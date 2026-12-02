<?php

declare(strict_types=1);

namespace Spmt\SeUpdater\Test\Unit;

/**
 * Creates a throwaway Magento-like root with controlled permissions.
 */
final class TempRoot
{
    public readonly string $path;

    public function __construct(int $rootMode = 0755)
    {
        $base = sys_get_temp_dir() . '/spmt-se-updater-test-' . bin2hex(random_bytes(6));
        mkdir($base, 0700);
        $this->path = (string)realpath($base);
        chmod($this->path, $rootMode);
    }

    /**
     * Writes an executable script at $relative with each directory created at $dirMode.
     */
    public function executable(string $relative, string $script, int $dirMode = 0755, int $fileMode = 0755): string
    {
        $dir = $this->path;
        foreach (explode('/', dirname($relative)) as $part) {
            $dir .= '/' . $part;
            if (!is_dir($dir)) {
                mkdir($dir);
            }
            chmod($dir, $dirMode);
        }
        $file = $this->path . '/' . $relative;
        file_put_contents($file, $script);
        chmod($file, $fileMode);
        return $file;
    }

    public function remove(): void
    {
        exec('rm -rf ' . escapeshellarg($this->path));
    }
}
