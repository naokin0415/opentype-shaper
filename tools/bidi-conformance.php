<?php

declare(strict_types=1);

// examples/text-runs/TextRuns.php against Unicode's conformance data for the Bidirectional Algorithm (UAX #9): the
// levels, and the order the characters are drawn in.
//   php tools/bidi-conformance.php BidiCharacterTest.txt [BidiTest.txt]
// Both files are in the Unicode Character Database; take them from the version of examples/text-runs/BidiData.php
// (TextRuns::unicodeVersion()).

require dirname(__DIR__) . '/examples/text-runs/TextRuns.php';

echo 'Unicode ', TextRuns::unicodeVersion(), "\n";

/** Rule L2 on single characters, the removed ones left out: the indices in drawing order */
function visualOrder(array $levels): array
{
    $order = [];
    foreach ($levels as $i => $l) {
        if ($l !== null) {
            $order[] = $i;
        }
    }
    if ($order === []) {
        return [];
    }
    $max = max(array_filter($levels, static fn ($l) => $l !== null));
    for ($level = $max; $level >= 1; $level--) {
        $n = count($order);
        for ($i = 0; $i < $n; $i++) {
            if ($levels[$order[$i]] < $level) {
                continue;
            }
            $j = $i;
            while ($j + 1 < $n && $levels[$order[$j + 1]] >= $level) {
                $j++;
            }
            array_splice($order, $i, $j - $i + 1, array_reverse(array_slice($order, $i, $j - $i + 1)));
            $i = $j;
        }
    }

    return $order;
}

function check(array $cps, ?int $base, array $wantLevels, array $wantOrder, ?int $wantBase, string $where, array &$stat): void
{
    $got = TextRuns::levels($cps, $base);
    $ok = $wantBase === null || $got['base'] === $wantBase;
    foreach ($wantLevels as $i => $w) {
        if ($w !== 'x' && (int) $w !== $got['levels'][$i]) {
            $ok = false;
        }
    }
    if ($ok && array_map('intval', $wantOrder) !== visualOrder($got['levels'])) {
        $ok = false;
    }
    $stat[$ok ? 'pass' : 'fail']++;
    if (! $ok && $stat['fail'] <= 5) {
        echo "FAIL $where\n  want ", implode(' ', $wantLevels), "\n  got  ", implode(' ', array_map(static fn ($l) => $l ?? 'x', $got['levels'])), "\n";
    }
}

$stat = ['pass' => 0, 'fail' => 0];
foreach (file($argv[1], FILE_IGNORE_NEW_LINES) as $n => $line) {
    if ($line === '' || $line[0] === '#') {
        continue;
    }
    [$text, $dir, $wantBase, $levels, $order] = explode(';', $line);
    $cps = array_map('hexdec', explode(' ', trim($text)));
    check($cps, (int) $dir === 2 ? null : (int) $dir, explode(' ', trim($levels)), trim($order) === '' ? [] : explode(' ', trim($order)), (int) $wantBase, 'BidiCharacterTest line ' . ($n + 1), $stat);
}
printf("BidiCharacterTest: %d passed, %d failed\n", $stat['pass'], $stat['fail']);
$failed = $stat['fail'];

if (isset($argv[2])) {
    // one character of each class
    $sample = ['L' => 0x61, 'R' => 0x5D0, 'EN' => 0x30, 'ES' => 0x2B, 'ET' => 0x23, 'AN' => 0x660, 'CS' => 0x2C, 'B' => 0x2029, 'S' => 0x9,
        'WS' => 0x20, 'ON' => 0x21, 'LRE' => 0x202A, 'LRO' => 0x202D, 'AL' => 0x627, 'RLE' => 0x202B, 'RLO' => 0x202E, 'PDF' => 0x202C,
        'NSM' => 0x300, 'BN' => 0xAD, 'FSI' => 0x2068, 'LRI' => 0x2066, 'RLI' => 0x2067, 'PDI' => 0x2069];
    $stat = ['pass' => 0, 'fail' => 0];
    $levels = $order = [];
    foreach (file($argv[2], FILE_IGNORE_NEW_LINES) as $n => $line) {
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        if (str_starts_with($line, '@Levels:')) {
            $levels = preg_split('/\s+/', trim(substr($line, 8)), -1, PREG_SPLIT_NO_EMPTY);
            continue;
        }
        if (str_starts_with($line, '@Reorder:')) {
            $order = preg_split('/\s+/', trim(substr($line, 9)), -1, PREG_SPLIT_NO_EMPTY);
            continue;
        }
        if ($line[0] === '@') {
            continue;
        }
        [$classes, $bits] = array_map('trim', explode(';', $line));
        $cps = array_map(static fn ($c) => $sample[$c], explode(' ', $classes));
        foreach ([1 => null, 2 => 0, 4 => 1] as $bit => $base) {
            if ((int) $bits & $bit) {
                check($cps, $base, $levels, $order, null, 'BidiTest line ' . ($n + 1) . " base " . var_export($base, true), $stat);
            }
        }
    }
    printf("BidiTest: %d passed, %d failed\n", $stat['pass'], $stat['fail']);
    $failed += $stat['fail'];
}
exit($failed ? 1 : 0);
