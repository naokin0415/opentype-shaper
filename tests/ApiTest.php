<?php

declare(strict_types=1);

use OpenTypeShaper\Internal\CmapRanges;
use OpenTypeShaper\Wasm\HarfBuzzCompiled;
use PHPUnit\Framework\TestCase;

/** Public helpers that applications use to choose an engine and a font */
final class ApiTest extends TestCase
{
    public function testHarfBuzzCompiledAvailability(): void
    {
        $this->assertSame(PHP_INT_SIZE === 8, HarfBuzzCompiled::available());
    }

    public function testCmapRangesIsReadOnlyAndCounts(): void
    {
        $m = new CmapRanges([[0x41, 0x43, 5], [0x30, 0x31, 7], [0x50, 0x52, 0]]);
        $this->assertCount(5, $m, 'ranges mapped to glyph 0 are dropped');
        $this->assertSame(5, $m[0x42]);
        $this->assertTrue(isset($m[0x30]));
        $this->assertFalse(isset($m[0x51]));
        foreach ([
            static fn() => $m[0x60] = 1,
            static function () use ($m) {
                unset($m[0x41]);
            },
        ] as $write) {
            try {
                $write();
                $this->fail('write accepted');
            } catch (LogicException $e) {
                $this->assertSame('read-only character map', $e->getMessage());
            }
        }
    }
}
