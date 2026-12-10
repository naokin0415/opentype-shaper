<?php

declare(strict_types=1);

use OpenTypeShaper\Unicode;
use PHPUnit\Framework\TestCase;

/** Bundled Unicode 17.0 data (the version of HarfBuzz 12.3.2): the same results whatever PCRE PHP was built with */
final class UnicodeTest extends TestCase
{
    public function testScriptsAndCategories(): void
    {
        foreach ([
            0x0915 => 'Devanagari',
            0x0964 => 'Common',
            0x0951 => 'Inherited',
            0x1_1F00 => 'Kawi',
            0x0C5D => 'Telugu',
            0x10_FFFF => 'Unknown',
        ] as $u => $s) {
            $this->assertSame($s, Unicode::script($u), sprintf('U+%04X', $u));
        }
        foreach ([0x0915 => 'Lo', 0x094D => 'Mn', 0x093F => 'Mc', 0x200D => 'Cf', 0x0378 => 'Cn'] as $u => $g) {
            $this->assertSame($g, Unicode::gc($u), sprintf('U+%04X', $u));
        }
    }
}
