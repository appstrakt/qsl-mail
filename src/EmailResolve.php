<?php
declare(strict_types=1);

namespace QslMail;

final class EmailResolve
{
    public static function normalizeEmail(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '' || !preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $text)) {
            return null;
        }
        return $text;
    }

    /**
     * Reihenfolge: QSO-Feld email, dann QRZ, dann HamQTH.
     *
     * @param callable(string):(?string)|null $qrzLookup
     * @param callable(string):(?string)|null $hamqthLookup
     * @return array{0:?string,1:?string}
     */
    public static function resolve(array $qso, ?callable $qrzLookup = null, ?callable $hamqthLookup = null): array
    {
        $stored = self::normalizeEmail($qso['email'] ?? null);
        if ($stored !== null) {
            return [$stored, 'qso'];
        }
        $call = trim((string) ($qso['call'] ?? ''));
        if ($call === '') {
            return [null, null];
        }
        if ($qrzLookup !== null) {
            $found = self::normalizeEmail($qrzLookup($call));
            if ($found !== null) {
                return [$found, 'qrz'];
            }
        }
        if ($hamqthLookup !== null) {
            $found = self::normalizeEmail($hamqthLookup($call));
            if ($found !== null) {
                return [$found, 'hamqth'];
            }
        }
        return [null, null];
    }
}
