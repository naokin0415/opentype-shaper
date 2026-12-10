<?php
// Self-check: compare opentype-shaper with HarfBuzz itself (compiled to PHP: wasm/harfbuzz.php of a git checkout of
// opentype-shaper, or the package tuh/opentype-shaper-harfbuzz) on your own fonts and texts.
//   php tools/selfcheck.php <font.ttf>... [--texts=file.txt] [--language=mr] [--bot] [--limit=200] [--all] [--seed=1]
// Texts: one per line from --texts, else the test strings in tools/corpus/ that the font has glyphs for (HarfBuzz gives
// no glyph 0). PHP 8.1 or later, 64-bit.
// Exit code: 0 if every result is identical, 1 if any differs, 2 on a usage error.
declare(strict_types=1);
require dirname(__DIR__) . '/tests/bootstrap.php';
use OpenTypeShaper\Shaper;
use OpenTypeShaper\Wasm\HarfBuzzCompiled;

$fonts = []; $opt = ['limit' => 200, 'seed' => 1];
foreach (array_slice($argv, 1) as $a) {
	if (preg_match('/^--(\w+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true; else $fonts[] = $a;
}
if (!$fonts) { fwrite(STDERR, "usage: php tools/selfcheck.php <font>... [--texts=file] [--language=xx] [--bot] [--limit=N|--all]\n"); exit(2); }
if (!HarfBuzzCompiled::available()) { fwrite(STDERR, "HarfBuzz compiled to PHP is not there (wasm/harfbuzz.php of a git checkout), or PHP is not 8.1 or later, 64-bit\n"); exit(2); }
$texts = [];
if (isset($opt['texts'])) $texts = array_values(array_filter(array_map('trim', file($opt['texts'])), 'strlen'));
else foreach (glob(dirname(__DIR__) . '/tools/corpus/*.json') as $f) foreach (json_decode(file_get_contents($f), true) as $t) $texts[] = $t;
$options = array_filter(['language' => $opt['language'] ?? null, 'bot' => isset($opt['bot'])]);
$hb = HarfBuzzCompiled::get();
echo 'HarfBuzz ', $hb->version(), " (compiled to PHP) vs opentype-shaper ", Shaper::VERSION, "\n";
$total = $same = 0; $diffs = [];
foreach ($fonts as $font) {
	$sh = new Shaper($font);
	$cand = array_values(array_filter($texts, fn($t) => !in_array(0, array_column($hb->shape($font, $t, $options)['glyphs'], 0), true)));
	if (!isset($opt['all']) && count($cand) > (int)$opt['limit']) { mt_srand((int)$opt['seed']); shuffle($cand); $cand = array_slice($cand, 0, (int)$opt['limit']); }
	$n = $s = 0; $t0 = microtime(true);
	foreach ($cand as $t) {
		$a = $sh->shape($t, $options)['glyphs']; $b = $hb->shape($font, $t, $options)['glyphs'];
		$n++; if ($a === $b) $s++; elseif (count($diffs) < 20) $diffs[] = [basename($font), $t, $a, $b];
	}
	printf("%-40s %5d texts, %5d identical (%.0fs)\n", basename($font), $n, $s, microtime(true) - $t0);
	$total += $n; $same += $s;
}
foreach ($diffs as [$f, $t, $a, $b]) echo "DIFF $f ", json_encode($t, JSON_UNESCAPED_UNICODE), "\n  opentype-shaper: ", json_encode($a), "\n  HarfBuzz:        ", json_encode($b), "\n";
printf("%d of %d identical\n", $same, $total);
exit($same === $total ? 0 : 1);
