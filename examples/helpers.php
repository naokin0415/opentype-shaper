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
 * and names it after its file name as below.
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

/**
 * PDF content that draws a run of shaped glyphs (glyphRun()) with the current font of $pdf, at $x and the baseline $y
 * (tc-lib-pdf's user units), with tc-lib-pdf's public API only. Each glyph is placed where the shaper put it (its own
 * Td, so the widths the PDF declares for the glyphs do not matter), and is recorded with the font so that it is kept in
 * the subset with its characters in the ToUnicode map: the characters of its cluster for the first glyph of a cluster,
 * U+200B (zero width space) for the others, which have none of their own. The run's text, in reading order, is its
 * /ActualText, which PDF readers use for search and copy.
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
        $chars = ($glyph['text'] ?? []) !== [] ? $glyph['text'] : [0x200B];
        $code = $pdf->font->addUsedGlyph($font['key'], $glyph['gid'], $chars);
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
