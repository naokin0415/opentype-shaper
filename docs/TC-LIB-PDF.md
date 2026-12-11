# Using opentype-shaper with tc-lib-pdf

[tc-lib-pdf](https://github.com/tecnickcom/tc-lib-pdf) writes text one character after the other, without shaping. Its
fonts imported as `TrueTypeUnicode` use glyph indexes as character codes, so a PDF made with it can show any glyph of
the font: the glyphs that opentype-shaper chooses and places, for Arabic, Hindi, Thai and the other shaped scripts.
`ShapedText` in `examples/tc-lib-pdf/ShapedText.php` draws them with tc-lib-pdf's public API only, tc-lib-pdf as
released. Tested with tc-lib-pdf 8.90.1 (tc-lib-pdf-font 4.10.2) and 8.85.1 (4.9.3).

`examples/tc-lib-pdf.php` draws each sample with tc-lib-pdf alone and with `ShapedText`, then paragraphs (in this
repository, not in the library's release):

    composer require tuh/opentype-shaper tecnickcom/tc-lib-pdf
    php examples/tc-lib-pdf.php vendor/autoload.php <font dir> out.pdf

The same class, with the same methods, is in `examples/php-pdf/` for php-pdf; docs/DOMPDF-AND-PHP-PDF.md.

## Use

```php
require 'examples/tc-lib-pdf/ShapedText.php';

define('K_PATH_FONTS', '/path/to/converted-fonts/');
$pdf = new \Com\Tecnick\Pdf\Tcpdf();
$pdf->addPage();

$hindi = new ShapedText($pdf, 'NotoSansDevanagari-Regular.ttf', K_PATH_FONTS);
$hindi->line('किताब, क्षत्रिय', 20, 40, 12);                        // x 20 mm, baseline 40 mm, 12 pt
$y = $hindi->paragraph($text, 20, 50, 170, 12, 7, 'left');        // width 170 mm, leading 7 mm
```

- Positions and widths are in tc-lib-pdf's user units (millimetres by default), y from the top of the page; font sizes
  in points.
- `line()` draws one line (an optional last argument is a color: a name, `'#rrggbb'`, ...); `width()` measures it;
  `lines()` breaks text into lines no wider than a width; `paragraph()` draws them, left, center or right aligned, and
  returns the baseline after the last line.
- The constructor takes, after the font directory, the paragraph direction (`0` left to right, `1` right to left,
  `null` by the first strong character) and a BCP 47 language tag, for the forms a font has for a language
  (`language: 'mr'`, ...).
- `ShapedText::importFont()` converts a font for tc-lib-pdf as `TrueTypeUnicode` the first time, into the font
  directory, and gives its name; tc-lib-pdf refuses to convert a font again. Convert each font once and keep the
  converted files: conversion reads the whole font. tc-lib-pdf-font writes the font's glyph count (`numGlyphs`) in the
  definition file only for fonts with variation sequences; `importFont()` adds it (from the font's `maxp` table) when
  it is not there, so that a glyph drawn for other characters (त, and the cluster ता) gets a code for each. `fontName()` gives that name, for tc-lib-pdf's own text functions in
  the same font.

## How it works

1. A line is cut into runs of one script and one direction, in drawing order (`examples/text-runs/TextRuns.php`,
   UAX #9 with bundled Unicode 17.0 data), and each run is shaped (`ShapedLine.php`). A line with no character that
   needs shaping is shaped as a whole, for the font's kerning and ligatures.
2. Each glyph is written with its own `Td`, at the place the shaper gave it, so the widths the PDF declares for the
   glyphs do not change where they are drawn.
3. Each glyph is recorded with the font (`$pdf->font->addUsedGlyph()`), so that it is kept in the font's subset with its
   characters in the ToUnicode map: the characters of its cluster for the first glyph of a cluster; for the others,
   which bring no text, the character the font maps to the glyph, or U+200B (zero width space) when none does. The code
   of a glyph then keeps its character and its width when tc-lib-pdf's own text functions use the same glyph in the same
   font.
4. The text of the line, in reading order, is its /ActualText, which PDF readers use for search and copy first.
5. Lines are broken where `examples/text-runs/LineBreaks.php` allows: with the intl extension, ICU's line breaking
   (UAX #14, with dictionaries that find the words of Thai, Lao, Khmer and Burmese); without it, after spaces.

It uses tc-lib-pdf's public API: `$pdf->font->insert()`, `getFont()`, `getGidForOrd()`, `addUsedGlyph()`,
`$pdf->page->addContent()`, `$pdf->color->getPdfFillColor()`, `$pdf->toPoints()`, `$pdf->toYPoints()`, `$pdf->toUnit()`.

## Limits

- **Fonts converted elsewhere**: a font converted without `importFont()` may lack its glyph count (above). tc-lib-pdf
  then gives a glyph drawn for other characters one code, and the ToUnicode map keeps the characters of its first use:
  readers that use /ActualText (Acrobat, poppler, MuPDF) copy the right text, those that only read the ToUnicode map
  (pdfminer, pypdf) may not.
- **Right to left**: readers that use /ActualText copy the text in reading order; others extract it in the order it is
  drawn.
- **Fonts with Apple AAT tables**: `Shaper::needsHarfBuzz()` tells; this library shapes them with their OpenType tables
  only (README, *HarfBuzz compiled to PHP*).
- One font per `ShapedText`: text whose characters need two fonts is drawn as two lines placed side by side (`width()`
  gives where the second starts).

## Checking the result

- Look at it: conjuncts and reordered vowel signs (Indic), joined letters (Arabic), stacked marks (Thai) are visible at
  once.
- `pdftotext out.pdf -` gives the text back.
- `pdffonts out.pdf`: each font is a `CID TrueType` with `Identity-H` encoding, embedded, with a ToUnicode map (`uni
  yes`).
