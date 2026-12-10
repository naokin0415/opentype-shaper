<?php

declare(strict_types=1);

use OpenTypeShaper\Shaper;
use OpenTypeShaper\Wasm\HarfBuzzCompiled;
use PHPUnit\Framework\TestCase;

/**
 * Scripts beyond the corpus comparison (all of HarfBuzz's Universal Shaping Engine, joining and right-to-left USE
 * scripts, other right-to-left scripts, Hangul, Indic3 fonts, fonts without GDEF or GPOS): the library against HarfBuzz
 * compiled to PHP, on subset Noto fonts and random strings (tools/make-script-fixtures.php, .py).
 */
final class ScriptsTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: list<string>}> */
    public static function fonts(): array
    {
        /** @var array<string, array{script: string, texts: list<string>}> $d */
        $d = json_decode((string) file_get_contents(__DIR__ . '/fixtures/scripts/texts.json'), true);
        $r = [];
        foreach ($d as $font => $x) {
            $r["{$x['script']} {$font}"] = [$font, $x['script'], $x['texts']];
        }
        return $r;
    }

    /**
     * @dataProvider fonts
     * @param list<string> $texts
     */
    public function testSameAsHarfBuzz(string $font, string $script, array $texts): void
    {
        if (!HarfBuzzCompiled::available()) {
            $this->markTestSkipped('HarfBuzz compiled to PHP needs 64-bit PHP 8.1 or later');
        }
        $path = __DIR__ . "/fixtures/scripts/{$font}";
        $hb = HarfBuzzCompiled::get();
        $s = new Shaper($path);
        foreach ($texts as $t) {
            $cps = implode(' ', array_map(static fn(string $c): string => sprintf(
                'U+%04X',
                (int) mb_ord($c, 'UTF-8'),
            ), mb_str_split($t)));
            $this->assertSame(
                $hb->shape($path, $t, [])['glyphs'],
                $s->shape($t)['glyphs'],
                "{$font} ({$script}): {$cps}",
            );
        }
    }
}
