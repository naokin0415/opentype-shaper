<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/text-runs/ShapedLine.php';

use FontLib\BinaryStream;
use FontLib\Font;
use OpenTypeShaper\Shaper;

/**
 * Dompdf's PDF writer (CPDF backend), with the text of embedded TrueType fonts shaped by opentype-shaper. Dompdf's
 * own files are not changed: ShapingCanvas (ShapingCanvas.php) makes Dompdf use this class, and this class overrides
 * the two methods Dompdf calls for text, addText() and getTextWidth().
 *
 * Shaped text is written in a second font object of the same font file, whose character codes are glyph indices
 * (Type0, Identity-H): the font object Cpdf makes is written by Unicode code point, which cannot show a glyph that no
 * character maps to (a conjunct, a contextual form). Each glyph is placed where the shaper put it, with its own Td,
 * so the widths that font declares do not matter. A glyph gets a code for each text it stands for: its glyph index
 * for the first, an alias code from the glyph count of the font up for the others, so that the ToUnicode map gives
 * each code its own text (the characters of a cluster on its first glyph, an empty entry on the others). The text,
 * in reading order, is also the /ActualText of the run, which PDF readers use for search and copy first.
 *
 * Text with no character that needs shaping (Shaper::shapedCharClass('port')) is written by Cpdf as before.
 *
 * What it relies on in Cpdf: the public properties (objects, fonts, currentFont, numObj, numFonts, currentNode,
 * currentContents, nCallback) and the protected methods o_pages(), o_contents(), o_fontDescriptor(),
 * o_cidSystemInfo() and getFontSubsettingTag(). Subsetting by glyph sets the glyph list of php-font-lib's font
 * object, which has no method for it.
 */
class ShapingCpdf extends \Dompdf\Cpdf
{
    /**
     * @var array<string, array{objNum: int, fontNum: int, numGlyphs: int, codes: array<int, array{gid: int, text: string}>}>
     *      font file => font by glyph index, with its codes
     */
    private array $glyphFonts = [];

    /** @var array<string, Shaper> */
    private array $shapers = [];

    /** @var array<string, array{unitsPerEm: int, glyphs: list<array{gid: int, xAdvance: int, xOffset: int, yOffset: int, text: string}>}|null> */
    private array $shaped = [];

    public function addText($x, $y, $size, $text, $angle = 0, $wordSpaceAdjust = 0, $charSpaceAdjust = 0, $smallCaps = false)
    {
        $text = str_replace(["\r", "\n"], '', (string) $text);
        $shaped = $this->nCallback > 0 ? null : $this->shapeText($text);
        if ($shaped === null) {
            parent::addText($x, $y, $size, $text, $angle, $wordSpaceAdjust, $charSpaceAdjust, $smallCaps);

            return;
        }

        $glyphFont = &$this->glyphFont($this->currentFont);
        $scale = $size / $shaped['unitsPerEm'];
        $ops = '';
        [$pen, $lastX, $lastY] = [0.0, 0.0, 0.0];
        $count = count($shaped['glyphs']);
        foreach ($shaped['glyphs'] as $i => $g) {
            $code = $this->code($glyphFont, $g['gid'], $g['text']);
            $gx = $pen + ($g['xOffset'] * $scale);
            $gy = $g['yOffset'] * $scale;
            $ops .= sprintf(" %.3F %.3F Td <%04X> Tj", $gx - $lastX, $gy - $lastY, $code);
            [$lastX, $lastY] = [$gx, $gy];
            $pen += $g['xAdvance'] * $scale;
            if ($g['text'] === ' ') {
                $pen += $wordSpaceAdjust;
            }
            if ($charSpaceAdjust != 0 && ($i + 1 === $count || $shaped['glyphs'][$i + 1]['text'] !== '')) {
                $pen += $charSpaceAdjust;
            }
        }

        if ($angle == 0) {
            $start = sprintf("\nBT %.3F %.3F Td", $x, $y);
        } else {
            $a = deg2rad((float) $angle);
            $start = sprintf("\nBT %.3F %.3F %.3F %.3F %.3F %.3F Tm", cos($a), -sin($a), sin($a), cos($a), $x, $y);
        }
        $actual = strtoupper(bin2hex((string) mb_convert_encoding(str_replace("\u{200B}", '', $text), 'UTF-16BE', 'UTF-8')));
        $this->objects[$this->currentContents]['c'] .= "\n/Span <</ActualText <FEFF{$actual}>>> BDC"
            . $start . sprintf(' /F%d %.1F Tf', $glyphFont['fontNum'], $size) . $ops . ' ET EMC';
    }

    public function getTextWidth(float $size, string $text, float $wordSpacing = 0.0, float $charSpacing = 0.0): float
    {
        $shaped = $this->shapeText(str_replace(["\r", "\n"], '', $text));
        if ($shaped === null) {
            return parent::getTextWidth($size, $text, $wordSpacing, $charSpacing);
        }
        $width = 0.0;
        $count = count($shaped['glyphs']);
        foreach ($shaped['glyphs'] as $i => $g) {
            $width += $g['xAdvance'] * $size / $shaped['unitsPerEm'];
            if ($g['text'] === ' ') {
                $width += $wordSpacing;
            }
            if ($charSpacing != 0 && ($i + 1 === $count || $shaped['glyphs'][$i + 1]['text'] !== '')) {
                $width += $charSpacing;
            }
        }

        return $width;
    }

    public function output($debug = false)
    {
        // the fonts by glyph index get their glyphs before the objects are written
        foreach ($this->objects as $id => $object) {
            if ($object['t'] === 'glyphFont') {
                $this->o_glyphFont($id, 'add');
            }
        }

        return parent::output($debug);
    }

    /** The glyph count of a TrueType font file (its maxp table) */
    private static function numGlyphs(string $file): int
    {
        $head = (string) file_get_contents($file, false, null, 0, 12 + (16 * 64));
        $tables = strlen($head) >= 12 ? unpack('n', $head, 4)[1] : 0;
        for ($i = 0; $i < $tables && 12 + ($i * 16) + 16 <= strlen($head); $i++) {
            $entry = substr($head, 12 + ($i * 16), 16);
            if (substr($entry, 0, 4) === 'maxp') {
                $offset = unpack('N', $entry, 8)[1];

                return unpack('n', (string) file_get_contents($file, false, null, $offset + 4, 2))[1];
            }
        }

        return 0xFFFF;
    }

    /**
     * The code that shows a glyph for a text: the glyph index the first time, the code already given to the same
     * glyph and text, or a new alias code from the glyph count of the font up.
     *
     * @param array{objNum: int, fontNum: int, numGlyphs: int, codes: array<int, array{gid: int, text: string}>} $glyphFont
     */
    private function code(array &$glyphFont, int $gid, string $text): int
    {
        if (!isset($glyphFont['codes'][$gid])) {
            $glyphFont['codes'][$gid] = ['gid' => $gid, 'text' => $text];

            return $gid;
        }
        foreach ($glyphFont['codes'] as $code => $entry) {
            if ($entry['gid'] === $gid && $entry['text'] === $text) {
                return $code;
            }
        }
        $code = max($glyphFont['numGlyphs'], max(array_keys($glyphFont['codes'])) + 1);
        if ($code > 0xFFFF) {
            return $gid; // no code left: the first text stays
        }
        $glyphFont['codes'][$code] = ['gid' => $gid, 'text' => $text];

        return $code;
    }

    /**
     * The current font's text as opentype-shaper gives it, or null when the font is not an embedded TrueType font
     * or the text needs no shaping.
     */
    private function shapeText(string $text): ?array
    {
        $font = $this->fonts[$this->currentFont] ?? null;
        if ($text === '' || $font === null || !$font['isUnicode'] || strtolower($font['fileSuffix'] ?? '') !== 'ttf') {
            return null;
        }
        $key = $this->currentFont . "\0" . $text;
        if (!array_key_exists($key, $this->shaped)) {
            if (count($this->shaped) >= 4096) {
                $this->shaped = [];
            }
            $shaper = $this->shapers[$this->currentFont] ??= Shaper::forFont($this->currentFont . '.' . $font['fileSuffix']);
            $glyphs = ShapedLine::glyphs($shaper, $text);
            $this->shaped[$key] = $glyphs === null ? null : ['unitsPerEm' => $shaper->unitsPerEm(), 'glyphs' => $glyphs];
        }

        return $this->shaped[$key];
    }

    /**
     * The font by glyph index of a font file, made the first time shaped text uses the file.
     *
     * @return array{objNum: int, fontNum: int, numGlyphs: int, codes: array<int, array{gid: int, text: string}>}
     */
    private function &glyphFont(string $fontFileName): array
    {
        if (!isset($this->glyphFonts[$fontFileName])) {
            $this->numObj++;
            $this->numFonts++;
            $this->glyphFonts[$fontFileName] = [
                'objNum' => $this->numObj,
                'fontNum' => $this->numFonts,
                'numGlyphs' => self::numGlyphs($fontFileName . '.' . $this->fonts[$fontFileName]['fileSuffix']),
                'codes' => [0 => ['gid' => 0, 'text' => '']],
            ];
            $this->o_glyphFont($this->numObj, 'new', ['fontFileName' => $fontFileName, 'fontNum' => $this->numFonts]);
        }

        return $this->glyphFonts[$fontFileName];
    }

    /**
     * The PDF objects of a font by glyph index; called by Cpdf for the action 'out', like its own o_* methods.
     *
     * @param int $id
     * @param string $action 'new', 'add' (before output, when every glyph is known) or 'out'
     * @param array $options
     * @return string|null
     */
    protected function o_glyphFont($id, $action, $options = [])
    {
        if ($action === 'new') {
            $this->objects[$id] = ['t' => 'glyphFont', 'info' => $options];
            $this->o_pages($this->currentNode, 'font', ['fontNum' => $options['fontNum'], 'objNum' => $id]);

            return null;
        }
        $o = &$this->objects[$id];
        if ($action === 'out') {
            return "\n$id 0 obj\n<</Type /Font\n/Subtype /Type0\n/BaseFont /" . $o['info']['name'] . "\n"
                . "/Encoding /Identity-H\n/DescendantFonts [" . $o['info']['cidFont'] . " 0 R]\n"
                . '/ToUnicode ' . $o['info']['toUnicode'] . " 0 R\n>>\nendobj";
        }
        if ($action !== 'add' || isset($o['info']['name'])) {
            return null;
        }

        $fontFileName = $o['info']['fontFileName'];
        $font = $this->fonts[$fontFileName];
        $file = $fontFileName . '.' . $font['fileSuffix'];
        $codes = $this->glyphFonts[$fontFileName]['codes'];
        ksort($codes);
        $gids = array_values(array_unique(array_column($codes, 'gid')));

        // glyph index in the font file => glyph index in the font program written
        $name = $font['PostScriptName'] ?? $font['FontName'];
        if ($font['isSubsetting']) {
            [$data, $newGid] = $this->subsetByGlyph($file, $gids);
            $name = $this->getFontSubsettingTag(['fontNum' => $o['info']['fontNum']]) . '+' . $name;
        } else {
            $data = (string) file_get_contents($file);
            $newGid = array_combine($gids, $gids);
        }

        $fontFileId = ++$this->numObj;
        $this->o_contents($fontFileId, 'new');
        $this->objects[$fontFileId]['c'] = $data;
        $this->objects[$fontFileId]['info']['Length1'] = strlen($data);

        // the descriptor, with the values Cpdf gives the same font file
        $flags = 32 + ($font['ItalicAngle'] != 0 ? 64 : 0) + (($font['IsFixedPitch'] ?? '') === 'true' ? 1 : 0);
        $stemV = $font['StdVW'] ?? (preg_match('!(bold|black)!i', $font['Weight'] ?? '') ? 120 : 70);
        $descriptor = ['Flags' => $flags, 'FontName' => $name, 'StemV' => $stemV, 'FontFile2' => $fontFileId];
        foreach (['Ascent' => 'Ascender', 'CapHeight' => 'CapHeight', 'Descent' => 'Descender', 'FontBBox' => 'FontBBox', 'ItalicAngle' => 'ItalicAngle'] as $k => $v) {
            if (isset($font[$v])) {
                $descriptor[$k] = $font[$v];
            }
        }
        $descriptor['CapHeight'] ??= $descriptor['Ascent'] ?? 0;
        $descriptorId = ++$this->numObj;
        $this->o_fontDescriptor($descriptorId, 'new', $descriptor);

        // code => glyph index in the font program
        $map = str_repeat("\x00", (max(array_keys($codes)) + 1) * 2);
        foreach ($codes as $code => $entry) {
            $gid = $newGid[$entry['gid']];
            $map[$code * 2] = chr($gid >> 8);
            $map[($code * 2) + 1] = chr($gid & 0xFF);
        }
        $cidToGidId = ++$this->numObj;
        $this->o_contents($cidToGidId, 'new');
        $this->objects[$cidToGidId]['c'] = $map;
        $cidToGidRef = "$cidToGidId 0 R";

        $cidSystemInfoId = ++$this->numObj;
        $this->o_cidSystemInfo($cidSystemInfoId, 'new');

        // the widths of the glyphs as the font has them (the text is placed glyph by glyph, so they only describe it)
        $metrics = Font::load($file);
        $metrics->parse();
        $hmtx = $metrics->getData('hmtx');
        $unitsPerEm = $metrics->getData('head', 'unitsPerEm');
        $metrics->close();
        $w = '';
        foreach ($codes as $code => $entry) {
            $w .= "$code [" . (int) round((($hmtx[$entry['gid']][0] ?? 0) * 1000) / $unitsPerEm) . '] ';
        }
        $cidFontId = ++$this->numObj;
        $this->o_contents($cidFontId, 'new', 'raw');
        $this->objects[$cidFontId]['c'] = "<</Type /Font\n/Subtype /CIDFontType2\n/BaseFont /$name\n"
            . "/CIDSystemInfo $cidSystemInfoId 0 R\n/FontDescriptor $descriptorId 0 R\n"
            . "/W [$w]\n/CIDToGIDMap $cidToGidRef\n>>";

        // code => the characters it stands for; an empty entry for a glyph that follows another in its cluster
        $entries = [];
        foreach ($codes as $code => $entry) {
            if ($code > 0) {
                $entries[] = sprintf("<%04X> <%s>\n", $code, strtoupper(bin2hex((string) mb_convert_encoding(str_replace("\u{200B}", '', $entry['text']), 'UTF-16BE', 'UTF-8'))));
            }
        }
        $bfchar = '';
        foreach (array_chunk($entries, 100) as $chunk) {
            $bfchar .= count($chunk) . " beginbfchar\n" . implode('', $chunk) . "endbfchar\n";
        }
        $toUnicodeId = ++$this->numObj;
        $this->o_contents($toUnicodeId, 'new');
        $this->objects[$toUnicodeId]['c'] = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
            . "/CIDSystemInfo\n<</Registry (Adobe)\n/Ordering (UCS)\n/Supplement 0\n>> def\n"
            . "/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n"
            . "1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
            . $bfchar
            . "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";

        $o['info'] += ['name' => $name, 'cidFont' => $cidFontId, 'toUnicode' => $toUnicodeId];

        return null;
    }

    /**
     * The font file reduced to the given glyphs (and the glyphs they are made of), and where each of them is in the
     * reduced font.
     *
     * @param list<int> $gids
     * @return array{0: string, 1: array<int, int>} the font program, glyph index => index in the subset
     */
    private function subsetByGlyph(string $file, array $gids): array
    {
        $font = Font::load($file);
        $font->parse();
        $all = $font->getTableObject('glyf')->getGlyphIDs(array_merge([0, 1], $gids));
        sort($all);
        // php-font-lib takes the characters to keep (setSubset()), not the glyphs: its glyph list is set directly
        (fn () => $this->glyph_subset = $all)->call($font);
        $font->reduce();

        $tmp = (string) tempnam($this->tmp, 'cpdf_subset_');
        $font->open($tmp, BinaryStream::modeReadWrite);
        $font->encode(['OS/2']);
        $font->close();
        $data = (string) file_get_contents($tmp);
        unlink($tmp);

        return [$data, array_flip($all)];
    }
}
