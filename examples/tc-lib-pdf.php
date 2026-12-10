<?php

// Shaped text in a PDF made with tc-lib-pdf (docs/TC-LIB-PDF.md): opentype-shaper chooses and places the glyphs,
// tc-lib-pdf's Text::getGlyphRun() draws them, with their characters in the ToUnicode map so that the text can be
// searched and copied.
//
//   composer require tuh/opentype-shaper tecnickcom/tc-lib-pdf
//   php examples/tc-lib-pdf.php vendor/autoload.php NotoSansDevanagari-Regular.ttf 'मैं सहमत हूँ' out.pdf

declare(strict_types=1);

use OpenTypeShaper\Shaper;

[, $autoload, $fontFile, $text, $out] = $argv + [4 => 'example.pdf'];
require $autoload;

require __DIR__ . '/helpers.php';

// tc-lib-pdf converts a TrueType font into its own format, in K_PATH_FONTS (tcLibFont(): the first time only)
$fontDir = sys_get_temp_dir() . '/tc-lib-pdf-fonts/';
if (!is_dir($fontDir)) {
    mkdir($fontDir, 0o755, true);
}
define('K_PATH_FONTS', $fontDir);

$pdf = new \Com\Tecnick\Pdf\Tcpdf();
$pdf->addPage();
$font = $pdf->font->insert($pdf->pon, tcLibFont($fontFile, $fontDir), '', 18);
$pdf->page->addContent($font['out']);

$shaped = Shaper::forFont($fontFile)->shape($text, ['bot' => true]);
// x 20 mm, baseline 40 mm from the top (tc-lib-pdf's default unit and origin); the text, in reading order, as /ActualText
$pdf->page->addContent($pdf->getGlyphRun(glyphRun($shaped, $text), 20, 40, $shaped['upem'], $text));

// the width of the run, to place what follows: the sum of the advances, scaled to the font size (in points)
$width = array_sum(array_column($shaped['glyphs'], 3)) * 18 / $shaped['upem'];
printf("%s: %d glyphs, %.1f pt wide\n", $out, count($shaped['glyphs']), $width);

file_put_contents($out, $pdf->getOutPDFString());
