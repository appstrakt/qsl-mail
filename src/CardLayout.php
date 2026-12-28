<?php
declare(strict_types=1);

namespace QslMail;

/**
 * Placement of QSO data, free text and the own call sign on one card design.
 * Coordinates are fractions of the card (0..1). Font size is in points; rendering
 * converts points to pixels at the card's 150 dpi, matching the Wavelog designer idea
 * of placing fields, but on DIN A6 instead of a 5.5 × 3.5 inch postcard.
 */
final class CardLayout
{
    public const MAX_ELEMENTS = 80;
    public const MAX_TEXT = 200;
    public const MIN_SIZE = 6;
    public const MAX_SIZE = 48;

    /** @var array<string, string> field key => German label */
    public const FIELDS = [
        'call' => 'Rufzeichen',
        'date' => 'Datum',
        'time' => 'UTC',
        'band' => 'Band',
        'mode' => 'Modus',
        'rst_sent' => 'RST gesendet',
        'rst_rcvd' => 'RST empfangen',
        'name' => 'Name',
        'qth' => 'QTH',
        'grid' => 'Locator',
        'my_call' => 'Eigenes Rufzeichen',
        'my_qth' => 'Eigenes QTH',
        'my_grid' => 'Eigener Locator',
        'my_country' => 'Eigenes Land',
        'pse_qsl' => 'PSE QSL',
        'tnx_qsl' => 'TNX QSL',
        'comment' => 'Kommentar',
    ];

    public const FONTS = [
        'sans' => 'Sans',
        'serif' => 'Serif',
        'mono' => 'Mono',
    ];

    public const ALIGNS = ['left', 'center', 'right'];

    /**
     * @return array{elements: list<array<string, mixed>>}
     * @throws \InvalidArgumentException
     */
    public static function normalize(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw)) {
            throw new \InvalidArgumentException('Das Layout ist ungültig.');
        }
        $items = $raw['elements'] ?? null;
        if (!is_array($items)) {
            throw new \InvalidArgumentException('Das Layout enthält keine Elemente.');
        }
        if (count($items) > self::MAX_ELEMENTS) {
            throw new \InvalidArgumentException('Ein Layout darf höchstens ' . self::MAX_ELEMENTS . ' Elemente haben.');
        }
        $elements = [];
        foreach (array_values($items) as $index => $item) {
            if (!is_array($item)) {
                throw new \InvalidArgumentException('Ein Layout-Element ist ungültig.');
            }
            $elements[] = self::element($item, $index);
        }
        return ['elements' => $elements];
    }

    public static function encode(array $layout): string
    {
        return json_encode(self::normalize($layout), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @return array{elements: list<array<string, mixed>>}|null */
    public static function decode(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }
        try {
            return self::normalize($json);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Values a layout can print for one QSO. Missing optional QSO data stays empty and is not drawn.
     *
     * @param array<string, mixed> $fields card fields from Mapping::cardFields
     * @param array<string, mixed> $qso raw QSO, used for RST received, QTH and locator when Wavelog sent them
     * @return array<string, string>
     */
    public static function values(array $fields, array $qso = []): array
    {
        $name = trim(trim((string) ($fields['first_name'] ?? '')) . ' ' . trim((string) ($fields['last_name'] ?? '')));
        if ($name === '') {
            $name = trim((string) ($fields['full_name'] ?? ''));
        }
        $band = trim((string) ($fields['band_mhz'] ?? ''));
        return [
            'call' => strtoupper(trim((string) ($fields['to_radio'] ?? ''))),
            'date' => trim((string) ($fields['date_utc'] ?? '')),
            'time' => trim((string) ($fields['time_utc'] ?? '')),
            'band' => $band !== '' ? $band . ' MHz' : '',
            'mode' => strtoupper(trim((string) ($fields['mode'] ?? ''))),
            'rst_sent' => trim((string) ($fields['rst'] ?? '')),
            'rst_rcvd' => trim(Mapping::text($qso['rst_rcvd'] ?? '')),
            'name' => $name,
            'qth' => trim(Mapping::text($qso['qth'] ?? $qso['city'] ?? '')),
            'grid' => strtoupper(trim(Mapping::text($qso['gridsquare'] ?? ''))),
            'my_call' => strtoupper(trim((string) ($fields['station_callsign'] ?? ''))),
            'my_qth' => trim((string) ($fields['station_city'] ?? '')),
            'my_grid' => strtoupper(trim((string) ($fields['station_gridsquare'] ?? ''))),
            'my_country' => trim((string) ($fields['station_country'] ?? '')),
            'pse_qsl' => !empty($fields['pse_qsl']) ? 'PSE QSL' : '',
            'tnx_qsl' => !empty($fields['tnx_qsl']) ? 'TNX QSL' : '',
            'comment' => Mapping::normalizeComment($fields['comment'] ?? ''),
        ];
    }

    public static function textOf(array $element, array $values): string
    {
        if (($element['type'] ?? '') === 'text') {
            return (string) ($element['text'] ?? '');
        }
        $key = (string) ($element['field'] ?? '');
        return (string) ($values[$key] ?? '');
    }

    public static function fontFile(string $font, bool $bold): ?string
    {
        $family = match ($font) {
            'serif' => 'DejaVuSerif',
            'mono' => 'DejaVuSansMono',
            default => 'DejaVuSans',
        };
        $file = QSLMAIL_ROOT . '/assets/fonts/' . $family . ($bold ? '-Bold' : '') . '.ttf';
        return is_file($file) ? $file : Cards::fontPath();
    }

    /** @return array<string, mixed> */
    private static function element(array $item, int $index): array
    {
        $type = (string) ($item['type'] ?? '');
        if ($type !== 'field' && $type !== 'text') {
            throw new \InvalidArgumentException('Jedes Element ist ein Feld oder ein freier Text.');
        }
        $field = (string) ($item['field'] ?? '');
        $text = trim((string) ($item['text'] ?? ''));
        if ($type === 'field' && !isset(self::FIELDS[$field])) {
            throw new \InvalidArgumentException('Unbekanntes Kartenfeld.');
        }
        if ($type === 'text') {
            if ($text === '') {
                throw new \InvalidArgumentException('Freier Text darf nicht leer sein.');
            }
            if (function_exists('mb_strlen') ? mb_strlen($text) > self::MAX_TEXT : strlen($text) > self::MAX_TEXT) {
                throw new \InvalidArgumentException('Freier Text ist höchstens ' . self::MAX_TEXT . ' Zeichen lang.');
            }
            $field = '';
        } else {
            $text = '';
        }
        $font = (string) ($item['font'] ?? 'sans');
        if (!isset(self::FONTS[$font])) {
            throw new \InvalidArgumentException('Unbekannte Schriftart.');
        }
        $align = (string) ($item['align'] ?? 'left');
        if (!in_array($align, self::ALIGNS, true)) {
            throw new \InvalidArgumentException('Unbekannte Ausrichtung.');
        }
        $color = strtolower(trim((string) ($item['color'] ?? '#0c1c5c')));
        if (preg_match('/^#[0-9a-f]{6}$/', $color) !== 1) {
            throw new \InvalidArgumentException('Die Farbe muss als #rrggbb angegeben sein.');
        }
        $id = trim((string) ($item['id'] ?? ''));
        if ($id === '' || preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id) !== 1) {
            $id = 'e' . ($index + 1);
        }
        return [
            'id' => $id,
            'type' => $type,
            'field' => $field,
            'text' => $text,
            'x' => self::fraction($item['x'] ?? 0, 'x'),
            'y' => self::fraction($item['y'] ?? 0, 'y'),
            'w' => self::width($item['w'] ?? 0.28),
            'font' => $font,
            'size' => self::size($item['size'] ?? 12),
            'bold' => !empty($item['bold']),
            'color' => $color,
            'align' => $align,
        ];
    }

    private static function fraction(mixed $value, string $name): float
    {
        if (!is_numeric($value)) {
            throw new \InvalidArgumentException('Position ' . $name . ' ist ungültig.');
        }
        $number = (float) $value;
        if ($number < 0 || $number > 1) {
            throw new \InvalidArgumentException('Position ' . $name . ' muss auf der Karte liegen.');
        }
        return round($number, 4);
    }

    private static function width(mixed $value): float
    {
        if (!is_numeric($value)) {
            throw new \InvalidArgumentException('Die Breite ist ungültig.');
        }
        $number = (float) $value;
        if ($number < 0.05 || $number > 1) {
            throw new \InvalidArgumentException('Die Breite muss zwischen 5 % und 100 % der Karte liegen.');
        }
        return round($number, 4);
    }

    private static function size(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \InvalidArgumentException('Die Schriftgröße ist ungültig.');
        }
        $size = (int) round((float) $value);
        if ($size < self::MIN_SIZE || $size > self::MAX_SIZE) {
            throw new \InvalidArgumentException('Die Schriftgröße muss zwischen ' . self::MIN_SIZE . ' und ' . self::MAX_SIZE . ' Punkt liegen.');
        }
        return $size;
    }
}
