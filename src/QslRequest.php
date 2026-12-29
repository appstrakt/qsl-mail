<?php
declare(strict_types=1);

namespace QslMail;

/** Input checks and QSO matching for the public request page. */
final class QslRequest
{
    public const FIELDS = ['call', 'target', 'date', 'time', 'freq', 'mode', 'rst', 'email'];
    public const DEFAULT_TOLERANCE = 15;
    public const MAX_TOLERANCE = 120;
    public const SETTING_REQUESTS_ENABLED = 'requests_enabled';
    public const SETTING_REQUEST_TOLERANCE = 'request_tolerance';
    public const SETTING_REQUEST_AUTO = 'request_auto';
    public const STATION_CALLS_TTL = 86400;
    public const STATION_REFRESH_BUDGET = 10;
    public const TICKET_SECONDS = 1800;

    public const STATUS_MATCHED = 'matched';
    public const STATUS_SENDING = 'sending';
    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT = 'sent';
    public const STATUS_REJECTED = 'rejected';

    /** @var array<string, array{0:int,1:int}> limit and window in seconds */
    public const LIMITS = [
        'ip' => [10, 3600],
        'pair' => [10, 86400],
        'target' => [60, 3600],
        'all' => [500, 3600],
        'email' => [5, 86400],
        'account' => [50, 86400],
    ];

    public const MODES = ['SSB', 'USB', 'LSB', 'CW', 'AM', 'FM', 'FT8', 'FT4', 'RTTY', 'PSK31', 'JT65', 'JT9', 'JS8', 'MSK144', 'Q65', 'OLIVIA', 'SSTV', 'DMR', 'C4FM', 'DSTAR', 'M17'];

    private const PHONE = ['SSB', 'USB', 'LSB', 'AM', 'FM', 'PHONE', 'DIGITALVOICE', 'DMR', 'C4FM', 'DSTAR', 'M17', 'FREEDV'];
    private const CW = ['CW', 'PCW'];

    /** ADIF band edges in MHz. @var array<string, array{0:float,1:float}> */
    private const BANDS = [
        '2190m' => [0.1357, 0.1378], '630m' => [0.472, 0.479], '560m' => [0.501, 0.504],
        '160m' => [1.8, 2.0], '80m' => [3.5, 4.0], '60m' => [5.06, 5.45], '40m' => [7.0, 7.3],
        '30m' => [10.1, 10.15], '20m' => [14.0, 14.35], '17m' => [18.068, 18.168], '15m' => [21.0, 21.45],
        '12m' => [24.89, 24.99], '10m' => [28.0, 29.7], '8m' => [40.0, 45.0], '6m' => [50.0, 54.0],
        '5m' => [54.000001, 69.9], '4m' => [70.0, 71.0], '2m' => [144.0, 148.0], '1.25m' => [222.0, 225.0],
        '70cm' => [420.0, 450.0], '33cm' => [902.0, 928.0], '23cm' => [1240.0, 1300.0], '13cm' => [2300.0, 2450.0],
        '9cm' => [3300.0, 3500.0], '6cm' => [5650.0, 5925.0], '3cm' => [10000.0, 10500.0], '1.25cm' => [24000.0, 24250.0],
        '6mm' => [47000.0, 47200.0], '4mm' => [75500.0, 81000.0], '2.5mm' => [119980.0, 123000.0],
        '2mm' => [134000.0, 149000.0], '1mm' => [241000.0, 250000.0],
    ];

    public static function callsign(mixed $value): string
    {
        return is_string($value) ? strtoupper(trim($value)) : '';
    }

    public static function validCallsign(string $call): bool
    {
        return preg_match('#^[A-Z0-9]{1,10}(?:/[A-Z0-9]{1,10}){0,2}$#', $call) === 1
            && strlen($call) >= 3 && strlen($call) <= 30 && preg_match('/\d/', $call) === 1 && preg_match('/[A-Z]/', $call) === 1;
    }

    /** @return array<string, string> */
    public static function input(array $post): array
    {
        $out = [];
        foreach (self::FIELDS as $field) {
            $value = is_string($post[$field] ?? null) ? trim($post[$field]) : '';
            $out[$field] = substr($value, 0, 254);
        }
        return $out;
    }

    /**
     * @param array<string, string> $in
     * @return array{0:?array<string, mixed>,1:string} normalized request, or the first invalid field
     */
    public static function validate(array $in, ?int $now = null): array
    {
        foreach (self::FIELDS as $field) {
            if (($in[$field] ?? '') === '') {
                return [null, 'missing'];
            }
        }
        $call = self::callsign($in['call']);
        $target = self::callsign($in['target']);
        if (!self::validCallsign($call)) {
            return [null, 'call'];
        }
        if (!self::validCallsign($target)) {
            return [null, 'target'];
        }
        if (!self::validDate($in['date'])) {
            return [null, 'date'];
        }
        if (preg_match('/^([01]\d|2[0-3]):?([0-5]\d)(?::[0-5]\d)?$/', $in['time'], $m) !== 1) {
            return [null, 'time'];
        }
        $time = $m[1] . ':' . $m[2];
        $at = (int) strtotime($in['date'] . ' ' . $time . ':00 UTC');
        if ($at > ($now ?? time()) + 86400) {
            return [null, 'date'];
        }
        $freq = self::parseFrequency($in['freq']);
        if ($freq === null) {
            return [null, 'freq'];
        }
        $mode = strtoupper(str_replace([' ', '-', '_'], '', $in['mode']));
        if (preg_match('/^[A-Z0-9]{2,12}$/', $mode) !== 1) {
            return [null, 'mode'];
        }
        $rst = strtoupper(str_replace(' ', '', $in['rst']));
        if (preg_match('/^[+\-]?[0-9A-Z]{1,6}$/', $rst) !== 1) {
            return [null, 'rst'];
        }
        $email = $in['email'];
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false || EmailResolve::normalizeEmail($email) === null) {
            return [null, 'email'];
        }
        return [[
            'call' => $call, 'target' => $target, 'date' => $in['date'], 'time' => $time, 'at' => $at,
            'freq' => $freq['label'], 'band' => $freq['band'], 'mhz' => $freq['mhz'],
            'mode' => $mode, 'rst' => $rst, 'email' => $email,
        ], ''];
    }

    private static function validDate(string $date): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) === 1
            && (int) $m[1] >= 1900 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** @return array{label:string,band:string,mhz:float}|null */
    public static function parseFrequency(string $raw): ?array
    {
        $text = strtolower(str_replace([' ', ','], ['', '.'], $raw));
        if (isset(self::BANDS[$text])) {
            return ['label' => $text, 'band' => $text, 'mhz' => self::BANDS[$text][0]];
        }
        if (preg_match('/^(\d{1,9}(?:\.\d{1,6})?)(mhz|khz)?$/', $text, $m) !== 1) {
            return null;
        }
        $value = (float) $m[1];
        $unit = $m[2] ?? '';
        $mhz = $unit === 'khz' ? $value / 1000 : $value;
        $band = self::bandFor($mhz);
        if ($band === '' && $unit === '' && $value >= 1000 && self::bandFor($value / 1000) !== '') {
            $mhz = $value / 1000;
            $band = self::bandFor($mhz);
        }
        if ($band === '') {
            return null;
        }
        return ['label' => rtrim(rtrim(sprintf('%.6F', $mhz), '0'), '.') . ' MHz', 'band' => $band, 'mhz' => $mhz];
    }

    public static function bandFor(float $mhz): string
    {
        foreach (self::BANDS as $band => [$low, $high]) {
            if ($mhz >= $low && $mhz <= $high) {
                return $band;
            }
        }
        return '';
    }

    /** Wavelog API v2 reports Hz; small numbers are MHz. */
    private static function loggedMhz(mixed $freq): float
    {
        $raw = str_replace(',', '.', Mapping::text($freq));
        if (!is_numeric($raw) || (float) $raw <= 0) {
            return 0.0;
        }
        return (float) $raw >= 100000 ? (float) $raw / 1_000_000 : (float) $raw;
    }

    public static function modeGroup(string $mode): string
    {
        $mode = strtoupper(str_replace([' ', '-', '_'], '', $mode));
        return match (true) {
            $mode === '' => '',
            in_array($mode, self::CW, true) => 'CW',
            in_array($mode, self::PHONE, true) => 'PHONE',
            default => 'DATA',
        };
    }

    private static function loggedAt(mixed $value): ?int
    {
        [$date, $time] = Mapping::parseQsoDatetime($value);
        if (!self::validDate($date) || preg_match('/^\d{2}:\d{2}$/', $time) !== 1) {
            return null;
        }
        $at = strtotime($date . ' ' . $time . ':00 UTC');
        return $at === false ? null : $at;
    }

    /**
     * Seconds between request and logged QSO, or null when they do not match. Frequency is compared
     * by band and mode by group; a field the log lacks is skipped. RST is never compared.
     */
    public static function distance(array $request, array $qso, int $toleranceMinutes): ?int
    {
        if (self::callsign($qso['call'] ?? null) !== $request['call']) {
            return null;
        }
        $at = self::loggedAt($qso['qso_date'] ?? '');
        if ($at === null) {
            return null;
        }
        $distance = abs($at - (int) $request['at']);
        if ($distance > $toleranceMinutes * 60) {
            return null;
        }
        if (!self::bandMatches($request, $qso)) {
            return null;
        }
        $group = self::modeGroup(Mapping::text($qso['mode'] ?? '') ?: Mapping::text($qso['submode'] ?? ''));
        if ($group !== '' && $group !== self::modeGroup((string) $request['mode'])) {
            return null;
        }
        return $distance;
    }

    private static function bandMatches(array $request, array $qso): bool
    {
        $band = strtolower(Mapping::text($qso['band'] ?? ''));
        $mhz = self::loggedMhz($qso['freq'] ?? '');
        if ($band === 'sat') {
            return true;
        }
        if (!isset(self::BANDS[$band])) {
            $band = self::bandFor($mhz);
        }
        if ($band === '') {
            return $mhz <= 0 || abs($mhz - (float) $request['mhz']) <= $mhz * 0.01;
        }
        if ($band === $request['band']) {
            return true;
        }
        // Cross-band operation: the requester may name the other side's frequency.
        $rx = strtolower(Mapping::text($qso['band_rx'] ?? ''));
        if (!isset(self::BANDS[$rx])) {
            $rx = self::bandFor(self::loggedMhz($qso['freq_rx'] ?? ''));
        }
        return $rx === $request['band'];
    }

    /** IPv6 clients are grouped by their /64 network. */
    public static function clientKey(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 16) {
            if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
                return (string) inet_ntop(substr($packed, 12));
            }
            return bin2hex(substr($packed, 0, 8)) . '::/64';
        }
        return $ip;
    }

    public static function imageExtension(string $bytes): string
    {
        return match (true) {
            str_starts_with($bytes, "\x89PNG") => 'png',
            str_starts_with($bytes, "\xff\xd8") => 'jpg',
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'webp',
            default => '',
        };
    }
}
