<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/text-runs/ShapedLine.php';
require_once dirname(__DIR__) . '/text-runs/LineBreaks.php';

use Dskripchenko\PhpPdf\Font\Ttf\TtfFile;
use Dskripchenko\PhpPdf\Layout\TextMeasurer;
use Dskripchenko\PhpPdf\Pdf\Page;
use Dskripchenko\PhpPdf\Pdf\PdfFont;
use OpenTypeShaper\Shaper;

/**
 * Text in one font for php-pdf's low-level API (Page), shaped by opentype-shaper: lines, their width, and paragraphs
 * broken into lines. php-pdf's files are not changed: its classes are final, so this draws with its public API, the
 * resource name of a font (Page::fontResource()) and the content stream of a page (Page::rawContentStream()).
 *
 * The font is embedded whole (PdfFont with $subset false): php-pdf keeps in a subset, and in the ToUnicode map, only
 * the glyphs of its own text path, which has no way to take glyphs from elsewhere. Each glyph is placed where the
 * shaper put it, with its own Td, and the text, in reading order, is the /ActualText of the run, which PDF readers
 * use for search and copy.
 *
 * Text with no character that needs shaping is drawn by php-pdf (Page::showEmbeddedText()), in the same font.
 * php-pdf's HTML layout (Document::fromHtml()) has no place to plug this in.
 */
final class ShapedText
{
    private readonly PdfFont $font;

    private readonly Shaper $shaper;

    /** @var array<string, list<array{gid: int, xAdvance: int, xOffset: int, yOffset: int, text: string}>|null> */
    private array $shaped = [];

    /**
     * @param int|null $baseLevel 0: paragraphs run left to right, 1: right to left, null: by their first strong
     *                            character
     */
    public function __construct(string $fontPath, private readonly ?int $baseLevel = null)
    {
        $this->font = new PdfFont(TtfFile::fromFile($fontPath), subset: false);
        $this->shaper = Shaper::forFont($fontPath);
    }

    /** The php-pdf font, for its own text in the same font */
    public function font(): PdfFont
    {
        return $this->font;
    }

    /** The width of one line of text, in points */
    public function width(string $text, float $size): float
    {
        $glyphs = $this->glyphs($text);
        if ($glyphs === null) {
            return (new TextMeasurer($this->font, $size))->widthPt($text);
        }

        return array_sum(array_column($glyphs, 'xAdvance')) * $size / $this->shaper->unitsPerEm();
    }

    /**
     * Draws one line of text, its left end at $x and its baseline at $y (points, from the bottom of the page).
     *
     * @param array{0: float, 1: float, 2: float}|null $rgb fill color, 0 to 1
     */
    public function line(Page $page, string $text, float $x, float $y, float $size, ?array $rgb = null): void
    {
        [$r, $g, $b] = $rgb ?? [null, null, null];
        $glyphs = $this->glyphs($text);
        if ($glyphs === null) {
            $page->showEmbeddedText($text, $x, $y, $this->font, $size, $r, $g, $b);

            return;
        }
        $scale = $size / $this->shaper->unitsPerEm();
        $ttf = $this->font->ttf();
        $ops = '';
        [$pen, $lastX, $lastY] = [0.0, 0.0, 0.0];
        foreach ($glyphs as $glyph) {
            $gx = $pen + ($glyph['xOffset'] * $scale);
            $gy = $glyph['yOffset'] * $scale;
            $ops .= sprintf("%.3F %.3F Td <%04X> Tj\n", $gx - $lastX, $gy - $lastY, $ttf->cidForGlyph($glyph['gid']));
            [$lastX, $lastY] = [$gx, $gy];
            $pen += $glyph['xAdvance'] * $scale;
        }
        $actual = strtoupper(bin2hex((string) mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')));
        $page->rawContentStream()->textWithMatrix(
            $page->fontResource($this->font),
            $size,
            [1, 0, 0, 1, $x, $y],
            "/Span <</ActualText <FEFF{$actual}>>> BDC\n{$ops}EMC",
            $r,
            $g,
            $b,
        );
    }

    /**
     * Text broken into lines no wider than $width (points): where a line may break (LineBreaks: ICU with the intl
     * extension, which finds the words of Thai, Lao, Khmer and Burmese; after spaces without it), as many words on
     * a line as fit. A word wider than $width gets a line of its own.
     *
     * @return list<string>
     */
    public function lines(string $text, float $width, float $size): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $paragraph) {
            $pieces = [];
            $start = 0;
            foreach (LineBreaks::opportunities($paragraph) as $offset) {
                $pieces[] = substr($paragraph, $start, $offset - $start);
                $start = $offset;
            }
            $pieces[] = substr($paragraph, $start);

            $line = '';
            foreach ($pieces as $piece) {
                if ($line !== '' && $this->width(rtrim($line . $piece), $size) > $width) {
                    $lines[] = rtrim($line);
                    $line = '';
                }
                $line .= $piece;
            }
            $lines[] = rtrim($line);
        }

        return $lines;
    }

    /**
     * Draws a paragraph broken into lines, the first baseline at $y, and returns the baseline after the last line.
     *
     * @param 'left'|'center'|'right' $align
     * @param array{0: float, 1: float, 2: float}|null $rgb
     */
    public function paragraph(
        Page $page,
        string $text,
        float $x,
        float $y,
        float $width,
        float $size,
        float $leading,
        string $align = 'left',
        ?array $rgb = null,
    ): float {
        foreach ($this->lines($text, $width, $size) as $line) {
            $shift = match ($align) {
                'right' => $width - $this->width($line, $size),
                'center' => ($width - $this->width($line, $size)) / 2,
                default => 0.0,
            };
            $this->line($page, $line, $x + $shift, $y, $size, $rgb);
            $y -= $leading;
        }

        return $y;
    }

    /**
     * @return list<array{gid: int, xAdvance: int, xOffset: int, yOffset: int, text: string}>|null
     */
    private function glyphs(string $text): ?array
    {
        if (!array_key_exists($text, $this->shaped)) {
            if (count($this->shaped) >= 4096) {
                $this->shaped = [];
            }
            $this->shaped[$text] = ShapedLine::glyphs($this->shaper, $text, null, $this->baseLevel);
        }

        return $this->shaped[$text];
    }
}
