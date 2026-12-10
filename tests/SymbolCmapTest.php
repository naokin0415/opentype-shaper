<?php

declare(strict_types=1);

use OpenTypeShaper\Internal\OtShaper;
use PHPUnit\Framework\TestCase;

/**
 * Symbol-encoded cmaps (platform 3, encoding 0), by the font page of a version-0 OS/2 table (HarfBuzz get_font_page):
 * page 0 looks U+0000..U+00FF up at U+F000..U+F0FF, pages 0xB200 and 0xB300 at the private-use code points of legacy
 * Arabic fonts. Fonts made by tools/gen-symbol-fonts.py.
 */
final class SymbolCmapTest extends TestCase
{
    public function testPageZeroMapsLatin1ToTheF000Range(): void
    {
        $s = new OtShaper(__DIR__ . '/fixtures/symbol-page0.ttf');
        $this->assertSame(1, $s->shape('A')['glyphs'][0][0] ?? null);
        $this->assertTrue($s->hasGlyph(0xF041));
    }

    public function testArabicPageMapsLettersToTheirPrivateUseCodePoints(): void
    {
        $s = new OtShaper(__DIR__ . '/fixtures/symbol-pageB200.ttf');
        $this->assertSame(2, $s->shape("\u{0627}")['glyphs'][0][0] ?? null);
        $this->assertFalse($s->hasGlyph(0x0628)); // no glyph at its private-use code point
    }
}
