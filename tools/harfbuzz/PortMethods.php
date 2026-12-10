<?php

declare(strict_types=1);

/**
 * The port's methods and their `@harfbuzz <file> <function>` tags (src/Internal/*Shaper.php, with the traits of
 * OtShaper).
 *
 * `@harfbuzz -` marks a method with no HarfBuzz counterpart (reading the font's bytes, the port's buffer helpers).
 */
final class PortMethods
{
    /** The classes ported from HarfBuzz: every method has at least one tag */
    public const CLASSES = ['OtShaper', 'IndicShaper', 'SeaShaper', 'UseShaper', 'ArabicShaper'];

    /**
     * @return list<array{class: string, method: string, file: string, line: int, end: int, refs: list<string>}>
     */
    public static function all(string $root): array
    {
        $r = [];
        foreach (self::CLASSES as $class) {
            foreach (self::files($root, $class) as $file) {
                $lines = file("{$root}/{$file}", FILE_IGNORE_NEW_LINES);
                if ($lines === false) {
                    throw new RuntimeException("cannot read {$file}");
                }
                foreach ($lines as $i => $line) {
                    $m = [];
                    if (preg_match('/^\s+(?:abstract |final )?(?:protected|private|public)(?: static)? function (\w+)\(/', $line, $m) !== 1) {
                        continue;
                    }
                    $refs = [];
                    for ($j = $i - 1; $j >= 0 && preg_match('#^\s*(\*|/\*\*|//)#', $lines[$j]) === 1; $j--) {
                        $t = [];
                        if (preg_match('/^\s*\* @harfbuzz (.+?)\s*$/', $lines[$j], $t) === 1) {
                            array_unshift($refs, $t[1]);
                        }
                    }
                    $r[] = [
                        'class' => $class,
                        'method' => $m[1],
                        'file' => $file,
                        'line' => $i + 1,
                        'end' => self::end($lines, $i),
                        'refs' => $refs,
                    ];
                }
            }
        }
        return $r;
    }

    /**
     * The files of a class: its own, and those of the traits it uses (OtShaper's parts: OtShaperFontTables...)
     *
     * @return list<string>
     */
    private static function files(string $root, string $class): array
    {
        $file = "src/Internal/{$class}.php";
        $files = [$file];
        $m = [];
        preg_match_all('/^    use (\w+);$/m', (string) file_get_contents("{$root}/{$file}"), $m);
        foreach ($m[1] as $trait) {
            $files[] = "src/Internal/{$trait}.php";
        }
        return $files;
    }

    /**
     * The line of the method's closing brace (its indentation), or its own line for an abstract method
     *
     * @param list<string> $lines
     */
    private static function end(array $lines, int $start): int
    {
        if (str_ends_with(rtrim($lines[$start]), ';')) {
            return $start + 1;
        }
        $indent = strspn($lines[$start], ' ');
        for ($k = $start + 1, $n = count($lines); $k < $n; $k++) {
            if (str_starts_with($lines[$k], str_repeat(' ', $indent) . '}')) {
                return $k + 1;
            }
        }
        return $start + 1;
    }
}
