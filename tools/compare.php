<?php
// Compares opentype-shaper with HarfBuzz (through PHP FFI) on every font of tools/fonts.tsv found in a directory,
// using the test strings in tools/corpus/<script>.json. Glyph ids, offsets, advances and clusters must be identical.
// Usage: php tools/compare.php <font directory> [--script=deva] [--fuzz=N] [--seed=S] [--show=K]
//   --fuzz=N  also test N variants of each string with invisible control characters (ZWJ, ZWNJ, CGJ, soft hyphen,
//             word joiner, variation selectors) inserted at random positions; --seed makes the variants repeatable
//   --show=K  print up to K differing strings per font
// Needs the FFI extension (allowed on the command line by PHP's default ffi.enable=preload) and libharfbuzz.
// Exit status 1 if a font differs that is not listed in tools/known-differences.tsv.
require is_file(__DIR__ . '/../vendor/autoload.php') ? __DIR__ . '/../vendor/autoload.php' : __DIR__ . '/../tests/bootstrap.php';
require __DIR__ . '/HarfBuzzReference.php';
use OpenTypeShaper\Shaper;
$opt = ['script' => null, 'fuzz' => 0, 'seed' => 1, 'show' => 0]; $dir = null;
foreach (array_slice($argv, 1) as $a) {
	if (preg_match('/^--(\w+)=(.*)$/', $a, $m) && array_key_exists($m[1], $opt)) $opt[$m[1]] = $m[2]; else $dir = rtrim($a, '/');
}
if ($dir === null) { fwrite(STDERR, "usage: php tools/compare.php <font directory> [--script=S] [--fuzz=N] [--seed=S] [--show=K]\n"); exit(2); }
if (!HarfBuzzReference::available()) { fwrite(STDERR, 'HarfBuzz not available: ' . HarfBuzzReference::error() . "\n"); exit(2); }
$known = [];
foreach (file(__DIR__ . '/known-differences.tsv', FILE_IGNORE_NEW_LINES) as $l) if ($l !== '' && $l[0] !== '#') $known[explode("\t", $l)[0]] = true;
$ignorables = ["\u{200D}", "\u{200C}", "\u{034F}", "\u{00AD}", "\u{2060}", "\u{FE00}", "\u{FE01}"];
$fuzz = function ($s, $n) use ($ignorables) {
	$out = [];
	for ($v = 0; $v < $n; $v++) {
		$c = mb_str_split($s); $k = mt_rand(1, 3);
		for ($j = 0; $j < $k; $j++) array_splice($c, mt_rand(0, count($c)), 0, [$ignorables[mt_rand(0, count($ignorables) - 1)]]);
		$out[] = implode('', $c);
	}
	return $out;
};
mt_srand((int)$opt['seed']);
$corpora = []; $fail = 0; $tot = ['fonts' => 0, 'strings' => 0, 'same' => 0];
printf("%-6s %-40s %8s %8s %s\n", 'script', 'font', 'strings', 'same', 'note');
foreach (file(__DIR__ . '/fonts.tsv', FILE_IGNORE_NEW_LINES) as $line) {
	if ($line === '' || $line[0] === '#') continue;
	[$script, $file] = explode("\t", $line);
	if ($opt['script'] && $opt['script'] !== $script) continue;
	$path = "$dir/$file"; if (!is_file($path)) continue;
	$texts = $corpora[$script] ??= json_decode(file_get_contents(__DIR__ . "/corpus/$script.json"), true);
	if ($opt['fuzz']) { $f = []; foreach ($texts as $t) array_push($f, ...$fuzz($t, (int)$opt['fuzz'])); $texts = $f; }
	$shaper = new Shaper($path); $n = 0; $same = 0; $shown = 0;
	foreach ($texts as $t) {
		$ref = HarfBuzzReference::shape($path, $t); if (!$ref) continue;
		$n++; $mine = $shaper->shape($t);
		if ($mine['glyphs'] == $ref['glyphs']) { $same++; continue; }
		if ($shown++ < (int)$opt['show']) echo '    differs: ', json_encode($t, JSON_UNESCAPED_UNICODE), "\n";
	}
	$note = $same == $n ? '' : (isset($known[$file]) ? 'known difference' : 'DIFFERS');
	if ($note === 'DIFFERS') $fail++;
	printf("%-6s %-40s %8d %8d %s\n", $script, $file, $n, $same, $note);
	$tot['fonts']++; $tot['strings'] += $n; $tot['same'] += $same;
}
printf("%d fonts, %d comparisons, %d identical; %d fonts with unexpected differences\n", $tot['fonts'], $tot['strings'], $tot['same'], $fail);
exit($fail ? 1 : 0);
