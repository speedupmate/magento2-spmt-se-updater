<?php

declare(strict_types=1);

$packageRoot = dirname(__DIR__);
foreach ([$packageRoot . '/vendor/autoload.php', dirname(__DIR__, 3) . '/vendor/autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require_once $autoload;
        break;
    }
}

if (!defined('BP')) {
    define('BP', $packageRoot . '/Test/_tmp/bp');
}

spl_autoload_register(static function (string $class) use ($packageRoot): void {
    foreach (['Spmt\\SeUpdater\\Test\\Unit\\' => '/Test/Unit/', 'Spmt\\SeUpdater\\' => '/src/'] as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $packageRoot . $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
            return;
        }
    }
});
