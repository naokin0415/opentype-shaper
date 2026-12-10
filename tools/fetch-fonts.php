<?php
// Downloads the fonts listed in tools/fonts.tsv (Noto and Google Fonts at pinned commits) and checks their SHA-256.
// Usage: php tools/fetch-fonts.php <directory> [list, default tools/fonts.tsv; tools/rtl-fonts.tsv: right-to-left
// fonts]
if ($argc < 2) { fwrite(STDERR, "usage: php tools/fetch-fonts.php <directory>\n"); exit(2); }
$dir = rtrim($argv[1], '/'); if (!is_dir($dir) && !mkdir($dir, 0777, true)) exit(1);
$bad = 0; $n = 0;
foreach (file($argv[2] ?? __DIR__ . '/fonts.tsv', FILE_IGNORE_NEW_LINES) as $line) {
	if ($line === '' || $line[0] === '#') continue;
	[$script, $file, $url, $sha] = explode("\t", $line); $n++;
	$path = "$dir/$file";
	if (!is_file($path) || hash_file('sha256', $path) !== $sha) {
		$data = @file_get_contents($url);
		if ($data === false) { fwrite(STDERR, "download failed: $url\n"); $bad++; continue; }
		file_put_contents($path, $data);
	}
	if (hash_file('sha256', $path) !== $sha) { fwrite(STDERR, "checksum mismatch: $file\n"); $bad++; }
}
echo "$n fonts, ", $n - $bad, " ready in $dir\n";
exit($bad ? 1 : 0);
