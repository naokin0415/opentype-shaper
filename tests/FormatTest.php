<?php

declare(strict_types=1);

namespace OpenTypeShaper\Tests;

use OpenTypeShaper\Shaper;
use PHPUnit\Framework\TestCase;

/**
 * Character maps that HarfBuzz does not read (tests/fixtures/format-cmap-mac-only, format-cmap2): HarfBuzz uses the
 * first subtable found by platform and encoding ((3,0), (3,10), (0,6), (0,4), (3,1), (0,3), (0,2), (0,1), (0,0)), never
 * the Macintosh (1,0) one, and maps nothing through a format it does not read (2, 8). Every character gets glyph 0
 * then; tools/make-fixtures.php does not record such results, so they are checked here.
 */
class FormatTest extends TestCase
{
    public function testUnreadCharacterMapsGiveGlyphZero(): void
    {
        foreach (['format-cmap-mac-only.ttf', 'format-cmap2.ttf'] as $f) {
            $r = (new Shaper(__DIR__ . '/fixtures/fonts/' . $f))->shape('กข');
            $this->assertSame([0, 0], array_column($r['glyphs'], 0), $f);
        }
    }
}
