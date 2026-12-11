<?php

declare(strict_types=1);

require_once __DIR__ . '/ShapingCpdf.php';
require_once dirname(__DIR__) . '/text-runs/LineBreaks.php';

/**
 * Dompdf's CPDF backend with ShapingCpdf as its PDF writer. Dompdf takes it by its class name:
 *
 *     $options->setPdfBackend(ShapingCanvas::class);
 *
 * Text of embedded TrueType fonts is then shaped by opentype-shaper, in Dompdf's own layout: line breaks, tables,
 * alignment and justification work as they do for other text, with the widths of the shaped text.
 */
class ShapingCanvas extends \Dompdf\Adapter\CPDF
{
    public function __construct($paper = 'letter', string $orientation = 'portrait', ?\Dompdf\Dompdf $dompdf = null)
    {
        parent::__construct($paper, $orientation, $dompdf);

        // the same PDF writer as the parent's, of the class ShapingCpdf
        $options = $this->_dompdf->getOptions();
        $this->_pdf = new ShapingCpdf([0, 0, $this->_width, $this->_height], true, $options->getFontCache(), $options->getTempDir());
        $this->_pdf->addInfo('Producer', sprintf('%s + CPDF + opentype-shaper', $this->_dompdf->version));
        $time = substr_replace(date('YmdHisO'), '\'', -2, 0) . '\'';
        $this->_pdf->addInfo('CreationDate', "D:$time");
        $this->_pdf->addInfo('ModDate', "D:$time");
        if ($options->isPdfAEnabled()) {
            $this->_pdf->enablePdfACompliance();
        }
        $this->_pages = [$this->_pdf->getFirstPageId()];
    }

    /**
     * Lets Dompdf break a line at U+200B (zero width space), which LineBreaks::markWordEnds() puts where a word of
     * Thai, Lao, Khmer or Burmese ends. Dompdf breaks lines at the characters of a public pattern, which has no
     * U+200B; this adds it, for every Dompdf instance of the request.
     */
    public static function breakAtZeroWidthSpace(): void
    {
        $pattern = &\Dompdf\FrameReflower\Text::$_wordbreak_pattern;
        if (!str_contains($pattern, '\x{200B}')) {
            $pattern = substr($pattern, 0, -3) . '|\x{200B}+)/u';
        }
    }
}
