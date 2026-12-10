# php-waddiwasi (bundled)

A WebAssembly runtime in pure PHP by nsfisis (MIT, see LICENSE), from https://github.com/nsfisis/php-waddiwasi (main
branch, retrieved 2026-10-31). Requires PHP 8.4.

One change: src/WebAssembly/Execution/MemInst.php keeps linear memory in a PHP string instead of an FFI buffer, so
that no PHP extension is needed (FFI is disabled on most web servers). Its public API is unchanged.
