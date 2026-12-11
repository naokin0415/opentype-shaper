<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/text-runs/ShapedLine.php';
require_once dirname(__DIR__) . '/text-runs/LineBreaks.php';

use Com\Tecnick\Pdf\Font\Import;
use Com\Tecnick\Pdf\Tcpdf;
use OpenTypeShaper\Shaper;
use OpenTypeShaper\Unicode;

/**
 * Text in one font for tc-lib-pdf, shaped by opentype-shaper: lines, their width, and paragraphs broken into lines.
 * tc-lib-pdf's files are not changed: this draws with its public API.
 *
 * The font is converted for tc-lib-pdf as 'TrueTypeUnicode', whose character codes are glyph indexes, so that any glyph
 * of the font can be shown. Each glyph is placed where the shaper put it, with its own Td, and is recorded with the font
 * (Font\Stack::addUsedGlyph()) so that it is kept in the subset with its characters in the ToUnicode map: the characters
 * of its cluster for the first glyph of a cluster; for the others, which bring no text, the character the font maps to
 * the glyph, or U+200B (zero width space) when none does. The code of a glyph then keeps its character and its width
 * when tc-lib-pdf's own text functions use the same glyph in the same font. The text of a line, in reading order, is
 * also its /ActualText, which PDF readers use for search and copy first.
 *
 * Positions and widths are in tc-lib-pdf's user units (millimetres by default), y from the top of the page; font sizes
 * in points.
 */
final class ShapedText
{
    private readonly string $fontName;

    private readonly Shaper $shaper;

    /** @var array<int, int>|null glyph index => code point */
    private ?array $glyphCharacters = null;

    /** @var array<string, list<array{gid: int, xAdvance: int, xOffset: int, yOffset: int, text: string}>> */
    private array $shaped = [];

    /**
     * @param string $fontDir where tc-lib-pdf keeps converted fonts (K_PATH_FONTS)
     * @param int|null $baseLevel 0: paragraphs run left to right, 1: right to left, null: by their first strong
     *                            character
     * @param string|null $language a BCP 47 language tag, for the forms a font has for that language
     */
    public function __construct(
        private readonly Tcpdf $pdf,
        string $fontPath,
        string $fontDir,
        private readonly ?int $baseLevel = null,
        private readonly ?string $language = null,
    ) {
        $this->fontName = self::importFont($fontPath, $fontDir);
        $this->shaper = Shaper::forFont($fontPath);
    }

    /**
     * The name of a TrueType font converted for tc-lib-pdf as 'TrueTypeUnicode', converted into $fontDir the first
     * time only: tc-lib-pdf refuses to convert a font again, and names it after its file name as below.
     *
     * The font's glyph count is added to its definition file when tc-lib-pdf did not write it (tc-lib-pdf-font writes
     * it only for fonts with variation sequences): tc-lib-pdf numbers from it the codes it gives a glyph drawn for other
     * characters (a glyph drawn for त and for the cluster ता), and without it gives such a glyph one code, whose
     * characters in the ToUnicode map are those of its first use.
     */
    public static function importFont(string $fontPath, string $fontDir): string
    {
        $fontDir = rtrim($fontDir, '/\\') . '/';
        $name = str_replace(
            ['bold', 'oblique', 'italic', 'regular'],
            ['b', 'i', 'i', ''],
            (string) preg_replace('/[^a-z0-9_]/', '', strtolower(pathinfo($fontPath, PATHINFO_FILENAME))),
        );
        if (!is_file($fontDir . $name . '.json')) {
            $name = (new Import($fontPath, $fontDir, 'TrueTypeUnicode', '', 32, 3, 1, false))->getFontName();
        }
        $definition = (string) file_get_contents($fontDir . $name . '.json');
        $glyphs = self::glyphCount($fontPath);
        if ($glyphs > 0 && !str_contains($definition, '"numGlyphs":') && str_starts_with($definition, '{')) {
            file_put_contents($fontDir . $name . '.json', '{"numGlyphs":' . $glyphs . ',' . substr($definition, 1));
        }

        return $name;
    }

    /** The number of glyphs of a TrueType font (its maxp table); 0 when it cannot be read */
    private static function glyphCount(string $fontPath): int
    {
        $data = (string) file_get_contents($fontPath);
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

    /** The font's name in tc-lib-pdf, for its own text functions in the same font */
    public function fontName(): string
    {
        return $this->fontName;
    }

    /** The width of one line of text, in user units */
    public function width(string $text, float $size): float
    {
        $units = array_sum(array_column($this->glyphs($text), 'xAdvance'));

        return $this->pdf->toUnit(($units * $size) / $this->shaper->unitsPerEm());
    }

    /**
     * Draws one line of text, its left end at $x and its baseline at $y.
     *
     * @param string|null $color a color tc-lib-color knows: a name, '#rrggbb', ...; null: the current fill color
     */
    public function line(string $text, float $x, float $y, float $size, ?string $color = null): void
    {
        $font = $this->pdf->font->insert($this->pdf->pon, $this->fontName, '', $size);
        $scale = $size / $this->shaper->unitsPerEm();
        $ops = '';
        [$pen, $lastX, $lastY] = [0.0, 0.0, 0.0];
        foreach ($this->glyphs($text) as $glyph) {
            $code = $glyph['gid'];
            if ($glyph['text'] !== '') {
                $code = $this->pdf->font->addUsedGlyph($font['key'], $code, self::codepoints($glyph['text']));
            } elseif (!isset($this->pdf->font->getFont($font['key'])['usedgid'][$code])) {
                $this->pdf->font->addUsedGlyph($font['key'], $code, [$this->glyphCharacters()[$code] ?? 0x200B]);
            }
            $gx = $pen + ($glyph['xOffset'] * $scale);
            $gy = $glyph['yOffset'] * $scale;
            $ops .= sprintf("%F %F Td <%04X> Tj\n", $gx - $lastX, $gy - $lastY, $code);
            [$lastX, $lastY] = [$gx, $gy];
            $pen += $glyph['xAdvance'] * $scale;
        }
        $actual = strtoupper(bin2hex((string) mb_convert_encoding(str_replace("\u{200B}", '', $text), 'UTF-16BE', 'UTF-8')));
        $this->pdf->page->addContent(sprintf(
            "/Span <</ActualText <FEFF%s>>> BDC\nq\n%sBT\n%s\n%F %F Td\n%sET\nQ\nEMC\n",
            $actual,
            $color === null ? '' : $this->pdf->color->getPdfFillColor($color),
            $font['outraw'],
            $this->pdf->toPoints($x),
            $this->pdf->toYPoints($y),
            $ops,
        ));
    }

    /**
     * Text broken into lines no wider than $width (user units): where a line may break (LineBreaks: ICU with the intl
     * extension, which finds the words of Thai, Lao, Khmer and Burmese; after spaces without it), as many words on a
     * line as fit. A word wider than $width gets a line of its own.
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
     */
    public function paragraph(
        string $text,
        float $x,
        float $y,
        float $width,
        float $size,
        float $leading,
        string $align = 'left',
        ?string $color = null,
    ): float {
        foreach ($this->lines($text, $width, $size) as $line) {
            $shift = match ($align) {
                'right' => $width - $this->width($line, $size),
                'center' => ($width - $this->width($line, $size)) / 2,
                default => 0.0,
            };
            $this->line($line, $x + $shift, $y, $size, $color);
            $y += $leading;
        }

        return $y;
    }

    /**
     * The glyphs of a line in drawing order: ShapedLine's, or, for a line with no character that needs shaping, the
     * shaper's for the whole line (its kerning and ligatures).
     *
     * @return list<array{gid: int, xAdvance: int, xOffset: int, yOffset: int, text: string}>
     */
    private function glyphs(string $text): array
    {
        if (!isset($this->shaped[$text])) {
            if (count($this->shaped) >= 4096) {
                $this->shaped = [];
            }
            $this->shaped[$text] = ShapedLine::glyphs($this->shaper, $text, $this->language, $this->baseLevel)
                ?? $this->plainGlyphs($text);
        }

        return $this->shaped[$text];
    }

    /**
     * @return list<array{gid: int, xAdvance: int, xOffset: int, yOffset: int, text: string}>
     */
    private function plainGlyphs(string $text): array
    {
        $options = $this->language === null ? [] : ['language' => $this->language];
        $shaped = $this->shaper->shape($text, $options);
        $starts = array_values(array_unique(array_column($shaped['glyphs'], 4)));
        sort($starts);
        $glyphs = [];
        $done = [];
        foreach ($shaped['glyphs'] as [$gid, $xOffset, $yOffset, $xAdvance, $cluster]) {
            $glyph = ['gid' => $gid, 'xAdvance' => $xAdvance, 'xOffset' => $xOffset, 'yOffset' => $yOffset, 'text' => ''];
            if (!isset($done[$cluster])) {
                $done[$cluster] = true;
                $end = $starts[array_search($cluster, $starts, true) + 1] ?? strlen($text);
                $glyph['text'] = substr($text, $cluster, $end - $cluster);
            }
            $glyphs[] = $glyph;
        }

        return $glyphs;
    }

    /** @return list<int> */
    private static function codepoints(string $text): array
    {
        $codepoints = array_column(Unicode::codepoints($text), 0);

        return array_values(array_filter($codepoints, static fn (int $cp): bool => $cp !== 0x200B)) ?: [0x200B];
    }

    /**
     * The character the font maps to each glyph (the lowest code point, when several map to one glyph), read once.
     *
     * @return array<int, int> glyph index => code point
     */
    private function glyphCharacters(): array
    {
        if ($this->glyphCharacters === null) {
            $this->glyphCharacters = [];
            $data = $this->pdf->font->getFont($this->pdf->font->getCurrentFont()['key']);
            $ords = array_keys($data['cw'] + ($data['ctgu'] ?? []));
            sort($ords);
            foreach ($ords as $ord) {
                $gid = $this->pdf->font->getGidForOrd((int) $ord);
                if ($gid > 0 && !isset($this->glyphCharacters[$gid])) {
                    $this->glyphCharacters[$gid] = (int) $ord;
                }
            }
        }

        return $this->glyphCharacters;
    }
}
