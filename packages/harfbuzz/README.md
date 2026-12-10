# opentype-shaper-harfbuzz

HarfBuzz 12.3.2 for [opentype-shaper](https://github.com/naokin0415/opentype-shaper), in a package of its own:
`wasm/harfbuzz.php`, HarfBuzz compiled to PHP (`OpenTypeShaper\Wasm\HarfBuzzCompiled`; PHP 8.1+, 64-bit, OPcache
advised), built from HarfBuzz compiled to WebAssembly by opentype-shaper's tools/wasm2php.php.

opentype-shaper shapes text without this package. Install it to shape fonts with Apple AAT tables
(`Shaper::needsHarfBuzz()`) with HarfBuzz itself, or to compare the library with HarfBuzz on your own fonts
(`tools/selfcheck.php` of the opentype-shaper repository). Its version is always the same as the library's.

    composer require tuh/opentype-shaper-harfbuzz

```php
use OpenTypeShaper\Wasm\HarfBuzzCompiled;

if (HarfBuzzCompiled::available()) {                   // 64-bit PHP 8.1 or later
    $hb = HarfBuzzCompiled::get();                     // loads wasm/harfbuzz.php once
    $result = $hb->shape('/path/to/font.ttf', 'text', ['language' => 'ja']);
    // the same form as OpenTypeShaper\Shaper::shape(): ['upem' => ..., 'glyphs' => [[gid, dx, dy, advance, cluster], ...]]
    echo $hb->version();                               // 12.3.2
}
```

Without Composer, require `src/HarfBuzzCompiled.php` after opentype-shaper's autoloader (`OPENTYPE_SHAPER_HARFBUZZ_PHP`,
if set, is the path of `harfbuzz.php` to use instead of `wasm/harfbuzz.php`).

Licenses: HarfBuzz (Old MIT, LICENSE-HARFBUZZ), wasi-libc and musl (MIT, LICENSE-WASI-LIBC), libc++ (Apache-2.0 WITH
LLVM-exception), the compiler tools/wasm2php.php of opentype-shaper (MIT, LICENSE).
