<?php

declare(strict_types=1);

use OpenTypeShaper\Shaper;
use PHPUnit\Framework\TestCase;

/**
 * BCP 47 language tags to OpenType language system tags as HarfBuzz hb_ot_tags_from_language, with the tags matched on
 * several subtags (data/LanguageTagsComplex.php), and the language forms they select. The glyphs are HarfBuzz 12's for
 * the test font (tests/fixtures/locl: Noto Sans CJK, subset to 直骨角次、。).
 */
final class LanguageTagsTest extends TestCase
{
    private const FONT = __DIR__ . '/fixtures/locl/hani-locl.ttf';

    public function testTagsOfOneSubtagSeveralSubtagsAndExtendedLanguages(): void
    {
        $this->assertSame(['JAN '], Shaper::languageTags('ja'));
        $this->assertSame(['MAR '], Shaper::languageTags('mr'));
        $this->assertSame(['ZHS '], Shaper::languageTags('zh'));
        $this->assertSame(['ZHS '], Shaper::languageTags('zh-Hans-HK')); // the script first: Simplified
        $this->assertSame(['ZHT '], Shaper::languageTags('zh-Hant'));
        $this->assertSame(['ZHT '], Shaper::languageTags('zh-TW'));
        $this->assertSame(['ZHH '], Shaper::languageTags('zh-HK'));
        $this->assertSame(['ZHH '], Shaper::languageTags('zh-Hant-HK'));
        $this->assertSame(['ZHTM', 'ZHH '], Shaper::languageTags('zh-MO'));
        $this->assertSame(['ZHH '], Shaper::languageTags('yue'));
        $this->assertSame(['ZHS '], Shaper::languageTags('yue-Hans'));
        $this->assertSame(['ZHH '], Shaper::languageTags('zh-yue')); // the extended language subtag
        $this->assertSame(['ZHT '], Shaper::languageTags('lzh'));
        $this->assertSame(['ZHH '], Shaper::languageTags('ZH_hk'));
        $this->assertSame(['PGR '], Shaper::languageTags('el-polyton'));
        $this->assertSame(['ABC '], Shaper::languageTags('abc')); // a 3-letter subtag not in the table: the tag itself
        $this->assertSame([], Shaper::languageTags(''));
    }

    public function testTheLanguageSelectsTheFormsAsHarfBuzz(): void
    {
        $harfBuzz = [
            'ja' => [6, 11, 9, 3, 1, 2],
            'zh' => [7, 12, 10, 4, 1, 2],
            'zh-Hans-HK' => [7, 12, 10, 4, 1, 2],
            'zh-Hant' => [7, 13, 9, 5, 17, 18],
            'zh-TW' => [7, 13, 9, 5, 17, 18],
            'zh-HK' => [8, 11, 9, 4, 17, 18],
            'zh-MO' => [8, 11, 9, 4, 17, 18],
            'zh-Hant-MO' => [8, 11, 9, 4, 17, 18],
            'yue' => [8, 11, 9, 4, 17, 18],
            'yue-Hans' => [7, 12, 10, 4, 1, 2],
            'zh-yue' => [8, 11, 9, 4, 17, 18],
            'cmn-TW' => [7, 13, 9, 5, 17, 18],
            'lzh' => [7, 13, 9, 5, 17, 18],
            'ko' => [6, 11, 9, 16, 1, 2],
            'zh_hk' => [8, 11, 9, 4, 17, 18],
        ];
        $shaper = new Shaper(self::FONT);
        foreach ($harfBuzz as $language => $glyphs) {
            $got = array_column($shaper->shape('直骨角次、。', ['language' => $language])['glyphs'], 0);
            $this->assertSame($glyphs, $got, $language);
        }
    }

    public function testWhetherTheFontHasFormsForALanguage(): void
    {
        $shaper = new Shaper(self::FONT);
        $this->assertTrue($shaper->hasLanguageForms('zh-HK'));
        $this->assertTrue($shaper->hasLanguageForms('zh-Hant'));
        $this->assertTrue($shaper->hasLanguageForms('ko'));
        $this->assertFalse($shaper->hasLanguageForms('ja')); // the default forms: no language system of its own
        $this->assertFalse($shaper->hasLanguageForms('mr'));
        $this->assertFalse($shaper->hasLanguageForms('zh-HK', 'arab')); // a script the font does not have
    }
}
