<?php
declare(strict_types=1);

namespace QslMail;

final class Selection
{
    public const ELECTRONIC_CONFIRMATION_TYPES = ['lotw', 'eqsl', 'clublog', 'qrz'];

    public const ELECTRONIC_CONFIRMATION_FIELDS = [
        'lotw' => 'lotw_qsl_rcvd',
        'eqsl' => 'eqsl_qsl_rcvd',
        'clublog' => 'clublog_qso_download_status',
        'qrz' => 'qrzcom_qso_download_status',
    ];

    public static function qslSentStatus(array $qso): string
    {
        return strtoupper(Mapping::text($qso['qsl_sent'] ?? ''));
    }

    public static function needsQslCard(array $qso): bool
    {
        return !in_array(self::qslSentStatus($qso), ['Y', 'I'], true);
    }

    public static function selectOpenQsos(array $qsos): array
    {
        return array_values(array_filter($qsos, [self::class, 'needsQslCard']));
    }

    public static function normalizeConfirmationType(string $raw): ?string
    {
        $normalized = strtolower(trim($raw));
        return match ($normalized) {
            'lotw' => 'lotw',
            'eqsl' => 'eqsl',
            'clublog', 'club log' => 'clublog',
            'qrz', 'qrz.com' => 'qrz',
            'electronic' => 'electronic',
            default => null,
        };
    }

    /**
     * @param array<int, list<string>> $confirmationsByQso
     * @return list<string>
     */
    public static function electronicConfirmationTypes(array $qso, array $confirmationsByQso = []): array
    {
        $found = [];
        $qsoId = (int) ($qso['id'] ?? 0);
        if ($qsoId > 0 && isset($confirmationsByQso[$qsoId]) && is_array($confirmationsByQso[$qsoId])) {
            foreach ($confirmationsByQso[$qsoId] as $rawType) {
                $type = self::normalizeConfirmationType((string) $rawType);
                if ($type !== null) {
                    $found[$type] = true;
                }
            }
        }
        foreach (self::ELECTRONIC_CONFIRMATION_FIELDS as $type => $field) {
            if (strtoupper(Mapping::text($qso[$field] ?? '')) === 'Y') {
                $found[$type] = true;
            }
        }
        return array_keys($found);
    }

    /** @param array<int, list<string>> $confirmationsByQso */
    public static function isElectronicallyConfirmed(array $qso, array $confirmationsByQso = []): bool
    {
        return self::electronicConfirmationTypes($qso, $confirmationsByQso) !== [];
    }

    /**
     * @param list<array<string, mixed>> $qsos
     * @param array<int, list<string>> $confirmationsByQso
     * @return list<array<string, mixed>>
     */
    public static function excludeElectronicallyConfirmed(array $qsos, array $confirmationsByQso = []): array
    {
        return array_values(array_filter(
            $qsos,
            static fn(array $qso): bool => !self::isElectronicallyConfirmed($qso, $confirmationsByQso),
        ));
    }
}
