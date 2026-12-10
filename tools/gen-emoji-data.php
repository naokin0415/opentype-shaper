<?php
// data/ExtendedPictographic.php from HarfBuzz's own table:
//   g++ -O1 -std=c++17 -I<harfbuzz>/src tools/emoji-dump.cc <harfbuzz>/src/harfbuzz.cc -o emoji-dump && ./emoji-dump > emoji.txt
//   php tools/gen-emoji-data.php emoji.txt <HarfBuzz version>
[$_, $dump, $ver] = $argv;
$out = "<?php\n// Unicode Extended_Pictographic ranges, as in HarfBuzz $ver (hb-unicode-emoji-table.hh; tools/gen-emoji-data.php): emoji after ZWJ continue the cluster\nreturn [\n";
foreach (file($dump, FILE_IGNORE_NEW_LINES) as $l) { [$a, $b] = explode(' ', $l); $out .= sprintf("\t[0x%X, 0x%X],\n", hexdec($a), hexdec($b)); }
file_put_contents(dirname(__DIR__) . '/data/ExtendedPictographic.php', $out . "];\n");
