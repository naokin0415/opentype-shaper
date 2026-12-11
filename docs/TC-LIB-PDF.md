# Using opentype-shaper with tc-lib-pdf

[tc-lib-pdf](https://github.com/tecnickcom/tc-lib-pdf) writes text one character after the
other, without shaping. Its fonts imported as `TrueTypeUnicode` use glyph indices as character codes, so a PDF made with
it can show any glyph of the font: the glyphs that opentype-shaper chooses and places, for Arabic, Hindi, Thai and the
other shaped scripts. `glyphRunContent()` in `examples/helpers.php` writes them as PDF content with tc-lib-pdf's public
API only, tc-lib-pdf as released. Tested with tc-lib-pdf 8.90.1 (tc-lib-pdf-font 4.10.2) and 8.85.1 (4.9.3).

`examples/tc-lib-pdf.php` is a complete example (in this repository, not in the library's release):

    composer require tuh/opentype-shaper tecnickcom/tc-lib-pdf
    php examples/tc-lib-pdf.php vendor/autoload.php NotoSansDevanagari-Regular.ttf 'मैं सहमत हूँ' out.pdf

## Steps

1. **Load the font for tc-lib-pdf**, converted as `TrueTypeUnicode`: its character codes are then glyph indices, which
   `glyphRunContent()` needs (it throws an exception for another font).

   ```php
   define('K_PATH_FONTS', '/path/to/converted-fonts/');
   $import = new \Com\Tecnick\Pdf\Font\Import($ttf, K_PATH_FONTS, 'TrueTypeUnicode', '', 32, 3, 1, false);
   $pdf->font->insert($pdf->pon, $import->getFontName(), '', 12);
   ```

   Convert each font once and keep the converted files (`getFontName()` gives the name to insert); conversion reads
   the whole font.

   tc-lib-pdf-font writes the font's glyph count (`numGlyphs`) in the definition file only for fonts with variation
   sequences. Without it, `addUsedGlyph()` gives a glyph drawn for other characters (त, and the cluster ता) one code,
   and the ToUnicode map keeps the characters of its first use. `tcLibFont()` in `examples/helpers.php` converts the
   font and adds its glyph count (from its `maxp` table) to the definition file when it is not there.

2. **Shape the text** with the same font file:

   ```php
   $shaped = \OpenTypeShaper\Shaper::forFont($ttf)->shape($text, ['bot' => true]);
   ```

3. **Turn the glyphs into a run**: for each glyph, `gid`, `xadv`, `xoff`, `yoff` in font units, and `text`, the code
   points the glyph stands for: the characters of each cluster go to the first glyph of the cluster, none to the others
   (the cluster of a glyph is the UTF-8 byte offset of its first character, the fifth value of each glyph).
   `glyphRun()` in the example does this.

4. **Draw it**:

   ```php
   $pdf->page->addContent(glyphRunContent($pdf, $run, $x, $baseline, $shaped['upem'], $text));
   ```

   `$x` and `$baseline` are in tc-lib-pdf's user units (millimetres by default, from the top of the page). The last
   argument, the text in reading order, becomes the run's /ActualText, which PDF readers use for search and copy.

   `glyphRunContent()` uses tc-lib-pdf's public API: `$pdf->font->getCurrentFont()` (the font and its size),
   `$pdf->font->addUsedGlyph()` (each glyph is kept in the font's subset, with its characters in the ToUnicode map; a
   glyph that brings no text is recorded as the character the font maps to it, so that tc-lib-pdf's own text functions
   can use the same glyph in the same font, or as U+200B, zero width space, when no character maps to it), and
   `$pdf->toPoints()` / `$pdf->toYPoints()`. It writes each glyph with its own `Td`, at the place the shaper gave it, so
   the widths the PDF declares for the glyphs do not change where they are drawn.

## What the application still does

- **One run, one font, one script**: split mixed text first (README, API: `Shaper::shapedCharClass()`,
  `Unicode::script()`), and draw each run with a font that has its characters; text without shaping needs can still go
  through tc-lib-pdf's usual text functions.
- **Width and line breaks**: the width of a run is the sum of its advances, times the font size divided by `upem` (in
  points). Line breaking is not part of the library: PHP's intl extension (`IntlBreakIterator::createLineInstance()`)
  finds where a line may break; shape each line on its own.
- **Right to left**: the glyphs come in visual order, the order `glyphRunContent()` draws them. Readers that use
  /ActualText copy the text in reading order; others (poppler's `pdftotext`, for one) extract it in visual order. Text
  that every reader copies in reading order needs more than this example: the glyphs written in reading order, each
  placed where it is drawn.
- **Fonts with Apple AAT tables**: `Shaper::needsHarfBuzz()` tells; this library shapes them with their OpenType tables
  only (README, *HarfBuzz compiled to PHP*).

## Checking the result

- Look at it: conjuncts and reordered vowel signs (Indic), joined letters (Arabic), stacked marks (Thai) are visible at
  once.
- `pdftotext out.pdf -` gives the text back for scripts written left to right.
- `pdffonts out.pdf`: the font is a `CID TrueType` with `Identity-H` encoding, embedded, with a ToUnicode map (`uni
  yes`).
