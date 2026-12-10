<?php

declare(strict_types=1);

namespace Nsfisis\Waddiwasi\WebAssembly\Execution;

use Nsfisis\Waddiwasi\WebAssembly\Structure\Types\Limits;
use Nsfisis\Waddiwasi\WebAssembly\Structure\Types\MemType;

/** Linear memory in a PHP string (no FFI): same API as the original MemInst. Little-endian, as WebAssembly. */
final class MemInst
{
    private const PAGE_SIZE = 64 * 1024;
    private const MAX_PAGES = 0x10000;
    private string $d = '';
    private int $dataSize = 0;

    public function __construct(public MemType $type) { $this->dataSize = $type->limits->min * self::PAGE_SIZE; $this->d = str_repeat("\0", $this->dataSize + 8); }
    public function size(): int { return $this->dataSize; }
    public function nPages(): int { return intdiv($this->dataSize, self::PAGE_SIZE); }
    public function grow(int $n): int
    {
        $sz = $this->nPages(); $len = $sz + $n;
        if ($len > self::MAX_PAGES) return -1;
        $limits = new Limits($len, $this->type->limits->max);
        if (!$limits->isValid()) return -1;
        $this->type = new MemType($limits);
        $this->d = substr($this->d, 0, $this->dataSize) . str_repeat("\0", $n * self::PAGE_SIZE + 8);
        $this->dataSize = $len * self::PAGE_SIZE;
        return $sz;
    }
    public function copyData(array $data, int $src, int $dst, int $len): void { for ($i = 0; $i < $len; $i++) $this->d[$dst + $i] = chr($data[$src + $i] & 0xFF); }
    public function memcpy(int $dst, int $src, int $len): void
    {
        if ($src === $dst || $len === 0) return;
        $chunk = substr($this->d, $src, $len);
        $this->d = substr_replace($this->d, $chunk, $dst, $len);
    }
    public function memset(int $dst, int $c, int $len): void { if ($len > 0) $this->d = substr_replace($this->d, str_repeat(chr($c & 0xFF), $len), $dst, $len); }
    /** Bulk write (for the host) */
    public function storeBytes(int $ptr, string $s): void { $this->d = substr_replace($this->d, $s, $ptr, strlen($s)); }
    private function ok(int $ptr, int $n): bool { return $ptr >= 0 && $ptr + $n <= $this->dataSize; }
    public function loadI32_s8(int $p): ?int { if (!$this->ok($p, 1)) return null; $c = ord($this->d[$p]); return $c >= 0x80 ? $c - 0x100 : $c; }
    public function loadI32_u8(int $p): ?int { return $this->ok($p, 1) ? ord($this->d[$p]) : null; }
    public function loadI32_s16(int $p): ?int { if (!$this->ok($p, 2)) return null; $c = ord($this->d[$p]) | (ord($this->d[$p + 1]) << 8); return $c >= 0x8000 ? $c - 0x10000 : $c; }
    public function loadI32_u16(int $p): ?int { return $this->ok($p, 2) ? ord($this->d[$p]) | (ord($this->d[$p + 1]) << 8) : null; }
    public function loadI32_s32(int $p): ?int { if (!$this->ok($p, 4)) return null; $c = unpack('V', $this->d, $p)[1]; return $c >= 0x80000000 ? $c - 0x100000000 : $c; }
    public function loadI64_s8(int $p): ?int { return $this->loadI32_s8($p); }
    public function loadI64_u8(int $p): ?int { return $this->loadI32_u8($p); }
    public function loadI64_s16(int $p): ?int { return $this->loadI32_s16($p); }
    public function loadI64_u16(int $p): ?int { return $this->loadI32_u16($p); }
    public function loadI64_s32(int $p): ?int { return $this->loadI32_s32($p); }
    public function loadI64_u32(int $p): ?int { return $this->ok($p, 4) ? unpack('V', $this->d, $p)[1] : null; }
    public function loadI64_s64(int $p): ?int { return $this->ok($p, 8) ? unpack('q', $this->d, $p)[1] : null; }
    public function loadF32(int $p): ?float { return $this->ok($p, 4) ? unpack('g', $this->d, $p)[1] : null; }
    public function loadF64(int $p): ?float { return $this->ok($p, 8) ? unpack('e', $this->d, $p)[1] : null; }
    public function loadByte(int $p): ?int { return $this->loadI32_u8($p); }
    public function storeByte(int $p, int $c): bool { if (!$this->ok($p, 1)) return false; $this->d[$p] = chr($c & 0xFF); return true; }
    public function storeI32_s8(int $p, int $c): bool { return $this->storeByte($p, $c); }
    public function storeI32_s16(int $p, int $c): bool { if (!$this->ok($p, 2)) return false; $this->d[$p] = chr($c & 0xFF); $this->d[$p + 1] = chr(($c >> 8) & 0xFF); return true; }
    public function storeI32_s32(int $p, int $c): bool { if (!$this->ok($p, 4)) return false; $s = pack('V', $c & 0xFFFFFFFF); $this->d[$p] = $s[0]; $this->d[$p + 1] = $s[1]; $this->d[$p + 2] = $s[2]; $this->d[$p + 3] = $s[3]; return true; }
    public function storeI64_s8(int $p, int $c): bool { return $this->storeByte($p, $c); }
    public function storeI64_s16(int $p, int $c): bool { return $this->storeI32_s16($p, $c); }
    public function storeI64_s32(int $p, int $c): bool { return $this->storeI32_s32($p, $c); }
    public function storeI64_s64(int $p, int $c): bool { if (!$this->ok($p, 8)) return false; $s = pack('P', $c); for ($i = 0; $i < 8; $i++) $this->d[$p + $i] = $s[$i]; return true; }
    public function storeF32(int $p, float $c): bool { if (!$this->ok($p, 4)) return false; $s = pack('g', $c); for ($i = 0; $i < 4; $i++) $this->d[$p + $i] = $s[$i]; return true; }
    public function storeF64(int $p, float $c): bool { if (!$this->ok($p, 8)) return false; $s = pack('e', $c); for ($i = 0; $i < 8; $i++) $this->d[$p + $i] = $s[$i]; return true; }
}
