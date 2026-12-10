<?php

declare(strict_types=1);

namespace OpenTypeShaper\Tests;

use OpenTypeShaper\Shaper;
use PHPUnit\Framework\TestCase;

/**
 * Compares the shaping results with HarfBuzz's, recorded in tests/fixtures/<script>.json (see tools/make-fixtures.php).
 * The fonts in tests/fixtures/fonts are Noto and Google Fonts fonts, mostly subset to the test texts (SIL Open Font
 * License; see fonts/OFL.txt and fonts/FONTS.md).
 */
final class ShaperTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: list<list<int>>, 3: bool, 4: ?string}> */
    public static function fixtureCases(): array
    {
        $cases = [];
        foreach (\OpenTypeShaper\Tests\Fixtures::all() as $fx) {
            foreach ($fx['cases'] as $i => $c) {
                // named by the fixture file, so that two fixtures of one script never share a name
                $cases[basename($fx['file'], '.json') . " #{$i}"] = [
                    __DIR__ . '/fixtures/' . $fx['font'],
                    $c['text'],
                    $c['glyphs'],
                    $fx['bot'] ?? false,
                    $fx['language'] ?? null,
                ];
            }
        }
        return $cases;
    }

    /**
     * @dataProvider fixtureCases
     * @param list<list<int>> $expected
     */
    public function testMatchesHarfBuzz(
        string $font,
        string $text,
        array $expected,
        bool $bot = false,
        ?string $language = null,
    ): void {
        $this->assertSame(
            $expected,
            Shaper::forFont($font)->shape($text, array_filter([
                'bot' => $bot ? true : null,
                'language' => $language,
            ]))['glyphs'],
            $text,
        );
    }

    public function testEveryScriptHasFixtures(): void
    {
        $scripts = array_map(static fn(array $f): string => basename(
            $f['file'],
            '.json',
        ), \OpenTypeShaper\Tests\Fixtures::all());
        foreach ([
            'beng',
            'deva',
            'gujr',
            'guru',
            'khmr',
            'knda',
            'lao',
            'mlym',
            'mymr',
            'orya',
            'taml',
            'telu',
            'thai',
        ] as $s) {
            $this->assertContains($s, $scripts);
        }
        // fonts built in older styles: old-spec script tags, alternates called from rclt, duplicate kerning pairs, liga
        // off for Indic
        foreach ([
            'deva-oldspec',
            'telu-oldspec',
            'beng-alternate',
            'taml-duplicate-pairs',
            'deva-noliga',
            'mymr-graphite',
        ] as $s) {
            $this->assertContains($s, $scripts);
        }
    }

    /** Truncated or corrupt fonts: a RuntimeException, no PHP warnings, no endless work */
    public function testCorruptFontsFailCleanly(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/fixtures/fonts/deva.ttf');
        $warnings = 0;
        set_error_handler(static function () use (&$warnings) {
            $warnings++;
            return true;
        });
        try {
            foreach ([12, 100, 400, intdiv(strlen($src), 2)] as $cut) {
                $path = sys_get_temp_dir() . '/opentype-shaper-test-' . (int) getmypid() . '.ttf';
                file_put_contents($path, substr($src, 0, $cut));
                try {
                    (new Shaper($path))->shape('क्षत्रिय');
                    $this->fail("truncated at {$cut}: no exception");
                } catch (\RuntimeException $e) {
                    $this->addToAssertionCount(1);
                } finally {
                    unlink($path);
                }
            }
            // lookups with corrupt coverage ranges (a font that once made the shaper loop for minutes)
            $t = microtime(true);
            try {
                (new Shaper(__DIR__ . '/fixtures/fonts/corrupt-coverage.ttf'))->shape('क्षत्रिय हिन्दी ड़ि र्क');
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1); // refusing the font is fine: only the time matters
            }
            $this->assertLessThan(5.0, microtime(true) - $t);
        } finally {
            restore_error_handler();
        }
        $this->assertSame(0, $warnings);
    }

    public function testEmptyText(): void
    {
        $r = Shaper::forFont(__DIR__ . '/fixtures/fonts/thai.ttf')->shape('');
        $this->assertSame([], $r['glyphs']);
        $this->assertGreaterThan(0, $r['upem']);
    }

    public function testUnitsPerEm(): void
    {
        $this->assertSame(1000, Shaper::forFont(__DIR__ . '/fixtures/fonts/deva.ttf')->unitsPerEm());
    }

    public function testClustersAreByteOffsetsInOrder(): void
    {
        $text = 'ข้าพเจ้ายินยอม';
        $glyphs = Shaper::forFont(__DIR__ . '/fixtures/fonts/thai.ttf')->shape($text)['glyphs'];
        $prev = 0;
        foreach ($glyphs as $g) {
            $this->assertGreaterThanOrEqual($prev, $g[4]);
            $this->assertLessThan(strlen($text), $g[4]);
            $prev = $g[4];
        }
    }

    public function testUnreadableFontThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        new Shaper(__DIR__ . '/no-such-font.ttf');
    }

    public function testKernTableSkipsZwjAfterManualZwjLookup(): void
    {
        // GPOS 'mark' (manual ZWJ) and no GPOS 'kern', so the kern table applies; it skips ZWJ like HarfBuzz's
        // hb_kern_machine_t, whose apply context has auto_zwj, whatever the last lookup had (found with Segoe UI
        // Symbol)
        $g = Shaper::forFont(__DIR__ . '/fixtures/kern/latn-kern-mark.ttf')->shape("A\u{200D}V")['glyphs'];
        $this->assertSame([[36, 0, 0, 1220, 0], [3, 0, 0, 0, 0], [57, -40, 0, 1220, 4]], $g);
    }

    public function testIllFormedUtf8AsHarfBuzz(): void
    {
        // each byte of an ill-formed sequence is one U+FFFD with its own cluster (HarfBuzz hb_utf8_t)
        $g = Shaper::forFont(__DIR__ . '/fixtures/fonts/deva.ttf')->shape("क\xff\xc3ि\xe0\xa4")['glyphs'];
        $this->assertSame(
            [
                [37, 0, 0, 768, 0],
                [0, 0, 0, 600, 3],
                [0, 0, 0, 600, 4],
                [13, 0, 0, 259, 4],
                [535, 0, 0, 510, 4],
                [0, 0, 0, 600, 8],
                [0, 0, 0, 600, 9],
            ],
            $g,
        );
        $this->assertSame(
            [[0xFFFD, 0], [0x41, 1], [0xFFFD, 2], [0xFFFD, 3], [0xFFFD, 4]],
            \OpenTypeShaper\Unicode::codepoints("\xc0A\xed\xa0\x80"),
        );
    }

    public function testUnassignedDoesNotSetTheScript(): void
    {
        // HarfBuzz guess_segment_properties skips Common, Inherited and Unknown: the matra after an unassigned code
        // point is shaped by the Indic shaper (dotted circle), as after a space
        $g = Shaper::forFont(__DIR__ . '/fixtures/fonts/deva.ttf')->shape("\u{0378}\u{094B}")['glyphs'];
        $this->assertCount(3, $g);
    }

    public function testNoSpaceFallbackBeforeVariationSelector(): void
    {
        // HarfBuzz handle_variation_selector_cluster: nominal glyphs only, so a no-break space the font lacks stays
        // .notdef
        $g = Shaper::forFont(__DIR__ . '/fixtures/fonts/thai.ttf')->shape("\u{00A0}\u{E0100}")['glyphs'];
        $this->assertSame(0, $g[0][0] ?? null);
    }

    public function testLigatureStartingWithMarkBecomesLetter(): void
    {
        // HarfBuzz ligate_input: the ligature of U+05B1, ZWJ and U+05BD (ZWJ is not a mark in GDEF, so it gets a
        // ligature id) becomes a letter, so fallback positioning leaves it where it is
        $g = Shaper::forFont(__DIR__ . '/fixtures/kern/hebr-gposdflt.ttf')->shape(
            "\u{05D0}\u{05B1}\u{200D}\u{05BD}",
        )['glyphs'];
        $this->assertSame([[85, 0, 0, 0, 0], [7, 0, 0, 526, 0]], $g);
    }
}
