<?php

// Helpers of the examples: tcLibFont() converts a font for tc-lib-pdf once, glyphRun() puts opentype-shaper's result in
// the form tc-lib-pdf's Text::getGlyphRun() takes.

declare(strict_types=1);

use OpenTypeShaper\Unicode;

/**
 * The glyphs of one run as getGlyphRun() takes them: each glyph with its advance and offset in font units, and the
 * characters of each cluster given to the first glyph of the cluster (the ToUnicode map; the other glyphs get none).
 *
 * @return list<array{gid: int, xadv: int, xoff: int, yoff: int, text?: list<int>}>
 */
function glyphRun(array $shaped, string $text): array
{
    $chars = Unicode::codepoints($text); // [code point, byte offset]
    $starts = array_values(array_unique(array_column($shaped['glyphs'], 4)));
    sort($starts);
    $run = [];
    $done = [];
    foreach ($shaped['glyphs'] as [$gid, $xoff, $yoff, $xadv, $cluster]) {
        $glyph = ['gid' => $gid, 'xadv' => $xadv, 'xoff' => $xoff, 'yoff' => $yoff];
        if (!isset($done[$cluster])) {
            $done[$cluster] = true;
            $end = $starts[array_search($cluster, $starts, true) + 1] ?? strlen($text);
            $glyph['text'] = [];
            foreach ($chars as [$cp, $byte]) {
                if ($byte >= $cluster && $byte < $end) {
                    $glyph['text'][] = $cp;
                }
            }
        }
        $run[] = $glyph;
    }
    return $run;
}

/**
 * The name of a TrueType font converted for tc-lib-pdf ('TrueTypeUnicode': its character codes are glyph indices, which
 * getGlyphRun() needs), converted into $dir the first time only: tc-lib-pdf refuses to convert a font again, and names
 * it after its file name as below.
 */
function tcLibFont(string $file, string $dir): string
{
    $name = str_replace(
        ['bold', 'oblique', 'italic', 'regular'],
        ['b', 'i', 'i', ''],
        (string) preg_replace('/[^a-z0-9_]/', '', strtolower(pathinfo($file, PATHINFO_FILENAME))),
    );
    if (!is_file($dir . $name . '.json')) {
        $name = (new \Com\Tecnick\Pdf\Font\Import($file, $dir, 'TrueTypeUnicode', '', 32, 3, 1, false))->getFontName();
    }
    return $name;
}
