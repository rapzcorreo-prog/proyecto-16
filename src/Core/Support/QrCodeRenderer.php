<?php
declare(strict_types=1);

namespace App\Core\Support;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use chillerlan\QRCode\Output\QROutputInterface;
use InvalidArgumentException;

final class QrCodeRenderer
{
    public static function svg(string $content): string
    {
        return self::code($content)->render();
    }

    /** @return list<list<bool>> */
    public static function matrix(string $content): array
    {
        $matrix = self::code($content)->getQRMatrix()->getMatrix(true);
        foreach ($matrix as $row) {
            if (!is_array($row) || count($row) !== count($matrix)) {
                throw new \RuntimeException('El generador QR devolvió una matriz no cuadrada.');
            }
        }
        return array_values($matrix);
    }

    private static function code(string $content): QRCode
    {
        if ($content === '' || strlen($content) > 1200) {
            throw new InvalidArgumentException('El contenido del código QR está vacío o supera el límite permitido.');
        }
        $options = new QROptions([
            'eccLevel' => QRCode::ECC_M,
            'outputType' => QROutputInterface::MARKUP_SVG,
            'addQuietzone' => true,
            'quietzoneSize' => 4,
            'svgAddXmlHeader' => false,
            'imageBase64' => false,
        ]);
        $code = new QRCode($options);
        $code->addByteSegment($content);
        return $code;
    }
}
