<?php

declare(strict_types=1);

// tc-lib-pdf as released, without and with opentype-shaper (docs/TC-LIB-PDF.md): each sample drawn by tc-lib-pdf's own
// text function and by ShapedText (examples/tc-lib-pdf/), then paragraphs broken into lines by ShapedText. tc-lib-pdf's
// files are not changed. With the intl extension, the Thai and Khmer paragraphs are broken into lines between words.
//
//   composer require tuh/opentype-shaper tecnickcom/tc-lib-pdf
//   php examples/tc-lib-pdf.php vendor/autoload.php <font dir> [out.pdf]
//
// The font directory has, each as <name>-Regular.ttf: NotoSans, NotoSansDevanagari, NotoSansBengali, NotoSansTamil,
// NotoSansThai, NotoSansKhmer, NotoSansMyanmar, NotoNaskhArabic, NotoSansHebrew (SIL OFL), and DejaVuSans (its own free
// license) for the line that mixes directions.

[, $autoload, $fontDir, $out] = $argv + [1 => '', 2 => '', 3 => 'tc-lib-pdf.pdf'];
if (!is_file($autoload) || !is_dir($fontDir)) {
    fwrite(STDERR, "usage: php examples/tc-lib-pdf.php <autoload.php> <font dir> [out.pdf]\n");
    exit(1);
}
require $autoload;
require __DIR__ . '/tc-lib-pdf/ShapedText.php';

// tc-lib-pdf converts each TrueType font into its own format, in K_PATH_FONTS (the first time only)
$converted = sys_get_temp_dir() . '/tc-lib-pdf-fonts/';
if (!is_dir($converted)) {
    mkdir($converted, 0o755, true);
}
define('K_PATH_FONTS', $converted);

$samples = [
    ['Hindi', 'NotoSansDevanagari', 'मैं सहमत हूँ। किताब, क्षत्रिय, श्री, प्रार्थना'],
    ['Bengali', 'NotoSansBengali', 'আমি সম্মত। বাংলা ভাষা ক্ষেত্র'],
    ['Tamil', 'NotoSansTamil', 'நான் ஒப்புக்கொள்கிறேன். மொழி'],
    ['Thai', 'NotoSansThai', 'ฉันยินยอม น้ำ ที่นี่ ผู้ป่วย'],
    ['Khmer', 'NotoSansKhmer', 'ខ្ញុំយល់ព្រម ភាសាខ្មែរ'],
    ['Myanmar', 'NotoSansMyanmar', 'ကျွန်ုပ်သဘောတူပါသည်'],
    ['Arabic', 'NotoNaskhArabic', 'أوافق على المشاركة في الدراسة 2026'],
    ['Hebrew', 'NotoSansHebrew', 'שָׁלוֹם אני מסכים'],
    ['Mixed', 'DejaVuSans', 'قال (نعم) عن ١٢٣ و 45.6% abc def'],
];

$pdf = new \Com\Tecnick\Pdf\Tcpdf();
$pdf->addPage();
$font = static fn (string $name): ShapedText => new ShapedText($pdf, "$fontDir/$name-Regular.ttf", K_PATH_FONTS);
$gray = '#777777';

$label = $font('NotoSans');
$label->line('tc-lib-pdf with opentype-shaper', 18, 20, 16);
$label->line('tc-lib-pdf alone', 36, 30, 8, $gray);
$label->line('with ShapedText', 120, 30, 8, $gray);

// 1. one line each, tc-lib-pdf's own text function and ShapedText, in the same font
$y = 38.0;
foreach ($samples as [$name, $file, $text]) {
    $shaped = $font($file);
    $label->line($name, 18, $y, 9, $gray);
    $pdf->font->insert($pdf->pon, $shaped->fontName(), '', 11);
    $pdf->page->addContent($pdf->getTextLine($text, 36, $y));
    $shaped->line($text, 120, $y, 11);
    $y += 9;
}

// 2. paragraphs, broken into lines by ShapedText (width 105 mm, leading 7 mm)
$paragraphs = [
    ['Line breaks', 'NotoSansDevanagari', str_repeat('मैं इस अध्ययन में भाग लेने के लिए सहमत हूँ। ', 5), 'left'],
    ['No spaces between words (ICU)', 'NotoSansThai', str_repeat('ฉันยินยอมเข้าร่วมการศึกษานี้โดยสมัครใจ และเข้าใจข้อมูลที่ได้รับแล้ว ', 2), 'left'],
    ['No spaces between words (ICU)', 'NotoSansKhmer', str_repeat('ខ្ញុំយល់ព្រមចូលរួមក្នុងការសិក្សានេះដោយស្ម័គ្រចិត្ត។', 2), 'left'],
    ['Right to left, right aligned', 'DejaVuSans', str_repeat('أوافق على المشاركة في هذه الدراسة (2026). ', 3), 'right'],
];
$y += 2;
foreach ($paragraphs as [$title, $file, $text, $align]) {
    $label->line($title, 18, $y, 8, $gray);
    $y = $font($file)->paragraph($text, 18, $y + 7, 105, 12, 7, $align) + 3;
}

file_put_contents($out, $pdf->getOutPDFString());
echo "wrote $out\n";
