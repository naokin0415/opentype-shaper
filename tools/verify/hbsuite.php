<?php
// php hbsuite.php <tests.json> <known.tsv> <out.json>: every collected HarfBuzz case, the library against HarfBuzz
// compiled to PHP (OPENTYPE_SHAPER_HARFBUZZ_PHP picks another build); results per script, and differences not listed as
// known
require dirname(__DIR__, 2) . '/tests/bootstrap.php';
use OpenTypeShaper\Shaper; use OpenTypeShaper\Unicode;
[$_, $in, $knownFile, $out] = $argv;
$hb = OpenTypeShaper\Wasm\HarfBuzzCompiled::get();
$known = []; foreach (is_file($knownFile) ? file($knownFile, FILE_IGNORE_NEW_LINES) : [] as $l) if ($l !== '' && $l[0] !== '#') $known[explode("\t", $l)[0]] = true;
$by = []; $new = []; $knownSeen = 0;
foreach (json_decode(file_get_contents($in), true) as $t) {
	$txt = implode('', array_map(fn($c) => mb_chr($c, 'UTF-8'), $t['cps']));
	$u = OpenTypeShaper\Internal\OtShaper::firstScriptedChar($txt); $s = $u === null ? 'none' : Unicode::script($u);
	try { $a = $hb->shape($t['font'], $txt, [])['glyphs']; } catch (Throwable $e) { continue; }
	try { $b = (new Shaper($t['font']))->shape($txt)['glyphs']; } catch (Throwable $e) { $b = null; }
	$ok = $a === $b; $by[$s][0] = ($by[$s][0] ?? 0) + 1; $by[$s][1] = ($by[$s][1] ?? 0) + ($ok ? 1 : 0);
	if ($ok) continue;
	$id = "{$t['suite']}/{$t['file']}:{$t['line']}";
	if (isset($known[$id])) $knownSeen++; else $new[] = "$id $s";
}
ksort($by);
file_put_contents($out, json_encode(['scripts' => $by, 'known' => $knownSeen, 'new' => $new], JSON_PRETTY_PRINT));
$n = array_sum(array_column($by, 0)); $m = array_sum(array_column($by, 1));
echo "HarfBuzz suite: $m/$n match; known differences $knownSeen; new " . count($new) . "\n"; foreach (array_slice($new, 0, 20) as $x) echo "  NEW $x\n";
exit($new ? 1 : 0);
