<?php
/**
 * wasm2php: compiles a WebAssembly module (MVP, plus bulk memory and sign extension) into PHP source code.
 *   php tools/wasm2php.php input.wasm output.php Namespace
 * The compiler runs on PHP 8.3 or later (it uses the decoder of the bundled php-waddiwasi); the generated code runs on
 * PHP 8.2+.
 *
 * Generated code: one PHP function per WebAssembly function (f<index>), locals as $l<n>, the operand stack resolved at
 * compile time into variables $s<depth>. block, loop and if become one PHP loop each (do { } while (false), while
 * (true), do { if } while (false)), so a branch to label k is "break k+1" or "continue k+1". Values: i32 as integers in
 * [0, 2^32), i64 as PHP integers (wrapping helpers for + - *), f32 rounded to single precision after each operation,
 * f64 as floats.
 * Linear memory is a PHP string in a global variable; globals are global variables; the table is a global array.
 * Within straight-line code values stay PHP expressions (comparisons as booleans) and are stored in variables only at
 * control flow, before writes they depend on, and before calls. Every memory access is bounds-checked (a trap) unless
 * --unchecked. Inlining small functions (W2P_INLINE=1, W2P_INLINE_MAX, W2P_INLINE_CALLS, W2P_INLINE_DEPTH) is available
 * but gave no speed-up on HarfBuzz, so it is off.
 * --words keeps linear memory as an array of 64-bit integers instead (tools/wasm2php-runtime-words.php.inc): aligned
 * 32- and 64-bit accesses are one array access. On HarfBuzz the same results, shaping 1.5 to 1.9 times faster alone but
 * only some 10 ms less per PDF under opcache, and 15 MB more memory, so the bundled build does not use it.
 * Host code reads and writes memory with __mem_read() and __mem_write(), which both runtimes define.
 */
declare(strict_types=1);
spl_autoload_register(function ($c) { if (str_starts_with($c, 'Nsfisis\\Waddiwasi\\')) { $f = dirname(__DIR__) . '/wasm/waddiwasi/src/' . str_replace('\\', '/', substr($c, 18)) . '.php'; if (is_file($f)) require $f; } });
use Nsfisis\Waddiwasi\WebAssembly\Structure\Instructions\Instrs as I;
use Nsfisis\Waddiwasi\WebAssembly\Structure\Types\ValType;

$args = array_values(array_filter(array_slice($argv, 1), fn($a) => !in_array($a, ['--checked', '--unchecked', '--words'], true)));
Gen::$checked = !in_array('--unchecked', $argv, true);   // bounds checks unless --unchecked
Gen::$words = in_array('--words', $argv, true);   // linear memory as 64-bit words (tools/wasm2php-runtime-words.php.inc)
[$in, $out, $ns] = $args + [null, null, 'Generated'];
$mod = (new Nsfisis\Waddiwasi\WebAssembly\BinaryFormat\Decoder(new Nsfisis\Waddiwasi\Stream\FileStream($in)))->decode();

final class Gen
{
	public static bool $checked = false;
	public static bool $words = false;   // bounds checks on every memory access (traps instead of reading past memory)
	public array $code = [];
	public array $stack = [];        // compile-time operand stack: ['e' => expr, 'loc' => [n => 1], 'mem' => bool, 'glob' => [n => 1]]
	public array $labels = [];       // [kind: block|loop|func, height, arity]
	public bool $dead = false;       // after br/return/unreachable until the end of the construct
	public array $usesGlobals = [];
	public bool $usesMem = false;
	public int $temps = 0;
	public string $lp = '$l';          // prefix of the current function's locals ($i<k>_ inside an inlined body)
	public int $inlines = 0;
	public int $inlineDepth = 0;
	public int $retIdx = 0;            // label that 'return' leaves: the function, or the wrapper of an inlined body
	public static array $leaf = [];     // function index => Func: small straight-line functions inlined at their calls

	public function __construct(public $mod, public array $funcTypes, public int $nImports, public array $importNames) {}

	public function e(string $s): void { if (!$this->dead) $this->code[] = $s; }
	private function depth(): int { return count($this->stack); }
	private function pushE(string $e, array $loc = [], bool $mem = false, array $glob = [], bool $b = false): void { $this->stack[] = ['e' => $e, 'loc' => $loc, 'mem' => $mem, 'glob' => $glob, 'b' => $b]; }
	/** the entry as an integer expression (booleans from comparisons are converted only where a value is needed) */
	private static function val(array $x): string { return empty($x['b']) ? $x['e'] : '(int)(' . $x['e'] . ')'; }
	/** the entry as a condition */
	private static function cond(array $x): string { return empty($x['b']) ? $x['e'] : $x['e']; }
	private function pop(): array { return array_pop($this->stack); }
	private static function isVar(string $e): bool { return (bool)preg_match('/^\$\w+$/', $e); }
	private static function p(array $x): string { $e = self::val($x); return self::isVar($e) || preg_match('/^-?\d+$/', $e) ? $e : '(' . $e . ')'; }

	/** evaluate stack entry $i into a fresh temporary (it must not wait past a write it depends on) */
	private function materialize(int $i): void
	{
		$x = $this->stack[$i];
		if (self::isVar($x['e']) && !$x['loc'] && !$x['glob'] && empty($x['b'])) return;
		$t = '$t' . $this->temps++;
		$this->e("$t = " . self::val($x) . ";");
		$this->stack[$i] = ['e' => $t, 'loc' => [], 'mem' => false, 'glob' => []];
	}
	private function spill(callable $needs): void { foreach ($this->stack as $i => $x) if ($needs($x)) $this->materialize($i); }
	private function spillLocal(string $n): void { $this->spill(fn($x) => isset($x['loc'][$n])); }
	private function spillMem(): void { $this->spill(fn($x) => $x['mem']); }
	private function spillCall(): void { $this->spill(fn($x) => $x['mem'] || $x['glob']); }

	/** every stack entry into its canonical slot $s<position> (at control-flow boundaries), lowest first */
	private function flush(): void
	{
		foreach ($this->stack as $p => $x) {
			if ($x['e'] !== '$s' . $p || !empty($x['b'])) $this->e('$s' . $p . ' = ' . self::val($x) . ';');
			$this->stack[$p] = ['e' => '$s' . $p, 'loc' => [], 'mem' => false, 'glob' => []];
		}
	}
	/** after a construct: its results are in the slots */
	private function slots(int $h, int $n): void { $this->stack = array_slice($this->stack, 0, $h); for ($i = 0; $i < $n; $i++) $this->stack[] = ['e' => '$s' . ($h + $i), 'loc' => [], 'mem' => false, 'glob' => []]; }

	private function blockArity($type): array
	{
		if ($type instanceof I\Control\BlockTypes\TypeIdx) { $t = $this->mod->types[$type->inner]; return [count($t->params), count($t->results)]; }
		return [0, $type->inner === null ? 0 : 1];
	}

	/** with the stack flushed: copy the top values to the slots of label k, then jump */
	private function branch(int $k): string
	{
		[$kind, $h, $arity] = $this->labels[count($this->labels) - 1 - $k];
		$d = $this->depth();
		if ($kind === 'func') return $arity ? 'return $s' . ($d - 1) . ';' : 'return;';
		$s = '';
		for ($i = 0; $i < $arity; $i++) { $from = $d - $arity + $i; $to = $h + $i; if ($from !== $to) $s .= '$s' . $to . ' = $s' . $from . '; '; }
		return $s . ($kind === 'loop' ? 'continue ' : 'break ') . ($k + 1) . ';';
	}

	public function body(array $instrs): void { foreach ($instrs as $ins) $this->instr($ins); }

	private function mem(string $addr, int $off, int $size): string
	{
		$this->usesMem = true;
		$a = $off ? "$addr + $off" : $addr;
		return $a;
	}

	public function instr($ins): void
	{
		$c = substr(strrchr(get_class($ins), '\\'), 1);
		if ($c === 'Block' || $c === 'Loop' || $c === 'If_') {
			if ($this->dead) return;
			[$np, $nr] = $this->blockArity($ins->type);
			$cond = $c === 'If_' ? $this->pop() : null;
			if ($cond) { $t = '$t' . $this->temps++; $this->e("$t = " . self::cond($cond) . ";"); $cond = $t; }
			$this->flush();
			$h = $this->depth() - $np;
			$this->labels[] = [$c === 'Loop' ? 'loop' : 'block', $h, $c === 'Loop' ? $np : $nr];
			$entry = $this->stack;
			if ($c === 'Block') { $this->e('do {'); $this->body($ins->body); }
			elseif ($c === 'Loop') { $this->e('while (true) {'); $this->body($ins->body); }
			else {
				$this->e("do { if ($cond) {"); $this->body($ins->thenBody);
				if (!$this->dead) $this->flush();
				$this->dead = false; $this->stack = $entry;
				$this->e('} else {'); $this->body($ins->elseBody);
			}
			if (!$this->dead) { $this->flush(); if ($c === 'Loop') $this->e('break;'); }
			$this->dead = false;
			$this->e($c === 'Block' ? '} while (false);' : ($c === 'Loop' ? '}' : '} } while (false);'));
			array_pop($this->labels);
			$this->slots($h, $nr);
			return;
		}
		if ($this->dead) return;
		switch ($c) {
			case 'Nop': return;
			case 'Unreachable': $this->e("throw new \\RuntimeException('wasm trap: unreachable');"); $this->dead = true; return;
			case 'Br': $this->flush(); $this->e($this->branch($ins->label)); $this->dead = true; return;
			case 'BrIf':
				$cnd = $this->pop(); $t = '$t' . $this->temps++; $this->e("$t = " . self::cond($cnd) . ";");
				$this->flush(); $this->e("if ($t) { " . $this->branch($ins->label) . ' }'); return;
			case 'BrTable':
				$x = $this->pop(); $i = '$t' . $this->temps++; $this->e("$i = " . self::val($x) . ";"); $this->flush(); $s = '';
				foreach ($ins->labelTable as $n => $l) $s .= ($n ? ' elseif' : 'if') . " ($i === $n) { " . $this->branch($l) . ' }';
				$s .= ($s ? ' else { ' : '{ ') . $this->branch($ins->defaultLabel) . ' }';
				$this->e($s); $this->dead = true; return;
			case 'Return_': $this->flush(); $this->e($this->branch(count($this->labels) - 1 - $this->retIdx)); $this->dead = true; return;
			case 'Call': case 'CallIndirect':
				if ($c === 'Call') { $ft = $this->funcTypes[$ins->func]; $fn = $ins->func < $this->nImports ? $this->importNames[$ins->func] : 'f' . $ins->func; }
				else { $ft = $this->mod->types[$ins->type]; $idx = $this->pop(); $fn = '($__hbT[' . self::val($idx) . '])'; $this->e('global $__hbT;'); }
				$args = []; for ($k = count($ft->params) - 1; $k >= 0; $k--) $args[$k] = self::val($this->pop()); ksort($args);
				if ($c === 'Call' && isset(self::$leaf[$ins->func]) && $this->inlineDepth < (int)(getenv('W2P_INLINE_DEPTH') ?: 2) && getenv('W2P_INLINE')) { $this->inline(self::$leaf[$ins->func], $ft, $args); return; }
				$this->spillCall();
				$call = $fn . '(' . implode(', ', $args) . ')';
				if (count($ft->results) > 1) throw new RuntimeException('multi-value results not supported');
				if (count($ft->results)) { $t = '$t' . $this->temps++; $this->e("$t = $call;"); $this->pushE($t); } else $this->e("$call;");
				return;
			case 'Drop': $this->pop(); return;
			case 'Select':
				$cnd = $this->pop(); $b = $this->pop(); $a = $this->pop();
				$this->pushE('(' . self::cond($cnd) . ') ? ' . self::p($a) . ' : ' . self::p($b), $a['loc'] + $b['loc'] + $cnd['loc'], $a['mem'] || $b['mem'] || $cnd['mem'], $a['glob'] + $b['glob'] + $cnd['glob']); return;
			case 'LocalGet': $n = $this->lp . $ins->var; $this->pushE($n, [$n => 1]); return;
			case 'LocalSet': case 'LocalTee':
				$n = $this->lp . $ins->var; $v = $this->pop(); $this->spillLocal($n); $this->e($n . ' = ' . self::val($v) . ';');
				if ($c === 'LocalTee') $this->pushE($n, [$n => 1]);
				return;
			case 'GlobalGet': $this->usesGlobals[$ins->var] = true; $this->pushE('$__hbG' . $ins->var, [], false, [$ins->var => 1]); return;
			case 'GlobalSet': $this->usesGlobals[$ins->var] = true; $v = $this->pop(); $this->spill(fn($x) => isset($x['glob'][$ins->var])); $this->e('$__hbG' . $ins->var . ' = ' . self::val($v) . ';'); return;
			case 'I32Const': $this->pushE((string)($ins->value & 0xFFFFFFFF)); return;
			case 'I64Const': $this->pushE($ins->value === PHP_INT_MIN ? 'PHP_INT_MIN' : (string)$ins->value); return;
			case 'F32Const': case 'F64Const': $this->pushE(self::fl($ins->value)); return;
			case 'MemorySize': $this->usesMem = true; $this->pushE(self::$words ? 'intdiv($__hbN, 65536)' : 'intdiv(strlen($__hbM) - 8, 65536)', [], true); return;
			case 'MemoryGrow': $this->usesMem = true; $n = $this->pop(); $this->spillMem(); $t = '$t' . $this->temps++; $this->e("$t = __grow(" . (self::$words ? '' : '$__hbM, ') . self::val($n) . ");"); $this->pushE($t); return;
			case 'MemoryCopy': case 'MemoryFill':
				$this->usesMem = true; $n = $this->pop(); $b = $this->pop(); $a = $this->pop(); $this->spillMem();
				$this->e(($c === 'MemoryCopy' ? '__copy' : '__fill') . (self::$words ? '(' : "(\$__hbM, ") . self::val($a) . ', ' . self::val($b) . ', ' . self::val($n) . ");"); return;
		}
		if (preg_match('/^(I32|I64|F32|F64)(Load|Store)(8|16|32)?([SU])?$/', $c, $m)) {
			$this->usesMem = true;
			[$all, $t, $op, $bits, $sign] = $m + [null, null, null, '', ''];
			$size = $bits ? intdiv((int)$bits, 8) : ($t === 'I32' || $t === 'F32' ? 4 : 8);
			if ($op === 'Load') {
				$a = $this->pop();
				if (self::$checked) { $v = '$t' . $this->temps++; $this->e("$v = " . self::p($a) . ($ins->offset ? " + {$ins->offset}" : '') . "; if ($v + $size > \$__hbN) __oob($v);"); $p = $v; $deps = [[], []]; }
				else { $p = self::p($a) . ($ins->offset ? " + {$ins->offset}" : ''); $deps = [$a['loc'], $a['glob']]; }
				if (self::$words) {
					if (!self::isVar($p)) { $v = '$t' . $this->temps++; $this->e("$v = $p;"); $p = $v; $deps = [[], []]; }
					$w = "\$__hbW[$p >> 3]"; $k = "(($p & 7) << 3)";
					$u8 = "(($w >> $k) & 255)"; $u16 = "(($p & 7) < 7 ? ($w >> $k) & 0xFFFF : __ld16x($p))"; $u32 = "(($p & 7) <= 4 ? ($w >> $k) & 0xFFFFFFFF : __ld32x($p))";
					$u64 = "(($p & 7) === 0 ? $w : __ld64x($p))";
					$x = match ($t . $bits . $sign) {
						'I32', 'I6432U' => $u32, 'I64' => $u64, 'F32' => "unpack('g', pack('V', $u32))[1]", 'F64' => "unpack('e', pack('q', $u64))[1]",
						'I328U', 'I648U' => $u8, 'I328S' => "__s8_32($u8)", 'I648S' => "__s8($u8)",
						'I3216U', 'I6416U' => $u16, 'I3216S' => "__s16_32($u16)", 'I6416S' => "__s16($u16)", 'I6432S' => "(($u32 ^ 0x80000000) - 0x80000000)",
					};
					$this->pushE($x, $deps[0], true, $deps[1]);
					return;
				}
				$x = match ($t . $bits . $sign) {
					'I32' => "unpack('V', \$__hbM, $p)[1]", 'I64' => "unpack('P', \$__hbM, $p)[1]", 'F32' => "unpack('g', \$__hbM, $p)[1]", 'F64' => "unpack('e', \$__hbM, $p)[1]",
					'I328U', 'I648U' => "ord(\$__hbM[$p])", 'I328S' => "__s8_32(ord(\$__hbM[$p]))", 'I648S' => "__s8(ord(\$__hbM[$p]))",
					'I3216U', 'I6416U' => self::$checked ? "(ord(\$__hbM[$p]) | (ord(\$__hbM[$p + 1]) << 8))" : "unpack('v', \$__hbM, $p)[1]",
					'I3216S' => self::$checked ? "__s16_32(ord(\$__hbM[$p]) | (ord(\$__hbM[$p + 1]) << 8))" : "__s16_32(unpack('v', \$__hbM, $p)[1])",
					'I6416S' => self::$checked ? "__s16(ord(\$__hbM[$p]) | (ord(\$__hbM[$p + 1]) << 8))" : "__s16(unpack('v', \$__hbM, $p)[1])",
					'I6432U' => "unpack('V', \$__hbM, $p)[1]", 'I6432S' => "__s32(unpack('V', \$__hbM, $p)[1])",
				};
				$this->pushE($x, $deps[0], true, $deps[1]);
			} else {
				$v = $this->pop(); $a = $this->pop();
				$this->spillMem();
				$pa = '$t' . $this->temps++; $pv = '$t' . $this->temps++;
				$this->e("$pa = " . self::p($a) . ($ins->offset ? " + {$ins->offset}" : '') . "; $pv = " . self::val($v) . ";" . (self::$checked ? " if ($pa + $size > \$__hbN) __oob($pa);" : ''));
				if (self::$words) {
					$i = '$t' . $this->temps++; $k = '$t' . $this->temps++; $w = "\$__hbW[$i]";
					$pre = "$i = $pa >> 3; $k = ($pa & 7) << 3;";
					$this->e(match ($t . $bits) {
						'I328', 'I648' => "$pre $w = ($w & ~(255 << $k)) | (($pv & 255) << $k);",
						'I3216', 'I6416' => "$pre if ($k <= 48) $w = ($w & ~(0xFFFF << $k)) | (($pv & 0xFFFF) << $k); else __stx($pa, $pv, 2);",
						'I32', 'I6432' => "$pre if ($k <= 32) $w = ($w & ~(0xFFFFFFFF << $k)) | (($pv & 0xFFFFFFFF) << $k); else __stx($pa, $pv, 4);",
						'I64' => "$pre if ($k === 0) $w = $pv; else __stx($pa, $pv, 8);",
						'F32' => "__stx($pa, unpack('V', pack('g', $pv))[1], 4);", 'F64' => "__stx($pa, unpack('q', pack('e', $pv))[1], 8);",
					});
					return;
				}
				$this->e(match ($t . $bits) {
					'I32', 'I6432' => "\$__hbM[$pa] = chr($pv & 255); \$__hbM[$pa + 1] = chr(($pv >> 8) & 255); \$__hbM[$pa + 2] = chr(($pv >> 16) & 255); \$__hbM[$pa + 3] = chr(($pv >> 24) & 255);",
					'I328', 'I648' => "\$__hbM[$pa] = chr($pv & 255);",
					'I3216', 'I6416' => "\$__hbM[$pa] = chr($pv & 255); \$__hbM[$pa + 1] = chr(($pv >> 8) & 255);",
					'I64' => "__st64(\$__hbM, $pa, $pv);", 'F32' => "__stb(\$__hbM, $pa, pack('g', $pv));", 'F64' => "__stb(\$__hbM, $pa, pack('e', $pv));",
				});
			}
			return;
		}
		if (isset(self::UN[$c])) { $a = $this->pop(); [$e, $bool] = self::boolify(str_replace('%a', self::p($a), self::UN[$c])); $this->pushE($e, $a['loc'], $a['mem'], $a['glob'], $bool); return; }
		if (isset(self::BIN[$c])) { $b = $this->pop(); $a = $this->pop(); [$e, $bool] = self::boolify(str_replace(['%a', '%b'], [self::p($a), self::p($b)], self::BIN[$c])); $this->pushE($e, $a['loc'] + $b['loc'], $a['mem'] || $b['mem'], $a['glob'] + $b['glob'], $bool); return; }
		throw new RuntimeException("instruction not supported: $c");
	}

	const UN = [
			'I32Eqz' => '(int)(%a === 0)', 'I64Eqz' => '(int)(%a === 0)', 'I32Clz' => '__clz32(%a)', 'I32Ctz' => '__ctz32(%a)', 'I32Popcnt' => '__popcnt(%a)',
			'I32Extend8S' => '__s8_32(%a & 255)', 'I32Extend16S' => '__s16_32(%a & 65535)', 'I64Extend16S' => '__s16(%a & 65535)',
			'I32WrapI64' => '(%a & 0xFFFFFFFF)', 'I64ExtendI32U' => '%a', 'I64ExtendI32S' => '__s32(%a)',
			'F32Abs' => 'abs(%a)', 'F64Abs' => 'abs(%a)', 'F32Neg' => '-%a', 'F64Neg' => '-%a', 'F32Floor' => 'floor(%a)', 'F64Floor' => 'floor(%a)', 'F32Ceil' => 'ceil(%a)',
			'F32Sqrt' => '__f32(sqrt(%a))', 'F32ConvertI32S' => '__f32((float)__s32(%a))', 'F32ConvertI32U' => '__f32((float)%a)', 'F32ConvertI64S' => '__f32((float)%a)',
			'F64ConvertI32S' => '(float)__s32(%a)', 'F64ConvertI32U' => '(float)%a', 'F32DemoteF64' => '__f32(%a)', 'F64PromoteF32' => '%a',
			'I32TruncF32S' => '__trunc_s32(%a)', 'I32TruncF64S' => '__trunc_s32(%a)', 'I32TruncF32U' => '__trunc_u32(%a)', 'I32TruncF64U' => '__trunc_u32(%a)', 'I64TruncF32S' => '__trunc_s64(%a)',
			'I64Clz' => '__clz64(%a)', 'I64Ctz' => '__ctz64(%a)', 'I64Popcnt' => '__popcnt64(%a)', 'I64Extend8S' => '__s8(%a & 255)', 'I64Extend32S' => '__s32(%a & 0xFFFFFFFF)',
			'F32Trunc' => '__ftrunc(%a)', 'F64Trunc' => '__ftrunc(%a)', 'F32Nearest' => '__nearest(%a)', 'F64Nearest' => '__nearest(%a)', 'F64Ceil' => 'ceil(%a)', 'F64Sqrt' => 'sqrt(%a)',
			'F32ConvertI64U' => '__f32(__u64tof(%a))', 'F64ConvertI64S' => '(float)%a', 'F64ConvertI64U' => '__u64tof(%a)',
			'I64TruncF32U' => '__trunc_u64(%a)', 'I64TruncF64S' => '__trunc_s64(%a)', 'I64TruncF64U' => '__trunc_u64(%a)',
			'I32TruncSatF32S' => '__sat_s32(%a)', 'I32TruncSatF64S' => '__sat_s32(%a)', 'I32TruncSatF32U' => '__sat_u32(%a)', 'I32TruncSatF64U' => '__sat_u32(%a)',
			'I64TruncSatF32S' => '__sat_s64(%a)', 'I64TruncSatF64S' => '__sat_s64(%a)', 'I64TruncSatF32U' => '__sat_u64(%a)', 'I64TruncSatF64U' => '__sat_u64(%a)',
			'I32ReinterpretF32' => "unpack('V', pack('g', %a))[1]", 'F32ReinterpretI32' => "unpack('g', pack('V', %a))[1]",
			'I64ReinterpretF64' => "unpack('q', pack('e', %a))[1]", 'F64ReinterpretI64' => "unpack('e', pack('q', %a))[1]",
		];

	const BIN = [
			'I32Add' => '(%a + %b) & 0xFFFFFFFF', 'I32Sub' => '(%a - %b) & 0xFFFFFFFF', 'I32Mul' => '__mul32(%a, %b)', 'I32And' => '%a & %b', 'I32Or' => '%a | %b', 'I32Xor' => '%a ^ %b',
			'I32Shl' => '(%a << (%b & 31)) & 0xFFFFFFFF', 'I32ShrU' => '%a >> (%b & 31)', 'I32ShrS' => '(__s32(%a) >> (%b & 31)) & 0xFFFFFFFF', 'I32RotL' => '__rotl32(%a, %b)',
			'I32DivS' => '__divs32(%a, %b)', 'I32DivU' => '__divu(%a, %b)', 'I32RemU' => '__remu(%a, %b)',
			'I32Eq' => '(int)(%a === %b)', 'I32Ne' => '(int)(%a !== %b)', 'I32LtU' => '(int)(%a < %b)', 'I32GtU' => '(int)(%a > %b)', 'I32LeU' => '(int)(%a <= %b)', 'I32GeU' => '(int)(%a >= %b)',
			'I32LtS' => '(int)(__s32(%a) < __s32(%b))', 'I32GtS' => '(int)(__s32(%a) > __s32(%b))', 'I32LeS' => '(int)(__s32(%a) <= __s32(%b))', 'I32GeS' => '(int)(__s32(%a) >= __s32(%b))',
			'I64Add' => '__add64(%a, %b)', 'I64Sub' => '__sub64(%a, %b)', 'I64Mul' => '__mul64(%a, %b)', 'I64And' => '%a & %b', 'I64Or' => '%a | %b',
			'I64Shl' => '%a << (%b & 63)', 'I64ShrU' => '__shru64(%a, %b)', 'I64RotL' => '__rotl64(%a, %b)', 'I64DivS' => '__divs64(%a, %b)', 'I64DivU' => '__divu64(%a, %b)',
			'I64Eq' => '(int)(%a === %b)', 'I64Ne' => '(int)(%a !== %b)', 'I64GtS' => '(int)(%a > %b)', 'I64LtU' => '(int)__ltu64(%a, %b)', 'I64GtU' => '(int)__ltu64(%b, %a)',
			'I64LeU' => '(int)!__ltu64(%b, %a)', 'I64GeU' => '(int)!__ltu64(%a, %b)',
			'I32RotR' => '__rotl32(%a, 32 - (%b & 31))', 'I32RemS' => '__rems32(%a, %b)', 'I64Xor' => '%a ^ %b', 'I64ShrS' => '%a >> (%b & 63)',
			'I64RotR' => '__rotl64(%a, 64 - (%b & 63))', 'I64RemS' => '__rems64(%a, %b)', 'I64RemU' => '__remu64(%a, %b)',
			'I64LtS' => '(int)(%a < %b)', 'I64LeS' => '(int)(%a <= %b)', 'I64GeS' => '(int)(%a >= %b)',
			'F32Min' => '__fmin(%a, %b)', 'F64Min' => '__fmin(%a, %b)', 'F32Max' => '__fmax(%a, %b)', 'F64Max' => '__fmax(%a, %b)',
			'F32Copysign' => '__copysign(%a, %b)', 'F64Copysign' => '__copysign(%a, %b)',
			'F32Add' => '__f32(%a + %b)', 'F32Sub' => '__f32(%a - %b)', 'F32Mul' => '__f32(%a * %b)', 'F32Div' => '__f32(__fdiv(%a, %b))',
			'F64Add' => '%a + %b', 'F64Sub' => '%a - %b', 'F64Mul' => '%a * %b', 'F64Div' => '__fdiv(%a, %b)',
			'F32Eq' => '(int)(%a == %b)', 'F32Ne' => '(int)(%a != %b)', 'F32Lt' => '(int)(%a < %b)', 'F32Gt' => '(int)(%a > %b)', 'F32Le' => '(int)(%a <= %b)', 'F32Ge' => '(int)(%a >= %b)',
			'F64Eq' => '(int)(%a == %b)', 'F64Ne' => '(int)(%a != %b)', 'F64Lt' => '(int)(%a < %b)', 'F64Gt' => '(int)(%a > %b)', 'F64Le' => '(int)(%a <= %b)', 'F64Ge' => '(int)(%a >= %b)',
		];

	/** "(int)X" templates are comparisons: keep X as a PHP bool */
	private static function boolify(string $e): array { return str_starts_with($e, '(int)') ? [substr($e, 5), true] : [$e, false]; }

	/**
	 * A small function without calls, compiled in place as one block: its parameters and locals become $i<k>_<n>, and
	 * its 'return' is a branch to the end of that block, its results then in the slots, as after a block.
	 */
	private function inline($f, $ft, array $args): void
	{
		$k = $this->inlines++; $saved = [$this->lp, $this->retIdx]; $this->lp = '$i' . $k . '_';
		foreach ($args as $n => $a) $this->e($this->lp . $n . " = $a;");
		$li = count($ft->params); foreach ($f->locals as $loc) $this->e($this->lp . ($li++) . ' = ' . (in_array($loc->type, [ValType::I32, ValType::I64], true) ? '0' : '0.0') . ';');
		$this->flush();
		$h = $this->depth(); $nr = count($ft->results);
		$this->labels[] = ['block', $h, $nr]; $this->retIdx = count($this->labels) - 1;
		$this->inlineDepth++;
		$this->e('do {');
		$this->body($f->body);
		if (!$this->dead) $this->flush();
		$this->dead = false;
		$this->e('} while (false);');
		$this->inlineDepth--;
		array_pop($this->labels);
		[$this->lp, $this->retIdx] = $saved;
		$this->slots($h, $nr);
	}

	public static function fl(float $v): string
	{
		if (is_nan($v)) return 'NAN'; if (is_infinite($v)) return $v > 0 ? 'INF' : '-INF';
		if ($v == 0.0) return fdiv(1.0, $v) < 0 ? '-0.0' : '0.0';
		return var_export($v, true);
	}

	/** the function's code: its value at the end, if it falls through */
	public function finish(int $nResults): void
	{
		if (!$this->dead && $nResults) $this->code[] = 'return ' . self::val($this->stack[count($this->stack) - 1]) . ';';
	}
}

// ---- module
$importFuncs = []; $importNames = [];
foreach ($mod->imports as $imp) if ($imp->desc instanceof Nsfisis\Waddiwasi\WebAssembly\Structure\Modules\ImportDescs\Func) {
	$importFuncs[] = $mod->types[$imp->desc->func]; $importNames[] = '__import_' . preg_replace('/\W/', '_', $imp->module . '_' . $imp->name);
}
$nImp = count($importFuncs);
$funcTypes = $importFuncs; foreach ($mod->funcs as $f) $funcTypes[] = $mod->types[$f->type];
const NOTICE = "// HarfBuzz (Old MIT, see LICENSE-HARFBUZZ) compiled with wasi-sdk 25.0 to WebAssembly and translated to PHP. It embeds\n// parts of wasi-libc and musl (MIT) and of libc++ (Apache-2.0 WITH LLVM-exception): see LICENSE-WASI-LIBC.\n";   // licenses of what the generated file contains
$src = ["<?php\n// Generated by tools/wasm2php.php from " . basename($in) . ". Do not edit.\n" . NOTICE . "namespace $ns;\n"];
$rt = file_get_contents(__DIR__ . '/wasm2php-runtime.php.inc');
if (Gen::$words) $rt = substr($rt, 0, strpos($rt, 'function __st16(')) . file_get_contents(__DIR__ . '/wasm2php-runtime-words.php.inc');
else $rt .= "function __mem_read(int \$p, int \$n): string { global \$__hbM; return substr(\$__hbM, \$p, \$n); }\nfunction __mem_write(int \$p, string \$s): void { global \$__hbM; \$__hbM = substr_replace(\$__hbM, \$s, \$p, strlen(\$s)); }\n";
$src[] = $rt;
// functions inlined at their calls: no calls (so no recursion), no memory growth, at most W2P_INLINE_MAX instructions
// in all
$countIns = function (array $b) use (&$countIns): ?int {
	$n = 0;
	foreach ($b as $ins) {
		$c = substr(strrchr(get_class($ins), '\\'), 1);
		if ($c === 'MemoryGrow' || (!getenv('W2P_INLINE_CALLS') && ($c === 'Call' || $c === 'CallIndirect'))) return null;
		$n++;
		foreach (['body', 'thenBody', 'elseBody'] as $p) if (property_exists($ins, $p)) { $m = $countIns($ins->$p); if ($m === null) return null; $n += $m; }
	}
	return $n;
};
foreach ($mod->funcs as $k => $f) {
	$n = $countIns($f->body);
	if ($n !== null && $n <= (int)(getenv('W2P_INLINE_MAX') ?: 40) && count($mod->types[$f->type]->results) <= 1) Gen::$leaf[$nImp + $k] = $f;
}
$zeroOf = fn($t) => match ($t) { ValType::I32, ValType::I64 => '0', default => '0.0' };
foreach ($mod->funcs as $k => $f) {
	$idx = $nImp + $k; $ft = $funcTypes[$idx];
	$g = new Gen($mod, $funcTypes, $nImp, $importNames);
	$g->labels[] = ['func', 0, count($ft->results)];
	$g->body($f->body);
	$g->finish(count($ft->results));
	$params = []; for ($i = 0; $i < count($ft->params); $i++) $params[] = '$l' . $i;
	$head = 'function f' . $idx . '(' . implode(', ', $params) . ') {';
	$decl = [];
	if ($g->usesMem) $decl[] = Gen::$words ? 'global $__hbW, $__hbN;' : 'global $__hbM, $__hbN;';
	foreach (array_keys($g->usesGlobals) as $gi) $decl[] = 'global $__hbG' . $gi . ';';
	$li = count($ft->params); foreach ($f->locals as $loc) $decl[] = '$l' . ($li++) . ' = ' . $zeroOf($loc->type) . ';';
	$src[] = $head . "\n" . implode("\n", array_merge($decl, $g->code)) . "\n}\n";
}
// globals, table, data, exports
$init = ['function __init(): void {', Gen::$words ? 'global $__hbW, $__hbT;' : 'global $__hbM, $__hbT;'];
$constOf = function (array $expr) {
	$i = $expr[0]; $c = substr(strrchr(get_class($i), '\\'), 1);
	return match ($c) { 'I32Const' => (string)($i->value & 0xFFFFFFFF), 'I64Const' => (string)$i->value, 'F32Const', 'F64Const' => Gen::fl($i->value), 'RefFunc' => "__NAMESPACE__ . '\\\\f{$i->func}'", default => throw new RuntimeException("const expr $c") };
};
foreach ($mod->globals as $gi => $gl) { $init[] = "global \$__hbG$gi; \$__hbG$gi = " . $constOf($gl->init) . ';'; }
$pages = $mod->mems[0]->type->limits->min ?? 0;
if (Gen::$words) $init[] = "\$__hbW = array_fill(0, $pages * 8192 + 1, 0); global \$__hbN; \$__hbN = $pages * 65536;";
else $init[] = "\$__hbM = str_repeat(\"\\0\", $pages * 65536 + 8); global \$__hbN; \$__hbN = $pages * 65536;";
foreach ($mod->datas as $d) if ($d->mode instanceof Nsfisis\Waddiwasi\WebAssembly\Structure\Modules\DataModes\Active) {
	$bytes = implode('', array_map('chr', $d->init));
	$init[] = Gen::$words ? '__mem_write(' . $constOf($d->mode->offset) . ', base64_decode(\'' . base64_encode($bytes) . '\'));'
		: '$__hbM = substr_replace($__hbM, base64_decode(\'' . base64_encode($bytes) . '\'), ' . $constOf($d->mode->offset) . ', ' . strlen($bytes) . ');';
}
$init[] = '$__hbT = [];';
foreach ($mod->elems as $e) if ($e->mode instanceof Nsfisis\Waddiwasi\WebAssembly\Structure\Modules\ElemModes\Active) {
	$off = (int)$constOf($e->mode->offset);
	foreach ($e->init as $n => $expr) $init[] = '$__hbT[' . ($off + $n) . '] = ' . $constOf($expr) . ';';
}
$init[] = '}';
$src[] = implode("\n", $init) . "\n";
$exp = [];
foreach ($mod->exports as $ex) if ($ex->desc instanceof Nsfisis\Waddiwasi\WebAssembly\Structure\Modules\ExportDescs\Func) $exp[$ex->name] = $ex->desc->func;
$src[] = 'const EXPORTS = ' . var_export($exp, true) . ";\n";
file_put_contents($out, implode("\n", $src));
printf("%d functions (%d imports), %d bytes of PHP\n", count($mod->funcs), $nImp, filesize($out));
