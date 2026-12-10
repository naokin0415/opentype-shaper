// ---- runtime helpers (tools/wasm2php-runtime.php.inc): i32 values are integers in [0, 2^32), i64 values PHP integers
function __s32(int $x): int { return $x >= 0x80000000 ? $x - 0x100000000 : $x; }
function __s8(int $x): int { return $x >= 0x80 ? $x - 0x100 : $x; }
function __s16(int $x): int { return $x >= 0x8000 ? $x - 0x10000 : $x; }
function __s8_32(int $x): int { return $x >= 0x80 ? $x | 0xFFFFFF00 : $x; }
function __s16_32(int $x): int { return $x >= 0x8000 ? $x | 0xFFFF0000 : $x; }
function __mul32(int $a, int $b): int { return (($a * ($b & 0xFFFF)) + ((($a * ($b >> 16)) & 0xFFFF) << 16)) & 0xFFFFFFFF; }
function __rotl32(int $a, int $n): int { $n &= 31; return $n ? (($a << $n) | ($a >> (32 - $n))) & 0xFFFFFFFF : $a; }
function __clz32(int $a): int { if ($a === 0) return 32; $n = 0; while (!($a & 0x80000000)) { $a <<= 1; $n++; } return $n; }
function __ctz32(int $a): int { if ($a === 0) return 32; $n = 0; while (!($a & 1)) { $a >>= 1; $n++; } return $n; }
function __popcnt(int $a): int { $n = 0; while ($a) { $n += $a & 1; $a >>= 1; } return $n; }
function __divs32(int $a, int $b): int { if ($b === 0) throw new \RuntimeException('wasm trap: division by zero'); $a = __s32($a); $b = __s32($b); if ($a === -2147483648 && $b === -1) throw new \RuntimeException('wasm trap: overflow'); return intdiv($a, $b) & 0xFFFFFFFF; }
function __divu(int $a, int $b): int { if ($b === 0) throw new \RuntimeException('wasm trap: division by zero'); return intdiv($a, $b); }
function __remu(int $a, int $b): int { if ($b === 0) throw new \RuntimeException('wasm trap: division by zero'); return $a % $b; }
function __add64(int $a, int $b): int { $lo = ($a & 0xFFFFFFFF) + ($b & 0xFFFFFFFF); $hi = (($a >> 32) + ($b >> 32) + ($lo >> 32)) & 0xFFFFFFFF; return ($hi << 32) | ($lo & 0xFFFFFFFF); }
function __sub64(int $a, int $b): int { return __add64($a, __add64(~$b, 1)); }
function __mulu32_64(int $a, int $b): int { return __add64($a * ($b & 0xFFFF), ($a * ($b >> 16)) << 16); }
function __mul64(int $a, int $b): int { $al = $a & 0xFFFFFFFF; $ah = ($a >> 32) & 0xFFFFFFFF; $bl = $b & 0xFFFFFFFF; $bh = ($b >> 32) & 0xFFFFFFFF; return __add64(__mulu32_64($al, $bl), ((__mul32($al, $bh) + __mul32($ah, $bl)) & 0xFFFFFFFF) << 32); }
function __shru64(int $a, int $n): int { $n &= 63; return $n ? ($a >> $n) & (PHP_INT_MAX >> ($n - 1)) : $a; }
function __rotl64(int $a, int $n): int { $n &= 63; return $n ? ($a << $n) | __shru64($a, 64 - $n) : $a; }
function __ltu64(int $a, int $b): bool { return ($a ^ PHP_INT_MIN) < ($b ^ PHP_INT_MIN); }
function __divs64(int $a, int $b): int { if ($b === 0) throw new \RuntimeException('wasm trap: division by zero'); if ($a === PHP_INT_MIN && $b === -1) throw new \RuntimeException('wasm trap: overflow'); return intdiv($a, $b); }
function __divu64(int $a, int $b): int
{
	if ($b === 0) throw new \RuntimeException('wasm trap: division by zero');
	if ($a >= 0 && $b > 0) return intdiv($a, $b);
	$q = 0; $r = 0;
	for ($i = 63; $i >= 0; $i--) { $r = ($r << 1) | (($a >> $i) & 1); if (!__ltu64($r, $b)) { $r = __sub64($r, $b); $q |= 1 << $i; } }
	return $q;
}
function __clz64(int $a): int { if ($a === 0) return 64; $n = 0; while ($a > 0) { $a <<= 1; $n++; } return $n; }
function __ctz64(int $a): int { if ($a === 0) return 64; $n = 0; while (!($a & 1)) { $a = __shru64($a, 1); $n++; } return $n; }
function __popcnt64(int $a): int { $n = 0; for ($i = 0; $i < 64; $i++) $n += ($a >> $i) & 1; return $n; }
function __rems32(int $a, int $b): int { if ($b === 0) throw new \RuntimeException('wasm trap: division by zero'); $a = __s32($a); $b = __s32($b); if ($b === -1) return 0; return ($a % $b) & 0xFFFFFFFF; }
function __rems64(int $a, int $b): int { if ($b === 0) throw new \RuntimeException('wasm trap: division by zero'); if ($b === -1) return 0; return $a % $b; }
function __remu64(int $a, int $b): int { return __sub64($a, __mul64(__divu64($a, $b), $b)); }
function __u64tof(int $a): float { return $a >= 0 ? (float)$a : (float)__shru64($a, 1) * 2.0 + (float)($a & 1); }
function __ftrunc(float $x): float { return $x < 0 ? ceil($x) : floor($x); }
function __nearest(float $x): float { $r = round($x); if (abs($x - floor($x)) == 0.5) $r = 2.0 * round($x / 2.0); return $r; }
function __fmin(float $a, float $b): float { if (is_nan($a) || is_nan($b)) return NAN; if ($a == $b) return (fdiv(1.0, $a) < 0 || fdiv(1.0, $b) < 0) ? -0.0 : $a; return min($a, $b); }
function __fmax(float $a, float $b): float { if (is_nan($a) || is_nan($b)) return NAN; if ($a == $b) return (fdiv(1.0, $a) > 0 || fdiv(1.0, $b) > 0) ? 0.0 : $a; return max($a, $b); }
function __copysign(float $a, float $b): float { $neg = $b < 0 || ($b == 0 && fdiv(1.0, $b) < 0); return $neg ? -abs($a) : abs($a); }
function __trunc_u64(float $x): int { if (is_nan($x) || $x <= -1.0 || $x >= 1.8446744073709552E19) throw new \RuntimeException('wasm trap: invalid conversion'); return $x >= 9.2233720368547758E18 ? (int)($x - 9.2233720368547758E18) | PHP_INT_MIN : (int)$x; }
function __sat_s32(float $x): int { if (is_nan($x)) return 0; if ($x <= -2147483648.0) return 0x80000000; if ($x >= 2147483647.0) return 0x7FFFFFFF; return ((int)$x) & 0xFFFFFFFF; }
function __sat_u32(float $x): int { if (is_nan($x) || $x <= 0) return 0; if ($x >= 4294967295.0) return 0xFFFFFFFF; return (int)$x; }
function __sat_s64(float $x): int { if (is_nan($x)) return 0; if ($x <= -9.2233720368547758E18) return PHP_INT_MIN; if ($x >= 9.2233720368547758E18) return PHP_INT_MAX; return (int)$x; }
function __sat_u64(float $x): int { if (is_nan($x) || $x <= 0) return 0; if ($x >= 1.8446744073709552E19) return -1; return $x >= 9.2233720368547758E18 ? (int)($x - 9.2233720368547758E18) | PHP_INT_MIN : (int)$x; }
function __oob(int $p): void { throw new \RuntimeException("wasm trap: out of bounds memory access at $p"); }
function __f32(float $x): float { return unpack('g', pack('g', $x))[1]; }
function __fdiv(float $a, float $b): float { return fdiv($a, $b); }
function __trunc_s32(float $x): int { if (is_nan($x) || $x <= -2147483649.0 || $x >= 2147483648.0) throw new \RuntimeException('wasm trap: invalid conversion'); return ((int)$x) & 0xFFFFFFFF; }
function __trunc_u32(float $x): int { if (is_nan($x) || $x <= -1.0 || $x >= 4294967296.0) throw new \RuntimeException('wasm trap: invalid conversion'); return (int)$x; }
function __trunc_s64(float $x): int { if (is_nan($x) || $x < -9.2233720368547758E18 || $x >= 9.2233720368547758E18) throw new \RuntimeException('wasm trap: invalid conversion'); return (int)$x; }
function __st16(string &$M, int $p, int $v): void { $M[$p] = chr($v & 255); $M[$p + 1] = chr(($v >> 8) & 255); }
function __st32(string &$M, int $p, int $v): void { $s = pack('V', $v & 0xFFFFFFFF); $M[$p] = $s[0]; $M[$p + 1] = $s[1]; $M[$p + 2] = $s[2]; $M[$p + 3] = $s[3]; }
function __st64(string &$M, int $p, int $v): void { $s = pack('P', $v); for ($i = 0; $i < 8; $i++) $M[$p + $i] = $s[$i]; }
function __stb(string &$M, int $p, string $s): void { for ($i = 0, $n = strlen($s); $i < $n; $i++) $M[$p + $i] = $s[$i]; }
function __copy(string &$M, int $d, int $s, int $n): void
{
	if ($d + $n > strlen($M) - 8 || $s + $n > strlen($M) - 8) __oob(max($d, $s));
	if ($n === 0) return;
	$chunk = substr($M, $s, $n);
	if ($n > 512) { $M = substr_replace($M, $chunk, $d, $n); return; }
	for ($i = 0; $i < $n; $i++) $M[$d + $i] = $chunk[$i];
}
function __fill(string &$M, int $d, int $v, int $n): void
{
	if ($d + $n > strlen($M) - 8) __oob($d);
	if ($n === 0) return;
	$c = chr($v & 255);
	if ($n > 512) { $M = substr_replace($M, str_repeat($c, $n), $d, $n); return; }
	for ($i = 0; $i < $n; $i++) $M[$d + $i] = $c;
}
function __grow(string &$M, int $n): int
{
	$old = intdiv(strlen($M) - 8, 65536);
	if ($old + $n > 65536) return 0xFFFFFFFF;
	if ($n) { $M = substr($M, 0, -8) . str_repeat("\0", $n * 65536 + 8); global $__hbN; $__hbN = ($old + $n) * 65536; }
	return $old;
}
// WASI: no environment, no files; output discarded
function __import_wasi_snapshot_preview1_environ_get(int $a, int $b): int { return 0; }
function __import_wasi_snapshot_preview1_environ_sizes_get(int $a, int $b): int { global $__hbM; __st32($__hbM, $a, 0); __st32($__hbM, $b, 0); return 0; }
function __import_wasi_snapshot_preview1_fd_close(int $a): int { return 8; }
function __import_wasi_snapshot_preview1_fd_prestat_get(int $a, int $b): int { return 8; }
function __import_wasi_snapshot_preview1_fd_prestat_dir_name(int $a, int $b, int $c): int { return 8; }
function __import_wasi_snapshot_preview1_fd_seek(int $a, int $b, int $c, int $d): int { return 8; }
function __import_wasi_snapshot_preview1_fd_write(int $fd, int $iov, int $n, int $out): int { global $__hbM; __st32($__hbM, $out, 0); return 0; }
function __import_wasi_snapshot_preview1_proc_exit(int $c): void { throw new \RuntimeException("wasm exit $c"); }

