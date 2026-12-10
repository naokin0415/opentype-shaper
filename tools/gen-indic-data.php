<?php
// data/IndicData.php 'cat' and 'pos' from HarfBuzz's Indic table (also used for Khmer and Myanmar):
//   g++ -O1 -std=c++17 -I<harfbuzz>/src tools/hb-indic-categories.cc <harfbuzz>/src/harfbuzz.cc -o indic && ./indic > indic.txt
//   php tools/gen-indic-data.php indic.txt <harfbuzz>/src [data/IndicData.php]
// Only the code points of the table's ranges and single entries (hb_indic_get_categories in
// hb-ot-shaper-indic-table.cc).
// Categories: one letter for the Indic machine's (SMPst = Q), '?Name' for Khmer and Myanmar ones; positions as numbered
// here (HarfBuzz's POS_SMVD and POS_END + 1). The other parts of the file (dec, comp, ccc, gc) are kept.
[$_, $dump, $src] = $argv; $out = $argv[3] ?? dirname(__DIR__) . '/data/IndicData.php';
$letters = ['X' => 'X', 'C' => 'C', 'V' => 'V', 'N' => 'N', 'H' => 'H', 'ZWNJ' => 'Z', 'ZWJ' => 'J', 'M' => 'M', 'SM' => 'S', 'A' => 'A',
	'PLACEHOLDER' => 'P', 'DOTTEDCIRCLE' => 'D', 'RS' => 'r', 'MPst' => 'm', 'Repha' => 'F', 'Ra' => 'R', 'CM' => 'c', 'Symbol' => 'y', 'CS' => 's', 'SMPst' => 'Q'];
$names = [];
foreach (['indic', 'myanmar', 'khmer'] as $k) foreach (file("$src/hb-ot-shaper-$k-machine.rl") as $l)
	if (preg_match('/^export\s+(\w+)\s*=\s*(\d+);/', $l, $m) && !isset($names[(int)$m[2]])) $names[(int)$m[2]] = $k === 'indic' ? ($letters[$m[1]] ?? null) : ($letters[$m[1]] ?? '?' . $m[1]);
$fn = file_get_contents("$src/hb-ot-shaper-indic-table.cc"); $fn = substr($fn, strpos($fn, 'hb_indic_get_categories (hb_codepoint_t u)'));
$in = [];
preg_match_all('/hb_in_range<hb_codepoint_t> \(u, 0x([0-9A-F]+)u, 0x([0-9A-F]+)u\)/', $fn, $m, PREG_SET_ORDER); foreach ($m as $r) $in[] = [hexdec($r[1]), hexdec($r[2])];
preg_match_all('/u == 0x([0-9A-F]+)u/', $fn, $m); foreach ($m[1] as $x) $in[] = [hexdec($x), hexdec($x)];
$d = require $out; $cat = []; $pos = [];
foreach (file($dump, FILE_IGNORE_NEW_LINES) as $l) {
	[$u, $c, $p] = explode(' ', $l); $u = hexdec($u);
	$ok = false; foreach ($in as [$a, $b]) if ($u >= $a && $u <= $b) { $ok = true; break; } if (!$ok) continue;
	if (!isset($names[(int)$c])) { fwrite(STDERR, "unknown category $c at " . dechex($u) . "\n"); exit(1); }
	$cat[$u] = $names[(int)$c]; $pos[$u] = (int)$p >= 13 ? (int)$p + 1 : (int)$p;
}
ksort($cat); ksort($pos); $d['cat'] = $cat; $d['pos'] = $pos;
$head = implode('', array_slice(file($out), 0, 4));
$enc = fn($a) => '[' . implode(',', array_map(fn($k, $v) => $k . '=>' . (is_array($v) ? '[' . implode(',', array_map(fn($x) => is_string($x) ? var_export($x, true) : $x, $v)) . ']' : (is_string($v) ? var_export($v, true) : $v)), array_keys($a), $a)) . ']';
file_put_contents($out, $head . 'return [' . implode(',', array_map(fn($k) => var_export($k, true) . '=>' . $enc($d[$k]), array_keys($d))) . "];\n");
echo count($cat), " code points\n";
