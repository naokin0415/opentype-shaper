<?php

declare(strict_types=1);

namespace OpenTypeShaper\Tests\Wasm;

use OpenTypeShaper\Wasm\HarfBuzzCompiled;
use PHPUnit\Framework\TestCase;

/** HarfBuzz translated to PHP (wasm/harfbuzz.php, tools/wasm2php.php) gives the results recorded from native HarfBuzz 12.3.2 */
final class HarfBuzzCompiledTest extends TestCase
{
    protected function setUp(): void
    {
        if (!HarfBuzzCompiled::available()) {
            $this->markTestSkipped('HarfBuzz compiled to PHP needs 64-bit PHP 8.1 or later');
        }
    }

    public function testVersion(): void
    {
        $this->assertSame('12.3.2', HarfBuzzCompiled::get()->version());
    }

    /**
     * The first case of every fixture (every case and the 132-font corpus were compared when the file was generated).
     * The fixtures hold HarfBuzz 12.3.2's results, which this library follows.
     */
    public function testMatchesNativeHarfBuzzOnFixtures(): void
    {
        $hb = HarfBuzzCompiled::get();
        $n = 0;
        foreach (\OpenTypeShaper\Tests\Fixtures::all() as $fx) {
            $c = $fx['cases'][0] ?? null;
            if ($c === null || $c['glyphs'] === []) {
                continue;
            }
            $this->assertSame(
                $c['glyphs'],
                $hb->shape(
                    __DIR__ . '/../fixtures/' . $fx['font'],
                    $c['text'],
                    \OpenTypeShaper\Tests\Fixtures::options($fx),
                )['glyphs'],
                basename($fx['file']) . ' ' . $c['text'],
            );
            $n++;
        }
        $this->assertGreaterThan(100, $n);
    }

    /** The generated code checks every memory access: a bad pointer is a WebAssembly trap, not a write past the memory */
    public function testOutOfBoundsAccessTraps(): void
    {
        $hb = HarfBuzzCompiled::get();
        $call = new \ReflectionMethod($hb, 'call');
        $this->expectExceptionMessage('wasm trap: out of bounds memory access');
        $call->invoke($hb, 'hb_buffer_get_length', 0xFFFF_FF00);
    }

    public function testInstanceStartsAgainAfterTrap(): void
    {
        $hb = HarfBuzzCompiled::get();
        $font = __DIR__ . '/../fixtures/fonts/deva.ttf';
        $before = $hb->shape($font, 'क्षत्रिय हिन्दी');
        $call = new \ReflectionMethod($hb, 'call');
        try {
            $call->invoke($hb, 'hb_buffer_get_length', 0xFFFF_FF00);
            $this->fail('no trap');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1); // the trap
        }
        $this->assertSame($before, $hb->shape($font, 'क्षत्रिय हिन्दी'));
    }

    public function testReleaseFreesAndReloads(): void
    {
        $hb = HarfBuzzCompiled::get();
        $font = __DIR__ . '/../fixtures/fonts/thai.ttf';
        $a = $hb->shape($font, 'สวัสดีครับ');
        $size = $hb->memoryBytes();
        for ($i = 0; $i < 50; $i++) {
            $hb->release($font);
            $hb->shape($font, 'สวัสดีครับ');
        }
        $this->assertSame($a, $hb->shape($font, 'สวัสดีครับ'));
        $this->assertSame($size, $hb->memoryBytes(), 'memory did not grow');
    }
}
