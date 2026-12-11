<?php

declare(strict_types=1);

require_once __DIR__ . '/TextRuns.php';

use OpenTypeShaper\Shaper;
use OpenTypeShaper\Unicode;

/**
 * One line of text in one font, shaped: the line is cut into runs (TextRuns), each run is shaped, and the glyphs are
 * put in the order they are drawn. What the examples for other PDF libraries share; not part of the library.
 */
final class ShapedLine
{
    /** @var array<string, string> the PCRE classes of Shaper::shapedCharClass(), as patterns */
    private static array $patterns = [];

    /**
     * The glyphs of a line in drawing order, left to right, with advances and offsets in font units.
     *
     * `text` is the characters a glyph stands for, for a ToUnicode map: the characters of a cluster on its first
     * glyph, an empty string on the others.
     *
     * Null when the line has no character that needs shaping (Shaper::shapedCharClass('port')): the application's
     * usual text path draws it.
     *
     * @param  string|null  $language  a BCP 47 language tag, for the forms a font has for that language
     * @param  int|null  $baseLevel  0: the paragraph runs left to right, 1: right to left, null: by its first strong
     *                               character
     * @return list<array{gid: int, xAdvance: int, xOffset: int, yOffset: int, text: string}>|null
     */
    public static function glyphs(Shaper $shaper, string $utf8, ?string $language = null, ?int $baseLevel = null): ?array
    {
        if (preg_match(self::pattern('port'), $utf8) !== 1) {
            return null;
        }
        $options = $language === null ? [] : ['language' => $language];
        $glyphs = [];
        foreach (TextRuns::visual($utf8, [Unicode::class, 'script'], $baseLevel) as $run) {
            $rightToLeft = ($run['level'] % 2) === 1;
            // the shaper takes the direction from the script of the run
            $shapedRightToLeft = preg_match(self::pattern('rtl'), $run['text']) === 1;
            // a right-to-left run with no character of a right-to-left script (punctuation between two runs, text
            // under an override) is laid out left to right by the shaper: its brackets are mirrored here
            $text = $rightToLeft && !$shapedRightToLeft ? TextRuns::mirrored($run['text']) : $run['text'];
            // the characters as they were given, not as they were mirrored
            $source = strlen($text) === strlen($run['text']) ? $run['text'] : $text;

            $shaped = $shaper->shape($text, $options)['glyphs'];
            $starts = array_values(array_unique(array_column($shaped, 4)));
            sort($starts);
            $end = [];
            foreach ($starts as $i => $start) {
                $end[$start] = $starts[$i + 1] ?? strlen($text);
            }
            // clusters in drawing order; the characters of a cluster go to its first glyph
            $clusters = [];
            $at = [];
            foreach ($shaped as [$gid, $xOffset, $yOffset, $xAdvance, $cluster]) {
                $first = !isset($at[$cluster]);
                if ($first) {
                    $at[$cluster] = count($clusters);
                    $clusters[] = [];
                }
                $clusters[$at[$cluster]][] = [
                    'gid' => $gid,
                    'xAdvance' => $xAdvance,
                    'xOffset' => $xOffset,
                    'yOffset' => $yOffset,
                    'text' => $first ? substr($source, $cluster, $end[$cluster] - $cluster) : '',
                ];
            }
            // a run the shaper laid out in the other direction than the one it is drawn in (numbers in Arabic script
            // run left to right): the clusters in the opposite order, the glyphs of each cluster as they were
            if ($rightToLeft !== $shapedRightToLeft) {
                $clusters = array_reverse($clusters);
            }
            foreach ($clusters as $cluster) {
                array_push($glyphs, ...$cluster);
            }
        }

        return $glyphs;
    }

    private static function pattern(string $set): string
    {
        return self::$patterns[$set] ??= '/[' . Shaper::shapedCharClass($set) . ']/u';
    }
}
