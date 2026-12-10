<?php
// php fuzztext.php <count> <font>...: hostile text for both engines (this library's shapers and the compiled HarfBuzz)
//   random bytes (ill-formed UTF-8), random code points of the font's scripts with marks, joiners, variation selectors
//   and controls, and long runs (a mark repeated, a long syllable chain). Checks: only RuntimeException is acceptable,
//   the two engines give the same result, no shaping takes more than 2 s plus 1 ms per byte of text (linear time; long lines in heavy fonts
//   are slow in the compiled HarfBuzz) or 256 MB more memory, and the compiled HarfBuzz still shapes an intact line as
//   before at the end. Exit 1 on any failure.
require dirname(__DIR__, 2) . '/tests/bootstrap.php';
use OpenTypeShaper\Shaper; use OpenTypeShaper\Unicode; use OpenTypeShaper\Wasm\HarfBuzzCompiled;
$N = (int)$argv[1]; $fonts = array_slice($argv, 2); mt_srand((int)(getenv('SEED') ?: 1));
set_error_handler(function ($no, $msg, $file, $line) { throw new ErrorException("$msg @" . basename($file) . ":$line"); });
$hb = HarfBuzzCompiled::get(); $fail = 0;
$extra = [0x200C, 0x200D, 0x034F, 0x25CC, 0xFE00, 0xFE0F, 0xE0100, 0x00A0, 0x2060, 0x0020, 0x000A, 0x0000, 0xFEFF, 0x200E, 0x202E, 0xFFFD, 0x10FFFF, 0x0301, 0x0951];
foreach ($fonts as $font) {
	$cmap = array_keys((function () { return $this->cmap; })->call((function () { return $this->impl; })->call(new Shaper($font))));
	$pool = array_values(array_filter($cmap, fn($u) => $u > 0x7F));
	if (!$pool) $pool = $cmap;
	$probe = implode('', array_map(fn($u) => mb_chr($u, 'UTF-8'), array_slice($pool, 0, 12)));
	$base = $hb->shape($font, $probe)['glyphs'];
	$st = ['texts' => 0, 'same' => 0, 'rex' => 0, 'bad' => 0, 'slow' => 0, 'maxms' => 0.0]; $ex = [];
	for ($k = 0; $k < $N; $k++) {
		$kind = $k % 4;
		if ($kind === 0) { $t = ''; for ($m = mt_rand(1, 40); $m > 0; $m--) $t .= chr(mt_rand(0, 255)); }   // ill-formed UTF-8
		elseif ($kind === 1 || $kind === 2) {   // code points of the font with extras
			$t = ''; for ($m = mt_rand(1, $kind === 1 ? 30 : 400); $m > 0; $m--) $t .= mb_chr(mt_rand(0, 4) ? $pool[mt_rand(0, count($pool) - 1)] : $extra[mt_rand(0, count($extra) - 1)], 'UTF-8');
			$t = str_replace("\0", '', $t) ?: 'a';
		} else {   // a long run: one character, or a short sequence, repeated
			$seq = ''; for ($m = mt_rand(1, 3); $m > 0; $m--) $seq .= mb_chr($pool[mt_rand(0, count($pool) - 1)], 'UTF-8');
			$t = str_repeat($seq, mt_rand(500, 3000));
		}
		$opt = mt_rand(0, 1) ? ['bot' => true] : [];
		$res = [];
		foreach (['port', 'harfbuzz'] as $e) {
			$m0 = memory_get_usage(); $t0 = microtime(true);
			try { $res[$e] = $e === 'port' ? Shaper::forFont($font)->shape($t, $opt)['glyphs'] : $hb->shape($font, $t, $opt)['glyphs']; }
			catch (RuntimeException $x) { $res[$e] = 'RuntimeException'; $st['rex']++; }
			catch (Throwable $x) { $res[$e] = 'ERR'; $st['bad']++; $ex[] = "$e " . get_class($x) . ': ' . substr($x->getMessage(), 0, 120) . ' ' . bin2hex(substr($t, 0, 24)); }
			$ms = 1000 * (microtime(true) - $t0); $st['maxms'] = max($st['maxms'], $ms);
			if ($ms > 2000 + strlen($t) || memory_get_usage() - $m0 > 256 << 20) { $st['slow']++; $ex[] = sprintf('%s slow %.0f ms, %d bytes of text', $e, $ms, strlen($t)); }
		}
		$st['texts']++;
		if ($res['port'] === $res['harfbuzz']) $st['same']++;
		elseif (getenv('DUMP')) file_put_contents(getenv('DUMP'), json_encode([$font, bin2hex($t), $opt]) . "\n", FILE_APPEND);
		if ($res['port'] === $res['harfbuzz']) {} elseif (count($ex) < 8) $ex[] = 'differs: ' . bin2hex(substr($t, 0, 48)) . (strlen($t) > 48 ? '...' : '') . ' (' . strlen($t) . ' bytes)';
	}
	$intact = $hb->shape($font, $probe)['glyphs'] === $base;
	printf("%s: %d texts, same %d, RuntimeException %d, errors %d, slow %d, max %.0f ms, intact %s\n", basename($font), $st['texts'], $st['same'], $st['rex'], $st['bad'], $st['slow'], $st['maxms'], $intact ? 'yes' : 'NO');
	foreach (array_slice($ex, 0, 8) as $x) echo "   $x\n";
	if ($st['bad'] || $st['slow'] || !$intact || $st['same'] !== $st['texts']) $fail = 1;
}
exit($fail);
