<?php

declare(strict_types=1);

namespace Spmt\SeUpdater\Console\Command;

use Spmt\SeUpdater\Binary\TrustedBinaryLocator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * Replaces bin/magento setup:upgrade with the se-updater binary.
 *
 * se-updater skips Magento's setup when nothing setup-relevant changed and otherwise runs
 * Magento's own setup:upgrade itself, so the command line and output stay the same.
 *
 * The command steps aside (isEnabled() returns false, so Magento's own setup:upgrade is used
 * in-process) when se-updater's native fallback is calling bin/magento, when no trusted binary
 * exists, or when the command line carries an option this wrapper does not map.
 */
class SetupUpgradeCommand extends Command
{
    public const NAME = 'setup:upgrade';

    /**
     * Set by se-updater on its native fallback child and by --standard.
     */
    public const NATIVE_GUARD_ENV = 'SE_UPDATER_NATIVE';

    /** PHP binary se-updater uses for its scripts and native setup:upgrade. */
    public const PHP_ENV = 'SE_UPDATER_PHP';

    private const OPTION_KEEP_GENERATED = 'keep-generated';
    private const OPTION_STANDARD = 'standard';

    /**
     * Option tokens this wrapper understands. Anything else means the caller wants a Magento
     * setup:upgrade feature (safe mode, data restore, DDL dry-run, ...) that only Magento's own
     * command implements.
     */
    private const SUPPORTED_OPTION_TOKENS = [
        '--keep-generated',
        '--standard',
        '-n', '--no-interaction',
        '-q', '--quiet', '--silent',
        '-v', '-vv', '-vvv', '--verbose',
        '--ansi', '--no-ansi',
        '-h', '--help',
    ];

    /**
     * @var bool|null Cached result of isEnabled()
     */
    private ?bool $enabled = null;

    /**
     * @param TrustedBinaryLocator $binaryLocator
     * @param string[]|null $argv Command line; defaults to $_SERVER['argv']
     * @param array|null $environment Environment (name => value); defaults to the process environment
     * @param string|null $magentoRoot Defaults to BP
     * @param string|null $phpBinary Defaults to PHP_BINARY
     */
    public function __construct(
        private readonly TrustedBinaryLocator $binaryLocator,
        private readonly ?array $argv = null,
        private readonly ?array $environment = null,
        private readonly ?string $magentoRoot = null,
        private readonly ?string $phpBinary = null
    ) {
        parent::__construct(self::NAME);
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName(self::NAME)
            ->setDescription(
                'Upgrades the Magento application, DB data, and schema (skipped by se-updater when nothing changed)'
            )
            ->addOption(
                self::OPTION_KEEP_GENERATED,
                null,
                InputOption::VALUE_NONE,
                'Prevents generated files from being deleted.'
            )
            ->addOption(
                self::OPTION_STANDARD,
                null,
                InputOption::VALUE_NONE,
                "Run Magento's standard setup:upgrade instead of se-updater"
            );
    }

    /**
     * Hand setup:upgrade back to Magento when se-updater cannot run it.
     *
     * Symfony only registers enabled commands, so returning false leaves Magento's own command.
     *
     * @return bool
     */
    public function isEnabled(): bool
    {
        if ($this->enabled !== null) {
            return $this->enabled;
        }

        return $this->enabled = !$this->nativeGuardSet()
            && $this->binaryLocator->locate() !== null
            && $this->onlySupportedOptions();
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $keepGenerated = (bool)$input->getOption(self::OPTION_KEEP_GENERATED);

        if ($input->getOption(self::OPTION_STANDARD)) {
            $command = [$this->phpBinary ?? PHP_BINARY, $this->root() . '/bin/magento', self::NAME];
            if ($keepGenerated) {
                $command[] = '--' . self::OPTION_KEEP_GENERATED;
            }
            // The child writes to a pipe, so Magento cannot see the terminal; pass the decision on.
            $command[] = $output->isDecorated() ? '--ansi' : '--no-ansi';
            return $this->runStreaming($command, [self::NATIVE_GUARD_ENV => '1'], $output);
        }

        $binary = $this->binaryLocator->locate();
        if ($binary === null) {
            // isEnabled() prevents this; kept as a fail-safe if the binary vanished meanwhile.
            $output->writeln('<error>se-updater binary is unavailable: ' . $this->binaryLocator->reason() . '</error>');
            $output->writeln("<error>Run 'bin/magento setup:upgrade --standard' to use Magento's own command.</error>");
            return Command::FAILURE;
        }

        // se-updater writes to our pipe, so it cannot detect the terminal itself.
        $command = [
            $binary,
            '--root',
            $this->root(),
            '--color',
            $output->isDecorated() ? 'always' : 'never',
            'upgrade',
        ];
        if ($keepGenerated) {
            $command[] = '--' . self::OPTION_KEEP_GENERATED;
        }
        if ($output->isVerbose()) {
            $command[] = '--explain';
        }
        // se-updater's stderr is our pipe too, so its own terminal check for the skip notice is
        // always false. Ask for the notice when our stderr is a terminal; otherwise omit the flag,
        // which means no notice and also works with binaries that predate it.
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        if ($errorOutput->isDecorated() && $this->supportsSkipNotice($binary)) {
            $command[] = '--skip-notice';
            $command[] = 'always';
        }

        return $this->runStreaming($command, $this->phpEnvironment(), $output);
    }

    /**
     * Environment that points se-updater at the PHP running this command.
     *
     * The se-updater binary runs PHP for its scripts and for native setup:upgrade. The caller's own
     * SE_UPDATER_PHP wins; older binaries ignore the variable.
     *
     * @return array<string, string>
     */
    private function phpEnvironment(): array
    {
        $preset = $this->environment !== null
            ? ($this->environment[self::PHP_ENV] ?? null)
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- Real environment unless one is injected.
            : (getenv(self::PHP_ENV) ?: null);
        if ($preset !== null && $preset !== '') {
            return [];
        }
        $php = $this->phpBinary ?? PHP_BINARY;
        // PHP_BINARY can be empty under some SAPIs.
        return $php === '' ? [] : [self::PHP_ENV => $php];
    }

    /**
     * Runs a child process, streams its output unchanged and returns its exit code.
     *
     * @param string[] $command
     * @param array $extraEnvironment Variables (name => value) added to the child's environment
     * @param OutputInterface $output
     * @return int
     */
    private function runStreaming(array $command, array $extraEnvironment, OutputInterface $output): int
    {
        $process = new Process($command, $this->root(), $extraEnvironment === [] ? null : $extraEnvironment);
        // Native setup:upgrade can take minutes; se-updater has its own lock.
        $process->setTimeout(null);
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        $exitCode = $process->run(
            static function (string $type, string $buffer) use ($output, $errorOutput): void {
                $target = $type === Process::ERR ? $errorOutput : $output;
                $target->write($buffer, false, OutputInterface::OUTPUT_RAW);
            }
        );

        return $exitCode ?? Command::FAILURE;
    }

    /**
     * Whether the binary knows --skip-notice (added after the first releases).
     *
     * @param string $binary
     * @return bool
     */
    private function supportsSkipNotice(string $binary): bool
    {
        $process = new Process([$binary, 'upgrade', '--help'], $this->root());
        $process->setTimeout(10);
        try {
            $process->run();
        } catch (\Throwable) {
            return false;
        }

        return $process->isSuccessful() && str_contains($process->getOutput(), '--skip-notice');
    }

    /**
     * Whether se-updater's native fallback is running this process (loop guard).
     *
     * @return bool
     */
    private function nativeGuardSet(): bool
    {
        $value = $this->environment !== null
            ? ($this->environment[self::NATIVE_GUARD_ENV] ?? null)
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- Real environment unless one is injected.
            : (getenv(self::NATIVE_GUARD_ENV) ?: null);

        return $value !== null && $value !== '' && $value !== '0';
    }

    /**
     * Whether the command line uses only options se-updater maps.
     *
     * @return bool
     */
    private function onlySupportedOptions(): bool
    {
        // phpcs:ignore Magento2.Security.Superglobal -- bin/magento's argv; isEnabled() runs before input parsing.
        $argv = $this->argv ?? ($_SERVER['argv'] ?? []);
        foreach (array_slice($argv, 1) as $token) {
            $token = (string)$token;
            if ($token === '--') {
                return false;
            }
            if ($token === '' || $token[0] !== '-') {
                continue;
            }
            if (!in_array($token, self::SUPPORTED_OPTION_TOKENS, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The Magento root without a trailing slash.
     *
     * @return string
     */
    private function root(): string
    {
        return rtrim($this->magentoRoot ?? BP, '/');
    }
}
