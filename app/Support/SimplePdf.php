<?php

namespace App\Support;

/**
 * Tiny dependency-free PDF writer (PDF 1.4, built-in Helvetica fonts).
 *
 * It only supports what the certificate template needs: single-line text, wrapped text,
 * lines and rectangles. Coordinates passed to the public methods are measured from the
 * TOP-LEFT corner of the page in points (1/72 inch); the PDF origin conversion is internal.
 * Text is converted to Windows-1252 so the built-in fonts can render it.
 */
class SimplePdf
{
    /** @var array<int, array<int, string>> */
    private array $pages = [];

    private int $currentPage = -1;

    private float $width;

    private float $height;

    /** Current non-stroking colour (used for text and filled rectangles). */
    private string $fillColor = '0 0 0 rg';

    /** Current stroking colour (used for lines). */
    private string $strokeColor = '0 0 0 RG';

    public function __construct(float $width = 595.28, float $height = 841.89)
    {
        $this->width = $width;
        $this->height = $height;
    }

    public function width(): float
    {
        return $this->width;
    }

    public function height(): float
    {
        return $this->height;
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    public function currentPage(): int
    {
        return $this->currentPage;
    }

    public function addPage(): int
    {
        $this->pages[] = [];
        $this->currentPage = count($this->pages) - 1;

        return $this->currentPage;
    }

    /** Sets the colour used for text and filled rectangles (values 0..1). */
    public function setFillColor(float $r, float $g, float $b): void
    {
        $this->fillColor = sprintf('%.3F %.3F %.3F rg', $r, $g, $b);
    }

    /** Sets the colour used for lines (values 0..1). */
    public function setStrokeColor(float $r, float $g, float $b): void
    {
        $this->strokeColor = sprintf('%.3F %.3F %.3F RG', $r, $g, $b);
    }

    public function text(float $x, float $top, string $text, float $size = 10, bool $bold = false, ?int $page = null): void
    {
        $p = $page ?? $this->currentPage;
        $font = $bold ? '/F2' : '/F1';

        $this->pages[$p][] = sprintf(
            '%s BT %s %.2F Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET',
            $this->fillColor,
            $font,
            $size,
            $x,
            $this->height - $top,
            $this->escape($text)
        );
    }

    /** Rough width estimate for the built-in Helvetica fonts. */
    public function textWidth(string $text, float $size, bool $bold = false): float
    {
        return mb_strlen($text) * $size * ($bold ? 0.55 : 0.5);
    }

    public function textCentered(float $x, float $width, float $top, string $text, float $size = 10, bool $bold = false, ?int $page = null): void
    {
        $offset = max(0, ($width - $this->textWidth($text, $size, $bold)) / 2);
        $this->text($x + $offset, $top, $text, $size, $bold, $page);
    }

    public function textRight(float $right, float $top, string $text, float $size = 10, bool $bold = false, ?int $page = null): void
    {
        $this->text($right - $this->textWidth($text, $size, $bold), $top, $text, $size, $bold, $page);
    }

    public function line(float $x1, float $top1, float $x2, float $top2, float $lineWidth = 0.6, ?int $page = null): void
    {
        $p = $page ?? $this->currentPage;

        $this->pages[$p][] = sprintf(
            '%s %.2F w %.2F %.2F m %.2F %.2F l S',
            $this->strokeColor,
            $lineWidth,
            $x1,
            $this->height - $top1,
            $x2,
            $this->height - $top2
        );
    }

    public function rect(float $x, float $top, float $width, float $height, bool $fill = false, float $lineWidth = 0.6, ?int $page = null): void
    {
        $p = $page ?? $this->currentPage;

        $this->pages[$p][] = sprintf(
            '%s %.2F w %.2F %.2F %.2F %.2F re %s',
            $fill ? $this->fillColor : $this->strokeColor,
            $lineWidth,
            $x,
            $this->height - $top - $height,
            $width,
            $height,
            $fill ? 'f' : 'S'
        );
    }

    /**
     * Splits text into lines that fit within $maxWidth (word wrapping, long words are split).
     *
     * @return array<int, string>
     */
    public function wrapLines(string $text, float $maxWidth, float $size = 10, bool $bold = false): array
    {
        $charWidth = $size * ($bold ? 0.55 : 0.5);
        $maxChars = max(8, (int) floor($maxWidth / $charWidth));
        $lines = [];

        foreach (preg_split('/\r\n|\r|\n/', $text) as $paragraph) {
            if (trim($paragraph) === '') {
                $lines[] = '';
                continue;
            }

            $current = '';
            foreach (preg_split('/\s+/', trim($paragraph)) as $word) {
                $candidate = $current === '' ? $word : $current.' '.$word;

                if (mb_strlen($candidate) <= $maxChars) {
                    $current = $candidate;
                    continue;
                }

                if ($current !== '') {
                    $lines[] = $current;
                }

                while (mb_strlen($word) > $maxChars) {
                    $lines[] = mb_substr($word, 0, $maxChars);
                    $word = mb_substr($word, $maxChars);
                }

                $current = $word;
            }

            if ($current !== '') {
                $lines[] = $current;
            }
        }

        return $lines;
    }

    /** Draws wrapped text and returns the Y coordinate (from top) after the last line. */
    public function wrapText(float $x, float $top, string $text, float $maxWidth, float $size = 10, bool $bold = false, float $lineHeight = 14): float
    {
        foreach ($this->wrapLines($text, $maxWidth, $size, $bold) as $line) {
            $this->text($x, $top, $line, $size, $bold);
            $top += $lineHeight;
        }

        return $top;
    }

    public function output(): string
    {
        if (count($this->pages) === 0) {
            $this->addPage();
        }

        $n = count($this->pages);
        $f1 = 3 + 2 * $n;
        $f2 = $f1 + 1;

        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';

        $kids = [];
        for ($i = 0; $i < $n; $i++) {
            $kids[] = (3 + 2 * $i).' 0 R';
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$n.' >>';

        for ($i = 0; $i < $n; $i++) {
            $pageId = 3 + 2 * $i;
            $contentId = $pageId + 1;
            $content = implode("\n", $this->pages[$i]);

            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 %d 0 R /F2 %d 0 R >> >> /Contents %d 0 R >>',
                $this->width,
                $this->height,
                $f1,
                $f2,
                $contentId
            );
            $objects[$contentId] = '<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream";
        }

        $objects[$f1] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[$f2] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id." 0 obj\n".$body."\nendobj\n";
        }

        $xrefPosition = strlen($pdf);
        $size = count($objects) + 1;

        $pdf .= "xref\n0 ".$size."\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i < $size; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        $pdf .= "trailer\n<< /Size ".$size." /Root 1 0 R >>\nstartxref\n".$xrefPosition."\n%%EOF\n";

        return $pdf;
    }

    private function escape(string $text): string
    {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);

        if ($converted === false) {
            $converted = preg_replace('/[^\x20-\x7E]/', '?', $text);
        }

        $out = '';
        $length = strlen($converted);

        for ($i = 0; $i < $length; $i++) {
            $char = $converted[$i];
            $code = ord($char);

            if ($char === '\\' || $char === '(' || $char === ')') {
                $out .= '\\'.$char;
            } elseif ($code < 32 || $code > 126) {
                $out .= sprintf('\\%03o', $code);
            } else {
                $out .= $char;
            }
        }

        return $out;
    }
}
