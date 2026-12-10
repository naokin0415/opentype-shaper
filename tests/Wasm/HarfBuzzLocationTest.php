<?php

declare(strict_types=1);

namespace OpenTypeShaper\Tests\Wasm;

use OpenTypeShaper\Wasm\HarfBuzzCompiled;
use PHPUnit\Framework\TestCase;

/** Where HarfBuzz compiled to PHP is: wasm/ of the package opentype-shaper-harfbuzz, else wasm/ of a source checkout */
final class HarfBuzzLocationTest extends TestCase
{
    public function testSourceCheckout(): void
    {
        $this->assertSame(dirname(__DIR__, 2) . '/wasm', HarfBuzzCompiled::dir());
        $this->assertFileExists(HarfBuzzCompiled::file());
    }

    public function testPackage(): void
    {
        $package = sys_get_temp_dir() . '/ots-harfbuzz-' . (string) getmypid();
        mkdir($package . '/wasm', 0o777, true);
        mkdir($package . '/src');
        copy(
            dirname(__DIR__, 2) . '/packages/harfbuzz/src/HarfBuzzCompiled.php',
            $package . '/src/HarfBuzzCompiled.php',
        );
        try {
            // the class of the package, read in a process of its own (this one has loaded the checkout's)
            $code =
                'require '
                . var_export($package . '/src/HarfBuzzCompiled.php', true)
                . '; echo OpenTypeShaper\\Wasm\\HarfBuzzCompiled::dir();';
            $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code));
            $this->assertSame($package . '/wasm', $out);
        } finally {
            unlink($package . '/src/HarfBuzzCompiled.php');
            rmdir($package . '/src');
            rmdir($package . '/wasm');
            rmdir($package);
        }
    }
}
