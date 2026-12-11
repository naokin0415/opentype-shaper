# Dompdf and php-pdf

Examples that draw shaped text with [Dompdf](https://github.com/dompdf/dompdf) and with
[dskripchenko/php-pdf](https://github.com/dskripchenko/php-pdf) as they are released: neither library's files are
changed. They are examples, not part of the library: copy them into an application and adapt them.

| | Dompdf | php-pdf |
|---|---|---|
| Files | `examples/dompdf/ShapingCpdf.php`, `ShapingCanvas.php` | `examples/php-pdf/ShapedText.php` |
| How it plugs in | its own PDF backend (`Options::setPdfBackend()`) | draws on a page with php-pdf's public API |
| HTML | yes: tables, wrapping, `text-align` (also `justify`), `letter-spacing`, `word-spacing`, underline, `direction: rtl` | no: `Document::fromHtml()` has no place to plug in; text is placed by coordinates |
| Line breaking | Dompdf's, at spaces, and at U+200B that `LineBreaks::markWordEnds()` inserts between words of Thai, Lao, Khmer, Burmese | `ShapedText::lines()`, at the break opportunities of `LineBreaks` |
| Font embedded | subset (glyphs used) | whole font |
| Search and copy | ToUnicode map and /ActualText | /ActualText |
| Tested with | Dompdf 3.x (main of 2026-12-08) | php-pdf 1.28.0 |

These examples, and the one for tc-lib-pdf (docs/TC-LIB-PDF.md), share `examples/text-runs/`:

- `TextRuns.php`: a line cut into runs of one script and one direction, in drawing order (UAX #9, the Unicode
  Bidirectional Algorithm, with bundled Unicode 17.0 data; no intl). `tools/bidi-conformance.php` runs Unicode's
  conformance tests (BidiCharacterTest, BidiTest) on it.
- `ShapedLine.php`: the glyphs of a line, in drawing order, with advances, offsets and the text each glyph stands for.
  Null when the line has no character that needs shaping, so that the library draws it as usual.
- `LineBreaks.php`: where a line may break. With the intl extension, ICU's line breaking (UAX #14 and dictionaries
  that find the words of Thai, Lao, Khmer and Burmese); without it, after spaces.

## Dompdf

```php
require 'examples/dompdf/ShapingCanvas.php';

$options = new Dompdf\Options();
$options->setPdfBackend(ShapingCanvas::class); // the class must be loaded: Dompdf checks it without autoloading
ShapingCanvas::breakAtZeroWidthSpace();         // Dompdf breaks lines at U+200B too

$dompdf = new Dompdf\Dompdf($options);
$dompdf->loadHtml($html);                       // Thai, Khmer, ...: LineBreaks::markWordEnds($text) first
$dompdf->render();
```

The fonts are registered as usual (`@font-face`, or `FontMetrics::registerFont()`), TrueType with Unicode cmap.

`ShapingCpdf` (a subclass of `Dompdf\Cpdf`) shapes the text of `addText()` and gives its width in `getTextWidth()`,
which Dompdf uses for layout. A run is drawn with a second font object for the same font file, whose character codes
are glyph indexes (Type0, Identity-H), each glyph placed with its own `Td`. A glyph that stands for more than one text
(the same glyph in two clusters) gets alias codes above the glyph count of the font, so that each code has its own
entry in the ToUnicode map. Text without characters that need shaping goes through Dompdf as before.

It depends on `Cpdf` members that are public or protected but not documented as an extension point (`objects`,
`currentContents`, `currentFont`, `fonts`, `o_pages()`, `o_contents()`, ...): check the example after updating Dompdf.
Not covered: text drawn through Cpdf's callbacks (`nCallback`), vertical writing, and fonts that are not TrueType.

`examples/dompdf.php` renders the same HTML without and with it:

```
php examples/dompdf.php vendor/autoload.php <font dir> [built-in.pdf] [shaped.pdf]
```

## php-pdf

php-pdf's classes are final, so `ShapedText` (with the same methods as the one for tc-lib-pdf) draws next to them,
with `Page::fontResource()` and `Page::rawContentStream()`:

```php
require 'examples/php-pdf/ShapedText.php';

$doc = Dskripchenko\PhpPdf\Pdf\Document::new();
$page = $doc->addPage();

$hindi = new ShapedText('NotoSansDevanagari-Regular.ttf');
$hindi->line($page, 'किताब, क्षत्रिय', 50, 780, 12);                    // baseline at (50, 780) pt
$y = $hindi->paragraph($page, $text, 50, 750, 300, 12, 18, 'left');      // width 300 pt, leading 18 pt

$doc->toFile('out.pdf');
```

- `line()` draws one line; `width()` measures it; `lines()` breaks text into lines no wider than a width;
  `paragraph()` draws them, left, center or right aligned, and returns the baseline after the last line.
- The font is embedded whole (`PdfFont` with `subset: false`): php-pdf's subset and ToUnicode map hold only the glyphs
  of its own text path, which cannot take glyphs from elsewhere. Readers that use /ActualText (Acrobat, poppler,
  MuPDF) search and copy the text; those that only read ToUnicode (pdfminer, pypdf) do not.
- `font()` is the `PdfFont`, for php-pdf's own text in the same font.

`examples/php-pdf.php` draws each sample with php-pdf alone and with `ShapedText`, then paragraphs:

```
php examples/php-pdf.php vendor/autoload.php <font dir> [out.pdf]
```
