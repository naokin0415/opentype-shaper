<?php

declare(strict_types=1);

// HTML to PDF with Dompdf as released, without and with opentype-shaper (docs/DOMPDF-AND-PHP-PDF.md). Dompdf's files
// are not changed: it takes the backend ShapingCanvas (examples/dompdf/) by its class name. With the intl extension,
// the Thai and Khmer paragraphs are also broken into lines between words (LineBreaks::markWordEnds()).
//
//   php examples/dompdf.php vendor/autoload.php <font dir> [out-built-in.pdf] [out-shaped.pdf]
//
// The font directory has, each as <name>-Regular.ttf: NotoSans, NotoSansDevanagari, NotoSansBengali, NotoSansTamil,
// NotoSansThai, NotoSansKhmer, NotoSansMyanmar, NotoNaskhArabic, NotoSansHebrew (SIL OFL), and DejaVuSans (its own free
// license) for the lines that mix directions.

[, $autoload, $fontDir, $outBuiltIn, $outShaped] = $argv + [1 => '', 2 => '', 3 => 'dompdf-built-in.pdf', 4 => 'dompdf-shaped.pdf'];
if (!is_file($autoload) || !is_dir($fontDir)) {
    fwrite(STDERR, "usage: php examples/dompdf.php <autoload.php> <font dir> [out-built-in.pdf] [out-shaped.pdf]\n");
    exit(1);
}
require $autoload;
require __DIR__ . '/dompdf/ShapingCanvas.php';

use Dompdf\Dompdf;
use Dompdf\Options;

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

$rows = '';
foreach ($samples as [$name, $family, $text]) {
    $rows .= "<tr><td>$name</td><td style=\"font-family: '$family'; font-size: 14pt\">$text</td></tr>";
}
$hindi = str_repeat('मैं इस अध्ययन में भाग लेने के लिए सहमत हूँ। ', 5);
$thai = str_repeat('ฉันยินยอมเข้าร่วมการศึกษานี้โดยสมัครใจ และเข้าใจข้อมูลที่ได้รับแล้ว ', 2);
$khmer = str_repeat('ខ្ញុំយល់ព្រមចូលរួមក្នុងការសិក្សានេះដោយស្ម័គ្រចិត្ត។', 2);
$arabic = str_repeat('أوافق على المشاركة في هذه الدراسة (2026). ', 4);

$render = static function (bool $shaped, string $out) use ($fontDir, $samples, $rows, $hindi, $arabic, $thai, $khmer): void {
    if ($shaped) {
        // where the words of Thai and Khmer end (ICU), for Dompdf's line breaks
        [$thai, $khmer] = [LineBreaks::markWordEnds($thai), LineBreaks::markWordEnds($khmer)];
    }
    $work = sys_get_temp_dir() . '/dompdf-shaper-demo';
    is_dir($work) || mkdir($work, 0o755, true);
    $options = new Options();
    $options->setFontDir($work)->setFontCache($work)->setTempDir($work)->setChroot([$fontDir]);
    $options->setDefaultFont('NotoSans');
    if ($shaped) {
        // the CPDF backend, with the text of TrueType fonts shaped
        $options->setPdfBackend(ShapingCanvas::class);
        // a line may break where LineBreaks::markWordEnds() put a zero width space
        ShapingCanvas::breakAtZeroWidthSpace();
    }
    $dompdf = new Dompdf($options);
    foreach (array_merge([['', 'NotoSans', '']], $samples) as [, $family]) {
        $dompdf->getFontMetrics()->registerFont(
            ['family' => $family, 'weight' => 'normal', 'style' => 'normal'],
            "$fontDir/$family-Regular.ttf",
        );
    }
    $title = $shaped ? 'Dompdf with opentype-shaper' : 'Dompdf, built-in text path';
    $dompdf->loadHtml(<<<HTML
        <html><head><meta charset="utf-8"><style>
          body { font-family: 'NotoSans'; font-size: 10pt; }
          td, th { border: 0.5pt solid #999; padding: 3pt 6pt; }
          table { border-collapse: collapse; margin-bottom: 10pt; }
          p { font-size: 12pt; margin: 6pt 0; }
          .box { width: 330pt; border: 0.5pt solid #ccc; padding: 4pt; }
          .label { font-size: 8pt; color: #777; margin: 8pt 0 0; }
        </style></head><body>
        <h2>$title</h2>
        <table><tr><th>Language</th><th>Text</th></tr>$rows</table>
        <p class="label">Line breaks, left aligned</p>
        <p class="box" style="font-family: 'NotoSansDevanagari'">$hindi</p>
        <p class="label">Justified (word spacing)</p>
        <p class="box" style="font-family: 'NotoSansDevanagari'; text-align: justify">$hindi</p>
        <p class="label">letter-spacing: 2pt, underline</p>
        <p style="font-family: 'NotoSansThai'; letter-spacing: 2pt; text-decoration: underline">น้ำ ที่นี่ ผู้ป่วย</p>
        <p class="label">No spaces between words: lines broken by ICU when the intl extension is loaded (Thai, Khmer)</p>
        <p class="box" style="font-family: 'NotoSansThai'; width: 215pt">$thai</p>
        <p class="box" style="font-family: 'NotoSansKhmer'; width: 215pt">$khmer</p>
        <p class="label">Right to left, right aligned</p>
        <p class="box" style="font-family: 'DejaVuSans'; text-align: right">$arabic</p>
        <p class="label">Two fonts in one line</p>
        <p>Consent: <span style="font-family: 'NotoSansDevanagari'">मैं सहमत हूँ</span> / <span style="font-family: 'NotoSansThai'">ฉันยินยอม</span> (signed)</p>
        </body></html>
        HTML, 'UTF-8');
    $dompdf->setPaper('A4');
    $dompdf->render();
    file_put_contents($out, $dompdf->output());
    echo "wrote $out\n";
};
$render(false, $outBuiltIn);
$render(true, $outShaped);
