<?php

declare(strict_types=1);

// php-pdf as released, without and with opentype-shaper (docs/DOMPDF-AND-PHP-PDF.md): each sample drawn by php-pdf's
// own text path and by ShapedText (examples/php-pdf/), then paragraphs broken into lines by ShapedText. php-pdf's files
// are not changed. With the intl extension, the Thai and Khmer paragraphs are broken into lines between words.
//
//   php examples/php-pdf.php vendor/autoload.php <font dir> [out.pdf]
//
// The font directory has, each as <name>-Regular.ttf: NotoSans, NotoSansDevanagari, NotoSansBengali, NotoSansTamil,
// NotoSansThai, NotoSansKhmer, NotoSansMyanmar, NotoNaskhArabic, NotoSansHebrew (SIL OFL), and DejaVuSans (its own free
// license) for the line that mixes directions.

[, $autoload, $fontDir, $out] = $argv + [1 => '', 2 => '', 3 => 'php-pdf.pdf'];
if (!is_file($autoload) || !is_dir($fontDir)) {
    fwrite(STDERR, "usage: php examples/php-pdf.php <autoload.php> <font dir> [out.pdf]\n");
    exit(1);
}
require $autoload;
require __DIR__ . '/php-pdf/ShapedText.php';

use Dskripchenko\PhpPdf\Font\Ttf\TtfFile;
use Dskripchenko\PhpPdf\Pdf\Document;
use Dskripchenko\PhpPdf\Pdf\PdfFont;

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
$font = static fn (string $name): ShapedText => new ShapedText("$fontDir/$name-Regular.ttf");
$gray = [0.45, 0.45, 0.45];

$doc = Document::new();
$page = $doc->addPage();
$label = $font('NotoSans');
$label->line($page, 'php-pdf with opentype-shaper', 50, 790, 16);
$label->line($page, 'php-pdf alone', 100, 762, 8, $gray);
$label->line($page, 'with ShapedText', 340, 762, 8, $gray);

// 1. one line each, php-pdf's own text path and ShapedText, in the same font file
$y = 740.0;
foreach ($samples as [$name, $file, $text]) {
    $builtIn = new PdfFont(TtfFile::fromFile("$fontDir/$file-Regular.ttf"));
    $label->line($page, $name, 50, $y, 9, $gray);
    $page->showEmbeddedText($text, 100, $y, $builtIn, 11);
    $font($file)->line($page, $text, 340, $y, 11);
    $y -= 26;
}

// 2. paragraphs, broken into lines by ShapedText
$paragraphs = [
    ['Line breaks', 'NotoSansDevanagari', str_repeat('मैं इस अध्ययन में भाग लेने के लिए सहमत हूँ। ', 5), 'left'],
    ['No spaces between words (ICU)', 'NotoSansThai', str_repeat('ฉันยินยอมเข้าร่วมการศึกษานี้โดยสมัครใจ และเข้าใจข้อมูลที่ได้รับแล้ว ', 2), 'left'],
    ['No spaces between words (ICU)', 'NotoSansKhmer', str_repeat('ខ្ញុំយល់ព្រមចូលរួមក្នុងការសិក្សានេះដោយស្ម័គ្រចិត្ត។', 2), 'left'],
    ['Right to left, right aligned', 'DejaVuSans', str_repeat('أوافق على المشاركة في هذه الدراسة (2026). ', 3), 'right'],
];
$y -= 6;
foreach ($paragraphs as [$title, $file, $text, $align]) {
    $label->line($page, $title, 50, $y, 8, $gray);
    $y = $font($file)->paragraph($page, $text, 50, $y - 18, 300, 12, 20, $align) - 8;
}

$doc->toFile($out);
echo "wrote $out\n";
