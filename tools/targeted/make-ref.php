<?php
// Re-create ref.json from cases.json with HarfBuzz (native, through PHP FFI: OPENTYPE_SHAPER_HARFBUZZ_LIB; the compiled
// HarfBuzz for all-.notdef results), the version the library follows. usage: OTS_FONTS=<corpus fonts> php make-ref.php;
// fonts are found as check.php finds them.
require dirname(__DIR__) . '/HarfBuzzReference.php';
require dirname(__DIR__, 2) . '/tests/bootstrap.php';   // the compiled HarfBuzz, for texts native HarfBuzz gives only .notdef for (the binding returns nothing then)
if (!HarfBuzzReference::available()) { fwrite(STDERR, 'HarfBuzz not available: ' . HarfBuzzReference::error() . "\n"); exit(1); }
$dirs = array_filter(array_merge([__DIR__ . '/fonts', dirname(__DIR__, 2) . '/tests/fixtures/fonts', dirname(__DIR__, 2) . '/tests/fixtures/kern'], explode(':', (string)getenv('OTS_FONTS'))));
$find = function ($f) use ($dirs) { static $c = []; if (isset($c[$f])) return $c[$f]; if (is_file($f)) return $c[$f] = $f;
	foreach ($dirs as $d) if (is_file("$d/" . basename($f))) return $c[$f] = "$d/" . basename($f); return $c[$f] = null; };
$old = json_decode(file_get_contents(__DIR__ . '/ref.json'), true); $out = []; $missing = 0; $changed = 0;
foreach (json_decode(file_get_contents(__DIR__ . '/cases.json'), true) as $i => [$f, $t, $set]) {
	$p = $find($f);
	if ($p === null) { $missing++; $out[] = $old[$i]; continue; }   // font not here: the recorded result is kept
	$r = HarfBuzzReference::shape($p, $t); $g = $r === null ? OpenTypeShaper\Wasm\HarfBuzzCompiled::get()->shape($p, $t, [])['glyphs'] : $r['glyphs'];
	if (($old[$i][3] ?? null) !== $g) $changed++;
	$out[] = [$f, $t, $set, $g];
}
file_put_contents(__DIR__ . '/ref.json', json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
echo 'HarfBuzz ', HarfBuzzReference::version(), ': ', count($out), " cases, $changed changed, $missing kept (font missing)\n";
