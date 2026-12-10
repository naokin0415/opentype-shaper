<?php

// The names of languages in their own scripts, shaped by opentype-shaper and drawn with tc-lib-pdf (as in
// examples/tc-lib-pdf.php): the sample of docs/images/languages.png.
//
//   php examples/languages.php vendor/autoload.php <folder of the fonts> <font for the English names> languages.pdf
//   pdftoppm -r 150 -png -singlefile languages.pdf docs/images/languages

declare(strict_types=1);

use OpenTypeShaper\Shaper;

[, $autoload, $fonts, $latin, $out] = $argv + [4 => 'languages.pdf'];
require $autoload;
require __DIR__ . '/helpers.php';

// English name, the name in its script, font file, BCP 47 tag for shape()
const LANGUAGES = [
    ['Hindi', 'हिन्दी', 'NotoSansDevanagari-Regular.ttf', 'hi'],
    ['Marathi', 'मराठी', 'NotoSansDevanagari-Regular.ttf', 'mr'],
    ['Nepali', 'नेपाली', 'NotoSansDevanagari-Regular.ttf', 'ne'],
    ['Bengali', 'বাংলা', 'NotoSansBengali-Regular.ttf', 'bn'],
    ['Punjabi', 'ਪੰਜਾਬੀ', 'NotoSansGurmukhi-Regular.ttf', 'pa'],
    ['Gujarati', 'ગુજરાતી', 'NotoSansGujarati-Regular.ttf', 'gu'],
    ['Odia', 'ଓଡ଼ିଆ', 'NotoSansOriya-Regular.ttf', 'or'],
    ['Tamil', 'தமிழ்', 'NotoSansTamil-Regular.ttf', 'ta'],
    ['Telugu', 'తెలుగు', 'NotoSansTelugu-Regular.ttf', 'te'],
    ['Kannada', 'ಕನ್ನಡ', 'NotoSansKannada-Regular.ttf', 'kn'],
    ['Malayalam', 'മലയാളം', 'NotoSansMalayalam-Regular.ttf', 'ml'],
    ['Sinhala', 'සිංහල', 'NotoSansSinhala-Regular.ttf', 'si'],
    ['Dhivehi', 'ދިވެހި', 'NotoSansThaana-Regular.ttf', 'dv'],
    ['Tibetan', 'བོད་ཡིག', 'NotoSerifTibetan-Regular.ttf', 'bo'],
    ['Thai', 'ภาษาไทย', 'NotoSansThai-Regular.ttf', 'th'],
    ['Lao', 'ພາສາລາວ', 'NotoSansLao-Regular.ttf', 'lo'],
    ['Khmer', 'ភាសាខ្មែរ', 'NotoSansKhmer-Regular.ttf', 'km'],
    ['Burmese', 'မြန်မာဘာသာ', 'NotoSansMyanmar-Regular.ttf', 'my'],
    ['Javanese', 'ꦧꦱꦗꦮ', 'NotoSansJavanese-Regular.ttf', 'jv'],
    ['Balinese', 'ᬩᬲᬩᬮᬶ', 'NotoSansBalinese-Regular.ttf', 'ban'],
    ['Vietnamese', 'Tiếng Việt', 'DejaVuSansCondensed.ttf', 'vi'],
    ['Japanese', '日本語', 'NotoSansCJK-Regular-static.ttf', 'ja'],
    ['Chinese', '中文', 'NotoSansCJK-Regular-static.ttf', 'zh'],
    ['Korean', '한국어', 'NotoSansCJK-Regular-static.ttf', 'ko'],
    ['Mongolian', 'ᠮᠣᠩᠭᠣᠯ', 'NotoSansMongolian-Regular.ttf', 'mn'],
    ['Uyghur', 'ئۇيغۇرچە', 'NotoNaskhArabic-Regular.ttf', 'ug'],
    ['Russian', 'Русский', 'DejaVuSansCondensed.ttf', 'ru'],
    ['Ukrainian', 'Українська', 'DejaVuSansCondensed.ttf', 'uk'],
    ['Greek', 'Ελληνικά', 'DejaVuSansCondensed.ttf', 'el'],
    ['Armenian', 'Հայերեն', 'NotoSansArmenian-Regular.ttf', 'hy'],
    ['Georgian', 'ქართული', 'NotoSansGeorgian-Regular.ttf', 'ka'],
    ['Amharic', 'አማርኛ', 'NotoSansEthiopic-Regular.ttf', 'am'],
    ['Tigrinya', 'ትግርኛ', 'NotoSansEthiopic-Regular.ttf', 'ti'],
    ['Arabic', 'العربية', 'NotoNaskhArabic-Regular.ttf', 'ar'],
    ['Persian', 'فارسی', 'NotoNaskhArabic-Regular.ttf', 'fa'],
    ['Urdu', 'اردو', 'NotoNastaliqUrdu-Regular.ttf', 'ur'],
    ['Hebrew', 'עברית', 'NotoSansHebrew-Regular.ttf', 'he'],
    ['Syriac', 'ܣܘܪܝܝܐ', 'NotoSansSyriac-Regular.ttf', 'syr'],
    ['Cherokee', 'ᏣᎳᎩ', 'NotoSansCherokee-Regular.ttf', 'chr'],
];

$fontDir = sys_get_temp_dir() . '/tc-lib-pdf-fonts/';
if (!is_dir($fontDir)) {
    mkdir($fontDir, 0o755, true);
}
define('K_PATH_FONTS', $fontDir);

$pdf = new \Com\Tecnick\Pdf\Tcpdf();
$pdf->addPage(['format' => '', 'width' => 222, 'height' => 120]);
$names = [];
foreach (LANGUAGES as $i => [$english, $native, $file, $lang]) {
    $path = $fonts . '/' . $file;
    $names[$file] ??= tcLibFont($path, $fontDir);
    // three columns of thirteen lines
    $x = 12 + (intdiv($i, 13) * 70);
    $y = 14 + (($i % 13) * 8);
    $label = $pdf->font->insert($pdf->pon, tcLibFont($latin, $fontDir), '', 9);
    $shaped = Shaper::forFont($latin)->shape($english);
    $pdf->page->addContent($label['out'] . $pdf->getGlyphRun(glyphRun($shaped, $english), $x, $y, $shaped['upem'], $english));
    $font = $pdf->font->insert($pdf->pon, $names[$file], '', 14);
    $shaped = Shaper::forFont($path)->shape($native, ['bot' => true, 'language' => $lang]);
    $pdf->page->addContent($font['out'] . $pdf->getGlyphRun(glyphRun($shaped, $native), $x + 24, $y, $shaped['upem'], $native));
}
file_put_contents($out, $pdf->getOutPDFString());
echo "$out\n";
