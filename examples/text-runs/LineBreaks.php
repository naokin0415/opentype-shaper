<?php

declare(strict_types=1);

/**
 * Where a line may break. Thai, Lao, Khmer and Burmese are written without spaces between words, and only a
 * dictionary finds where a word ends: ICU's line breaker (UAX #14) has one, so the intl extension is used when it is
 * loaded. Without it, lines break after spaces only. Not part of the library.
 */
final class LineBreaks
{
    private const NO_SPACES = '/[\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]/u';

    /**
     * The byte offsets where a line of $text may start, after the first one.
     *
     * @return list<int>
     */
    public static function opportunities(string $text): array
    {
        if (class_exists(\IntlBreakIterator::class, false)) {
            $iterator = \IntlBreakIterator::createLineInstance();
            $iterator->setText($text);
            $breaks = [];
            foreach ($iterator as $offset) {
                if ($offset > 0 && $offset < strlen($text)) {
                    $breaks[] = $offset;
                }
            }

            return $breaks;
        }
        preg_match_all('/ +/', $text, $matches, PREG_OFFSET_CAPTURE);

        return array_map(static fn (array $m): int => $m[1] + strlen($m[0]), $matches[0]);
    }

    /**
     * $text with U+200B (zero width space) where a word of Thai, Lao, Khmer or Burmese ends and no space does, for
     * a layout engine that breaks lines at characters it is told about but has no dictionary (Dompdf). Unchanged
     * without the intl extension.
     */
    public static function markWordEnds(string $text): string
    {
        if (!class_exists(\IntlBreakIterator::class, false) || preg_match(self::NO_SPACES, $text) !== 1) {
            return $text;
        }
        $out = '';
        $start = 0;
        foreach (self::opportunities($text) as $offset) {
            $piece = substr($text, $start, $offset - $start);
            $out .= $piece;
            $next = mb_strcut($text, $offset, 4, 'UTF-8');
            if (preg_match('/\s$/u', $piece) !== 1
                && preg_match(self::NO_SPACES, $piece) === 1
                && preg_match(self::NO_SPACES, $next) === 1
            ) {
                $out .= "\u{200B}";
            }
            $start = $offset;
        }

        return $out . substr($text, $start);
    }
}
