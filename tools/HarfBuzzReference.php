<?php
/**
 * Minimal HarfBuzz binding through PHP FFI, used only to create the reference results (tools/make-fixtures.php).
 * Uses HarfBuzz's OpenType shaper ('ot'); fonts with Apple AAT tables (morx) are still shaped with them by HarfBuzz.
 * PHP allows FFI in the CLI with its default settings (ffi.enable=preload). Needs libharfbuzz 1.7.5 or later.
 */
final class HarfBuzzReference
{
	const MIN_VERSION = '1.7.5';   // oldest version tested

	// Only functions present since HarfBuzz 0.9.x (no hb_blob_create_from_file: 1.7.7+)
	private const CDEF = <<<'C'
typedef struct hb_blob_t hb_blob_t;
typedef struct hb_face_t hb_face_t;
typedef struct hb_font_t hb_font_t;
typedef struct hb_buffer_t hb_buffer_t;
typedef struct hb_feature_t hb_feature_t;
typedef struct { uint32_t codepoint; uint32_t mask; uint32_t cluster; uint32_t var1; uint32_t var2; } hb_glyph_info_t;
typedef struct { int32_t x_advance; int32_t y_advance; int32_t x_offset; int32_t y_offset; uint32_t var; } hb_glyph_position_t;
const char *hb_version_string(void);
hb_blob_t *hb_blob_create(const char *data, unsigned int length, int mode, void *user_data, void *destroy);
void hb_blob_destroy(hb_blob_t *blob);
hb_face_t *hb_face_create(hb_blob_t *blob, unsigned int index);
void hb_face_destroy(hb_face_t *face);
unsigned int hb_face_get_upem(const hb_face_t *face);
hb_font_t *hb_font_create(hb_face_t *face);
void hb_font_destroy(hb_font_t *font);
void hb_ot_font_set_funcs(hb_font_t *font);
hb_buffer_t *hb_buffer_create(void);
void hb_buffer_destroy(hb_buffer_t *buffer);
void hb_buffer_add_utf8(hb_buffer_t *buffer, const char *text, int text_length, unsigned int item_offset, int item_length);
void hb_buffer_guess_segment_properties(hb_buffer_t *buffer);
void hb_buffer_set_flags(hb_buffer_t *buffer, unsigned int flags);
typedef struct hb_language_impl_t *hb_language_t;
hb_language_t hb_language_from_string(const char *str, int len);
void hb_buffer_set_language(hb_buffer_t *buffer, hb_language_t language);
unsigned int hb_buffer_get_length(const hb_buffer_t *buffer);
hb_glyph_info_t *hb_buffer_get_glyph_infos(hb_buffer_t *buffer, unsigned int *length);
hb_glyph_position_t *hb_buffer_get_glyph_positions(hb_buffer_t *buffer, unsigned int *length);
void hb_shape(hb_font_t *font, hb_buffer_t *buffer, const hb_feature_t *features, unsigned int num_features);
int hb_shape_full(hb_font_t *font, hb_buffer_t *buffer, const hb_feature_t *features, unsigned int num_features, const char * const *shaper_list);
C;

	private static $ffi = null;      // FFI instance, false when unavailable
	private static $error = '';
	private static $version = null;
	private static $fonts = [];      // path => [blob, face, font, upem]

	private static function lib()
	{
		$env = getenv('OPENTYPE_SHAPER_HARFBUZZ_LIB');
		if (is_string($env) && $env !== '') return $env;
		return PHP_OS_FAMILY === 'Windows' ? 'harfbuzz.dll' : 'libharfbuzz.so.0';
	}

	private static function ffi()
	{
		if (self::$ffi !== null) return self::$ffi ?: null;
		self::$ffi = false;
		try {
			if (!extension_loaded('ffi')) throw new RuntimeException('the PHP FFI extension is not loaded');
			$f = FFI::cdef(self::CDEF, self::lib());
			$v = (string)$f->hb_version_string();
			if (version_compare($v, self::MIN_VERSION, '<')) throw new RuntimeException("HarfBuzz $v is older than " . self::MIN_VERSION);
			self::$version = $v;
			self::$ffi = $f;
		} catch (\Throwable $e) {
			self::$error = $e->getMessage();
		}
		return self::$ffi ?: null;
	}

	/** Is shaping available? */
	public static function available() { return self::ffi() !== null; }
	/** HarfBuzz version, or null */
	public static function version() { self::ffi(); return self::$version; }
	/** Why shaping is not available ('' when available) */
	public static function error() { self::ffi(); return self::$error; }

	private static function font($path)
	{
		if (isset(self::$fonts[$path])) return self::$fonts[$path];
		$f = self::$ffi;
		if (!is_file($path) || !is_readable($path)) throw new RuntimeException("font not readable: $path");
		$data = file_get_contents($path);
		if ($data === false || strlen($data) < 12) throw new RuntimeException("font not readable: $path");
		// HB_MEMORY_MODE_DUPLICATE (= 0): HarfBuzz copies the data. Required: the PHP string is freed when this
		// function returns.
		$blob = $f->hb_blob_create($data, strlen($data), 0, null, null);
		$face = $f->hb_face_create($blob, 0);
		$font = $f->hb_font_create($face);
		$f->hb_ot_font_set_funcs($font);   // required before HarfBuzz 2.0 (otherwise every glyph is .notdef)
		$upem = (int)$f->hb_face_get_upem($face);
		if ($upem <= 0) { $f->hb_font_destroy($font); $f->hb_face_destroy($face); $f->hb_blob_destroy($blob); throw new RuntimeException("not a usable font: $path"); }
		return self::$fonts[$path] = [$blob, $face, $font, $upem];
	}

	/**
	 * Shape one line of UTF-8 text with a TrueType/OpenType font file.
	 * Returns ['upem' => int, 'glyphs' => [[gid, x_offset, y_offset, x_advance, cluster (byte offset)], ...]],
	 * or null (not available, unreadable font, or a result that looks wrong: every glyph .notdef). Never throws.
	 */
	/** $flags: hb_buffer_flags_t, e.g. 1 = HB_BUFFER_FLAG_BOT (beginning of text) */
	public static function shape($fontPath, $text, $flags = 0, $language = null)
	{
		if (!is_string($text) || $text === '' || strlen($text) > 65536 || !self::ffi()) return null;
		$f = self::$ffi;
		$buf = null;
		try {
			[, , $font, $upem] = self::font((string)$fontPath);
			$buf = $f->hb_buffer_create();
			$f->hb_buffer_add_utf8($buf, $text, strlen($text), 0, -1);
			if ($language !== null && $language !== '') $f->hb_buffer_set_language($buf, $f->hb_language_from_string($language, -1));
			$f->hb_buffer_guess_segment_properties($buf);
			if ($flags) $f->hb_buffer_set_flags($buf, $flags);
			// OpenType shaper only: a HarfBuzz built with Graphite would otherwise shape Graphite fonts with Graphite
			$ot = $f->new('char[3]', false); FFI::memcpy($ot, "ot\0", 3);
			$list = $f->new('char*[2]', false); $list[0] = FFI::cast('char*', FFI::addr($ot[0])); $list[1] = null;
			$f->hb_shape_full($font, $buf, null, 0, FFI::cast('const char * const *', FFI::addr($list[0])));
			FFI::free($list); FFI::free($ot);
			$n = $f->hb_buffer_get_length($buf);
			$info = $f->hb_buffer_get_glyph_infos($buf, null);
			$pos = $f->hb_buffer_get_glyph_positions($buf, null);
			$g = []; $notdef = 0;
			for ($i = 0; $i < $n; $i++) {
				$gid = $info[$i]->codepoint;
				if ($gid == 0) $notdef++;
				$g[] = [$gid, $pos[$i]->x_offset, $pos[$i]->y_offset, $pos[$i]->x_advance, $info[$i]->cluster];
			}
			if ($n > 0 && $notdef == $n) { self::$error = 'every glyph is .notdef (font lacks these characters, or the library does not work)'; return null; }
			return ['upem' => $upem, 'glyphs' => $g];
		} catch (\Throwable $e) {
			self::$error = $e->getMessage();
			return null;
		} finally {
			if ($buf !== null) $f->hb_buffer_destroy($buf);
		}
	}
}

