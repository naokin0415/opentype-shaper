<?php
// php warnings.php <list file> <tests.json>: shapes random text on every font and every HarfBuzz case with all PHP
// warnings recorded; any warning or unexpected exception fails
require dirname(__DIR__, 2) . '/tests/bootstrap.php';
error_reporting(E_ALL); $W = [];
set_error_handler(function ($no, $msg, $file, $line) use (&$W) { $k = basename($file) . ':' . $line . ' ' . $msg; $W[$k] = ($W[$k] ?? 0) + 1; return true; });
use OpenTypeShaper\Shaper; $n = 0;
foreach (file($argv[1], FILE_IGNORE_NEW_LINES) as $line) {
	[$k, $f] = explode("\t", $line); if (!is_file(OpenTypeShaper\Internal\OtShaper::splitFontPath($f)[0])) continue; mt_srand(crc32($f) + 99);
	try { $sh = new Shaper($f); } catch (Throwable $e) { continue; }
	$cmap = (function () { return $this->cmap; })->call((function () { return $this->impl; })->call($sh));
	$pool = array_merge(array_keys($cmap), [0x200D, 0x200C, 0x25CC, 0x34F, 0x20, 0x300, 0x1F600, 0xFE0F, 0x2044]);
	for ($i = 0; $i < 150; $i++) { $t = ''; for ($m = mt_rand(1, 12); $m > 0; $m--) $t .= mb_chr($pool[mt_rand(0, count($pool) - 1)], 'UTF-8'); try { $sh->shape($t); $n++; } catch (Throwable $e) { $W['EXC ' . get_class($e) . ' ' . $e->getMessage()] = ($W['EXC ' . get_class($e) . ' ' . $e->getMessage()] ?? 0) + 1; } }
}
if (is_file($argv[2] ?? '')) foreach (json_decode(file_get_contents($argv[2]), true) as $t) { try { (new Shaper($t['font']))->shape(implode('', array_map(fn($c) => mb_chr($c, 'UTF-8'), $t['cps']))); $n++; } catch (Throwable $e) { $W['EXC ' . substr($e->getMessage(), 0, 80)] = ($W['EXC ' . substr($e->getMessage(), 0, 80)] ?? 0) + 1; } }
echo "warnings: $n shapings, ", count($W), " kinds of warning\n"; arsort($W); foreach (array_slice($W, 0, 10, true) as $k => $v) echo "  $v  ", substr($k, 0, 150), "\n";
exit($W ? 1 : 0);
