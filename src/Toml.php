<?php
declare(strict_types=1);

namespace QslMail;

final class Toml
{
    /** Kleiner Leser für die lokale config.toml. */
    public static function parse(string $text): array
    {
        $data = [];
        $section = null;
        foreach (preg_split("/\r\n|\n|\r/", $text) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/^\[([A-Za-z0-9_]+)\]$/', $line, $match)) {
                $section = $match[1];
                $data[$section] ??= [];
                continue;
            }
            if (!preg_match('/^([A-Za-z0-9_]+)\s*=\s*(.+)$/', $line, $match)) {
                continue;
            }
            $value = self::value(trim($match[2]));
            if ($section === null) {
                $data[$match[1]] = $value;
            } else {
                $data[$section][$match[1]] = $value;
            }
        }
        return $data;
    }

    private static function value(string $raw): mixed
    {
        if (preg_match('/^"(.*)"$/', $raw, $match) || preg_match("/^'(.*)'$/", $raw, $match)) {
            return stripcslashes($match[1]);
        }
        $lower = strtolower($raw);
        if ($lower === 'true') {
            return true;
        }
        if ($lower === 'false') {
            return false;
        }
        if (is_numeric($raw)) {
            return str_contains($raw, '.') ? (float) $raw : (int) $raw;
        }
        return $raw;
    }
}
