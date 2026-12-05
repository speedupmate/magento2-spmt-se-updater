<?php

declare(strict_types=1);

namespace Spmt\SeUpdater\Test\Unit\Console\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Spmt\SeUpdater\Binary\TrustedBinaryLocator;
use Spmt\SeUpdater\Console\Command\SetupUpgradeCommand;
use Spmt\SeUpdater\Test\Unit\TempRoot;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\CommandLoader\FactoryCommandLoader;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

class SetupUpgradeCommandTest extends TestCase
{
    private const BINARY = 'rust/se-updater/target/release/se-updater';

    /**
     * Fake se-updater: prints its arguments and one stderr line.
     */
    private const FAKE_BINARY = <<<'SH'
        #!/bin/sh
        echo "args:$*"
        echo "stderr line" >&2
        exit 0
        SH;

    /**
     * Fake se-updater that knows --skip-notice: lists it in `upgrade --help`.
     */
    private const FAKE_BINARY_WITH_SKIP_NOTICE = <<<'SH'
        #!/bin/sh
        case "$*" in *--help*) echo "      --skip-notice <SKIP_NOTICE>"; exit 0;; esac
        echo "args:$*"
        exit 0
        SH;

    /**
     * Fake se-updater that reports which PHP it was asked to use.
     */
    private const FAKE_BINARY_PHP_ENV = <<<'SH'
        #!/bin/sh
        echo "php:${SE_UPDATER_PHP:-unset}"
        exit 0
        SH;

    private ?TempRoot $root = null;

    protected function tearDown(): void
    {
        $this->root?->remove();
    }

    public function testEnabledWithTrustedBinaryAndPlainCommandLine(): void
    {
        $this->assertTrue($this->command(['bin/magento', 'setup:upgrade', '--keep-generated'])->isEnabled());
    }

    public function testDisabledWhenNativeGuardIsSet(): void
    {
        $command = $this->command(['bin/magento', 'setup:upgrade'], ['SE_UPDATER_NATIVE' => '1']);

        $this->assertFalse($command->isEnabled());
    }

    public function testNativeGuardZeroOrEmptyDoesNotDisable(): void
    {
        $this->assertTrue($this->command(['bin/magento', 'setup:upgrade'], ['SE_UPDATER_NATIVE' => '0'])->isEnabled());
        $this->assertTrue($this->command(['bin/magento', 'setup:upgrade'], ['SE_UPDATER_NATIVE' => ''])->isEnabled());
    }

    public function testDisabledWithoutTrustedBinary(): void
    {
        $this->root = new TempRoot(0755);
        $command = new SetupUpgradeCommand(
            new TrustedBinaryLocator($this->root->path, [self::BINARY], posix_geteuid()),
            ['bin/magento', 'setup:upgrade'],
            [],
            $this->root->path
        );

        $this->assertFalse($command->isEnabled());
    }

    #[DataProvider('unmappedOptions')]
    public function testDisabledForOptionsOnlyMagentoImplements(string $option): void
    {
        $this->assertFalse($this->command(['bin/magento', 'setup:upgrade', $option])->isEnabled());
    }

    public static function unmappedOptions(): array
    {
        return [
            ['--safe-mode=1'],
            ['--data-restore=1'],
            ['--convert-old-scripts=1'],
            ['--dry-run=1'],
            ['--magento-init-params=MAGE_MODE=developer'],
            ['--'],
        ];
    }

    #[DataProvider('supportedOptions')]
    public function testEnabledForSupportedOptions(string $option): void
    {
        $this->assertTrue($this->command(['bin/magento', 'setup:upgrade', $option])->isEnabled());
    }

    public static function supportedOptions(): array
    {
        return [['--keep-generated'], ['--standard'], ['-n'], ['-q'], ['-vvv'], ['--no-ansi'], ['--help']];
    }

    public function testRunsSeUpdaterUpgradeAndStreamsOutput(): void
    {
        $command = $this->command(['bin/magento', 'setup:upgrade']);
        $tester = new CommandTester($command);

        $exit = $tester->execute(['--keep-generated' => true], ['capture_stderr_separately' => true]);

        $this->assertSame(0, $exit);
        $binary = realpath($this->root->path . '/' . self::BINARY);
        $this->assertSame(
            'args:--root ' . $this->root->path . " --color never upgrade --keep-generated\n",
            $tester->getDisplay()
        );
        $this->assertSame("stderr line\n", $tester->getErrorOutput());
        $this->assertNotFalse($binary);
    }

    public function testDefaultModeOmitsKeepGeneratedAndVerboseAddsExplain(): void
    {
        $tester = new CommandTester($this->command(['bin/magento', 'setup:upgrade']));

        $tester->execute(
            [],
            ['verbosity' => OutputInterface::VERBOSITY_VERBOSE, 'capture_stderr_separately' => true]
        );

        $this->assertSame(
            'args:--root ' . $this->root->path . " --color never upgrade --explain\n",
            $tester->getDisplay()
        );
    }

    public function testDecoratedOutputAsksSeUpdaterForColour(): void
    {
        $tester = new CommandTester($this->command(['bin/magento', 'setup:upgrade']));

        $tester->execute(['--keep-generated' => true], ['decorated' => true, 'capture_stderr_separately' => true]);

        $this->assertStringContainsString(' --color always upgrade --keep-generated', $tester->getDisplay());
    }

    public function testTerminalStderrAsksForSkipNoticeWhenBinarySupportsIt(): void
    {
        $tester = new CommandTester($this->command(['bin/magento', 'setup:upgrade']));
        $this->root->executable(self::BINARY, self::FAKE_BINARY_WITH_SKIP_NOTICE);

        $tester->execute(['--keep-generated' => true], ['decorated' => true, 'capture_stderr_separately' => true]);

        $this->assertStringContainsString(
            ' upgrade --keep-generated --skip-notice always',
            $tester->getDisplay()
        );
    }

    public function testOlderBinaryGetsNoSkipNoticeFlag(): void
    {
        $tester = new CommandTester($this->command(['bin/magento', 'setup:upgrade']));

        $tester->execute(['--keep-generated' => true], ['decorated' => true, 'capture_stderr_separately' => true]);

        $this->assertStringNotContainsString('--skip-notice', $tester->getDisplay());
    }

    public function testPipedStderrOmitsSkipNoticeFlag(): void
    {
        $tester = new CommandTester($this->command(['bin/magento', 'setup:upgrade']));
        $this->root->executable(self::BINARY, self::FAKE_BINARY_WITH_SKIP_NOTICE);

        $tester->execute(['--keep-generated' => true], ['capture_stderr_separately' => true]);

        $this->assertStringNotContainsString('--skip-notice', $tester->getDisplay());
    }

    public function testPassesItsOwnPhpBinaryToSeUpdater(): void
    {
        $command = $this->command(['bin/magento', 'setup:upgrade'], [], '/opt/php84/bin/php');
        $this->root->executable(self::BINARY, self::FAKE_BINARY_PHP_ENV);
        $tester = new CommandTester($command);

        $tester->execute([], ['capture_stderr_separately' => true]);

        $this->assertSame("php:/opt/php84/bin/php\n", $tester->getDisplay());
    }

    public function testCallerChosenPhpIsKept(): void
    {
        $command = $this->command(
            ['bin/magento', 'setup:upgrade'],
            ['SE_UPDATER_PHP' => '/caller/php'],
            '/opt/php84/bin/php'
        );
        $this->root->executable(self::BINARY, self::FAKE_BINARY_PHP_ENV);
        $tester = new CommandTester($command);

        $tester->execute([], ['capture_stderr_separately' => true]);

        // Not overridden by the companion; the child inherits the caller's environment.
        $this->assertStringNotContainsString('/opt/php84/bin/php', $tester->getDisplay());
    }

    public function testEmptyPhpBinarySetsNothing(): void
    {
        $command = $this->command(['bin/magento', 'setup:upgrade'], [], '');
        $this->root->executable(self::BINARY, self::FAKE_BINARY_PHP_ENV);
        $tester = new CommandTester($command);

        $tester->execute([], ['capture_stderr_separately' => true]);

        $this->assertSame("php:unset\n", $tester->getDisplay());
    }

    public function testReturnsSeUpdaterExitCode(): void
    {
        $this->root = new TempRoot(0755);
        $this->root->executable(self::BINARY, "#!/bin/sh\nexit 3\n");
        $tester = new CommandTester($this->command(['bin/magento', 'setup:upgrade']));

        $this->assertSame(3, $tester->execute([]));
    }

    public function testStandardRunsMagentoCommandWithNativeGuard(): void
    {
        $this->root = new TempRoot(0755);
        $this->root->executable(self::BINARY, self::FAKE_BINARY);
        // A fake bin/magento run by a fake PHP: report the guard and arguments.
        $this->root->executable('bin/magento', '');
        $php = $this->root->executable(
            'fake-php',
            "#!/bin/sh\necho \"guard:\$SE_UPDATER_NATIVE args:\$*\"\n"
        );
        $command = new SetupUpgradeCommand(
            $this->locator(),
            ['bin/magento', 'setup:upgrade', '--standard'],
            [],
            $this->root->path,
            $php
        );
        $tester = new CommandTester($command);

        $exit = $tester->execute(['--standard' => true, '--keep-generated' => true]);

        $this->assertSame(0, $exit);
        $this->assertSame(
            'guard:1 args:' . $this->root->path . "/bin/magento setup:upgrade --keep-generated --no-ansi\n",
            $tester->getDisplay()
        );
    }

    public function testRegisteredCommandTakesPrecedenceOverCommandLoader(): void
    {
        $magentoOwn = new Command('setup:upgrade');
        $application = new Application();
        $application->setCommandLoader(new FactoryCommandLoader(['setup:upgrade' => static fn() => $magentoOwn]));
        $ours = $this->command(['bin/magento', 'setup:upgrade']);

        $application->add($ours);

        $this->assertSame($ours, $application->get('setup:upgrade'));
    }

    public function testDisabledCommandLeavesMagentoCommandInPlace(): void
    {
        $magentoOwn = new Command('setup:upgrade');
        $application = new Application();
        $application->setCommandLoader(new FactoryCommandLoader(['setup:upgrade' => static fn() => $magentoOwn]));
        $ours = $this->command(['bin/magento', 'setup:upgrade'], ['SE_UPDATER_NATIVE' => '1']);

        $application->add($ours);

        $this->assertSame($magentoOwn, $application->get('setup:upgrade'));
    }

    /**
     * @param string[] $argv
     * @param array<string, string> $environment
     */
    private function command(array $argv, array $environment = [], ?string $phpBinary = null): SetupUpgradeCommand
    {
        $this->root ??= new TempRoot(0755);
        if (!is_file($this->root->path . '/' . self::BINARY)) {
            $this->root->executable(self::BINARY, self::FAKE_BINARY);
        }

        return new SetupUpgradeCommand($this->locator(), $argv, $environment, $this->root->path, $phpBinary);
    }

    private function locator(): TrustedBinaryLocator
    {
        return new TrustedBinaryLocator($this->root->path, [self::BINARY], posix_geteuid());
    }
}
