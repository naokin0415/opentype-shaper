<?php

declare(strict_types=1);

// Composer's autoloader when installed; otherwise a small PSR-4 loader (so the tests also run from a plain checkout)
$vendor = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($vendor)) {
    require $vendor;
    return;
}
spl_autoload_register(function ($class) {
    foreach ([
        'OpenTypeShaper\\Tests\\' => __DIR__ . '/',
        'OpenTypeShaper\\Wasm\\' => dirname(__DIR__) . '/packages/harfbuzz/src/',
        'OpenTypeShaper\\' => dirname(__DIR__) . '/src/',
    ] as $prefix => $dir) {
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
            continue;
        }
        $f = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($f)) {
            require $f;
        }
        return;
    }
});
