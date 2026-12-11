<?php

// Helpers of the examples, on tc-lib-pdf's public API: tcLibFont() converts a font for tc-lib-pdf once, glyphRun()
// gives each glyph of opentype-shaper's result its characters, and glyphRunContent() writes the glyphs as PDF content.

declare(strict_types=1);

use OpenTypeShaper\Unicode;

/**
 * The glyphs of one run as glyphRunContent() takes them: each glyph with its advance and offset in font units, and the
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
 * The name of a TrueType font converted for tc-lib-pdf ('TrueTypeUnicode': its character codes are glyph indices,
 * which glyphRunContent() needs), converted into $dir the first time only: tc-lib-pdf refuses to convert a font again,
 * and names it after its file name as below. The font's glyph count is added to its definition file when tc-lib-pdf
 * did not write it (tc-lib-pdf-font writes it only for fonts with variation sequences): tc-lib-pdf numbers from it the
 * codes it gives a glyph drawn for other characters (a glyph drawn for त and for the cluster ता), and without it gives
 * such a glyph one code, whose characters in the ToUnicode map are those of its first use.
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
    $definition = (string) file_get_contents($dir . $name . '.json');
    $glyphs = glyphCount($file);
    if ($glyphs > 0 && !str_contains($definition, '"numGlyphs":') && str_starts_with($definition, '{')) {
        file_put_contents($dir . $name . '.json', '{"numGlyphs":' . $glyphs . ',' . substr($definition, 1));
    }
    return $name;
}

/** The number of glyphs of a TrueType font (its maxp table); 0 when it cannot be read */
function glyphCount(string $file): int
{
    $data = (string) file_get_contents($file);
    $tables = strlen($data) >= 12 ? unpack('n', $data, 4)[1] : 0;
    for ($i = 0; $i < $tables && (28 + (16 * $i)) <= strlen($data); $i++) {
        $record = 12 + (16 * $i);
        if (substr($data, $record, 4) === 'maxp') {
            $offset = unpack('N', $data, $record + 8)[1];
            return ($offset + 6) <= strlen($data) ? unpack('n', $data, $offset + 4)[1] : 0;
        }
    }
    return 0;
}

/**
 * The character the current font of $pdf maps to each glyph (the lowest code point, when several map to one glyph),
 * read once per font.
 *
 * @return array<int, int> glyph index => code point
 */
function glyphCharacters(\Com\Tecnick\Pdf\Tcpdf $pdf, string $key): array
{
    /** @var array<string, array<int, int>> $maps */
    static $maps = [];
    if (!isset($maps[$key])) {
        $map = [];
        $data = $pdf->font->getFont($key);
        $ords = array_keys($data['cw'] + ($data['ctgu'] ?? []));
        sort($ords);
        foreach ($ords as $ord) {
            $gid = $pdf->font->getGidForOrd((int) $ord);
            if ($gid > 0 && !isset($map[$gid])) {
                $map[$gid] = (int) $ord;
            }
        }
        $maps[$key] = $map;
    }

    return $maps[$key];
}

/**
 * PDF content that draws a run of shaped glyphs (glyphRun()) with the current font of $pdf, at $x and the baseline $y
 * (tc-lib-pdf's user units), with tc-lib-pdf's public API only. Each glyph is placed where the shaper put it (its own
 * Td, so the widths the PDF declares for the glyphs do not matter), and is recorded with the font so that it is kept in
 * the subset with its characters in the ToUnicode map: the characters of its cluster for the first glyph of a cluster;
 * for the others, which bring no text, the character the font maps to the glyph (glyphCharacters()), or U+200B (zero
 * width space) when none does. The code of a glyph then keeps its character and its width when tc-lib-pdf's own text
 * functions use the same glyph in the same font. The run's text, in reading order, is its /ActualText, which PDF readers
 * use for search and copy.
 *
 * @param list<array{gid: int, xadv: int, xoff: int, yoff: int, text?: list<int>}> $glyphs
 */
function glyphRunContent(
    \Com\Tecnick\Pdf\Tcpdf $pdf,
    array $glyphs,
    float $x,
    float $y,
    int $upem,
    string $text,
): string {
    $font = $pdf->font->getCurrentFont();
    if (!$pdf->font->isCurrentGidEncoded()) {
        throw new RuntimeException('the current font must be imported as TrueTypeUnicode (tcLibFont())');
    }
    $scale = $font['size'] / $upem; // font units to points
    $ops = '';
    [$pen, $lastX, $lastY] = [0.0, 0.0, 0.0];
    foreach ($glyphs as $glyph) {
        $code = $glyph['gid'];
        if (($glyph['text'] ?? []) !== []) {
            $code = $pdf->font->addUsedGlyph($font['key'], $code, $glyph['text']);
        } elseif (!isset($pdf->font->getFont($font['key'])['usedgid'][$code])) {
            $pdf->font->addUsedGlyph($font['key'], $code, [glyphCharacters($pdf, $font['key'])[$code] ?? 0x200B]);
        }
        $gx = $pen + ($glyph['xoff'] * $scale);
        $gy = $glyph['yoff'] * $scale;
        $ops .= sprintf("%F %F Td <%04X> Tj\n", $gx - $lastX, $gy - $lastY, $code);
        [$lastX, $lastY] = [$gx, $gy];
        $pen += $glyph['xadv'] * $scale;
    }
    $content = sprintf("BT\n%s\n%F %F Td\n%sET\n", $font['outraw'], $pdf->toPoints($x), $pdf->toYPoints($y), $ops);
    $utf16 = strtoupper(bin2hex((string) mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')));
    return "/Span <</ActualText <FEFF{$utf16}>>> BDC\n{$content}EMC\n";
}
