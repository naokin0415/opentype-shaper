<?php

declare(strict_types=1);

namespace OpenTypeShaper\Internal;

/*
 * Parts of this file port the behavior of HarfBuzz (https://github.com/harfbuzz/harfbuzz), MIT ("Old MIT") license,
 * Copyright (c) the HarfBuzz authors. See LICENSE-HARFBUZZ.
 */
/**
 * Glyph extents of CFF (version 1) fonts as HarfBuzz computes them (hb-ot-cff1-table.cc, cff1_path_procs_extents_t):
 * the Type 2 charstring is run and the points of the drawn path (control points included, a moveto alone not) bound the
 * glyph; x bearing and y bearing are rounded, width and height rounded from them. seac (accented glyphs from standard
 * codes) is not supported: such glyphs have no extents here.
 *
 * @phpstan-type Index array{0: int, 1: int, 2: int, 3: int, 4: int} [count, offset size, offsets start, data base, end]
 * @phpstan-type Dict array<int|string, list<int|float>> operator => operands
 *
 * @internal
 */
class CffExtents
{
    private string $d;
    /** @var Index */
    private array $cs = [0, 0, 0, 0, 0];
    /** @var Index */
    private array $gsubrs = [0, 0, 0, 0, 0];
    /** @var Index */
    private array $lsubrs = [0, 0, 0, 0, 0];
    /** @var ?array<int, int> glyph => font dict */
    private ?array $fdSelect = null;
    /** @var array<int, Index> */
    private array $fdSubrs = [];
    public bool $ok = false;

    public function __construct(string $data, int $off)
    {
        $this->d = $data;
        $p = $off + self::byte($data, $off + 2);
        [, $p] = $this->index($p); // names
        [$tops, $p] = $this->index($p);
        [, $p] = $this->index($p); // strings
        $this->gsubrs = $this->lazyIndex($p);
        if ($tops === []) {
            return;
        }
        $top = $this->dict($tops[0]);
        if ((float) ($top['12.6'][0] ?? 2) !== 2.0 || !isset($top[17])) {
            return;
        }
        $this->cs = $this->lazyIndex($off + (int) ($top[17][0] ?? 0));
        if (isset($top['12.36'])) { // CID-keyed: FDArray of font dicts, FDSelect
            [$fds] = $this->index($off + (int) ($top['12.36'][0] ?? 0));
            foreach ($fds as $k => $fd) {
                $fdd = $this->dict($fd);
                $this->fdSubrs[$k] = $this->privSubrs($off, $fdd);
            }
            $this->fdSelect = $this->readFdSelect($off + (int) ($top['12.37'][0] ?? 0), $this->cs[0]);
        } else {
            $this->lsubrs = $this->privSubrs($off, $top);
        }
        $this->ok = true;
    }

    /** Byte $i of $s; 0 past its end (as ord() of the empty string a read past the end gave) */
    private static function byte(string $s, int $i): int
    {
        return $i >= 0 && isset($s[$i]) ? ord($s[$i]) : 0;
    }

    /** Unsigned 16-bit integer at $i of $s; 0 if it does not fit (as the failed unpack() gave) */
    private static function u16(string $s, int $i): int
    {
        return $i >= 0 && isset($s[$i + 1]) ? (ord($s[$i]) << 8) | ord($s[$i + 1]) : 0;
    }

    /** Signed 32-bit integer at $i of $s; 0 if it does not fit */
    private static function s32(string $s, int $i): int
    {
        if ($i < 0 || !isset($s[$i + 3])) {
            return 0;
        }
        $v = (ord($s[$i]) << 24) | (ord($s[$i + 1]) << 16) | (ord($s[$i + 2]) << 8) | ord($s[$i + 3]);
        return $v >= 0x8000_0000 ? $v - 0x1_0000_0000 : $v;
    }

    /**
     * @param Dict $dict
     *
     * @return Index
     */
    private function privSubrs(int $off, array $dict): array
    {
        if (!isset($dict[18])) {
            return [0, 0, 0, 0, 0];
        }
        $size = (int) ($dict[18][0] ?? 0);
        $po = (int) ($dict[18][1] ?? 0);
        $priv = $this->dict(substr($this->d, $off + $po, $size));
        if (!isset($priv[19])) {
            return [0, 0, 0, 0, 0];
        }
        return $this->lazyIndex($off + $po + (int) ($priv[19][0] ?? 0));
    }

    /** @return array<int, int> */
    private function readFdSelect(int $p, int $n): array
    {
        $fmt = self::byte($this->d, $p);
        $r = [];
        if ($fmt === 0) {
            for ($g = 0; $g < $n; $g++) {
                $r[$g] = self::byte($this->d, $p + 1 + $g);
            }
            return $r;
        }
        $nr = self::u16($this->d, $p + 1);
        $q = $p + 3;
        for ($i = 0; $i < $nr; $i++) {
            $first = self::u16($this->d, $q);
            $fd = self::byte($this->d, $q + 2);
            $next = self::u16($this->d, $q + 3);
            for ($g = $first; $g < $next && $g < $n; $g++) {
                $r[$g] = $fd;
            }
            $q += 3;
        }
        return $r;
    }

    /**
     * An INDEX read lazily: [count, offset size, offsets start, data base, end]
     *
     * @return Index
     */
    private function lazyIndex(int $p): array
    {
        $count = self::u16($this->d, $p);
        if ($count === 0) {
            return [0, 0, 0, 0, $p + 2];
        }
        $os = self::byte($this->d, $p + 2);
        $base = $p + 3 + (($count + 1) * $os) - 1;
        return [$count, $os, $p + 3, $base, $base + $this->offAt([$count, $os, $p + 3, $base, 0], $count)];
    }

    /** @param Index $ix */
    private function offAt(array $ix, int $i): int
    {
        $v = 0;
        for ($k = 0, $q = $ix[2] + ($i * $ix[1]); $k < $ix[1]; $k++) {
            $v = ($v << 8) | self::byte($this->d, $q + $k);
        }
        return $v;
    }

    /** @param Index $ix */
    private function item(array $ix, int $i): ?string
    {
        if ($i < 0 || $i >= $ix[0]) {
            return null;
        }
        $a = $this->offAt($ix, $i);
        return substr($this->d, $ix[3] + $a, $this->offAt($ix, $i + 1) - $a);
    }

    /** @return array{0: list<string>, 1: int} the items and the end of the INDEX */
    private function index(int $p): array
    {
        $count = self::u16($this->d, $p);
        if ($count === 0) {
            return [[], $p + 2];
        }
        $os = self::byte($this->d, $p + 2);
        $base = $p + 3 + (($count + 1) * $os) - 1;
        $offs = [];
        for ($i = 0; $i <= $count; $i++) {
            $v = 0;
            for ($k = 0; $k < $os; $k++) {
                $v = ($v << 8) | self::byte($this->d, $p + 3 + ($i * $os) + $k);
            }
            $offs[] = $v;
        }
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $items[] = substr($this->d, $base + ($offs[$i] ?? 0), ($offs[$i + 1] ?? 0) - ($offs[$i] ?? 0));
        }
        $end = end($offs); // offset $count: the end of the data
        return [$items, $base + ($end === false ? 0 : $end)];
    }

    /** @return Dict */
    private function dict(string $s): array
    {
        $r = [];
        $ops = [];
        $n = strlen($s);
        for ($i = 0; $i < $n;) {
            $b = self::byte($s, $i);
            if ($b <= 21) {
                $k = $b;
                $i++;
                if ($b === 12) {
                    $k = '12.' . (string) self::byte($s, $i);
                    $i++;
                }
                $r[$k] = $ops;
                $ops = [];
                continue;
            }
            if ($b === 28) {
                $ops[] = (self::u16($s, $i + 1) << 48) >> 48;
                $i += 3;
            } elseif ($b === 29) {
                $ops[] = self::s32($s, $i + 1);
                $i += 5;
            } elseif ($b === 30) {
                $i++;
                $str = '';
                while ($i < $n) {
                    $c = self::byte($s, $i++);
                    foreach ([$c >> 4, $c & 15] as $nib) {
                        if ($nib === 15) {
                            break 2;
                        }
                        $str .= self::nibble($nib);
                    }
                }
                $ops[] = floatval($str);
            } elseif ($b >= 32 && $b <= 246) {
                $ops[] = $b - 139;
                $i++;
            } elseif ($b >= 247 && $b <= 250) {
                $ops[] = (($b - 247) * 256) + self::byte($s, $i + 1) + 108;
                $i += 2;
            } elseif ($b >= 251 && $b <= 254) {
                $ops[] = (-($b - 251) * 256) - self::byte($s, $i + 1) - 108;
                $i += 2;
            } else {
                $i++;
            }
        }
        return $r;
    }

    /** Characters of a nibble of a real number operand */
    private static function nibble(int $nib): string
    {
        return match ($nib) {
            10 => '.',
            11 => 'E',
            12 => 'E-',
            14 => '-',
            13, 15 => '',
            default => (string) $nib,
        };
    }

    /** The bias of subroutine numbers for a subroutine index of $n entries (CFF Type 2 charstrings) */
    private static function bias(int $n): int
    {
        if ($n < 1240) {
            return 107;
        }
        return $n < 33_900 ? 1131 : 32_768;
    }

    /**
     * [x_bearing, y_bearing, width, height] as HarfBuzz, or null (seac, errors)
     *
     * @return ?array{0: int, 1: int, 2: int, 3: int}
     */
    public function extents(int $g): ?array
    {
        if (!$this->ok) {
            return null;
        }
        $cs = $this->item($this->cs, $g);
        if ($cs === null) {
            return null;
        }
        $subrs = $this->fdSelect !== null ? $this->fdSubrs[$this->fdSelect[$g] ?? 0] ?? [0, 0, 0, 0, 0] : $this->lsubrs;
        $st = new CffPath();
        $stack = [];
        $this->run($cs, $stack, $st, $subrs);
        if ($st->err) {
            return null;
        }
        $b = $st->bounds;
        if ($b === null) {
            return [0, 0, 0, 0];
        }
        $rnd = static fn(float $v): int => (int) ($v < 0 ? -floor(-$v + 0.5) : floor($v + 0.5)); // roundf
        [$x0, $y0, $x1, $y1] = $b;
        $xb = $x0 >= $x1 ? 0 : $rnd($x0);
        $w = $x0 >= $x1 ? 0 : $rnd($x1 - $xb);
        $yb = $y0 >= $y1 ? 0 : $rnd($y1);
        $h = $y0 >= $y1 ? 0 : $rnd($y0 - $yb);
        return [$xb, $yb, $w, $h];
    }

    /**
     * Six operands from $k (0 for missing ones), for curve()
     *
     * @param list<int|float> $stack
     *
     * @return array{0: int|float, 1: int|float, 2: int|float, 3: int|float, 4: int|float, 5: int|float}
     */
    private static function six(array $stack, int $k): array
    {
        return [
            $stack[$k] ?? 0,
            $stack[$k + 1] ?? 0,
            $stack[$k + 2] ?? 0,
            $stack[$k + 3] ?? 0,
            $stack[$k + 4] ?? 0,
            $stack[$k + 5] ?? 0,
        ];
    }

    /**
     * @param list<int|float> $stack
     * @param Index $subrs
     */
    private function run(string $s, array &$stack, CffPath $st, array $subrs): void
    {
        if (++$st->depth > 10) {
            $st->err = true;
            return;
        }
        $n = strlen($s);
        for ($i = 0; $i < $n && !$st->done && !$st->err;) {
            $b = self::byte($s, $i);
            if ($b === 28) {
                $stack[] = (self::u16($s, $i + 1) << 48) >> 48;
                $i += 3;
                continue;
            }
            if ($b >= 32 && $b <= 246) {
                $stack[] = $b - 139;
                $i++;
                continue;
            }
            if ($b >= 247 && $b <= 250) {
                $stack[] = (($b - 247) * 256) + self::byte($s, $i + 1) + 108;
                $i += 2;
                continue;
            }
            if ($b >= 251 && $b <= 254) {
                $stack[] = (-($b - 251) * 256) - self::byte($s, $i + 1) - 108;
                $i += 2;
                continue;
            }
            if ($b === 255) {
                $stack[] = self::s32($s, $i + 1) / 65_536;
                $i += 5;
                continue;
            }
            $i++;
            // width: the first stack-clearing operator may carry one extra argument
            $takeWidth = static function (bool $even) use (&$stack, $st): void {
                if (!$st->width) {
                    $st->width = true;
                    if (((count($stack) % 2) === 1) === $even) {
                        array_shift($stack);
                    }
                }
            };
            switch ($b) {
                case 1:
                case 3:
                case 18:
                case 23:
                    $takeWidth(true);
                    $st->stems += intdiv(count($stack), 2);
                    $stack = [];
                    break;
                case 19:
                case 20:
                    $takeWidth(true);
                    $st->stems += intdiv(count($stack), 2);
                    $stack = [];
                    $i += intdiv($st->stems + 7, 8);
                    break;
                case 21:
                    $takeWidth(true);
                    $st->moveto($stack[0] ?? 0, $stack[1] ?? 0);
                    $stack = [];
                    break;
                case 22:
                    $takeWidth(false);
                    $st->moveto($stack[0] ?? 0, 0);
                    $stack = [];
                    break;
                case 4:
                    $takeWidth(false);
                    $st->moveto(0, $stack[0] ?? 0);
                    $stack = [];
                    break;
                case 5:
                    for ($k = 0; ($k + 1) < count($stack); $k += 2) {
                        $st->line($stack[$k] ?? 0, $stack[$k + 1] ?? 0);
                    }
                    $stack = [];
                    break;
                case 6:
                case 7:
                    $h = $b === 6;
                    foreach ($stack as $v) {
                        if ($h) {
                            $st->line($v, 0);
                        } else {
                            $st->line(0, $v);
                        }
                        $h = !$h;
                    }
                    $stack = [];
                    break;
                case 8:
                    for ($k = 0; ($k + 5) < count($stack); $k += 6) {
                        $st->curve(...self::six($stack, $k));
                    }
                    $stack = [];
                    break;
                case 24:
                    $m = count($stack);
                    for ($k = 0; ($k + 5) < ($m - 2); $k += 6) {
                        $st->curve(...self::six($stack, $k));
                    }
                    if ($m >= 2) {
                        $st->line($stack[$m - 2] ?? 0, $stack[$m - 1] ?? 0);
                    }
                    $stack = [];
                    break;
                case 25:
                    $m = count($stack);
                    for ($k = 0; ($k + 1) < ($m - 6); $k += 2) {
                        $st->line($stack[$k] ?? 0, $stack[$k + 1] ?? 0);
                    }
                    if ($m >= 6) {
                        $st->curve(...self::six($stack, $m - 6));
                    }
                    $stack = [];
                    break;
                case 26:
                    $k = 0;
                    $dx1 = 0;
                    if ((count($stack) % 2) === 1) {
                        $dx1 = $stack[$k++] ?? 0;
                    }
                    for (; ($k + 3) < count($stack); $k += 4) {
                        [$a, $c, $d, $f] = [
                            $stack[$k] ?? 0,
                            $stack[$k + 1] ?? 0,
                            $stack[$k + 2] ?? 0,
                            $stack[$k + 3] ?? 0,
                        ];
                        $st->curve($dx1, $a, $c, $d, 0, $f);
                        $dx1 = 0;
                    }
                    $stack = [];
                    break;
                case 27:
                    $k = 0;
                    $dy1 = 0;
                    if ((count($stack) % 2) === 1) {
                        $dy1 = $stack[$k++] ?? 0;
                    }
                    for (; ($k + 3) < count($stack); $k += 4) {
                        [$a, $c, $d, $e] = [
                            $stack[$k] ?? 0,
                            $stack[$k + 1] ?? 0,
                            $stack[$k + 2] ?? 0,
                            $stack[$k + 3] ?? 0,
                        ];
                        $st->curve($a, $dy1, $c, $d, $e, 0);
                        $dy1 = 0;
                    }
                    $stack = [];
                    break;
                case 30:
                case 31:
                    $h = $b === 31;
                    $m = count($stack);
                    for ($k = 0; ($k + 3) < $m; $k += 4) {
                        $last = ($m - $k) === 5 ? $stack[$k + 4] ?? 0 : 0;
                        [$a, $c, $d, $e] = [
                            $stack[$k] ?? 0,
                            $stack[$k + 1] ?? 0,
                            $stack[$k + 2] ?? 0,
                            $stack[$k + 3] ?? 0,
                        ];
                        if ($h) {
                            $st->curve($a, 0, $c, $d, $last, $e);
                        } else {
                            $st->curve(0, $a, $c, $d, $e, $last);
                        }
                        $h = !$h;
                    }
                    $stack = [];
                    break;
                case 10:
                case 29:
                    $list = $b === 10 ? $subrs : $this->gsubrs;
                    $sub = $this->item($list, (int) array_pop($stack) + self::bias($list[0]));
                    if ($sub === null) {
                        $st->err = true;
                        break;
                    }
                    $this->run($sub, $stack, $st, $subrs);
                    break;
                case 11:
                    $st->depth--;
                    return;
                case 14:
                    $takeWidth(false);
                    if (count($stack) >= 4) {
                        $st->err = true;
                        break;
                    }
                    $st->done = true;
                    $stack = [];
                    break; // seac: not supported
                case 12:
                    $e = self::byte($s, $i++);
                    $a = array_pad($stack, 11, 0);
                    if ($e === 35) {
                        $st->curve(...self::six($a, 0));
                        $st->curve(...self::six($a, 6));
                    } elseif ($e === 34) {
                        [$dx1, $dx2, $dy2, $dx3, $dx4, $dx5, $dx6] = $a;
                        $st->curve($dx1, 0, $dx2, $dy2, $dx3, 0);
                        $st->curve($dx4, 0, $dx5, -$dy2, $dx6, 0);
                    } elseif ($e === 36) {
                        [$dx1, $dy1, $dx2, $dy2, $dx3, $dx4, $dx5, $dy5, $dx6] = $a;
                        $st->curve($dx1, $dy1, $dx2, $dy2, $dx3, 0);
                        $st->curve($dx4, 0, $dx5, $dy5, $dx6, -($dy1 + $dy2 + $dy5));
                    } elseif ($e === 37) {
                        $dx = $a[0] + $a[2] + $a[4] + $a[6] + $a[8];
                        $dy = $a[1] + $a[3] + $a[5] + $a[7] + $a[9];
                        $st->curve($a[0], $a[1], $a[2], $a[3], $a[4], $a[5]);
                        if (abs($dx) > abs($dy)) {
                            $st->curve($a[6], $a[7], $a[8], $a[9], $a[10], -$dy);
                        } else {
                            $st->curve($a[6], $a[7], $a[8], $a[9], -$dx, $a[10]);
                        }
                    } else {
                        // arithmetic and storage operators: not supported
                        $st->err = true;
                        break;
                    }
                    $stack = [];
                    break;
                default:
                    $st->err = true;
            }
        }
        $st->depth--;
    }
}
