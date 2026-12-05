<?php

declare(strict_types=1);

namespace Spmt\SeUpdater\Binary;

/**
 * Finds an se-updater binary that is safe to execute from bin/magento.
 *
 * The binary runs with the deploy user's rights, so it must be at least as protected as the
 * PHP code bin/magento already executes:
 *
 * - its real path is inside the Magento project root (symlinks are resolved, so a Composer
 *   path repository under the root is fine, but nothing may point outside it);
 * - it is owned by the current user or root;
 * - no file or directory from the root down to it is world-writable;
 * - group-writable is accepted only when the project root itself is group-writable, i.e. the
 *   same group can already change the application's code.
 */
class TrustedBinaryLocator
{
    /**
     * Binary locations relative to the Magento root, in priority order.
     */
    public const CANDIDATES = [
        'vendor/spmt/magento2-spmt-se-updater/bin/se-updater',
        'rust/se-updater/target/release/se-updater',
    ];

    private const GROUP_WRITE = 0020;
    private const WORLD_WRITE = 0002;

    /**
     * Resolved result, cached per instance because isEnabled() runs on every bin/magento call.
     *
     * @var array{path: ?string, reason: string}|null
     */
    private ?array $result = null;

    /**
     * @param string|null $root Magento root; defaults to BP
     * @param string[]|null $candidates Relative candidate paths; defaults to CANDIDATES
     * @param int|null $userId Effective user id; defaults to the current process user
     */
    public function __construct(
        private readonly ?string $root = null,
        private readonly ?array $candidates = null,
        private readonly ?int $userId = null
    ) {
    }

    /**
     * Absolute real path of the first trusted binary, or null when none is trusted.
     *
     * @return string|null
     */
    public function locate(): ?string
    {
        return $this->resolve()['path'];
    }

    /**
     * Why no binary was found (or which one was selected), for diagnostics.
     *
     * @return string
     */
    public function reason(): string
    {
        return $this->resolve()['reason'];
    }

    // phpcs:disable Magento2.Functions.DiscouragedFunction -- Trust checks need the raw stat data
    // (real path behind symlinks, owner, permission bits) that Magento's filesystem driver does
    // not expose, and run before the binary is executed.

    /**
     * Resolves the first trusted candidate once and caches the result.
     *
     * @return array{path: ?string, reason: string}
     */
    private function resolve(): array
    {
        if ($this->result !== null) {
            return $this->result;
        }

        $root = realpath($this->root ?? (defined('BP') ? BP : ''));
        if ($root === false || $root === '') {
            return $this->result = ['path' => null, 'reason' => 'Magento root could not be resolved'];
        }

        $reasons = [];
        foreach ($this->candidates ?? self::CANDIDATES as $relative) {
            $problem = $this->problemWith($root, $relative);
            if ($problem === null) {
                $path = (string)realpath($root . DIRECTORY_SEPARATOR . $relative);
                return $this->result = ['path' => $path, 'reason' => 'using ' . $relative];
            }
            $reasons[] = $relative . ': ' . $problem;
        }

        return $this->result = ['path' => null, 'reason' => implode('; ', $reasons)];
    }

    /**
     * Returns null when the candidate is trusted, otherwise a short explanation.
     *
     * @param string $root
     * @param string $relative
     * @return string|null
     */
    private function problemWith(string $root, string $relative): ?string
    {
        $candidate = $root . DIRECTORY_SEPARATOR . $relative;
        if (!is_file($candidate)) {
            return 'not found';
        }
        if (!is_executable($candidate)) {
            return 'not executable';
        }

        $real = realpath($candidate);
        if ($real === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            return 'resolves outside the Magento root';
        }

        $owner = fileowner($real);
        $userId = $this->currentUserId();
        if ($userId === null) {
            return 'current user id is unavailable (posix extension missing)';
        }
        if ($owner !== $userId && $owner !== 0) {
            return 'owned by uid ' . $owner . ', expected the current user or root';
        }

        $rootPermissions = fileperms($root);
        if ($rootPermissions === false) {
            return 'Magento root permissions are unreadable';
        }
        $groupWritableAllowed = ($rootPermissions & self::GROUP_WRITE) !== 0;

        $current = $root;
        $paths = [$root];
        foreach (explode(DIRECTORY_SEPARATOR, substr($real, strlen($root) + 1)) as $part) {
            $current .= DIRECTORY_SEPARATOR . $part;
            $paths[] = $current;
        }
        foreach ($paths as $path) {
            $permissions = fileperms($path);
            if ($permissions === false) {
                return 'permissions of ' . $path . ' are unreadable';
            }
            if (($permissions & self::WORLD_WRITE) !== 0) {
                return $path . ' is world-writable';
            }
            if (!$groupWritableAllowed && ($permissions & self::GROUP_WRITE) !== 0) {
                return $path . ' is group-writable while the Magento root is not';
            }
        }

        return null;
    }

    /**
     * The effective user id, or null without the posix extension.
     *
     * @return int|null
     */
    private function currentUserId(): ?int
    {
        if ($this->userId !== null) {
            return $this->userId;
        }

        return function_exists('posix_geteuid') ? posix_geteuid() : null;
    }
    // phpcs:enable Magento2.Functions.DiscouragedFunction
}
