<?php
// php fonts.php <list file> <out json> [random count]: each line "script<TAB>font path"; corpus, random and mixed
// strings, the library against HarfBuzz compiled to PHP (OPENTYPE_SHAPER_HARFBUZZ_PHP picks another build)
require dirname(__DIR__, 2) . '/tests/bootstrap.php';
use OpenTypeShaper\Shaper; use OpenTypeShaper\Unicode;
$hb = OpenTypeShaper\Wasm\HarfBuzzCompiled::get();
$names = ['thai' => 'Thai', 'lao' => 'Lao', 'deva' => 'Devanagari', 'beng' => 'Bengali', 'guru' => 'Gurmukhi', 'gujr' => 'Gujarati', 'orya' => 'Oriya', 'taml' => 'Tamil', 'telu' => 'Telugu', 'knda' => 'Kannada', 'mlym' => 'Malayalam', 'khmr' => 'Khmer', 'mymr' => 'Myanmar', 'sinh' => 'Sinhala', 'tibt' => 'Tibetan', 'mtei' => 'Meetei_Mayek', 'arab' => 'Arabic', 'hebr' => 'Hebrew', 'syrc' => 'Syriac', 'latn' => 'Latin', 'grek' => 'Greek'];
$byTag = array_flip(OpenTypeShaper\Internal\UseShaper::scripts()['tags']);   // other scripts by their OpenType tag (data/Scripts.php)
$res = is_file($argv[2]) ? (json_decode(file_get_contents($argv[2]), true) ?: []) : [];   // resume: fonts already done are kept and skipped
foreach (file($argv[1], FILE_IGNORE_NEW_LINES) as $line) {
	[$k, $f] = explode("\t", $line); if (!is_file(OpenTypeShaper\Internal\OtShaper::splitFontPath($f)[0]) || isset($res[$f])) continue;
	$sc = $names[$k] ?? ($byTag[$k] ?? ($byTag[str_pad($k, 4)] ?? null)); mt_srand(crc32($f) + (int)(getenv("SEED") ?: 0));   // SEED: other strings on each run (reported)
	try { $sh = new Shaper($f); } catch (Throwable $e) { $res[$f] = ['err' => $e->getMessage()]; continue; }
	$cmap = (function () { return $this->cmap; })->call((function () { return $this->impl; })->call($sh));
	$pool = []; foreach ($cmap as $u => $g) if ($sc && Unicode::script($u) === $sc) $pool[] = $u;
	foreach ([0x200D, 0x200C, 0x20, 0x25CC, 0x34F] as $u) $pool[] = $u;
	if ($sc && (in_array($sc, ['Arabic', 'Syriac', 'Hebrew'], true) || isset(OpenTypeShaper\Internal\UseShaper::scripts()['rtl'][$sc]))) { $pool[] = 0x661; $pool[] = 0x28; $pool[] = 0x29; }
	$texts = [];
	$cf = dirname(__DIR__) . "/corpus/$k.json"; $R = (int)($argv[3] ?? 300);
	if (is_file($cf)) { $c = json_decode(file_get_contents($cf), true); $c = isset($c['texts']) ? $c['texts'] : $c; foreach (array_slice(array_values((array)$c), 0, $R) as $t) if (is_string($t)) $texts[] = ['c', $t]; }
	for ($i = 0; $i < $R && count($pool) > 5; $i++) { $t = ''; for ($m = mt_rand(1, 8); $m > 0; $m--) $t .= mb_chr($pool[mt_rand(0, count($pool) - 1)], 'UTF-8'); $texts[] = ['r', $t]; }
	$extra = ['Hello ', '123 ', '(', ')', ' 2026/11/04 ', '😀', ' — ', '“', '”', 'mg/kg ', '٣'];
	for ($i = 0; $i < intdiv($R, 5) && count($pool) > 5; $i++) { $t = ''; for ($m = mt_rand(2, 5); $m > 0; $m--) { $t .= mt_rand(0, 1) ? $extra[mt_rand(0, count($extra) - 1)] : implode('', array_map(fn() => mb_chr($pool[mt_rand(0, count($pool) - 1)], 'UTF-8'), range(1, mt_rand(1, 4)))); } $texts[] = ['m', $t]; }
	$st = ['c' => [0, 0], 'r' => [0, 0], 'm' => [0, 0]]; $ex = [];
	foreach ($texts as [$kind, $t]) {
		$st[$kind][0]++;
		try { $a = $hb->shape($f, $t, [])['glyphs']; } catch (Throwable $e) { continue; }
		try { $b = $sh->shape($t)['glyphs']; } catch (Throwable $e) { $b = 'ERR ' . $e->getMessage(); }
		if ($a === $b) $st[$kind][1]++; elseif (count($ex) < 3) $ex[] = [$kind, $t];
	}
	$res[$f] = ['k' => $k, 'st' => $st, 'ex' => $ex];
	file_put_contents($argv[2], json_encode($res, JSON_UNESCAPED_UNICODE));
}
file_put_contents($argv[2], json_encode($res, JSON_UNESCAPED_UNICODE));
