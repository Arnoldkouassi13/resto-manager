<?php

declare(strict_types=1);

namespace App\Support\Ordering;

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Writer\SvgWriter;

/**
 * Génère les QR de commande localement, sans service externe.
 *
 * Le SVG est renvoyé tel quel pour l’impression et peut aussi être embarqué via
 * une data URI dans les écrans de configuration.
 */
final class QrCodeService
{
    public function svg(string $data, int $size = 320, int $margin = 12): string
    {
        $builder = new Builder(
            writer: new SvgWriter,
            writerOptions: [
                SvgWriter::WRITER_OPTION_EXCLUDE_XML_DECLARATION => false,
                SvgWriter::WRITER_OPTION_COMPACT => true,
            ],
            validateResult: false,
            data: $data,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Quartile,
            size: $size,
            margin: $margin,
        );

        return $builder->build()->getString();
    }

    public function dataUri(string $data, int $size = 320, int $margin = 12): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode($this->svg($data, $size, $margin));
    }
}
