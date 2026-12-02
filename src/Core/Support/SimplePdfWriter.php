<?php
declare(strict_types=1);
namespace App\Core\Support;

/** Lightweight PDF writer with readable section hierarchy, pagination, and page numbers. */
final class SimplePdfWriter
{
    /** @param list<string> $lines */
    public static function render(string $title, array $lines, ?array $qrMatrix = null): string
    {
        $pages = [[]];
        $page = 0;
        $y = 742.0;
        $newPage = static function () use (&$pages, &$page, &$y): void {
            $pages[] = [];
            $page++;
            $y = 770.0;
        };
        $write = static function (string $text, string $font, int $size, string $color, float $x, float $baseline) use (&$pages, &$page): void {
            $encoded = self::toPdfText($text);
            $pages[$page][] = "BT /{$font} {$size} Tf {$color} rg 1 0 0 1 {$x} {$baseline} Tm (" . self::escape($encoded) . ") Tj ET\n";
        };

        $write($title, 'F2', 20, '0.08 0.22 0.36', 48, 798);
        $pages[$page][] = "0.10 0.39 0.57 RG 48 783 m 547 783 l S\n";
        $write('Generado: ' . gmdate('Y-m-d H:i:s') . ' UTC', 'F1', 8, '0.35 0.42 0.49', 48, 766);

        foreach ($lines as $rawLine) {
            $line = trim((string)$rawLine);
            if ($line === '') {
                $y -= 7;
                continue;
            }

            $isHeading = preg_match('/^[A-Z0-9ÁÉÍÓÚÜÑ][A-Z0-9ÁÉÍÓÚÜÑ ·&\/-]{4,}$/u', $line) === 1;
            if ($isHeading) {
                $bottomMargin = $qrMatrix !== null && $page === 0 ? 190 : 85;
                if ($y < $bottomMargin) $newPage();
                $pages[$page][] = "q 0.08 0.25 0.40 rg 48 " . ($y - 5) . " 499 23 re f Q\n";
                $write($line, 'F2', 10, '1 1 1', 58, $y + 2);
                $y -= 30;
                continue;
            }

            $wrapped = self::wrap($line, 96);
            foreach ($wrapped as $index => $part) {
                $bottomMargin = $qrMatrix !== null && $page === 0 ? 177 : 54;
                if ($y < $bottomMargin) $newPage();
                $isRecord = str_starts_with($line, 'Registro ');
                $isRecordField = str_starts_with($line, '- ');
                $x = $isRecord ? 58 : ($isRecordField ? 64 : 48);
                $font = $isRecord ? 'F2' : 'F1';
                $size = $isRecord ? 9 : 9;
                $color = $isRecord ? '0.08 0.25 0.40' : '0.10 0.16 0.22';
                $write($part, $font, $size, $color, $x, $y);
                $y -= $isRecord ? 12 : 13;
            }
        }

        if ($qrMatrix !== null) {
            $matrixSize = count($qrMatrix);
            if ($matrixSize < 21) {
                throw new \InvalidArgumentException('La matriz QR no tiene un tamaño válido.');
            }
            $originX = 435.0;
            $originY = 50.0;
            $qrSize = 112.0;
            $moduleSize = $qrSize / $matrixSize;
            $pages[0][] = sprintf("1 1 1 rg %.2f %.2f %.2f %.2f re f\n", $originX, $originY, $qrSize, $qrSize);
            foreach ($qrMatrix as $rowIndex => $row) {
                if (!is_array($row) || count($row) !== $matrixSize) {
                    throw new \InvalidArgumentException('La matriz QR debe ser cuadrada.');
                }
                foreach ($row as $columnIndex => $dark) {
                    if ($dark !== true) continue;
                    $x = $originX + ($columnIndex * $moduleSize);
                    $y = $originY + ($matrixSize - $rowIndex - 1) * $moduleSize;
                    $pages[0][] = sprintf("0 0 0 rg %.2f %.2f %.2f %.2f re f\n", $x, $y, $moduleSize + 0.02, $moduleSize + 0.02);
                }
            }
            $write('Escanee el código QR para consultar el portal empresarial', 'F1', 8, '0.40 0.47 0.54', 48, 68);
        }

        $objects = [];
        $pageRefs = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        foreach ($pages as $index => $commands) {
            $pageId = 5 + ($index * 2);
            $contentId = $pageId + 1;
            $pageRefs[] = $pageId . ' 0 R';
            $footer = "0.72 0.77 0.81 RG 48 42 m 547 42 l S\n";
            $footer .= self::textCommand('Sistema 16 · Informe de empresa', 'F1', 8, '0.40 0.47 0.54', 48, 27);
            $footer .= self::textCommand('Página ' . ($index + 1) . ' de ' . count($pages), 'F1', 8, '0.40 0.47 0.54', 485, 27);
            $stream = implode('', $commands) . $footer;
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . $contentId . ' 0 R >>';
            $objects[$contentId] = '<< /Length ' . strlen($stream) . ">>\nstream\n" . $stream . "endstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $pageRefs) . '] /Count ' . count($pages) . ' >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        $max = max(array_keys($objects));
        for ($i = 1; $i <= $max; $i++) {
            $offsets[$i] = strlen($pdf);
            $pdf .= $i . " 0 obj\n" . $objects[$i] . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        return $pdf . 'trailer << /Size ' . ($max + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }

    private static function textCommand(string $text, string $font, int $size, string $color, int $x, int $y): string
    {
        return "BT /{$font} {$size} Tf {$color} rg 1 0 0 1 {$x} {$y} Tm (" . self::escape(self::toPdfText($text)) . ") Tj ET\n";
    }

    private static function toPdfText(string $text): string
    {
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
            if ($converted !== false) return $converted;
        }
        return preg_replace('/[^\x20-\x7E]/', '?', $text) ?? $text;
    }

    private static function escape(string $text): string
    {
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $text);
    }

    /** @return list<string> */
    private static function wrap(string $text, int $width): array
    {
        if ($text === '') return [' '];
        return explode("\n", wordwrap($text, $width, "\n", true));
    }
}
