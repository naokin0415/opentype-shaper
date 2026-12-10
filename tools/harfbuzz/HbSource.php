<?php

declare(strict_types=1);

/**
 * Functions of the HarfBuzz source tree (HB_SRC/src), found by name, for tools/harfbuzz/check-map.php and side.php.
 *
 * A name is a function (`reorder_syllable_use`) or a member of a struct, class or namespace (`PairPosFormat2_4::apply`,
 * `hb_buffer_t::merge_clusters`); the member is searched in the body of the struct. Definitions only: a declaration
 * (ending in `;`) is skipped, as are calls.
 */
final class HbSource
{
    /** @var array<string, string> file name => content */
    private array $files = [];

    public function __construct(
        private string $src,
    ) {
        if (!is_dir($src)) {
            throw new RuntimeException("not a directory: {$src} (HB_SRC/src)");
        }
    }

    public function exists(string $file): bool
    {
        return is_file("{$this->src}/{$file}");
    }

    private function content(string $file): string
    {
        return $this->files[$file] ??= (string) file_get_contents("{$this->src}/{$file}");
    }

    /**
     * The source of function $name in $file (from its return type to its closing brace), or null
     */
    public function find(string $file, string $name): ?string
    {
        if (!$this->exists($file)) {
            return null;
        }
        $text = $this->content($file);
        $scope = $text;
        $parts = explode('::', $name);
        $func = array_pop($parts);
        foreach ($parts as $owner) { // narrow to the body of each enclosing struct, class or namespace
            $body = self::block($scope, '/\b(?:struct|class|namespace)\s+' . preg_quote($owner, '/') . '\b[^;{]*\{/');
            if ($body === null) {
                // a member defined outside its struct: Owner::name (
                $m = [];
                if (preg_match('/^[^\n;{}]*\b' . preg_quote($owner . '::' . $func, '/') . '\s*\(/m', $scope, $m, PREG_OFFSET_CAPTURE) === 1) {
                    return self::definitionAt($scope, (int) $m[0][1]);
                }
                return null;
            }
            [$scope] = $body;
        }
        $m = [];
        if ($parts !== []) { // a member defined outside its struct: Owner::name (
            $qualified = implode('::', $parts) . '::' . $func;
            if (preg_match('/^[^\n;{}]*\b' . preg_quote($qualified, '/') . '\s*\(/m', $text, $m, PREG_OFFSET_CAPTURE) === 1) {
                $def = self::definitionAt($text, (int) $m[0][1]);
                if ($def !== null) {
                    return $def;
                }
            }
        }
        $pattern = '/^[ \t]*(?:[\w:<>,*&~ \t]+[ \t\n*&]+)?' . preg_quote($func, '/') . '\s*\(/m';
        $at = 0;
        while (preg_match($pattern, $scope, $m, PREG_OFFSET_CAPTURE, $at) === 1) {
            $start = (int) $m[0][1];
            $def = self::definitionAt($scope, $start);
            if ($def !== null) {
                return $def;
            }
            $at = $start + strlen((string) $m[0][0]);
        }
        return null;
    }

    /**
     * The definition starting at $start: up to the matching brace, if the parameter list is followed by a body
     */
    private static function definitionAt(string $text, int $start): ?string
    {
        $open = strpos($text, '(', $start);
        if ($open === false) {
            return null;
        }
        $close = self::match($text, $open, '(', ')');
        if ($close === null) {
            return null;
        }
        // a macro used like a function (foreach_syllable (buffer, start, end) {...}): bare names, no parameter types
        $params = trim(substr($text, $open + 1, $close - $open - 1));
        if ($params !== '' && preg_match('/^\w+(\s*,\s*\w+)*$/', $params) === 1 && $params !== 'void') {
            return null;
        }
        // after the parameters: qualifiers, a trailing return type or initializers, then { (a body) or ; (a declaration)
        $m = [];
        if (preg_match('/\G[^;{}()]*(?:\([^;{}]*\)[^;{}()]*)*([{;])/', $text, $m, PREG_OFFSET_CAPTURE, $close + 1) !== 1) {
            return null;
        }
        if ($m[1][0] !== '{') {
            return null;
        }
        $brace = (int) $m[1][1];
        $end = self::match($text, $brace, '{', '}');
        if ($end === null) {
            return null;
        }
        // the return type on the line before (HarfBuzz style: `static void\nname (...)`)
        $lineStart = strrpos(substr($text, 0, $start), "\n");
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;
        $prev = strrpos(substr($text, 0, max(0, $lineStart - 1)), "\n");
        $prevLine = substr($text, $prev === false ? 0 : $prev + 1, $lineStart - ($prev === false ? 0 : $prev + 1));
        if (preg_match('/^[\w:<>,*& \t]+$/', rtrim($prevLine)) === 1 && trim($prevLine) !== '') {
            $lineStart = $prev === false ? 0 : $prev + 1;
        }
        return substr($text, $lineStart, $end - $lineStart + 1);
    }

    /**
     * The body of the first match of $head: [body, offset]
     *
     * @return ?array{0: string, 1: int}
     */
    private static function block(string $text, string $head): ?array
    {
        $m = [];
        if (preg_match($head, $text, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $brace = (int) $m[0][1] + strlen((string) $m[0][0]) - 1;
        $end = self::match($text, $brace, '{', '}');
        return $end === null ? null : [substr($text, $brace + 1, $end - $brace - 1), $brace + 1];
    }

    /** The position of the bracket closing the one at $at (comments and strings skipped) */
    private static function match(string $text, int $at, string $open, string $close): ?int
    {
        $depth = 0;
        $n = strlen($text);
        for ($i = $at; $i < $n; $i++) {
            $c = $text[$i];
            if ($c === '/' && ($text[$i + 1] ?? '') === '/') {
                $nl = strpos($text, "\n", $i);
                $i = $nl === false ? $n : $nl;
                continue;
            }
            if ($c === '/' && ($text[$i + 1] ?? '') === '*') {
                $e = strpos($text, '*/', $i + 2);
                $i = $e === false ? $n : $e + 1;
                continue;
            }
            if ($c === '"' || $c === "'") {
                for ($i++; $i < $n && $text[$i] !== $c; $i++) {
                    if ($text[$i] === '\\') {
                        $i++;
                    }
                }
                continue;
            }
            if ($c === $open) {
                $depth++;
            } elseif ($c === $close) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return null;
    }
}
