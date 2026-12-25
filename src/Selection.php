<?php
declare(strict_types=1);

namespace QslMail;

final class Selection
{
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
}
