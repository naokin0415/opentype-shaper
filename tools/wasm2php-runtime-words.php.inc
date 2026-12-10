// ---- linear memory as 64-bit words (tools/wasm2php-runtime-words.php.inc, --words): $__hbW[i] holds bytes 8i..8i+7,
// little-endian, as a PHP integer; $__hbN is the size in bytes. One word more than the memory lets a read at the last
// bytes look at the next word. Aligned loads and stores are one array access, unaligned ones that cross a word use these.
function __shr64(int $w, int $k): int { return $k ? ($w >> $k) & (PHP_INT_MAX >> ($k - 1)) : $w; }
function __ld16x(int $p): int { global $__hbW; $i = $p >> 3; return (__shr64($__hbW[$i], 56) | ($__hbW[$i + 1] << 8)) & 0xFFFF; }
function __ld32x(int $p): int { global $__hbW; $i = $p >> 3; $k = ($p & 7) << 3; return (__shr64($__hbW[$i], $k) | ($__hbW[$i + 1] << (64 - $k))) & 0xFFFFFFFF; }
function __ld64x(int $p): int { global $__hbW; $i = $p >> 3; $k = ($p & 7) << 3; return __shr64($__hbW[$i], $k) | ($__hbW[$i + 1] << (64 - $k)); }
function __st8(int $p, int $v): void { global $__hbW; $i = $p >> 3; $k = ($p & 7) << 3; $__hbW[$i] = ($__hbW[$i] & ~(255 << $k)) | (($v & 255) << $k); }
function __stx(int $p, int $v, int $n): void { for ($j = 0; $j < $n; $j++) { __st8($p + $j, $v); $v >>= 8; } }
function __st32(int $p, int $v): void { __stx($p, $v, 4); }
/** bytes [p, p+n) as a string */
function __mem_read(int $p, int $n): string
{
	global $__hbW;
	if ($n <= 0) return '';
	$i0 = $p >> 3; $i1 = ($p + $n - 1) >> 3;
	return substr(pack('P*', ...array_slice($__hbW, $i0, $i1 - $i0 + 1)), $p & 7, $n);
}
/** writes the string at p */
function __mem_write(int $p, string $s): void
{
	global $__hbW;
	$n = strlen($s); $j = 0;
	while ($j < $n && (($p + $j) & 7)) { __st8($p + $j, ord($s[$j])); $j++; }
	$full = ($n - $j) >> 3;
	if ($full) { $i = ($p + $j) >> 3; foreach (unpack('P*', substr($s, $j, $full << 3)) as $w) $__hbW[$i++] = $w; $j += $full << 3; }
	while ($j < $n) { __st8($p + $j, ord($s[$j])); $j++; }
}
function __copy(int $d, int $s, int $n): void
{
	global $__hbN;
	if ($d + $n > $__hbN || $s + $n > $__hbN) __oob(max($d, $s));
	if ($n > 0) __mem_write($d, __mem_read($s, $n));
}
function __fill(int $d, int $v, int $n): void
{
	global $__hbN;
	if ($d + $n > $__hbN) __oob($d);
	if ($n > 0) __mem_write($d, str_repeat(chr($v & 255), $n));
}
function __grow(int $n): int
{
	global $__hbW, $__hbN;
	$old = intdiv($__hbN, 65536);
	if ($old + $n > 65536) return 0xFFFFFFFF;
	if ($n) { for ($k = $n * 8192; $k > 0; $k--) $__hbW[] = 0; $__hbN = ($old + $n) * 65536; }
	return $old;
}
// WASI: no environment, no files; output discarded
function __import_wasi_snapshot_preview1_environ_get(int $a, int $b): int { return 0; }
function __import_wasi_snapshot_preview1_environ_sizes_get(int $a, int $b): int { __st32($a, 0); __st32($b, 0); return 0; }
function __import_wasi_snapshot_preview1_fd_close(int $a): int { return 8; }
function __import_wasi_snapshot_preview1_fd_prestat_get(int $a, int $b): int { return 8; }
function __import_wasi_snapshot_preview1_fd_prestat_dir_name(int $a, int $b, int $c): int { return 8; }
function __import_wasi_snapshot_preview1_fd_seek(int $a, int $b, int $c, int $d): int { return 8; }
function __import_wasi_snapshot_preview1_fd_write(int $fd, int $iov, int $n, int $out): int { __st32($out, 0); return 0; }
function __import_wasi_snapshot_preview1_proc_exit(int $c): void { throw new \RuntimeException("wasm exit $c"); }
