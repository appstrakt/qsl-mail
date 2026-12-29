<?php
declare(strict_types=1);

namespace QslMail;

/**
 * Uncompressed ZIP archives on disk, written and read in pieces so that large backups fit in memory.
 * ZIP64 records are added once sizes, offsets or the entry count exceed the classic limits.
 */
final class ZipFile
{
    private const CHUNK = 262144;
    private const MAX32 = 0xFFFFFFFF;
    private const MAX16 = 0xFFFF;

    /**
     * @param array<string, string> $files entry name => path on disk
     * @return array<string, array{size:int,sha256:string}>
     */
    public static function write(string $target, array $files, ?callable $trailer = null, ?int $now = null, int $zip64From = self::MAX32): array
    {
        $out = @fopen($target, 'xb');
        if ($out === false) {
            throw new \RuntimeException('zip write');
        }
        $now ??= time();
        $time = ((int) gmdate('G', $now) << 11) | ((int) gmdate('i', $now) << 5) | intdiv((int) gmdate('s', $now), 2);
        $date = ((max(1980, (int) gmdate('Y', $now)) - 1980) << 9) | ((int) gmdate('n', $now) << 5) | (int) gmdate('j', $now);
        $central = '';
        $offset = 0;
        $count = 0;
        $done = [];
        try {
            $add = static function (string $name, $in) use ($out, $time, $date, $zip64From, &$central, &$offset, &$count, &$done): void {
                $start = $offset;
                self::put($out, str_repeat("\0", 30) . $name);
                $crc = hash_init('crc32b');
                $sha = hash_init('sha256');
                $size = 0;
                while (!feof($in)) {
                    $chunk = fread($in, self::CHUNK);
                    if ($chunk === false) {
                        throw new \RuntimeException('zip read');
                    }
                    if ($chunk === '') {
                        break;
                    }
                    hash_update($crc, $chunk);
                    hash_update($sha, $chunk);
                    self::put($out, $chunk);
                    $size += strlen($chunk);
                }
                if ($size >= self::MAX32) {
                    throw new \RuntimeException('zip entry too large');
                }
                $sum = (int) hexdec(hash_final($crc));
                $done[$name] = ['size' => $size, 'sha256' => hash_final($sha)];
                $end = $start + 30 + strlen($name) + $size;
                fseek($out, $start);
                self::put($out, pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $time, $date, $sum, $size, $size, strlen($name), 0));
                fseek($out, $end);
                $extra = $start >= $zip64From ? pack('vvP', 1, 8, $start) : '';
                $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 45, $extra !== '' ? 45 : 20, 0x0800, 0, $time, $date, $sum, $size, $size,
                    strlen($name), strlen($extra), 0, 0, 0, 0, $extra !== '' ? self::MAX32 : $start) . $name . $extra;
                $offset = $end;
                $count++;
            };
            foreach ($files as $name => $path) {
                $in = @fopen($path, 'rb');
                if ($in === false) {
                    throw new \RuntimeException('zip read');
                }
                try {
                    $add((string) $name, $in);
                } finally {
                    fclose($in);
                }
            }
            if ($trailer !== null) {
                [$name, $content] = $trailer($done);
                $in = fopen('php://temp', 'w+b');
                fwrite($in, $content);
                rewind($in);
                $add($name, $in);
                fclose($in);
            }
            self::put($out, $central);
            $length = strlen($central);
            if ($count >= self::MAX16 || $offset >= $zip64From || $length >= self::MAX32) {
                self::put($out, pack('VPvvVVPPPP', 0x06064b50, 44, 45, 45, 0, 0, $count, $count, $length, $offset));
                self::put($out, pack('VVPV', 0x07064b50, 0, $offset + $length, 1));
            }
            $short = min($count, self::MAX16);
            self::put($out, pack('VvvvvVVv', 0x06054b50, 0, 0, $short, $short, min($length, self::MAX32), min($offset, self::MAX32), 0));
            if (!fflush($out)) {
                throw new \RuntimeException('zip write');
            }
        } finally {
            fclose($out);
        }
        return $done;
    }

    /**
     * Reads the directory of an archive. Throws \UnexpectedValueException with "format", "incomplete" or "compressed".
     *
     * @return array<string, array{offset:int,size:int,crc:int}>
     */
    public static function entries(string $path): array
    {
        $in = @fopen($path, 'rb');
        if ($in === false) {
            throw new \UnexpectedValueException('format');
        }
        try {
            $total = (int) fstat($in)['size'];
            if ($total < 4 || fread($in, 4) !== "PK\x03\x04") {
                throw new \UnexpectedValueException($total >= 4 && self::at($in, 0, 4) === "PK\x05\x06" ? 'incomplete' : 'format');
            }
            $tailStart = max(0, $total - 65557);
            $tail = self::at($in, $tailStart, $total - $tailStart);
            $pos = strrpos($tail, "PK\x05\x06");
            if ($pos === false || strlen($tail) - $pos < 22) {
                throw new \UnexpectedValueException('incomplete');
            }
            $eocd = unpack('vcount/Vlength/Voffset', substr($tail, $pos + 10, 10));
            ['count' => $count, 'length' => $length, 'offset' => $offset] = $eocd;
            $end = $tailStart + $pos;
            if ($end >= 20 && self::at($in, $end - 20, 4) === "PK\x06\x07") {
                $record = unpack('P', self::at($in, $end - 12, 8))[1];
                if ($record < 0 || $record > $end - 76 || self::at($in, $record, 4) !== "PK\x06\x06") {
                    throw new \UnexpectedValueException('incomplete');
                }
                ['count' => $count, 'length' => $length, 'offset' => $offset] = unpack('Pcount/Plength/Poffset', self::at($in, $record + 32, 24));
                $end = $record;
            }
            if ($offset < 0 || $length < 0 || $count < 0 || $offset > $end || $length > $end - $offset || $count > intdiv($length, 46) || $length > 64 * self::CHUNK) {
                throw new \UnexpectedValueException('incomplete');
            }
            $dir = $length > 0 ? self::at($in, $offset, $length) : '';
            $entries = [];
            $at = 0;
            $used = 0;
            for ($i = 0; $i < $count; $i++) {
                if (substr($dir, $at, 4) !== "PK\x01\x02" || strlen($dir) - $at < 46) {
                    throw new \UnexpectedValueException('incomplete');
                }
                $h = unpack('vflags/vmethod/x4/Vcrc/Vpacked/Vsize/vname/vextra/vcomment/x8/Vlocal', substr($dir, $at + 8, 38));
                $name = substr($dir, $at + 46, $h['name']);
                $extra = substr($dir, $at + 46 + $h['name'], $h['extra']);
                $at += 46 + $h['name'] + $h['extra'] + $h['comment'];
                if ($at > $length || isset($entries[$name])) {
                    throw new \UnexpectedValueException('incomplete');
                }
                if ($h['method'] !== 0 || ($h['flags'] & 1) !== 0) {
                    throw new \UnexpectedValueException('compressed');
                }
                $local = $h['local'];
                if ($local === self::MAX32) {
                    if (strlen($extra) < 12 || substr($extra, 0, 4) !== pack('vv', 1, 8)) {
                        throw new \UnexpectedValueException('incomplete');
                    }
                    $local = unpack('P', substr($extra, 4, 8))[1];
                }
                if ($h['packed'] !== $h['size'] || $local < 0 || $local > $offset - 30) {
                    throw new \UnexpectedValueException('incomplete');
                }
                $head = self::at($in, $local, 30);
                $l = unpack('vname/vextra', substr($head, 26, 4));
                $data = $local + 30 + $l['name'] + $l['extra'];
                $used += $h['size'];
                if (substr($head, 0, 4) !== "PK\x03\x04" || $data + $h['size'] > $offset || $used > $offset) {
                    throw new \UnexpectedValueException('incomplete');
                }
                $entries[$name] = ['offset' => $data, 'size' => $h['size'], 'crc' => $h['crc']];
            }
            return $entries;
        } finally {
            fclose($in);
        }
    }

    /**
     * Copies one entry and returns its SHA-256.
     *
     * @param resource $in
     * @param array{offset:int,size:int,crc:int} $entry
     */
    public static function extract($in, array $entry, string $target): string
    {
        $out = @fopen($target, 'xb');
        if ($out === false) {
            throw new \RuntimeException('zip extract');
        }
        try {
            fseek($in, $entry['offset']);
            $crc = hash_init('crc32b');
            $sha = hash_init('sha256');
            $left = $entry['size'];
            while ($left > 0) {
                $chunk = fread($in, min(self::CHUNK, $left));
                if ($chunk === false || $chunk === '') {
                    throw new \UnexpectedValueException('incomplete');
                }
                hash_update($crc, $chunk);
                hash_update($sha, $chunk);
                self::put($out, $chunk);
                $left -= strlen($chunk);
            }
            if ((int) hexdec(hash_final($crc)) !== $entry['crc']) {
                throw new \UnexpectedValueException('incomplete');
            }
            if (!fflush($out)) {
                throw new \RuntimeException('zip extract');
            }
            return hash_final($sha);
        } finally {
            fclose($out);
        }
    }

    /** @param resource $in */
    public static function at($in, int $offset, int $length): string
    {
        fseek($in, $offset);
        $data = $length > 0 ? stream_get_contents($in, $length) : '';
        if (!is_string($data) || strlen($data) !== $length) {
            throw new \UnexpectedValueException('incomplete');
        }
        return $data;
    }

    /** @param resource $out */
    private static function put($out, string $data): void
    {
        if ($data !== '' && @fwrite($out, $data) !== strlen($data)) {
            throw new \RuntimeException('zip write');
        }
    }
}
