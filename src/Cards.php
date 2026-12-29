<?php
declare(strict_types=1);

namespace QslMail;

final class Cards
{
    public const A6_DPI = 150;
    public const A6_LONG_MM = 148;
    public const A6_SHORT_MM = 105;
    public const A6_LONG_PX = 874;
    public const A6_SHORT_PX = 620;
    /** Uploads may deviate this much from the A6 side ratio (scans, slightly cropped exports). */
    public const A6_RATIO_TOLERANCE = 0.12;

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
    private const COMMENT_BOX = [364, 947, 821, 977];
    private const FOOTER_TEXT = [860, 946, 1395, 972];

    /** @return array{0:int,1:int} */
    public static function a6Dimensions(int $width, int $height): array
    {
        return $width >= $height
            ? [self::A6_LONG_PX, self::A6_SHORT_PX]
            : [self::A6_SHORT_PX, self::A6_LONG_PX];
    }

    public static function isPortrait(string $path): bool
    {
        $info = @getimagesize($path);
        if (is_array($info) && isset($info[0], $info[1])) {
            return (int) $info[1] > (int) $info[0];
        }
        $raw = @file_get_contents($path);
        return is_string($raw) && self::isPortraitBytes($raw);
    }

    public static function isPortraitBytes(string $bytes): bool
    {
        $info = @getimagesizefromstring($bytes);
        if (is_array($info) && isset($info[0], $info[1])) {
            return (int) $info[1] > (int) $info[0];
        }
        return false;
    }

    public static function render(string $designPath, array $fields, ?array $layout = null, array $qso = []): string
    {
        $raw = @file_get_contents($designPath);
        if ($raw === false) {
            throw new \RuntimeException(I18n::t('card.unreadable'));
        }
        return self::renderBytes($raw, $fields, $layout, $qso);
    }

    /**
     * Without a layout the card keeps the previous lettering. A saved layout replaces that lettering
     * and draws only the placed elements, on the same A6 image at 150 dpi.
     *
     * @param array{elements?: list<array<string, mixed>>}|null $layout
     * @param array<string, mixed> $qso
     */
    public static function renderBytes(string $designBytes, array $fields, ?array $layout = null, array $qso = []): string
    {
        $source = @imagecreatefromstring(self::withoutColorProfile($designBytes));
        if ($source === false) {
            throw new \RuntimeException(I18n::t('card.invalid'));
        }
        $image = self::toA6($source);
        if ($layout !== null) {
            self::drawLayout($image, $layout, $fields, $qso);
            ob_start();
            imagepng($image);
            return (string) ob_get_clean();
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min($width / self::TEMPLATE_W, $height / self::TEMPLATE_H);
        $font = self::fontPath();
        $fontSize = max(9, (int) round(20 * $scale));
        $padX = max(4, (int) round(10 * $scale));
        $color = imagecolorallocate($image, 12, 28, 92);

        foreach (self::FIELD_BOXES as $key => $box) {
            $value = (string) ($fields[$key] ?? '');
            if ($key === 'band_mhz') {
                $value = Mapping::bandOnCard($value);
            }
            self::drawCentered($image, self::scaleBox($box, $width, $height), $value, $font, $fontSize, $color, $padX);
        }
        $fields = Mapping::exclusiveTicks($fields);
        if (!empty($fields['pse_qsl'])) {
            self::drawCheck($image, self::scaleBox(self::PSE_BOX, $width, $height), $color);
        }
        if (!empty($fields['tnx_qsl'])) {
            self::drawCheck($image, self::scaleBox(self::TNX_BOX, $width, $height), $color);
        }
        $comment = Mapping::normalizeComment($fields['comment'] ?? '');
        if ($comment !== '') {
            $commentSize = max(8, (int) round(16 * $scale));
            self::drawCentered($image, self::scaleBox(self::COMMENT_BOX, $width, $height), $comment, $font, $commentSize, $color, $padX);
        }

        $footerLine = self::footerText($fields);
        if ($footerLine !== '') {
            $footer = self::scaleBox(self::FOOTER_TEXT, $width, $height);
            $fill = imagecolorallocate($image, 252, 249, 246);
            imagefilledrectangle($image, $footer[0], $footer[1], $footer[2], $footer[3], $fill);
            $footerSize = max(8, (int) round(16 * $scale));
            self::drawCentered($image, $footer, $footerLine, $font, $footerSize, $color, $padX);
        }

        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        return $png;
    }

    /**
     * Standard card of one Wavelog station profile: call sign, QTH and locator from the profile, the
     * same field grid as the bundled template. Wavelog's API has no card image, so accounts without an
     * uploaded design get this instead of another operator's card.
     */
    public static function stationDefault(?array $station): string
    {
        $w = self::TEMPLATE_W;
        $h = self::TEMPLATE_H;
        $image = imagecreatetruecolor($w, $h);
        imagealphablending($image, true);
        $panelTop = 820;
        for ($y = 0; $y < $panelTop; $y++) {
            $t = $y / $panelTop;
            imageline($image, 0, $y, $w - 1, $y, imagecolorallocate($image, (int) (14 + 16 * $t), (int) (40 + 44 * $t), (int) (92 + 66 * $t)));
        }
        $wave = imagecolorallocatealpha($image, 255, 255, 255, 108);
        imagesetthickness($image, 6);
        foreach ([180, 300, 420, 540, 660] as $radius) {
            imagearc($image, 1360, 700, $radius * 2, $radius * 2, 200, 340, $wave);
        }
        imagesetthickness($image, 1);
        $white = imagecolorallocate($image, 255, 255, 255);
        $gold = imagecolorallocate($image, 240, 190, 60);
        $light = imagecolorallocate($image, 205, 220, 245);
        $ink = imagecolorallocate($image, 12, 28, 92);
        $line = imagecolorallocate($image, 150, 162, 190);
        $paper = imagecolorallocate($image, 252, 249, 246);
        $font = self::fontPath();

        self::drawText($image, 'QSL', $font, 120, 60, 170, $white);
        self::drawText($image, 'Amateur Radio', $font, 34, 66, 228, $light);
        imagefilledrectangle($image, 66, 250, 420, 256, $gold);

        $call = strtoupper(trim(Mapping::text($station['callsign'] ?? '')));
        $city = trim(Mapping::text($station['city'] ?? ''));
        $grid = strtoupper(trim(Mapping::text($station['gridsquare'] ?? '')));
        $country = self::countryLabel(trim(Mapping::text($station['country'] ?? '')));
        $right = $w - 70;
        if ($call !== '') {
            $size = 190;
            while ($size > 60 && self::textWidth($call, $font, $size) > 1000) {
                $size -= 6;
            }
            self::drawText($image, $call, $font, $size, $right - self::textWidth($call, $font, $size), 470, $white);
            imagefilledrectangle($image, $right - 700, 510, $right, 516, $gold);
        }
        $qth = $city !== '' ? (function_exists('mb_strtoupper') ? mb_strtoupper($city, 'UTF-8') : strtoupper($city)) : trim(Mapping::text($station['name'] ?? ''));
        if ($qth !== '') {
            $fitted = self::fitText($qth, $font, 46, 900);
            self::drawText($image, $fitted, $font, 46, $right - self::textWidth($fitted, $font, 46), 586, $white);
        }
        $details = implode("  \u{00B7}  ", array_values(array_filter([$country, $grid !== '' ? 'Locator ' . $grid : ''])));
        if ($details !== '') {
            $fitted = self::fitText($details, $font, 32, 900);
            self::drawText($image, $fitted, $font, 32, $right - self::textWidth($fitted, $font, 32), 646, $light);
        }

        imagefilledrectangle($image, 0, $panelTop, $w - 1, $h - 1, $paper);
        imagefilledrectangle($image, 0, $panelTop, $w - 1, $panelTop + 7, $gold);
        $labels = [
            'to_radio' => 'To Radio', 'via' => 'Via', 'date_utc' => 'Date (UTC)', 'time_utc' => 'Time (UTC)',
            'band_mhz' => 'Band (MHz)', 'mode' => 'Mode', 'rst' => 'RST',
        ];
        imagesetthickness($image, 2);
        foreach (self::FIELD_BOXES as $key => [$x0, $y0, $x1, $y1]) {
            self::drawCentered($image, [$x0 - 11, $y0 - 36, $x1 + 11, $y0 - 6], $labels[$key], $font, 20, $ink, 0);
            imagerectangle($image, $x0, $y0, $x1, $y1, $line);
        }
        foreach ([[self::PSE_BOX, 'PSE QSL'], [self::TNX_BOX, 'TNX QSL']] as [[$x0, $y0, $x1, $y1], $label]) {
            imagerectangle($image, $x0, $y0, $x1, $y1, $line);
            self::drawCentered($image, [$x1 + 6, $y0, $x1 + 128, $y1], $label, $font, 19, $ink, 0);
        }
        [$cx0, $cy0, $cx1, $cy1] = self::COMMENT_BOX;
        imagerectangle($image, $cx0, $cy0, $cx1, $cy1, $line);
        imagesetthickness($image, 1);

        ob_start();
        imagepng(self::toA6($image));
        return (string) ob_get_clean();
    }

    private static function drawText(\GdImage $image, string $text, ?string $font, int $size, int $x, int $baseline, int $color): void
    {
        if ($font !== null) {
            imagettftext($image, $size, 0, $x, $baseline, $color, $font, $text);
            return;
        }
        imagestring($image, 5, $x, $baseline - imagefontheight(5), self::bitmapSafeText($text), $color);
    }

    /**
     * Checks an uploaded card image against DIN A6 and scales it to 148 × 105 mm (or 105 × 148 mm) at
     * 150 dpi. Images whose side ratio is clearly not A6 are refused instead of being distorted.
     */
    public static function normalizeDesignUpload(string $bytes): string
    {
        $bytes = self::withoutColorProfile($bytes);
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info) || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1 || @imagecreatefromstring($bytes) === false) {
            throw new \InvalidArgumentException(I18n::t('card.not_image'));
        }
        $ratio = max($info[0], $info[1]) / min($info[0], $info[1]);
        $a6Ratio = self::A6_LONG_MM / self::A6_SHORT_MM;
        if (abs($ratio / $a6Ratio - 1) > self::A6_RATIO_TOLERANCE) {
            throw new \InvalidArgumentException(I18n::t('card.bad_ratio', $ratio, $a6Ratio));
        }
        return self::toPng($bytes);
    }

    /**
     * Drops the embedded colour profile (iCCP chunk) of a PNG. GD ignores the profile when it reads the
     * pixels, but libpng warns about faulty ones such as the old "sRGB IEC61966-2.1" profile of many
     * image editors. Anything that is not a well-formed PNG up to its image data is returned unchanged.
     */
    public static function withoutColorProfile(string $bytes): string
    {
        $signature = "\x89PNG\r\n\x1a\n";
        if (!str_starts_with($bytes, $signature)) {
            return $bytes;
        }
        $clean = $signature;
        $offset = strlen($signature);
        $size = strlen($bytes);
        while ($offset + 12 <= $size) {
            $length = (int) unpack('N', $bytes, $offset)[1];
            $type = substr($bytes, $offset + 4, 4);
            if ($type === 'IDAT') {
                return $clean . substr($bytes, $offset);
            }
            $end = $offset + 12 + $length;
            if ($end > $size) {
                return $bytes;
            }
            if ($type !== 'iCCP') {
                $clean .= substr($bytes, $offset, $end - $offset);
            }
            $offset = $end;
        }
        return $bytes;
    }

    public static function toPng(string $bytes): string
    {
        $bytes = self::withoutColorProfile($bytes);
        $source = imagecreatefromstring($bytes);
        if ($source === false) {
            throw new \RuntimeException(I18n::t('card.unreadable'));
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

    public static function fontPath(): ?string
    {
        if (!function_exists('imagettftext') || !function_exists('imagettfbbox')) {
            return null;
        }
        foreach ([
            QSLMAIL_ROOT . '/assets/fonts/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            '/System/Library/Fonts/Supplemental/Arial Bold.ttf',
            '/System/Library/Fonts/Supplemental/Arial.ttf',
            '/Library/Fonts/Arial Unicode.ttf',
        ] as $path) {
            if (is_file($path)) {
                return $path;
            }
        }
        return null;
    }

    public static function footerText(array $fields): string
    {
        $city = trim((string) ($fields['station_city'] ?? ''));
        $grid = trim((string) ($fields['station_gridsquare'] ?? ''));
        $country = self::countryLabel(trim((string) ($fields['station_country'] ?? '')));
        $parts = array_values(array_filter([$city, $country, $grid !== '' ? 'Locator: ' . $grid : '']));
        return implode("  \u{00B7}  ", $parts);
    }

    public static function bitmapSafeText(string $text): string
    {
        $replaced = str_replace(["\u{2026}", "\u{2013}", "\u{2014}"], ['...', '-', '-'], $text);
        if (function_exists('mb_convert_encoding')) {
            return mb_convert_encoding($replaced, 'ISO-8859-1', 'UTF-8');
        }
        return str_replace("\u{00B7}", "\xB7", $replaced);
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

    /**
     * @param array{elements?: list<array<string, mixed>>} $layout
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $qso
     */
    private static function drawLayout(\GdImage $image, array $layout, array $fields, array $qso): void
    {
        $width = imagesx($image);
        $height = imagesy($image);
        // fitMarks keeps only the elements, so the logo file has to be read first.
        $logoPath = (string) ($layout['logoPath'] ?? '');
        $layout = CardLayout::fitMarks($layout, $width);
        $values = CardLayout::values($fields, $qso);
        foreach ($layout['elements'] ?? [] as $element) {
            if (!is_array($element)) {
                continue;
            }
            if (($element['type'] ?? '') === 'logo') {
                self::drawLogo($image, $element, $logoPath);
                continue;
            }
            $text = CardLayout::textOf($element, $values);
            if ($text === '') {
                continue;
            }
            $font = CardLayout::fontFile((string) ($element['font'] ?? CardLayout::DEFAULT_FONT), !empty($element['bold']));
            if ($font === null) {
                continue;
            }
            // GD treats the size argument as pixels. 150 dpi: 1 pt = 150/72 px.
            $size = max(6, (int) round(((int) ($element['size'] ?? CardLayout::DEFAULT_SIZE)) * self::A6_DPI / 72));
            $rgb = sscanf((string) ($element['color'] ?? '#0c1c5c'), '#%02x%02x%02x') ?: [12, 28, 92];
            $color = imagecolorallocate($image, (int) $rgb[0], (int) $rgb[1], (int) $rgb[2]);
            $boxX = (int) round(((float) ($element['x'] ?? 0)) * $width);
            $boxY = (int) round(((float) ($element['y'] ?? 0)) * $height);
            $mark = ($element['type'] ?? '') === 'field' && CardLayout::isMark((string) ($element['field'] ?? ''));
            $boxW = $mark
                ? max(1, (int) round(((float) ($element['w'] ?? 0.03)) * $width))
                : max(8, (int) round(((float) ($element['w'] ?? 0.28)) * $width));
            $align = (string) ($element['align'] ?? 'left');
            $lines = self::wrapText($text, $font, $size, $boxW);
            $lineHeight = (int) round($size * 1.25);
            foreach ($lines as $lineIndex => $line) {
                $bbox = imagettfbbox($size, 0, $font, $line);
                $textWidth = abs($bbox[2] - $bbox[0]);
                $x = $boxX;
                if ($align === 'center') {
                    $x = (int) round($boxX + ($boxW - $textWidth) / 2);
                } elseif ($align === 'right') {
                    $x = $boxX + $boxW - $textWidth;
                }
                $y = $boxY + $size + $lineIndex * $lineHeight;
                imagettftext($image, $size, 0, $x - (int) $bbox[0], $y, $color, $font, $line);
            }
        }
    }

    /** @param array<string, mixed> $element */
    private static function drawLogo(\GdImage $image, array $element, string $path): void
    {
        if ($path === '' || !is_file($path)) {
            return;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return;
        }
        $logo = @imagecreatefromstring(self::withoutColorProfile($raw));
        if ($logo === false) {
            return;
        }
        $srcW = imagesx($logo);
        $srcH = imagesy($logo);
        $cardW = imagesx($image);
        $cardH = imagesy($image);
        $dstW = max(1, (int) round(((float) ($element['w'] ?? 0.18)) * $cardW));
        $dstH = max(1, (int) round($dstW * $srcH / max(1, $srcW)));
        $dstX = (int) round(((float) ($element['x'] ?? 0)) * $cardW);
        $dstY = (int) round(((float) ($element['y'] ?? 0)) * $cardH);
        if ($dstY + $dstH > $cardH) {
            $dstH = max(1, $cardH - $dstY);
            $dstW = max(1, (int) round($dstH * $srcW / max(1, $srcH)));
        }
        imagealphablending($image, true);
        imagesavealpha($logo, true);
        imagecopyresampled($image, $logo, $dstX, $dstY, 0, 0, $dstW, $dstH, $srcW, $srcH);
    }

    /** @return list<string> */
    private static function wrapText(string $text, string $font, int $size, int $maxWidth): array
    {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $lines = [];
        $current = '';
        foreach ($words as $word) {
            $trial = $current === '' ? $word : $current . ' ' . $word;
            if ($current !== '' && self::textWidth($trial, $font, $size) > $maxWidth) {
                $lines[] = $current;
                $current = $word;
            } else {
                $current = $trial;
            }
        }
        if ($current !== '') {
            $lines[] = $current;
        }
        return $lines === [] ? [$text] : $lines;
    }

    private static function drawCentered(\GdImage $image, array $box, string $text, ?string $font, int $size, int $color, int $padX = 6): void
    {
        if ($text === '') {
            return;
        }
        [$x0, $y0, $x1, $y1] = $box;
        $maxWidth = max(8, ($x1 - $x0) - $padX);
        if ($font !== null) {
            $minSize = max(7, $size - 3);
            while ($size > $minSize && self::textWidth($text, $font, $size) > $maxWidth) {
                $size--;
            }
            $fitted = self::fitText($text, $font, $size, $maxWidth);
            if ($fitted === '') {
                return;
            }
            $bbox = imagettfbbox($size, 0, $font, $fitted);
            $textWidth = abs($bbox[2] - $bbox[0]);
            $x = (int) round($x0 + (($x1 - $x0) - $textWidth) / 2 - $bbox[0]);
            $y = (int) round($y0 + (($y1 - $y0) - ($bbox[1] + $bbox[7])) / 2);
            imagettftext($image, $size, 0, $x, $y, $color, $font, $fitted);
            return;
        }
        $safe = self::bitmapSafeText($text);
        $fitted = self::fitText($safe, null, $size, $maxWidth);
        if ($fitted === '') {
            return;
        }
        $textWidth = imagefontwidth(5) * strlen($fitted);
        $x = (int) round($x0 + (($x1 - $x0) - $textWidth) / 2);
        $y = (int) round($y0 + (($y1 - $y0) - imagefontheight(5)) / 2);
        imagestring($image, 5, $x, $y, $fitted, $color);
    }

    private static function fitText(string $text, ?string $font, int $size, int $maxWidth): string
    {
        if (self::textWidth($text, $font, $size) <= $maxWidth) {
            return $text;
        }
        $ellipsis = $font === null ? '...' : "\u{2026}";
        $trimmed = $text;
        while ($trimmed !== '' && self::textWidth($trimmed . $ellipsis, $font, $size) > $maxWidth) {
            $trimmed = $font === null ? substr($trimmed, 0, -1) : mb_substr($trimmed, 0, -1);
        }
        return $trimmed === '' ? '' : $trimmed . $ellipsis;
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
        $thickness = max(2, intdiv($side, 6));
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
