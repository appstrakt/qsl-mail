<?php
declare(strict_types=1);

namespace QslMail;

/** Reads replies to QSL mails: which send they belong to and which image is the card. */
final class InboxMail
{
    public const MAX_IMAGE_BYTES = 8 * 1024 * 1024;
    private const MAX_PIXELS = 40_000_000;
    private const MAX_CANDIDATES = 10;
    private const MIN_SHORT_SIDE = 200;
    private const MIN_LONG_SIDE = 300;
    private const LOG_PREFIX = '[[inbox]]';
    private const IMAGE_TYPES = [IMAGETYPE_PNG => ['image/png', 'png'], IMAGETYPE_JPEG => ['image/jpeg', 'jpg'], IMAGETYPE_WEBP => ['image/webp', 'webp']];
    private const HARMLESS_TYPES = [
        'application/pkcs7-signature', 'application/x-pkcs7-signature', 'application/pgp-signature',
        'text/vcard', 'text/x-vcard', 'text/directory', 'text/calendar', 'application/ics', 'text/plain', 'text/html',
    ];
    private const HARMLESS_EXTENSIONS = ['p7s', 'asc', 'sig', 'vcf', 'ics', 'txt', 'htm', 'html'];

    public static function isAutomatic(MimeMessage $mail): bool
    {
        if ($mail->report || $mail->contentType === 'multipart/report') {
            return true;
        }
        $auto = strtolower(trim(explode(';', $mail->header('auto-submitted'))[0]));
        if ($auto !== '' && $auto !== 'no') {
            return true;
        }
        if ($mail->has('x-autoreply') || $mail->has('x-autorespond') || $mail->has('x-failed-recipients')) {
            return true;
        }
        if (in_array(strtolower($mail->header('precedence')), ['bulk', 'junk', 'list', 'auto_reply'], true)) {
            return true;
        }
        if (trim($mail->header('return-path')) === '<>') {
            return true;
        }
        return preg_match('/(?:^|[<\s"])(?:mailer-daemon|postmaster)@/i', $mail->header('from')) === 1;
    }

    /**
     * @return array{0:list<string>,1:bool} tokens of the matching sends and whether the match is ambiguous
     */
    public static function match(MimeMessage $mail, Store $store, Config $config): array
    {
        $plus = [];
        if ($config->inboxPlusAddressing) {
            $at = (int) strrpos($config->inboxReplyAddr, '@');
            $pattern = '/' . preg_quote(substr($config->inboxReplyAddr, 0, $at), '/') . '\+([0-9a-f]{32})@'
                . preg_quote(substr($config->inboxReplyAddr, $at + 1), '/') . '(?![a-z0-9.-])/i';
            $fields = [];
            foreach (['to', 'cc', 'delivered-to', 'x-original-to', 'envelope-to', 'x-envelope-to'] as $field) {
                array_push($fields, ...$mail->headers($field));
            }
            preg_match_all($pattern, implode(' ', $fields), $found);
            $plus = self::tokens($found[1], $store);
        }
        $direct = self::tokens(self::messageKeys($mail->header('in-reply-to')), $store);
        $primary = array_values(array_unique(array_merge($plus, $direct)));
        if ($primary !== []) {
            return [$primary, count($primary) > 1];
        }
        $references = self::tokens(self::messageKeys($mail->header('references')), $store);
        if ($references !== []) {
            return [[end($references)], false];
        }
        $text = $mail->text;
        if (str_contains($text, '%2F') || str_contains($text, '%2f')) {
            $text .= "\n" . rawurldecode($text);
        }
        preg_match_all('#/bestaetigen/([A-Za-z0-9_-]{8,100})#', $text, $found);
        $quoted = [];
        foreach (array_slice(array_values(array_unique($found[1])), 0, 20) as $token) {
            if ($store->getByToken($token) !== null) {
                $quoted[] = $token;
            }
        }
        return [$quoted, count($quoted) > 1];
    }

    /** @return list<string> */
    private static function messageKeys(string $header): array
    {
        preg_match_all('/<qsl\.([0-9a-f]{32})@[^>\s]{1,255}>/i', $header, $found);
        return $found[1];
    }

    /** @return list<string> */
    private static function tokens(array $keys, Store $store): array
    {
        $tokens = [];
        foreach (array_slice(array_values(array_unique(array_map('strtolower', $keys))), -20) as $key) {
            $token = $store->tokenForReplyKey($key);
            if ($token !== null) {
                $tokens[] = $token;
            }
        }
        return $tokens;
    }

    /**
     * @return array{image:?array{data:string,type:string,ext:string},count:int,problem:string,format:string}
     */
    public static function pickCard(MimeMessage $mail, string $ownCard, string $ownName): array
    {
        $candidates = [];
        $problem = '';
        $format = '';
        $ownPrint = null;
        $decoded = 0;
        foreach ($mail->parts as $part) {
            $data = $part['data'];
            $ext = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', pathinfo($part['name'], PATHINFO_EXTENSION)));
            if ($data === '' || in_array($part['type'], self::HARMLESS_TYPES, true) || in_array($ext, self::HARMLESS_EXTENSIONS, true)) {
                continue;
            }
            if (strcasecmp($part['cid'], MailTemplates::INLINE_CARD_CID) === 0
                || strcasecmp($part['cid'], MailTemplates::INLINE_LOGO_CID) === 0
                || ($ownName !== '' && strcasecmp($part['name'], $ownName) === 0)
                || ($ownCard !== '' && $data === $ownCard)) {
                continue;
            }
            $info = @getimagesizefromstring($data);
            $width = $info !== false ? (int) $info[0] : 0;
            $height = $info !== false ? (int) $info[1] : 0;
            if ($info !== false && (min($width, $height) < self::MIN_SHORT_SIDE || max($width, $height) < self::MIN_LONG_SIDE)) {
                continue;
            }
            if ($info === false && str_starts_with($part['type'], 'image/') && strlen($data) < 10 * 1024 && $part['cid'] !== '') {
                continue;
            }
            if ($info === false || !isset(self::IMAGE_TYPES[$info[2]])) {
                $broken = $info === false && in_array($part['type'], ['image/png', 'image/jpeg', 'image/webp'], true);
                $problem = $problem ?: ($broken ? 'invalid' : 'format');
                $format = $format ?: substr($ext !== '' ? $ext : (string) preg_replace('/[^a-z0-9.+\/-]/', '', $part['type']), 0, 40);
                continue;
            }
            if (strlen($data) > self::MAX_IMAGE_BYTES || $width * $height > self::MAX_PIXELS) {
                $problem = 'too_large';
                continue;
            }
            $hash = hash('sha256', $data);
            if (isset($candidates[$hash])) {
                continue;
            }
            if (++$decoded > self::MAX_CANDIDATES) {
                break;
            }
            $image = @imagecreatefromstring(Cards::withoutColorProfile($data));
            if ($image === false) {
                $problem = $problem ?: 'invalid';
                continue;
            }
            if ($ownCard !== '') {
                $ownPrint ??= self::fingerprint(@imagecreatefromstring($ownCard));
                if (self::looksAlike($ownPrint, self::fingerprint($image))) {
                    continue;
                }
            }
            unset($image);
            [$type, $cleanExt] = self::IMAGE_TYPES[$info[2]];
            $candidates[$hash] = ['data' => $data, 'type' => $type, 'ext' => $cleanExt, 'pixels' => $width * $height];
        }
        // An oversized image is most likely the card, so a smaller one must not stand in for it.
        $list = $problem === 'too_large' ? [] : array_values($candidates);
        usort($list, static fn(array $a, array $b): int => [$b['pixels'], strlen($b['data'])] <=> [$a['pixels'], strlen($a['data'])]);
        return [
            'image' => isset($list[0]) ? ['data' => $list[0]['data'], 'type' => $list[0]['type'], 'ext' => $list[0]['ext']] : null,
            'count' => count($list),
            'problem' => $list !== [] ? '' : ($problem ?: 'no_card'),
            'format' => $format,
        ];
    }

    /** @return array{ratio:float,values:list<int>}|array{} */
    private static function fingerprint(\GdImage|false $image): array
    {
        if ($image === false) {
            return [];
        }
        $small = imagecreatetruecolor(24, 16);
        imagecopyresampled($small, $image, 0, 0, 0, 0, 24, 16, imagesx($image), imagesy($image));
        $values = [];
        for ($y = 0; $y < 16; $y++) {
            for ($x = 0; $x < 24; $x++) {
                $rgb = imagecolorat($small, $x, $y);
                array_push($values, ($rgb >> 16) & 255, ($rgb >> 8) & 255, $rgb & 255);
            }
        }
        return ['ratio' => imagesx($image) / max(1, imagesy($image)), 'values' => $values];
    }

    /** Mail programs often shrink or recompress the quoted card. */
    private static function looksAlike(array $a, array $b): bool
    {
        if ($a === [] || $b === [] || abs($a['ratio'] - $b['ratio']) > 0.04) {
            return false;
        }
        $sum = 0;
        foreach ($a['values'] as $i => $value) {
            $sum += abs($value - $b['values'][$i]);
        }
        return $sum / count($a['values']) < 6;
    }

    /** Protocol details are stored as keys and shown in the reader's language. */
    public static function logDetail(string $key, int|string ...$args): string
    {
        return self::LOG_PREFIX . json_encode([$key, $args], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public static function translateDetail(string $detail): string
    {
        if (!str_starts_with($detail, self::LOG_PREFIX)) {
            return $detail;
        }
        $data = json_decode(substr($detail, strlen(self::LOG_PREFIX)), true);
        if (!is_array($data) || !is_string($data[0] ?? null) || !is_array($data[1] ?? null)) {
            return $detail;
        }
        return I18n::t('inbox.log.' . $data[0], ...$data[1]);
    }
}
