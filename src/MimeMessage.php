<?php
declare(strict_types=1);

namespace QslMail;

/** Tolerant, bounded parser for incoming e-mail. */
final class MimeMessage
{
    private const MAX_DEPTH = 10;
    private const MAX_PARTS = 100;
    private const MAX_HEADER = 256 * 1024;
    private const MAX_TEXT = 512 * 1024;

    /** @var array<string, list<string>> */
    private array $headers = [];
    public string $contentType = 'text/plain';
    public string $text = '';
    /** @var list<array{type:string,name:string,cid:string,data:string}> */
    public array $parts = [];
    public bool $report = false;
    public bool $truncated = false;
    private int $count = 0;

    public static function parse(string $raw): self
    {
        $message = new self();
        [$headers, $body] = self::split($raw);
        $message->headers = $headers;
        [$message->contentType] = self::params($message->header('content-type'));
        $message->walk($headers, $body, 0);
        return $message;
    }

    public function header(string $name): string
    {
        return $this->headers[$name][0] ?? '';
    }

    /** @return list<string> */
    public function headers(string $name): array
    {
        return $this->headers[$name] ?? [];
    }

    public function has(string $name): bool
    {
        return isset($this->headers[$name]);
    }

    /** @param array<string, list<string>> $headers */
    private function walk(array $headers, string $body, int $depth): void
    {
        if (++$this->count > self::MAX_PARTS || $depth > self::MAX_DEPTH) {
            $this->truncated = true;
            return;
        }
        [$type, $params] = self::params($headers['content-type'][0] ?? 'text/plain');
        if (!str_contains($type, '/')) {
            $type = 'text/plain';
        }
        if ($type === 'multipart/report' || in_array($type, ['message/delivery-status', 'message/global-delivery-status', 'message/disposition-notification'], true)) {
            $this->report = true;
        }
        if (str_starts_with($type, 'multipart/')) {
            $boundary = $params['boundary'] ?? '';
            if ($boundary === '' || strlen($boundary) > 200) {
                $this->truncated = true;
                return;
            }
            $chunks = preg_split('/(?:^|\n)--' . preg_quote($boundary, '/') . '(--|)[ \t]*\r?(?:\n|$)/', $body, self::MAX_PARTS + 2, PREG_SPLIT_DELIM_CAPTURE);
            if ($chunks === false) {
                $this->truncated = true;
                return;
            }
            // Chunks come as: preamble, marker, part, marker, part, ...
            for ($i = 1; $i + 1 < count($chunks); $i += 2) {
                if ($chunks[$i] === '--' || $this->count > self::MAX_PARTS) {
                    break;
                }
                [$childHeaders, $childBody] = self::split(rtrim($chunks[$i + 1], "\r"));
                $this->walk($childHeaders, $childBody, $depth + 1);
            }
            return;
        }
        if (str_starts_with($type, 'message/')) {
            return;
        }
        $data = self::decode($body, $headers['content-transfer-encoding'][0] ?? '');
        [$disposition, $dispositionParams] = self::params($headers['content-disposition'][0] ?? '');
        $name = self::decodeWords($dispositionParams['filename'] ?? $params['name'] ?? '');
        if (($type === 'text/plain' || $type === 'text/html') && $disposition !== 'attachment' && $name === '') {
            $room = self::MAX_TEXT - strlen($this->text);
            if ($room > 0) {
                $text = substr($data, 0, $room);
                if ($type === 'text/html') {
                    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
                $this->text .= $text . "\n";
            }
            return;
        }
        $this->parts[] = [
            'type' => $type,
            'name' => $name,
            'cid' => trim($headers['content-id'][0] ?? '', " <>\t"),
            'data' => $data,
        ];
    }

    /** @return array{0:array<string, list<string>>,1:string} */
    private static function split(string $raw): array
    {
        if (str_starts_with($raw, "\r\n") || str_starts_with($raw, "\n")) {
            return [[], ltrim($raw, "\r\n")];
        }
        $head = $raw;
        $body = '';
        if (preg_match('/\r?\n\r?\n/', substr($raw, 0, self::MAX_HEADER), $match, PREG_OFFSET_CAPTURE) === 1) {
            $head = substr($raw, 0, $match[0][1]);
            $body = substr($raw, $match[0][1] + strlen($match[0][0]));
        } elseif (strlen($raw) > self::MAX_HEADER) {
            $head = substr($raw, 0, self::MAX_HEADER);
        }
        $head = (string) preg_replace('/\r?\n[ \t]+/', ' ', $head);
        $headers = [];
        foreach (preg_split('/\r?\n/', $head) ?: [] as $line) {
            $colon = strpos($line, ':');
            if ($colon === false || $colon === 0) {
                continue;
            }
            $headers[strtolower(trim(substr($line, 0, $colon)))][] = trim(substr($line, $colon + 1));
        }
        return [$headers, $body];
    }

    private static function decode(string $body, string $encoding): string
    {
        return match (strtolower(trim($encoding))) {
            'base64' => (string) base64_decode($body, false),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
    }

    /** @return array{0:string,1:array<string,string>} */
    private static function params(string $value): array
    {
        $value = substr($value, 0, 8192);
        $segments = preg_split('/;(?=(?:[^"]*"[^"]*")*[^"]*$)/', $value) ?: [$value];
        $main = strtolower(trim((string) array_shift($segments)));
        $params = [];
        $extended = [];
        foreach ($segments as $segment) {
            $pair = explode('=', $segment, 2);
            if (count($pair) !== 2) {
                continue;
            }
            $key = strtolower(trim($pair[0]));
            $val = trim($pair[1]);
            if (strlen($val) >= 2 && $val[0] === '"' && str_ends_with($val, '"')) {
                $val = stripcslashes(substr($val, 1, -1));
            }
            if (preg_match('/^([^*]+)\*(?:(\d{1,3})(\*)?)?$/', $key, $match) === 1) {
                $index = isset($match[2]) && $match[2] !== '' ? (int) $match[2] : 0;
                $encoded = !isset($match[2]) || $match[2] === '' || isset($match[3]);
                $extended[$match[1]][$index] = [$val, $encoded];
                continue;
            }
            $params[$key] = $val;
        }
        foreach ($extended as $key => $pieces) {
            ksort($pieces);
            $charset = 'UTF-8';
            $joined = '';
            foreach ($pieces as $index => [$piece, $encoded]) {
                if ($encoded && $index === 0 && preg_match("/^([^']*)'[^']*'(.*)$/s", $piece, $match) === 1) {
                    $charset = $match[1] !== '' ? $match[1] : 'UTF-8';
                    $piece = $match[2];
                }
                $joined .= $encoded ? rawurldecode($piece) : $piece;
            }
            $params[$key] = self::toUtf8($joined, $charset);
        }
        return [$main, $params];
    }

    private static function decodeWords(string $value): string
    {
        if (!str_contains($value, '=?')) {
            return $value;
        }
        $value = (string) preg_replace('/(\?=)\s+(=\?)/', '$1$2', $value);
        return (string) preg_replace_callback(
            '/=\?([^?\s]{1,40})\?([bBqQ])\?([^?\s]*)\?=/',
            static function (array $match): string {
                $data = strtolower($match[2]) === 'b'
                    ? (string) base64_decode($match[3], false)
                    : quoted_printable_decode(str_replace('_', ' ', $match[3]));
                return self::toUtf8($data, $match[1]);
            },
            $value,
        );
    }

    private static function toUtf8(string $value, string $charset): string
    {
        try {
            return (string) mb_convert_encoding($value, 'UTF-8', $charset);
        } catch (\ValueError) {
            return $value;
        }
    }
}
