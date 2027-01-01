<?php
declare(strict_types=1);

namespace QslMail;

final class Mapping
{
    private const BAND_MHZ = [
        '2190m' => '0.137',
        '630m' => '0.475',
        '560m' => '0.501',
        '160m' => '1.8',
        '80m' => '3.5',
        '60m' => '5',
        '40m' => '7',
        '30m' => '10',
        '20m' => '14',
        '17m' => '18',
        '15m' => '21',
        '12m' => '24',
        '10m' => '28',
        '8m' => '40',
        '6m' => '50',
        '5m' => '56',
        '4m' => '70',
        '2m' => '144',
        '1.25m' => '222',
        '70cm' => '432',
        '33cm' => '902',
        '23cm' => '1296',
        '13cm' => '2300',
        '9cm' => '3400',
        '6cm' => '5650',
        '3cm' => '10000',
    ];

    public static function text(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        return trim((string) $value);
    }

    /** @return array{0:string,1:string} */
    public static function parseQsoDatetime(mixed $qsoDate): array
    {
        $raw = str_replace('T', ' ', self::text($qsoDate));
        if ($raw === '') {
            return ['', ''];
        }
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $fmt) {
            $slice = $fmt === 'Y-m-d' ? substr($raw, 0, 10) : substr($raw, 0, 19);
            $parsed = \DateTimeImmutable::createFromFormat('!' . $fmt, $slice);
            if ($parsed instanceof \DateTimeImmutable) {
                return [
                    $parsed->format('Y-m-d'),
                    $fmt === 'Y-m-d' ? '' : $parsed->format('H:i'),
                ];
            }
        }
        if (str_contains($raw, ' ')) {
            [$date, $time] = explode(' ', $raw, 2);
            return [$date, substr($time, 0, 5)];
        }
        return [$raw, ''];
    }

    public static function formatBandMhz(mixed $freq, mixed $band): string
    {
        $rawFreq = str_replace(',', '.', self::text($freq));
        if ($rawFreq !== '' && is_numeric($rawFreq)) {
            $number = (float) $rawFreq;
            if ($number > 0) {
                $mhz = $number >= 1000 ? $number / 1_000_000 : $number;
                return rtrim(rtrim(sprintf('%.6F', $mhz), '0'), '.');
            }
        }
        $bandKey = strtolower(self::text($band));
        return self::BAND_MHZ[$bandKey] ?? self::text($band);
    }

    /**
     * Band name for the card layout, for example 20m.
     * Uses the logged band; if that is empty, derives the band from the frequency.
     */
    public static function cardBand(mixed $band, mixed $freq = ''): string
    {
        $text = self::text($band);
        if ($text !== '') {
            return $text;
        }
        $rawFreq = str_replace(',', '.', self::bandOnCard($freq));
        if ($rawFreq === '') {
            return '';
        }
        if (preg_match('/^\d+(?:\.\d+)?(?:m|cm|mm)$/i', $rawFreq) === 1) {
            return strtolower($rawFreq);
        }
        $mhz = self::formatBandMhz($rawFreq, '');
        if ($mhz === '' || !is_numeric($mhz)) {
            return '';
        }
        return QslRequest::bandFor((float) $mhz);
    }

    /** Band value for the QSL card, without a trailing MHz unit. Other text stays unchanged. */
    public static function bandOnCard(mixed $band): string
    {
        $text = self::text($band);
        if ($text === '') {
            return '';
        }
        $stripped = preg_replace('/\s*mhz$/iu', '', $text);
        return is_string($stripped) ? trim($stripped) : $text;
    }

    public static function qslAlreadyReceived(array $qso): bool
    {
        return in_array(strtoupper(self::text($qso['qsl_rcvd'] ?? '')), ['Y', 'V'], true);
    }

    /** One line of text without control characters, bidi overrides or invalid UTF-8. */
    public static function normalizeQth(string $value): string
    {
        if (preg_match('//u', $value) !== 1) {
            $value = function_exists('mb_scrub') ? mb_scrub($value, 'UTF-8') : (string) preg_replace('/[^\x20-\x7e]/', '', $value);
        }
        $value = (string) preg_replace('/[\s\x{85}\x{2028}\x{2029}]+/u', ' ', $value);
        $value = (string) preg_replace('/[\p{Cc}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $value);
        return trim((string) preg_replace('/ {2,}/', ' ', $value));
    }

    public static function normalizeComment(mixed $value): string
    {
        $text = self::text($value);
        if ($text === '') {
            return '';
        }
        $collapsed = preg_replace('/\s+/u', ' ', $text);
        return is_string($collapsed) ? trim($collapsed) : $text;
    }

    /** @return array{first_name:string,last_name:string} */
    public static function extractSeparateNames(?array $source): array
    {
        if ($source === null) {
            return ['first_name' => '', 'last_name' => ''];
        }
        $first = self::text($source['first_name'] ?? ($source['fname'] ?? ''));
        $last = self::text($source['last_name'] ?? ($source['name_last'] ?? ''));
        return [
            'first_name' => $first,
            'last_name' => $last,
        ];
    }

    /** PSE QSL and TNX QSL exclude each other; when both arrive set, TNX QSL wins. */
    public static function exclusiveTicks(array $fields): array
    {
        if (!empty($fields['pse_qsl']) && !empty($fields['tnx_qsl'])) {
            $fields['pse_qsl'] = false;
        }
        return $fields;
    }

    public static function cardFields(array $qso, array $station, ?array $options = null, ?array $contact = null): array
    {
        [$dateUtc, $timeUtc] = self::parseQsoDatetime($qso['qso_date'] ?? '');
        $received = self::qslAlreadyReceived($qso);
        $mode = self::text($qso['submode'] ?? '') ?: self::text($qso['mode'] ?? '');
        $pseGiven = isset($options['pse_qsl']) ? (bool) $options['pse_qsl'] : null;
        $tnxGiven = isset($options['tnx_qsl']) ? (bool) $options['tnx_qsl'] : null;
        $pseQsl = $pseGiven ?? (!$received && $tnxGiven !== true);
        $tnxQsl = $tnxGiven ?? ($received && $pseGiven !== true);
        $pseQsl = $pseQsl && !$tnxQsl;
        $comment = ($options !== null && isset($options['comment'])) ? self::normalizeComment($options['comment']) : '';
        $qsoNames = self::extractSeparateNames($qso);
        $contactNames = self::extractSeparateNames($contact);
        $firstName = $contactNames['first_name'] !== '' ? $contactNames['first_name'] : $qsoNames['first_name'];
        $lastName = $contactNames['last_name'] !== '' ? $contactNames['last_name'] : $qsoNames['last_name'];
        return [
            'to_radio' => strtoupper(self::text($qso['call'] ?? '')),
            'first_name' => $firstName,
            'last_name' => $lastName,
            'full_name' => self::text($qso['name'] ?? ''),
            'via' => self::text($qso['qsl_via'] ?? ''),
            'date_utc' => $dateUtc,
            'time_utc' => $timeUtc,
            'band' => self::cardBand($qso['band'] ?? '', $qso['freq'] ?? ''),
            'band_mhz' => self::formatBandMhz($qso['freq'] ?? '', $qso['band'] ?? ''),
            'mode' => strtoupper($mode),
            'rst' => self::text($qso['rst_sent'] ?? ''),
            'pse_qsl' => $pseQsl,
            'tnx_qsl' => $tnxQsl,
            'comment' => $comment,
            'station_callsign' => strtoupper(self::text($station['callsign'] ?? '')),
            'station_city' => self::text($station['city'] ?? ''),
            'station_gridsquare' => strtoupper(self::text($station['gridsquare'] ?? '')),
            'station_country' => self::text($station['country'] ?? ''),
        ];
    }
}
