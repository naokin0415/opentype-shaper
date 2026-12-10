<?php

declare(strict_types=1);

/**
 * A port method beside the HarfBuzz functions its `@harfbuzz` tags name.
 *
 *   HB_SRC=<HarfBuzz 12.3.2 source tree> php tools/harfbuzz/side.php IndicShaper::finalReorder [width]
 *   ... side.php --list    the tagged methods
 *
 * Two columns when the terminal is wide enough (width, default 200), one after the other otherwise (width 0).
 */

require __DIR__ . '/HbSource.php';
require __DIR__ . '/PortMethods.php';

$root = dirname(__DIR__, 2);
$arg = $argv[1] ?? '';
$methods = PortMethods::all($root);
if ($arg === '--list' || $arg === '') {
    foreach ($methods as $m) {
        echo "{$m['class']}::{$m['method']}  ", implode('; ', $m['refs']), "\n";
    }
    exit($arg === '' ? 1 : 0);
}
$hbSrc = getenv('HB_SRC');
if (!is_string($hbSrc) || $hbSrc === '') {
    fwrite(STDERR, "HB_SRC: a HarfBuzz 12.3.2 source tree\n");
    exit(1);
}
$hb = new HbSource("{$hbSrc}/src");
$found = null;
foreach ($methods as $m) {
    if (strcasecmp("{$m['class']}::{$m['method']}", $arg) === 0 || strcasecmp($m['method'], $arg) === 0) {
        $found = $m;
        break;
    }
}
if ($found === null) {
    fwrite(STDERR, "no method {$arg} (--list)\n");
    exit(1);
}
$lines = file("{$root}/{$found['file']}", FILE_IGNORE_NEW_LINES) ?: [];
$port = array_slice($lines, $found['line'] - 1, $found['end'] - $found['line'] + 1);
$left = array_merge(["== {$found['file']}:{$found['line']} {$found['class']}::{$found['method']}"], $port);
$right = [];
foreach ($found['refs'] as $ref) {
    if ($ref === '-') {
        $right[] = '== (no HarfBuzz counterpart)';
        continue;
    }
    [$file, $func] = explode(' ', $ref, 2) + [1 => ''];
    $src = $hb->find($file, $func);
    $right[] = "== HarfBuzz {$file} {$func}";
    foreach (explode("\n", $src ?? '(not found)') as $l) {
        $right[] = str_replace("\t", '        ', $l);
    }
}
$width = (int) ($argv[2] ?? 200);
if ($width === 0) {
    echo implode("\n", $left), "\n\n", implode("\n", $right), "\n";
    exit(0);
}
$col = intdiv($width - 3, 2);
for ($i = 0, $n = max(count($left), count($right)); $i < $n; $i++) {
    $a = mb_strimwidth($left[$i] ?? '', 0, $col, '…');
    $b = mb_strimwidth($right[$i] ?? '', 0, $col, '…');
    echo $a, str_repeat(' ', max(0, $col - mb_strwidth($a))), ' | ', $b, "\n";
}
