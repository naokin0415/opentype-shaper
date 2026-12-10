<?php
// php fuzzfont.php <font> <table|header> <count> <text> [port|harfbuzz]: byte mutations inside a table; only
// RuntimeException is acceptable. harfbuzz: the compiled HarfBuzz (wasm/harfbuzz.php); afterwards the intact font must
// still shape as before.
require dirname(__DIR__, 2) . '/tests/bootstrap.php';
[$_, $src, $tag, $N, $text] = $argv; $engine = $argv[5] ?? 'port'; $d0 = file_get_contents($src);
$hb = $engine === 'harfbuzz' ? OpenTypeShaper\Wasm\HarfBuzzCompiled::get() : null;
$base = $hb ? $hb->shape($src, $text)['glyphs'] : null; $traps = [];
$off = 0; $len = 64;
if ($tag !== 'header') { $n = unpack('n', $d0, 4)[1]; for ($i = 0; $i < $n; $i++) { $r = 12 + 16 * $i; if (substr($d0, $r, 4) === $tag) { $off = unpack('N', $d0, $r + 8)[1]; $len = unpack('N', $d0, $r + 12)[1]; } } if (!$off) { echo "no table $tag\n"; exit; } }
$bad = []; $RX = []; $slow = 0; $rex = 0; $done = 0; $tmp = sys_get_temp_dir() . '/fz-' . getmypid() . (str_ends_with($src, '.ttc') ? '.ttc' : '.ttf'); mt_srand(crc32($src . $tag));
set_error_handler(function ($no, $msg, $file, $line) { throw new ErrorException("$msg @" . basename($file) . ":$line"); });
for ($k = 0; $k < (int)$N; $k++) {
	$d = $d0; for ($m = mt_rand(1, 8); $m > 0; $m--) { $p = $off + mt_rand(0, max(0, $len - 1)); $d[$p] = chr(mt_rand(0, 1) ? mt_rand(0, 255) : [0, 0xFF, 0x7F, 0x80][mt_rand(0, 3)]); }
	file_put_contents($tmp, $d); $t0 = microtime(true);
	try {
		$path = str_ends_with($src, '.ttc') ? "$tmp#" . mt_rand(0, 1) : $tmp;
		if ($hb) { try { $hb->shape($path, $text); } finally { $hb->release($path); } }
		else (new OpenTypeShaper\Shaper($path))->shape($text);
		$done++;
	} catch (RuntimeException $e) { $rex++; if ($hb) { $m = preg_replace('/ \d+$/', '', $e->getMessage()); $traps[$m] = ($traps[$m] ?? 0) + 1; } $tr = $e->getTrace(); $w = ($tr[0]['function'] ?? '?') . '<' . ($tr[1]['function'] ?? '?') . '<' . ($tr[2]['function'] ?? '?'); $RX[$w] = ($RX[$w] ?? 0) + 1;
	} catch (Throwable $e) { $key = get_class($e) . ': ' . substr($e->getMessage(), 0, 110); $bad[$key] = ($bad[$key] ?? 0) + 1; }
	if (microtime(true) - $t0 > 2) $slow++;
}
@unlink($tmp);
if ($hb && $hb->shape($src, $text)['glyphs'] !== $base) $bad['intact font shaped differently after the mutants'] = 1;
echo basename($src), ($hb ? ' [harfbuzz]' : ''), " $tag: $N mutants, completed $done, RuntimeException $rex, errors ", array_sum($bad), ", slow $slow\n"; foreach ($bad as $k => $v) echo "   $v  $k\n";
foreach ($traps as $k => $v) echo "   ($v  $k)\n";

arsort($RX);
exit(array_sum($bad) || $slow ? 1 : 0);
