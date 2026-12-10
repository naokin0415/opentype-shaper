<?php

declare(strict_types=1);

namespace OpenTypeShaper\Tests;

/**
 * The fixture files of tests/fixtures: a font, test texts and the glyphs HarfBuzz gave for them
 *
 * @phpstan-type Fixture array{
 *     file: string, script: string, font: string, bot?: bool, language?: string,
 *     cases: list<array{text: string, glyphs: list<list<int>>}>
 * }
 */
final class Fixtures
{
    /** @return list<Fixture> */
    public static function all(): array
    {
        $files = glob(__DIR__ . '/fixtures/*.json');
        $r = [];
        foreach ($files === false ? [] : $files as $file) {
            /** @var array{script: string, font: string, bot?: bool, language?: string, cases: list<array{text: string, glyphs: list<list<int>>}>} $fx */
            $fx = json_decode((string) file_get_contents($file), true);
            $r[] = ['file' => $file, ...$fx];
        }
        return $r;
    }

    /**
     * Shaping options of a fixture ('bot', 'language')
     *
     * @param Fixture $fx
     * @return array{bot?: bool, language?: string}
     */
    public static function options(array $fx): array
    {
        $o = [];
        if ($fx['bot'] ?? false) {
            $o['bot'] = true;
        }
        if (isset($fx['language'])) {
            $o['language'] = $fx['language'];
        }
        return $o;
    }
}
