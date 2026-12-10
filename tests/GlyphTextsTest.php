<?php

declare(strict_types=1);

use OpenTypeShaper\Shaper;
use PHPUnit\Framework\TestCase;

/** Text of glyphs from the cmap and the GSUB substitutions (for ToUnicode maps of PDFs) */
final class GlyphTextsTest extends TestCase
{
    public function testConjunctsAndHalfFormsGetTheirCharacters(): void
    {
        $font = __DIR__ . '/fixtures/fonts/deva.ttf';
        $sh = Shaper::forFont($font);
        $t = $sh->glyphTexts();
        // every glyph of a shaped conjunct has a text, and together they are the characters of the text (in some order)
        foreach (['क्ष', 'त्र', 'क्त', 'द्ध', 'श्र'] as $word) {
            $glyphs = $sh->shape($word)['glyphs'];
            $chars = '';
            foreach ($glyphs as $g) {
                $this->assertArrayHasKey($g[0], $t, "glyph {$g[0]} of {$word}");
                $chars .= $t[$g[0]] ?? '';
            }
            $sort = static function (string $s): string {
                $a = mb_str_split($s);
                sort($a);
                return implode('', $a);
            };
            $this->assertSame($sort($word), $sort($chars), $word);
        }
        $this->assertSame('क', $t[$sh->shape('क')['glyphs'][0][0] ?? -1] ?? null);
    }
}
