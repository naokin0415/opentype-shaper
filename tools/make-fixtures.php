<?php
/**
 * Re-create tests/fixtures/<script>.json from HarfBuzz (reference) for the texts already listed there.
 *   php tools/make-fixtures.php            (all scripts)
 *   php tools/make-fixtures.php deva thai  (some scripts)
 * Needs the PHP FFI extension and libharfbuzz (CLI only; set OPENTYPE_SHAPER_HARFBUZZ_LIB to use another library file).
 * New texts: add {"text": "...", "glyphs": []} entries to a fixture file, then run this script.
 */
require __DIR__ . '/HarfBuzzReference.php';
$dir = dirname(__DIR__) . '/tests/fixtures/';
if (!HarfBuzzReference::available()) { fwrite(STDERR, 'HarfBuzz not available: ' . HarfBuzzReference::error() . "\n"); exit(1); }
$only = array_slice($argv, 1);
foreach (glob($dir . '*.json') as $file) {
	$fx = json_decode(file_get_contents($file), true);
	if ($only && !in_array($fx['script'], $only, true)) continue;
	$font = $dir . $fx['font']; $cases = [];
	foreach ($fx['cases'] as $c) {
		$r = HarfBuzzReference::shape($font, $c['text'], !empty($fx['bot']) ? 1 : 0, $fx['language'] ?? null);   // 1: HB_BUFFER_FLAG_BOT
		if ($r === null) { fwrite(STDERR, "skipped (not shaped): {$c['text']}\n"); continue; }
		$cases[] = ['text' => $c['text'], 'glyphs' => $r['glyphs']]; $upem = $r['upem'];
	}
	$fx['reference'] = 'HarfBuzz ' . HarfBuzzReference::version() . ' (OpenType shaper)'; $fx['upem'] = $upem ?? $fx['upem']; $fx['cases'] = $cases;
	$out = "{\n";
	foreach (['script', 'font', 'font_source', 'note', 'bot', 'language', 'reference', 'upem', 'format'] as $k) if (isset($fx[$k])) $out .= '  ' . json_encode($k) . ': ' . json_encode($fx[$k], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ",\n";
	$out .= "  \"cases\": [\n" . implode(",\n", array_map(fn($c) => '    ' . json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $cases)) . "\n  ]\n}\n";
	file_put_contents($file, $out);
	printf("%-5s %d cases (%s)\n", $fx['script'], count($cases), $fx['reference']);
}
