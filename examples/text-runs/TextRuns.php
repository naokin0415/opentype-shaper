<?php

declare(strict_types=1);

/**
 * One line of text cut into the runs a shaper takes, in the order they are drawn: each run is in one script and one
 * direction. Not part of the library (it is not in its releases): an example of what an application does before it
 * calls Shaper::shape(), kept here for the examples that draw text with other PDF libraries.
 *
 * Direction is the Unicode Bidirectional Algorithm (UAX #9, with the paired brackets and the isolates). The character
 * data is BidiData.php, generated from the Unicode Character Database (tools/gen-bidi-data.py), so the results are the
 * same on every PHP build, with or without the intl extension. tools/bidi-conformance.php checks levels() against
 * Unicode's conformance data.
 *
 * The text is taken as one paragraph and one line: rules L1 and L2 are applied to all of it.
 */
final class TextRuns
{
    private const MAX_DEPTH = 125;

    /** @var array{unicode_version: string, classes: list<string>, ranges: list<int>, opening: array<int, int>, closing: array<int, int>, mirror: array<int, int>}|null */
    private static ?array $data = null;

    /** @var array<int, string> the classes already looked up */
    private static array $classOf = [];

    /**
     * @return array{unicode_version: string, classes: list<string>, ranges: list<int>, opening: array<int, int>, closing: array<int, int>, mirror: array<int, int>}
     */
    private static function data(): array
    {
        if (self::$data === null) {
            /** @var array{unicode_version: string, classes: list<string>, ranges: list<int>, opening: array<int, int>, closing: array<int, int>, mirror: array<int, int>} $data */
            $data = require __DIR__ . '/BidiData.php';
            self::$data = $data;
        }

        return self::$data;
    }

    /** The version of the Unicode Character Database the character data comes from */
    public static function unicodeVersion(): string
    {
        return self::data()['unicode_version'];
    }

    /** Bidi_Class of a code point ('L', 'R', 'AL', 'EN', ...) */
    public static function bidiClass(int $cp): string
    {
        $known = self::$classOf[$cp] ?? null;
        if ($known !== null) {
            return $known;
        }
        $data = self::data();
        $ranges = $data['ranges'];
        // the last range that begins at or before the code point
        $low = 0;
        $high = intdiv(count($ranges), 3) - 1;
        $class = 'L';
        while ($low <= $high) {
            $mid = ($low + $high) >> 1;
            if ($ranges[$mid * 3] > $cp) {
                $high = $mid - 1;
            } elseif ($ranges[($mid * 3) + 1] < $cp) {
                $low = $mid + 1;
            } else {
                $class = $data['classes'][$ranges[($mid * 3) + 2]];
                break;
            }
        }
        if (count(self::$classOf) >= 4096) {
            self::$classOf = [];
        }

        return self::$classOf[$cp] = $class;
    }

    /**
     * Text with its brackets and other mirrored characters replaced by their mirror images (rule L3), for a
     * right-to-left run that is laid out left to right.
     */
    public static function mirrored(string $utf8): string
    {
        $mirror = self::data()['mirror'];
        $out = '';
        foreach (self::decode($utf8) as [$cp]) {
            $out .= mb_chr($mirror[$cp] ?? $cp, 'UTF-8');
        }

        return $out;
    }

    /**
     * The runs of a line in drawing order, left to right.
     *
     * `text` is the run in reading order; `level` is its embedding level
     * (odd: right to left); `start` is its byte offset in the line.
     *
     * @param  callable(int): string  $script  the script of a code point; 'Common', 'Inherited' and 'Unknown' follow
     *                                         the characters around them
     * @param  int|null  $baseLevel  0 for a left-to-right paragraph, 1 for right-to-left, null: from the first strong
     *                               character (rules P2 and P3)
     * @return list<array{text: string, level: int, start: int}>
     */
    public static function visual(string $utf8, callable $script, ?int $baseLevel = null): array
    {
        $chars = self::decode($utf8);
        if ($chars === []) {
            return [];
        }
        $cps = array_column($chars, 0);
        $levels = self::levels($cps, $baseLevel)['levels'];

        // a removed character (X9) goes with the character before it
        $previous = null;
        foreach ($levels as $i => $level) {
            if ($level === null) {
                $levels[$i] = $previous;
            } else {
                $previous = $level;
            }
        }
        $next = $previous ?? 0;
        for ($i = count($levels) - 1; $i >= 0; $i--) {
            if ($levels[$i] === null) {
                $levels[$i] = $next;
            } else {
                $next = $levels[$i];
            }
        }

        // scripts: a character common to all scripts takes the script before it, or the one after at the start
        $scripts = [];
        $current = null;
        foreach ($cps as $i => $cp) {
            $s = $script($cp);
            if ($s === 'Common' || $s === 'Inherited' || $s === 'Unknown') {
                $scripts[$i] = $current;
            } else {
                $scripts[$i] = $current = $s;
            }
        }
        $following = null;
        for ($i = count($cps) - 1; $i >= 0; $i--) {
            if ($scripts[$i] === null) {
                $scripts[$i] = $following;
            } else {
                $following = $scripts[$i];
            }
        }

        // runs in reading order: cut where the level changes, and where the script changes inside a level run
        $runs = [];
        $from = 0;
        $n = count($cps);
        $runScript = $scripts[0];
        for ($i = 1; $i <= $n; $i++) {
            $cut = $i === $n || $levels[$i] !== $levels[$from];
            if (! $cut && $scripts[$i] !== $runScript) {
                $s = $script($cps[$i]);
                // a common character with another script after it stays in this run
                $cut = $s !== 'Common' && $s !== 'Inherited' && $s !== 'Unknown';
            }
            if ($cut) {
                $startByte = $chars[$from][1];
                $endByte = $i === $n ? strlen($utf8) : $chars[$i][1];
                $runs[] = ['text' => substr($utf8, $startByte, $endByte - $startByte), 'level' => (int) $levels[$from], 'start' => $startByte];
                $from = $i;
                if ($i < $n) {
                    $runScript = $scripts[$i];
                }
            }
        }

        // L2 on the runs: from the highest level down to the lowest odd one, reverse every sequence at that level or higher
        $runLevels = array_column($runs, 'level');
        $highest = max($runLevels);
        $lowestOdd = null;
        foreach ($runLevels as $l) {
            if ($l % 2 === 1 && ($lowestOdd === null || $l < $lowestOdd)) {
                $lowestOdd = $l;
            }
        }
        if ($lowestOdd !== null) {
            for ($level = $highest; $level >= $lowestOdd; $level--) {
                $count = count($runs);
                for ($i = 0; $i < $count; $i++) {
                    if ($runs[$i]['level'] < $level) {
                        continue;
                    }
                    $j = $i;
                    while ($j + 1 < $count && $runs[$j + 1]['level'] >= $level) {
                        $j++;
                    }
                    if ($j > $i) {
                        array_splice($runs, $i, $j - $i + 1, array_reverse(array_slice($runs, $i, $j - $i + 1)));
                    }
                    $i = $j;
                }
            }
        }

        return $runs;
    }

    /**
     * The embedding levels of the characters of one paragraph, after rule L1
     * (the paragraph is one line). A character removed by rule X9 has null.
     *
     * @param  list<int>  $cps
     * @return array{base: int, levels: list<int|null>}
     */
    public static function levels(array $cps, ?int $baseLevel = null): array
    {
        $n = count($cps);
        $original = [];
        foreach ($cps as $cp) {
            $original[] = self::bidiClass($cp);
        }

        // BD9: the PDI that matches each isolate initiator, and the reverse
        $matchingPdi = [];
        $matchingInitiator = [];
        $open = [];
        foreach ($original as $i => $t) {
            if ($t === 'LRI' || $t === 'RLI' || $t === 'FSI') {
                $open[] = $i;
            } elseif ($t === 'PDI' && $open !== []) {
                $start = array_pop($open);
                $matchingPdi[$start] = $i;
                $matchingInitiator[$i] = $start;
            }
        }

        $base = $baseLevel ?? self::firstStrongLevel($original, $matchingPdi, 0, $n) ?? 0;

        // X1-X8: explicit levels and overrides
        $types = $original;
        $levels = array_fill(0, $n, null);
        $stack = [[$base, null, false]]; // [level, override, isolate]
        $overflowIsolates = 0;
        $overflowEmbeddings = 0;
        $validIsolates = 0;
        foreach ($original as $i => $t) {
            [$level, $override] = $stack[count($stack) - 1];
            switch ($t) {
                case 'RLE':
                case 'LRE':
                case 'RLO':
                case 'LRO':
                    $new = ($t === 'RLE' || $t === 'RLO') ? ($level + 1) | 1 : ($level + 2) & ~1;
                    if ($new <= self::MAX_DEPTH && $overflowIsolates === 0 && $overflowEmbeddings === 0) {
                        $stack[] = [$new, $t === 'RLO' ? 'R' : ($t === 'LRO' ? 'L' : null), false];
                    } elseif ($overflowIsolates === 0) {
                        $overflowEmbeddings++;
                    }
                    break; // removed by X9

                case 'RLI':
                case 'LRI':
                case 'FSI':
                    $levels[$i] = $level;
                    if ($override !== null) {
                        $types[$i] = $override;
                    }
                    $rtl = $t === 'RLI';
                    if ($t === 'FSI') {
                        $rtl = self::firstStrongLevel($original, $matchingPdi, $i + 1, $matchingPdi[$i] ?? $n) === 1;
                    }
                    $new = $rtl ? ($level + 1) | 1 : ($level + 2) & ~1;
                    if ($new <= self::MAX_DEPTH && $overflowIsolates === 0 && $overflowEmbeddings === 0) {
                        $validIsolates++;
                        $stack[] = [$new, null, true];
                    } else {
                        $overflowIsolates++;
                    }
                    break;

                case 'PDI':
                    if ($overflowIsolates > 0) {
                        $overflowIsolates--;
                    } elseif ($validIsolates > 0) {
                        $overflowEmbeddings = 0;
                        while (! $stack[count($stack) - 1][2]) {
                            array_pop($stack);
                        }
                        array_pop($stack);
                        $validIsolates--;
                    }
                    [$level, $override] = $stack[count($stack) - 1];
                    $levels[$i] = $level;
                    if ($override !== null) {
                        $types[$i] = $override;
                    }
                    break;

                case 'PDF':
                    if ($overflowIsolates > 0) {
                        // nothing
                    } elseif ($overflowEmbeddings > 0) {
                        $overflowEmbeddings--;
                    } elseif (! $stack[count($stack) - 1][2] && count($stack) >= 2) {
                        array_pop($stack);
                    }
                    break; // removed by X9

                case 'B':
                    $levels[$i] = $base;
                    break;

                case 'BN':
                    break; // removed by X9

                default:
                    $levels[$i] = $level;
                    if ($override !== null) {
                        $types[$i] = $override;
                    }
            }
        }

        // X9: the characters that remain
        $kept = [];
        foreach ($levels as $i => $level) {
            if ($level !== null) {
                $kept[] = $i;
            }
        }
        if ($kept === []) {
            return ['base' => $base, 'levels' => $levels];
        }

        // X10: level runs, joined into isolating run sequences
        $levelRuns = [];
        $run = [];
        foreach ($kept as $i) {
            if ($run !== [] && $levels[$i] !== $levels[$run[0]]) {
                $levelRuns[] = $run;
                $run = [];
            }
            $run[] = $i;
        }
        $levelRuns[] = $run;
        $runStartingAt = [];
        foreach ($levelRuns as $r => $run) {
            $runStartingAt[$run[0]] = $r;
        }
        $keptIndex = array_flip($kept);
        $explicit = $levels; // sos and eos compare the levels of X1-X8, before I1 and I2 raise them
        foreach ($levelRuns as $r => $run) {
            $first = $run[0];
            if (isset($matchingInitiator[$first]) && $original[$first] === 'PDI') {
                continue; // continues the sequence of its isolate initiator
            }
            $sequence = $run;
            $last = $sequence[count($sequence) - 1];
            while (in_array($original[$last], ['LRI', 'RLI', 'FSI'], true) && isset($matchingPdi[$last]) && isset($runStartingAt[$matchingPdi[$last]])) {
                array_push($sequence, ...$levelRuns[$runStartingAt[$matchingPdi[$last]]]);
                $last = $sequence[count($sequence) - 1];
            }

            $level = $explicit[$sequence[0]];
            $before = $keptIndex[$sequence[0]] - 1;
            $previousLevel = $before >= 0 ? $explicit[$kept[$before]] : $base;
            $after = $keptIndex[$last] + 1;
            $nextLevel = $base;
            if (! (in_array($original[$last], ['LRI', 'RLI', 'FSI'], true) && ! isset($matchingPdi[$last])) && isset($kept[$after])) {
                $nextLevel = $explicit[$kept[$after]];
            }
            $sos = max($level, $previousLevel) % 2 === 1 ? 'R' : 'L';
            $eos = max($level, $nextLevel) % 2 === 1 ? 'R' : 'L';

            self::resolveSequence($sequence, $types, $original, $cps, $level, $sos, $eos);

            // I1, I2
            foreach ($sequence as $i) {
                $t = $types[$i];
                if ($level % 2 === 0) {
                    $levels[$i] = $level + ($t === 'R' ? 1 : ($t === 'AN' || $t === 'EN' ? 2 : 0));
                } else {
                    $levels[$i] = $level + ($t === 'L' || $t === 'EN' || $t === 'AN' ? 1 : 0);
                }
            }
        }

        // L1: separators, and the white space and isolate characters before them or at the end, take the base level
        $reset = true; // from the end of the line
        for ($i = $n - 1; $i >= 0; $i--) {
            $t = $original[$i];
            if ($t === 'B' || $t === 'S') {
                $levels[$i] = $base;
                $reset = true;
            } elseif ($t === 'WS' || $t === 'FSI' || $t === 'LRI' || $t === 'RLI' || $t === 'PDI') {
                if ($reset) {
                    $levels[$i] = $base;
                }
            } elseif ($levels[$i] !== null) {
                $reset = false;
            }
        }

        return ['base' => $base, 'levels' => $levels];
    }

    /**
     * P2, P3 (and X5c for FSI): the level the first strong character gives,
     * skipping the isolates; null when there is none.
     *
     * @param  list<string>  $types
     * @param  array<int, int>  $matchingPdi
     */
    private static function firstStrongLevel(array $types, array $matchingPdi, int $from, int $to): ?int
    {
        for ($i = $from; $i < $to; $i++) {
            $t = $types[$i];
            if ($t === 'L') {
                return 0;
            }
            if ($t === 'R' || $t === 'AL') {
                return 1;
            }
            if ($t === 'LRI' || $t === 'RLI' || $t === 'FSI') {
                if (! isset($matchingPdi[$i])) {
                    return null;
                }
                $i = $matchingPdi[$i];
            }
        }

        return null;
    }

    /**
     * W1-W7, N0-N2 on one isolating run sequence.
     *
     * @param  list<int>  $seq  indices of the characters of the sequence
     * @param  list<string>  $types  classes of all characters, changed in place
     * @param  list<string>  $original
     * @param  list<int>  $cps
     */
    private static function resolveSequence(array $seq, array &$types, array $original, array $cps, int $level, string $sos, string $eos): void
    {
        $count = count($seq);
        $isolate = static fn (string $t): bool => $t === 'LRI' || $t === 'RLI' || $t === 'FSI' || $t === 'PDI';

        // W1
        $previous = $sos;
        foreach ($seq as $i) {
            if ($types[$i] === 'NSM') {
                $types[$i] = $isolate($previous) ? 'ON' : $previous;
            }
            $previous = $types[$i];
        }
        // W2
        $strong = $sos;
        foreach ($seq as $i) {
            $t = $types[$i];
            if ($t === 'R' || $t === 'L' || $t === 'AL') {
                $strong = $t;
            } elseif ($t === 'EN' && $strong === 'AL') {
                $types[$i] = 'AN';
            }
        }
        // W3
        foreach ($seq as $i) {
            if ($types[$i] === 'AL') {
                $types[$i] = 'R';
            }
        }
        // W4
        for ($k = 1; $k < $count - 1; $k++) {
            $t = $types[$seq[$k]];
            $a = $types[$seq[$k - 1]];
            $b = $types[$seq[$k + 1]];
            if ($t === 'ES' && $a === 'EN' && $b === 'EN') {
                $types[$seq[$k]] = 'EN';
            } elseif ($t === 'CS' && $a === $b && ($a === 'EN' || $a === 'AN')) {
                $types[$seq[$k]] = $a;
            }
        }
        // W5
        for ($k = 0; $k < $count; $k++) {
            if ($types[$seq[$k]] !== 'ET') {
                continue;
            }
            $end = $k;
            while ($end + 1 < $count && $types[$seq[$end + 1]] === 'ET') {
                $end++;
            }
            $beside = ($k > 0 && $types[$seq[$k - 1]] === 'EN') || ($end + 1 < $count && $types[$seq[$end + 1]] === 'EN');
            if ($beside) {
                for ($m = $k; $m <= $end; $m++) {
                    $types[$seq[$m]] = 'EN';
                }
            }
            $k = $end;
        }
        // W6
        foreach ($seq as $i) {
            if ($types[$i] === 'ES' || $types[$i] === 'ET' || $types[$i] === 'CS') {
                $types[$i] = 'ON';
            }
        }
        // W7
        $strong = $sos;
        foreach ($seq as $i) {
            $t = $types[$i];
            if ($t === 'R' || $t === 'L') {
                $strong = $t;
            } elseif ($t === 'EN' && $strong === 'L') {
                $types[$i] = 'L';
            }
        }

        // N0: paired brackets
        $embedding = $level % 2 === 1 ? 'R' : 'L';
        $strongOf = static fn (string $t): ?string => $t === 'L' ? 'L' : ($t === 'R' || $t === 'EN' || $t === 'AN' ? 'R' : null);
        $opening = self::data()['opening'];
        $closing = self::data()['closing'];
        $pairs = [];
        $openers = []; // [bracket it closes with, position in the sequence]
        foreach ($seq as $k => $i) {
            if ($types[$i] !== 'ON') {
                continue;
            }
            $cp = $cps[$i];
            if (isset($opening[$cp])) {
                if (count($openers) >= 63) {
                    $pairs = [];
                    break;
                }
                $openers[] = [self::canonicalBracket($opening[$cp]), $k];
            } elseif (isset($closing[$cp])) {
                $closer = self::canonicalBracket($cp);
                for ($o = count($openers) - 1; $o >= 0; $o--) {
                    if ($openers[$o][0] === $closer) {
                        $pairs[] = [$openers[$o][1], $k];
                        array_splice($openers, $o);
                        break;
                    }
                }
            }
        }
        sort($pairs);
        foreach ($pairs as [$openAt, $closeAt]) {
            $foundEmbedding = false;
            $foundOpposite = false;
            for ($k = $openAt + 1; $k < $closeAt; $k++) {
                $s = $strongOf($types[$seq[$k]]);
                if ($s === $embedding) {
                    $foundEmbedding = true;
                    break;
                }
                if ($s !== null) {
                    $foundOpposite = true;
                }
            }
            $direction = null;
            if ($foundEmbedding) {
                $direction = $embedding;
            } elseif ($foundOpposite) {
                $context = $sos;
                for ($k = $openAt - 1; $k >= 0; $k--) {
                    $s = $strongOf($types[$seq[$k]]);
                    if ($s !== null) {
                        $context = $s;
                        break;
                    }
                }
                $direction = $context === $embedding ? $embedding : ($embedding === 'L' ? 'R' : 'L');
            }
            if ($direction === null) {
                continue;
            }
            foreach ([$openAt, $closeAt] as $at) {
                $types[$seq[$at]] = $direction;
                // the marks that follow the bracket go with it
                for ($k = $at + 1; $k < $count && $original[$seq[$k]] === 'NSM'; $k++) {
                    $types[$seq[$k]] = $direction;
                }
            }
        }

        // N1, N2
        $neutral = static fn (string $t): bool => $t === 'B' || $t === 'S' || $t === 'WS' || $t === 'ON' || $isolate($t);
        for ($k = 0; $k < $count; $k++) {
            if (! $neutral($types[$seq[$k]])) {
                continue;
            }
            $end = $k;
            while ($end + 1 < $count && $neutral($types[$seq[$end + 1]])) {
                $end++;
            }
            $before = $k > 0 ? $strongOf($types[$seq[$k - 1]]) : $sos;
            $after = $end + 1 < $count ? $strongOf($types[$seq[$end + 1]]) : $eos;
            $direction = ($before !== null && $before === $after) ? $before : $embedding;
            for ($m = $k; $m <= $end; $m++) {
                $types[$seq[$m]] = $direction;
            }
            $k = $end;
        }
    }

    /** U+2329/U+232A and U+3008/U+3009 are the same brackets (BD16) */
    private static function canonicalBracket(int $cp): int
    {
        return $cp === 0x2329 ? 0x3008 : ($cp === 0x232A ? 0x3009 : $cp);
    }

    /**
     * @return list<array{0: int, 1: int}>  code point and byte offset; an ill-formed byte is U+FFFD
     */
    private static function decode(string $utf8): array
    {
        $out = [];
        $length = strlen($utf8);
        for ($i = 0; $i < $length;) {
            $byte = ord($utf8[$i]);
            $size = $byte < 0x80 ? 1 : ($byte >= 0xF0 ? 4 : ($byte >= 0xE0 ? 3 : ($byte >= 0xC0 ? 2 : 0)));
            $char = $size > 0 ? substr($utf8, $i, $size) : '';
            if ($size === 0 || strlen($char) !== $size || ! mb_check_encoding($char, 'UTF-8')) {
                $out[] = [0xFFFD, $i];
                $i++;

                continue;
            }
            $out[] = [mb_ord($char, 'UTF-8'), $i];
            $i += $size;
        }

        return $out;
    }
}
