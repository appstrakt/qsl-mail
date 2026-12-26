<?php
declare(strict_types=1);

namespace QslMail;

final class Cards
{
    public const A6_DPI = 300;
    public const A6_LONG_MM = 148;
    public const A6_SHORT_MM = 105;
    public const A6_LONG_PX = 1748;
    public const A6_SHORT_PX = 1240;

    private const TEMPLATE_W = 1536;
    private const TEMPLATE_H = 1024;
    private const FIELD_BOXES = [
        'to_radio' => [42, 872, 270, 918],
        'via' => [294, 872, 436, 918],
        'date_utc' => [460, 872, 794, 918],
        'time_utc' => [818, 872, 1003, 918],
        'band_mhz' => [1028, 872, 1170, 918],
        'mode' => [1195, 872, 1332, 918],
        'rst' => [1356, 872, 1492, 918],
    ];
    private const PSE_BOX = [48, 948, 73, 972];
    private const TNX_BOX = [205, 948, 230, 972];
    private const FOOTER_TEXT = [860, 946, 1395, 972];

    /** @return array{0:int,1:int} */
    public static function a6Dimensions(int $width, int $height): array
    {
        return $width >= $height
            ? [self::A6_LONG_PX, self::A6_SHORT_PX]
            : [self::A6_SHORT_PX, self::A6_LONG_PX];
    }

    public static function render(string $designPath, array $fields): string
    {
        $raw = file_get_contents($designPath);
        if ($raw === false) {
            throw new \RuntimeException('Kartendesign konnte nicht gelesen werden');
        }
        $source = imagecreatefromstring($raw);
        if ($source === false) {
            throw new \RuntimeException('Kartendesign ist kein gültiges Bild');
        }
        $image = self::toA6($source);
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min($width / self::TEMPLATE_W, $height / self::TEMPLATE_H);
        $font = self::fontPath();
        $fontSize = max(14, (int) round(22 * $scale));
        $color = imagecolorallocate($image, 12, 28, 92);

        foreach (self::FIELD_BOXES as $key => $box) {
            self::drawCentered($image, self::scaleBox($box, $width, $height), (string) ($fields[$key] ?? ''), $font, $fontSize, $color);
        }
        if (!empty($fields['pse_qsl'])) {
            self::drawCheck($image, self::scaleBox(self::PSE_BOX, $width, $height), $color);
        }
        if (!empty($fields['tnx_qsl'])) {
            self::drawCheck($image, self::scaleBox(self::TNX_BOX, $width, $height), $color);
        }

        $city = trim((string) ($fields['station_city'] ?? ''));
        $grid = trim((string) ($fields['station_gridsquare'] ?? ''));
        $country = self::countryLabel(trim((string) ($fields['station_country'] ?? '')));
        $parts = array_values(array_filter([$city, $country, $grid !== '' ? 'Locator: ' . $grid : '']));
        if ($parts !== []) {
            $footer = self::scaleBox(self::FOOTER_TEXT, $width, $height);
            $fill = imagecolorallocate($image, 252, 249, 246);
            imagefilledrectangle($image, $footer[0], $footer[1], $footer[2], $footer[3], $fill);
            $footerSize = max(13, (int) round(18 * $scale));
            self::drawCentered($image, $footer, implode('  ·  ', $parts), $font, $footerSize, $color);
        }

        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        return $png;
    }

    public static function toPng(string $bytes): string
    {
        $source = imagecreatefromstring($bytes);
        if ($source === false) {
            throw new \RuntimeException('Kartendesign konnte nicht gelesen werden');
        }
        $srcW = imagesx($source);
        $srcH = imagesy($source);
        [$targetW, $targetH] = self::a6Dimensions($srcW, $srcH);
        $res = imageresolution($source);
        if (
            str_starts_with($bytes, "\x89PNG")
            && $srcW === $targetW
            && $srcH === $targetH
            && is_array($res)
            && ($res[0] ?? 0) === self::A6_DPI
            && ($res[1] ?? 0) === self::A6_DPI
        ) {
            return $bytes;
        }
        $image = self::toA6($source);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        return $png;
    }

    private static function toA6(\GdImage $source): \GdImage
    {
        $srcW = imagesx($source);
        $srcH = imagesy($source);
        [$targetW, $targetH] = self::a6Dimensions($srcW, $srcH);
        if ($srcW === $targetW && $srcH === $targetH) {
            imagealphablending($source, true);
            imageresolution($source, self::A6_DPI, self::A6_DPI);
            return $source;
        }
        $canvas = imagecreatetruecolor($targetW, $targetH);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $targetW - 1, $targetH - 1, $white);
        imagealphablending($canvas, true);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetW, $targetH, $srcW, $srcH);
        imageresolution($canvas, self::A6_DPI, self::A6_DPI);
        return $canvas;
    }

    private static function fontPath(): ?string
    {
        foreach ([
            '/System/Library/Fonts/Supplemental/Arial Bold.ttf',
            '/System/Library/Fonts/Supplemental/Arial.ttf',
            '/Library/Fonts/Arial Unicode.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
        ] as $path) {
            if (is_file($path)) {
                return $path;
            }
        }
        return null;
    }

    private static function scaleBox(array $box, int $width, int $height): array
    {
        $sx = $width / self::TEMPLATE_W;
        $sy = $height / self::TEMPLATE_H;
        return [
            (int) round($box[0] * $sx),
            (int) round($box[1] * $sy),
            (int) round($box[2] * $sx),
            (int) round($box[3] * $sy),
        ];
    }

    private static function drawCentered($image, array $box, string $text, ?string $font, int $size, int $color): void
    {
        if ($text === '') {
            return;
        }
        [$x0, $y0, $x1, $y1] = $box;
        $maxWidth = max(8, $x1 - $x0 - 12);
        $fitted = self::fitText($text, $font, $size, $maxWidth);
        if ($fitted === '') {
            return;
        }
        if ($font !== null) {
            $bbox = imagettfbbox($size, 0, $font, $fitted);
            $textWidth = abs($bbox[2] - $bbox[0]);
            $textHeight = abs($bbox[7] - $bbox[1]);
            $x = (int) ($x0 + (($x1 - $x0) - $textWidth) / 2);
            $y = (int) ($y0 + (($y1 - $y0) + $textHeight) / 2);
            imagettftext($image, $size, 0, $x, $y, $color, $font, $fitted);
            return;
        }
        $textWidth = imagefontwidth(5) * strlen($fitted);
        $x = (int) ($x0 + (($x1 - $x0) - $textWidth) / 2);
        $y = (int) ($y0 + (($y1 - $y0) - imagefontheight(5)) / 2);
        imagestring($image, 5, $x, $y, $fitted, $color);
    }

    private static function fitText(string $text, ?string $font, int $size, int $maxWidth): string
    {
        if (self::textWidth($text, $font, $size) <= $maxWidth) {
            return $text;
        }
        $trimmed = $text;
        while ($trimmed !== '' && self::textWidth($trimmed . '…', $font, $size) > $maxWidth) {
            $trimmed = mb_substr($trimmed, 0, -1);
        }
        return $trimmed === '' ? '' : $trimmed . '…';
    }

    private static function textWidth(string $text, ?string $font, int $size): int
    {
        if ($font === null) {
            return imagefontwidth(5) * strlen($text);
        }
        $bbox = imagettfbbox($size, 0, $font, $text);
        return abs($bbox[2] - $bbox[0]);
    }

    private static function drawCheck(\GdImage $image, array $box, int $color): void
    {
        [$x0, $y0, $x1, $y1] = $box;
        $side = max(1, min($x1 - $x0, $y1 - $y0));
        $pad = max(2, intdiv($side, 7));
        $thickness = max(3, intdiv($side, 5));
        imagesetthickness($image, $thickness);
        imageline($image, $x0 + $pad, (int) round($y0 + ($y1 - $y0) * 0.55), (int) round($x0 + ($x1 - $x0) * 0.40), $y1 - $pad, $color);
        imageline($image, (int) round($x0 + ($x1 - $x0) * 0.40), $y1 - $pad, $x1 - $pad, $y0 + $pad, $color);
        imagesetthickness($image, 1);
    }

    private static function countryLabel(string $country): string
    {
        $upper = strtoupper($country);
        if (str_contains($upper, 'GERMANY') || str_contains($upper, 'DEUTSCHLAND')) {
            return 'Germany';
        }
        return $country === strtoupper($country) ? ucwords(strtolower($country)) : $country;
    }
}
