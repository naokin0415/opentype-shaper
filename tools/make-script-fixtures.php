<?php
// php tools/make-script-fixtures.php <font>... : writes tests/fixtures/scripts/texts.json, test strings for the scripts
// of tests/ScriptsTest.php (characters of the font's main script, joiners, spaces, digits and brackets, at random;
// Hangul: jamo and tone marks). Then tools/make-script-fixtures.py subsets the fonts to these characters. ScriptsTest
// compares the library with HarfBuzz compiled to PHP on them.
require __DIR__ . '/../tests/bootstrap.php';
use OpenTypeShaper\Unicode;
$out = [];
foreach (array_slice($argv, 1) as $f) {
	mt_srand(crc32(basename($f)));
	$sh = new OpenTypeShaper\Shaper($f);
	$cmap = (function () { return $this->cmap; })->call((function () { return $this->impl; })->call($sh));
	$cnt = []; foreach ($cmap as $u => $g) { $s = Unicode::script($u); if (!in_array($s, ['Common', 'Inherited', 'Unknown', 'Latin'], true)) $cnt[$s] = ($cnt[$s] ?? 0) + 1; }
	arsort($cnt); $sc = array_key_first($cnt);
	$pool = []; foreach ($cmap as $u => $g) if (Unicode::script($u) === $sc) $pool[] = $u;
	if ($sc === 'Hangul') $pool = array_values(array_intersect($pool, array_merge(range(0x1100, 0x1112), range(0x1161, 0x1175), range(0x11A8, 0x11C2), [0x302E, 0x302F, 0xAC00, 0xAC01, 0xB098, 0xD7A3])));
	foreach ([0x200D, 0x200C, 0x20, 0x25CC, 0x28, 0x29, 0x31, 0x180B] as $u) if (isset($cmap[$u])) $pool[] = $u;
	$texts = [];
	for ($i = 0; $i < 12; $i++) { $t = ''; for ($m = mt_rand(2, 7); $m > 0; $m--) $t .= mb_chr($pool[mt_rand(0, count($pool) - 1)], 'UTF-8'); $texts[] = $t; }
	$out[basename($f)] = ['script' => $sc, 'texts' => $texts];
}
file_put_contents(__DIR__ . '/../tests/fixtures/scripts/texts.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
echo count($out), " fonts\n";
