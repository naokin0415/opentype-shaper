<?php
// Targeted inputs (random syllables with joiners, mark sequences, variation sequences, spaces) and test fonts (old-spec
// Indic, pair positioning with two value records), compared with HarfBuzz's results (ref.json, from HarfBuzz compiled
// to PHP). usage: php check.php [source root] [--json]; fonts are found at their recorded path, else by file name in
// tools/targeted/fonts or the folder OTS_FONTS; cases whose font is missing are skipped.
$root = $argv[1] ?? dirname(__DIR__, 2);
if ($root === '--json') $root = dirname(__DIR__, 2);
spl_autoload_register(function ($c) use ($root) { if (strncmp($c, 'OpenTypeShaper\\', 15) === 0) { $p = $root . '/src/' . str_replace('\\', '/', substr($c, 15)) . '.php'; if (is_file($p)) require $p; } });
set_error_handler(function ($no, $msg) { throw new ErrorException($msg, 0, $no); });
$dirs = array_filter(array_merge([__DIR__ . '/fonts', $root . '/tests/fixtures/fonts', $root . '/tests/fixtures/kern'], explode(':', (string)getenv('OTS_FONTS'))));   // OTS_FONTS: folders separated by ':'
$find = function ($f) use ($dirs) { static $c = []; if (isset($c[$f])) return $c[$f]; if (is_file($f)) return $c[$f] = $f;
	foreach ($dirs as $d) if (is_file("$d/" . basename($f))) return $c[$f] = "$d/" . basename($f); return $c[$f] = null; };
$fail = []; $skipped = 0; $sh = []; $i = -1;
foreach (json_decode(file_get_contents(__DIR__ . '/ref.json'), true) as [$f, $t, $set, $exp]) {
	$i++; $p = $find($f); if ($p === null) { $skipped++; continue; }
	try { $g = ($sh[$p] ??= new OpenTypeShaper\Shaper($p))->shape($t)['glyphs']; } catch (Throwable $e) { $g = null; }
	if ($g !== $exp) $fail[$i] = $set;
}
echo json_encode(['cases' => $i + 1, 'skipped' => $skipped, 'failed' => $fail]), "\n";
