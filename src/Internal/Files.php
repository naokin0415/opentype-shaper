<?php

declare(strict_types=1);

namespace OpenTypeShaper\Internal;

/**
 * Reading files with failure reported by the result instead of a PHP warning: fonts may be missing or not
 * readable, and the library must not emit warnings (an application may turn them into exceptions).
 *
 * @internal
 */
final class Files
{
    /** The file's content (from $offset, at most $length bytes), or null if it cannot be read */
    public static function read(string $file, int $offset = 0, ?int $length = null): ?string
    {
        $d = self::quiet(static fn(): string|false => file_get_contents($file, false, null, $offset, $length));
        return is_string($d) ? $d : null;
    }

    /**
     * Runs $f with PHP warnings turned into a failed result instead of output
     *
     * @template T
     *
     * @param callable(): T $f
     *
     * @return T|false
     */
    private static function quiet(callable $f): mixed
    {
        $failed = false;
        set_error_handler(static function () use (&$failed): bool {
            $failed = true;
            return true;
        });
        try {
            $r = $f();
        } finally {
            restore_error_handler();
        }
        return $failed ? false : $r;
    }
}
