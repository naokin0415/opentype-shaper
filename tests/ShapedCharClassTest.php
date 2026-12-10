<?php

declare(strict_types=1);

use OpenTypeShaper\Shaper;
use PHPUnit\Framework\TestCase;

/** The generated sets of characters that need shaping */
final class ShapedCharClassTest extends TestCase
{
    private static function in(string $set, string $ch): bool
    {
        return preg_match('/[' . Shaper::shapedCharClass($set) . ']/u', $ch) === 1;
    }

    public function testScriptsOfThisLibrary(): void
    {
        // the library shapes every script HarfBuzz has a shaper for
        foreach ([
            'क',
            'ক',
            'ก',
            'ກ',
            'ខ',
            'မ',
            'ස',
            'ཀ',
            "\u{1CD0}",
            "\u{A8E0}",
            "\u{AA60}",
            "\u{A9E0}",
            'ا',
            'א',
            'ꦲ',
            'ᠮ',
            'ߒ',
            'ދ',
            "\u{1100}",
        ] as $c) {
            $this->assertTrue(self::in('port', $c), $c);
        }
        foreach (['a', 'é', "\u{0303}", '日', '가', 'ᚠ'] as $c) {
            $this->assertFalse(self::in('port', $c), $c);
        }
    }

    public function testShapedAndRightToLeft(): void
    {
        foreach (['क', 'ꦲ', 'ᠮ', "\u{11103}", "\u{1100}", 'ا', 'א', 'ߒ', "\u{1E900}"] as $c) {
            $this->assertTrue(self::in('port', $c), $c);
        }
        foreach (['a', '日', '가', "\u{3131}", 'ᚠ', "\u{0303}"] as $c) {
            $this->assertFalse(self::in('port', $c), $c);
        }
        foreach (['ا', 'א', 'ܐ', 'ߒ', 'ދ', "\u{1E900}"] as $c) {
            $this->assertTrue(self::in('rtl', $c), $c);
        }
        foreach (['a', 'क', 'ꦲ', 'ᚠ'] as $c) {
            $this->assertFalse(self::in('rtl', $c), $c);
        }
    }

    public function testUnknownSet(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Shaper::shapedCharClass('harfbuzz'); // one set since the library shapes every script HarfBuzz shapes
    }
}
