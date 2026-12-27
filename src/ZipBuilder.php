<?php
declare(strict_types=1);

namespace QslMail;

final class ZipBuilder
{
    /**
     * Builds a standards-compliant uncompressed (STORE) ZIP archive in memory.
     *
     * @param list<array{name:string,content:string}> $entries
     */
    public static function build(array $entries, ?int $timestamp = null): string
    {
        $dosTime = self::dosDateTime($timestamp ?? time());
        $localData = '';
        $centralDir = '';
        $offset = 0;
        $count = 0;

        foreach ($entries as $entry) {
            $name = ltrim(str_replace('\\', '/', $entry['name']), '/');
            if ($name === '') {
                continue;
            }
            $content = $entry['content'];
            $size = strlen($content);
            $crc = crc32($content) & 0xffffffff;
            $nameLen = strlen($name);

            $localHeader = pack(
                'VvvvvvVVVvv',
                0x04034b50, // local file header signature
                20,         // version needed to extract (2.0)
                0x0800,     // UTF-8 filename flag
                0,          // compression method: STORE
                $dosTime['time'],
                $dosTime['date'],
                $crc,
                $size,
                $size,
                $nameLen,
                0           // extra field length
            );
            $localData .= $localHeader . $name . $content;

            $centralHeader = pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50, // central file header signature
                20,         // version made by
                20,         // version needed to extract
                0x0800,     // UTF-8 filename flag
                0,          // compression method: STORE
                $dosTime['time'],
                $dosTime['date'],
                $crc,
                $size,
                $size,
                $nameLen,
                0,          // extra field length
                0,          // file comment length
                0,          // disk number start
                0,          // internal file attributes
                0,          // external file attributes
                $offset     // relative offset of local header
            );
            $centralDir .= $centralHeader . $name;

            $offset += strlen($localHeader) + $nameLen + $size;
            $count++;
        }

        $eocd = pack(
            'VvvvvVVv',
            0x06054b50,          // end of central dir signature
            0,                   // number of this disk
            0,                   // disk with start of central directory
            $count,              // entries on this disk
            $count,              // total entries
            strlen($centralDir), // size of central directory
            $offset,             // offset of start of central directory
            0                    // comment length
        );

        return $localData . $centralDir . $eocd;
    }

    /** @return array{date:int,time:int} */
    private static function dosDateTime(int $timestamp): array
    {
        $parts = getdate($timestamp);
        $year = max(1980, min(2107, (int) ($parts['year'] ?? 1980)));
        $month = (int) ($parts['mon'] ?? 1);
        $day = (int) ($parts['mday'] ?? 1);
        $hour = (int) ($parts['hours'] ?? 0);
        $minute = (int) ($parts['minutes'] ?? 0);
        $second = (int) floor(((int) ($parts['seconds'] ?? 0)) / 2);

        return [
            'date' => (($year - 1980) << 9) | ($month << 5) | $day,
            'time' => ($hour << 11) | ($minute << 5) | $second,
        ];
    }
}
