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
    public const DEFAULT_FONT = 'mono';
    public const DEFAULT_SIZE = 9;
    /** Printed mark for a set PSE QSL or TNX QSL tick. One character, not the field name. */
    public const MARK = '×';
    private const DPI = 150;

    /** @var array<string, string> field key => German label */
    public const FIELDS = [
        'call' => 'Rufzeichen',
        'date' => 'Datum (UTC)',
        'time' => 'Time (UTC)',
        'band' => 'Band',
        'freq' => 'Frequenz',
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
            throw new \InvalidArgumentException(I18n::t('layout.invalid'));
        }
        $items = $raw['elements'] ?? null;
        if (!is_array($items)) {
            throw new \InvalidArgumentException(I18n::t('layout.no_elements'));
        }
        if (count($items) > self::MAX_ELEMENTS) {
            throw new \InvalidArgumentException(I18n::t('layout.too_many', self::MAX_ELEMENTS));
        }
        $elements = [];
        foreach (array_values($items) as $index => $item) {
            if (!is_array($item)) {
                throw new \InvalidArgumentException(I18n::t('layout.bad_element'));
            }
            $elements[] = self::element($item, $index);
        }
        return ['elements' => $elements];
    }

    public static function encode(array $layout): string
    {
        return json_encode(self::normalize($layout), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Shipped default layout for a standard card file, or null when the file has none.
     * Looked up by file name in the cards folder, then in assets/karten/kartenlayouts.json.
     *
     * @return array{elements: list<array<string, mixed>>}|null
     */
    public static function bundledFor(string $fileName, string $cardsDir = ''): ?array
    {
        $file = strtolower(basename($fileName));
        if ($file === '' || $file === '.' || $file === '..') {
            return null;
        }
        $dirs = [];
        if ($cardsDir !== '') {
            $dirs[] = $cardsDir;
        }
        $shipped = QSLMAIL_ROOT . '/assets/karten';
        if (!in_array($shipped, $dirs, true)) {
            $dirs[] = $shipped;
        }
        foreach ($dirs as $dir) {
            $layouts = self::bundledLayouts($dir);
            if (isset($layouts[$file])) {
                return $layouts[$file];
            }
        }
        return null;
    }

    /** Shipped logo that belongs to the shipped layout of a standard card, or null. */
    public static function bundledLogoFor(string $fileName, string $cardsDir = ''): ?string
    {
        $file = strtolower(basename($fileName));
        if ($file === '' || $file === '.' || $file === '..') {
            return null;
        }
        foreach (array_unique(array_filter([$cardsDir, QSLMAIL_ROOT . '/assets/karten'])) as $dir) {
            if (isset(self::bundledLayouts($dir)[$file])) {
                return self::bundledLogos($dir)[$file] ?? null;
            }
        }
        return null;
    }

    /** @return array<string, string> */
    private static function bundledLogos(string $cardsDir): array
    {
        $raw = json_decode((string) @file_get_contents(rtrim($cardsDir, '/') . '/kartenlayouts.json'), true);
        $logos = [];
        foreach (is_array($raw) && is_array($raw['cards'] ?? null) ? $raw['cards'] : [] as $entry) {
            if (!is_array($entry) || !is_string($entry['file'] ?? null) || !is_string($entry['logo'] ?? null)) {
                continue;
            }
            if (preg_match('~^logos/([^/\\\\]+\.png)$~i', $entry['logo'], $match) !== 1) {
                continue;
            }
            $path = rtrim($cardsDir, '/') . '/logos/' . $match[1];
            $info = is_file($path) && !is_link($path) ? @getimagesize($path) : false;
            if ($info !== false && $info[2] === IMAGETYPE_PNG && $info[0] <= 2000 && $info[1] <= 2000) {
                $logos[strtolower($entry['file'])] = $path;
            }
        }
        return $logos;
    }

    /** @return array<string, array{elements: list<array<string, mixed>>}> */
    private static function bundledLayouts(string $cardsDir): array
    {
        static $cache = [];
        $path = rtrim($cardsDir, '/') . '/kartenlayouts.json';
        $stamp = is_file($path) ? (string) filemtime($path) . ':' . (string) filesize($path) : '';
        $key = $path . ':' . $stamp;
        if (isset($cache[$key])) {
            return $cache[$key];
        }
        $layouts = [];
        if ($stamp !== '') {
            $raw = json_decode((string) file_get_contents($path), true);
            if (is_array($raw) && is_array($raw['cards'] ?? null)) {
                foreach ($raw['cards'] as $entry) {
                    if (!is_array($entry) || !isset($entry['layout'])) {
                        continue;
                    }
                    $name = strtolower(basename((string) ($entry['file'] ?? '')));
                    if ($name === '' || $name !== strtolower((string) ($entry['file'] ?? ''))) {
                        continue;
                    }
                    try {
                        $layouts[$name] = self::normalize($entry['layout']);
                    } catch (\InvalidArgumentException) {
                        continue;
                    }
                }
            }
        }
        $cache[$key] = $layouts;
        return $layouts;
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
        $band = Mapping::cardBand($fields['band'] ?? $qso['band'] ?? '', $qso['freq'] ?? $fields['band_mhz'] ?? '');
        $freq = trim((string) ($fields['band_mhz'] ?? ''));
        if ($freq === '') {
            $freq = Mapping::formatBandMhz($qso['freq'] ?? '', $qso['band'] ?? '');
        }
        return [
            'call' => strtoupper(trim((string) ($fields['to_radio'] ?? ''))),
            'date' => trim((string) ($fields['date_utc'] ?? '')),
            'time' => trim((string) ($fields['time_utc'] ?? '')),
            'band' => $band,
            'freq' => Mapping::bandOnCard($freq),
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
            'pse_qsl' => !empty($fields['pse_qsl']) && (empty($fields['tnx_qsl'])) ? self::MARK : '',
            'tnx_qsl' => !empty($fields['tnx_qsl']) ? self::MARK : '',
            'comment' => Mapping::normalizeComment($fields['comment'] ?? ''),
        ];
    }

    /** Choices in the card designer => whether TNX QSL is marked instead of PSE QSL. */
    public const SAMPLES = ['beispiel' => false, 'beispiel-tnx' => true];

    /**
     * Fictional record that fills every field in the card designer. It exists only in memory.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} card fields and QSO
     */
    public static function sample(?array $station = null, bool $tnx = false): array
    {
        $fields = MailTemplates::sampleFields($station);
        $defaults = MailTemplates::sampleFields();
        foreach (['station_callsign', 'station_city', 'station_gridsquare', 'station_country'] as $name) {
            if (trim((string) $fields[$name]) === '') {
                $fields[$name] = $defaults[$name];
            }
        }
        $fields['first_name'] = 'Max';
        $fields['last_name'] = 'Mustermann';
        $fields['full_name'] = 'Max Mustermann';
        $fields['mode'] = 'CW';
        $fields['band_mhz'] = '7.025';
        $fields['rst'] = '599';
        $fields['comment'] = 'Tnx QSO, 73!';
        $fields['pse_qsl'] = !$tnx;
        $fields['tnx_qsl'] = $tnx;
        return [$fields, ['call' => $fields['to_radio'], 'rst_rcvd' => '579', 'qth' => 'Hamburg', 'gridsquare' => 'JO53AN']];
    }

    public static function textOf(array $element, array $values): string
    {
        if (($element['type'] ?? '') === 'logo') {
            return '';
        }
        if (($element['type'] ?? '') === 'text') {
            return (string) ($element['text'] ?? '');
        }
        $key = (string) ($element['field'] ?? '');
        return (string) ($values[$key] ?? '');
    }

    public static function hasLogo(array $layout): bool
    {
        foreach ($layout['elements'] ?? [] as $element) {
            if (is_array($element) && ($element['type'] ?? '') === 'logo') {
                return true;
            }
        }
        return false;
    }

    public static function isMark(string $field): bool
    {
        return $field === 'pse_qsl' || $field === 'tnx_qsl';
    }

    /**
     * Existing PSE/TNX placements keep their position and take the width of one character
     * at the layout font size. Other elements stay unchanged.
     *
     * @param array{elements?: list<array<string, mixed>>} $layout
     * @return array{elements: list<array<string, mixed>>}
     */
    public static function fitMarks(array $layout, int $cardWidth): array
    {
        $elements = [];
        foreach ($layout['elements'] ?? [] as $element) {
            if (!is_array($element)) {
                continue;
            }
            if (($element['type'] ?? '') === 'field' && self::isMark((string) ($element['field'] ?? ''))) {
                $element['w'] = self::markWidth($element, $cardWidth);
            }
            $elements[] = $element;
        }
        return ['elements' => $elements];
    }

    /** Width of the cross as a fraction of the card, matching the element font size. */
    public static function markWidth(array $element, int $cardWidth): float
    {
        $sizePx = max(6, (int) round(((int) ($element['size'] ?? self::DEFAULT_SIZE)) * self::DPI / 72));
        $glyph = $sizePx;
        $font = self::fontFile((string) ($element['font'] ?? self::DEFAULT_FONT), !empty($element['bold']));
        if (is_string($font) && function_exists('imagettfbbox')) {
            $bbox = imagettfbbox($sizePx, 0, $font, self::MARK);
            if (is_array($bbox)) {
                $glyph = max(1, abs($bbox[2] - $bbox[0]));
            }
        }
        $fraction = $glyph / max(1, $cardWidth);
        return round(min(1.0, max(0.01, $fraction)), 4);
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
        if ($type === 'logo') {
            $id = trim((string) ($item['id'] ?? ''));
            if ($id === '' || preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id) !== 1) {
                $id = 'e' . ($index + 1);
            }
            return [
                'id' => $id,
                'type' => 'logo',
                'field' => '',
                'text' => '',
                'x' => self::fraction($item['x'] ?? 0, 'x'),
                'y' => self::fraction($item['y'] ?? 0, 'y'),
                'w' => self::width($item['w'] ?? 0.18),
                'font' => self::DEFAULT_FONT,
                'size' => self::DEFAULT_SIZE,
                'bold' => false,
                'color' => '#0c1c5c',
                'align' => 'left',
            ];
        }
        if ($type !== 'field' && $type !== 'text') {
            throw new \InvalidArgumentException(I18n::t('layout.bad_type'));
        }
        $field = (string) ($item['field'] ?? '');
        $text = trim((string) ($item['text'] ?? ''));
        if ($type === 'field' && !isset(self::FIELDS[$field])) {
            throw new \InvalidArgumentException(I18n::t('layout.unknown_field'));
        }
        if ($type === 'text') {
            if ($text === '') {
                throw new \InvalidArgumentException(I18n::t('layout.empty_text'));
            }
            if (function_exists('mb_strlen') ? mb_strlen($text) > self::MAX_TEXT : strlen($text) > self::MAX_TEXT) {
                throw new \InvalidArgumentException(I18n::t('layout.text_long', self::MAX_TEXT));
            }
            $field = '';
        } else {
            $text = '';
        }
        $font = (string) ($item['font'] ?? self::DEFAULT_FONT);
        if (!isset(self::FONTS[$font])) {
            throw new \InvalidArgumentException(I18n::t('layout.bad_font'));
        }
        $align = (string) ($item['align'] ?? 'left');
        if (!in_array($align, self::ALIGNS, true)) {
            throw new \InvalidArgumentException(I18n::t('layout.bad_align'));
        }
        $color = strtolower(trim((string) ($item['color'] ?? '#0c1c5c')));
        if (preg_match('/^#[0-9a-f]{6}$/', $color) !== 1) {
            throw new \InvalidArgumentException(I18n::t('layout.bad_color'));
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
            'w' => self::width($item['w'] ?? 0.28, $type === 'field' && self::isMark($field)),
            'font' => $font,
            'size' => self::size($item['size'] ?? self::DEFAULT_SIZE),
            'bold' => !empty($item['bold']),
            'color' => $color,
            'align' => $align,
        ];
    }

    private static function fraction(mixed $value, string $name): float
    {
        if (!is_numeric($value)) {
            throw new \InvalidArgumentException(I18n::t('layout.bad_pos', $name));
        }
        $number = (float) $value;
        if ($number < 0 || $number > 1) {
            throw new \InvalidArgumentException(I18n::t('layout.pos_range', $name));
        }
        return round($number, 4);
    }

    private static function width(mixed $value, bool $mark = false): float
    {
        if (!is_numeric($value)) {
            throw new \InvalidArgumentException(I18n::t('layout.bad_width'));
        }
        $number = (float) $value;
        $min = $mark ? 0.01 : 0.05;
        if ($number < $min || $number > 1) {
            throw new \InvalidArgumentException(I18n::t('layout.width_range'));
        }
        return round($number, 4);
    }

    private static function size(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \InvalidArgumentException(I18n::t('layout.bad_size'));
        }
        $size = (int) round((float) $value);
        if ($size < self::MIN_SIZE || $size > self::MAX_SIZE) {
            throw new \InvalidArgumentException(I18n::t('layout.size_range', self::MIN_SIZE, self::MAX_SIZE));
        }
        return $size;
    }
}
