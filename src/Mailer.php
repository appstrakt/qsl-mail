<?php
declare(strict_types=1);

namespace QslMail;

interface Mailer
{
    public function send(array $message): void;
}

final class SmtpMailer implements Mailer
{
    /** @param callable(array):void|null $sendFn */
    public function __construct(
        private Config $config,
        private $sendFn = null,
    ) {
    }

    public static function build(
        string $fromAddr,
        string $toAddr,
        string $stationCall,
        string $theirCall,
        string $confirmUrl,
        string $cardPng,
        string $firstName = '',
        string $lastName = '',
        ?array $template = null,
        ?array $fields = null,
        string $attachmentName = '',
        ?array $reply = null,
    ): array {
        $firstName = Mapping::text($firstName !== '' ? $firstName : ($fields['first_name'] ?? ''));
        $lastName = Mapping::text($lastName !== '' ? $lastName : ($fields['last_name'] ?? ''));
        $effectiveFields = $fields ?? [];
        $effectiveFields['to_radio'] = Mapping::text($effectiveFields['to_radio'] ?? $theirCall);
        $effectiveFields['station_callsign'] = Mapping::text($effectiveFields['station_callsign'] ?? $stationCall);
        $effectiveFields['first_name'] = $firstName;
        $effectiveFields['last_name'] = $lastName;

        if ($attachmentName === '') {
            $attachmentName = Store::cardFileName($stationCall, $theirCall);
        }
        $activeTemplate = $template ?? MailTemplates::defaultTemplate();
        $variables = MailTemplates::variablesFromFields($effectiveFields, $confirmUrl);
        $rendered = MailTemplates::render($activeTemplate, $variables, $attachmentName);

        $message = [
            'from' => $fromAddr,
            'to' => $toAddr,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'template_id' => isset($activeTemplate['id']) ? (int) $activeTemplate['id'] : 0,
            'template_name' => (string) ($activeTemplate['name'] ?? MailTemplates::DEFAULT_NAME),
            'subject' => $rendered['subject'],
            'text' => $rendered['text'],
            'html' => $rendered['html'],
            'inline_card_cid' => $rendered['inline_card_cid'],
            'inline_logo_cid' => $rendered['inline_logo_cid'],
            'uses_inline_card' => $rendered['uses_inline_card'],
            'uses_logo' => $rendered['uses_logo'],
            'inline_logo' => !empty($rendered['uses_logo']) ? MailTemplates::logoBytes() : '',
            'attachment_name' => $attachmentName,
            'attachment' => $cardPng,
        ];
        if ($reply !== null) {
            $message['message_id'] = (string) $reply['message_id'];
            $message['reply_to'] = (string) $reply['reply_to'];
        }
        return $message;
    }

    /** @return array{message_id:string,reply_to:string} */
    public static function replyHeaders(Config $config, string $key): array
    {
        $at = (int) strrpos($config->inboxReplyAddr, '@');
        $local = substr($config->inboxReplyAddr, 0, $at);
        $domain = substr($config->inboxReplyAddr, $at + 1);
        return [
            'message_id' => 'qsl.' . $key . '@' . $domain,
            'reply_to' => $config->inboxPlusAddressing ? $local . '+' . $key . '@' . $domain : $config->inboxReplyAddr,
        ];
    }

    public function send(array $message): void
    {
        if ($this->sendFn !== null) {
            ($this->sendFn)($message);
            return;
        }
        if (!$this->config->smtpConfigured()) {
            throw new \RuntimeException(I18n::t('mail.smtp_unconfigured'));
        }
        $remote = ($this->config->smtpSsl ? 'ssl://' : '') . $this->config->smtpHost . ':' . $this->config->smtpPort;
        $fp = @stream_socket_client($remote, $errno, $errstr, 30);
        if ($fp === false) {
            throw new \RuntimeException(I18n::t('mail.smtp_connect', $errstr));
        }
        stream_set_timeout($fp, 30);
        try {
            $this->expect($fp, 220);
            $this->command($fp, 'EHLO qsl-mail', 250);
            if ($this->config->smtpStarttls && !$this->config->smtpSsl) {
                $this->command($fp, 'STARTTLS', 220);
                if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new \RuntimeException(I18n::t('mail.smtp_tls'));
                }
                $this->command($fp, 'EHLO qsl-mail', 250);
            }
            if ($this->config->smtpUsername !== '') {
                $this->command($fp, 'AUTH LOGIN', 334);
                $this->command($fp, base64_encode($this->config->smtpUsername), 334);
                $this->command($fp, base64_encode($this->config->smtpPassword), 235);
            }
            $this->command($fp, 'MAIL FROM:<' . $message['from'] . '>', 250);
            $this->command($fp, 'RCPT TO:<' . $message['to'] . '>', 250);
            $this->command($fp, 'DATA', 354);
            fwrite($fp, $this->mime($message) . "\r\n.\r\n");
            $this->expect($fp, 250);
            $this->command($fp, 'QUIT', 221);
        } finally {
            fclose($fp);
        }
    }

    /** @return array{from:string,to:string,subject:string,text:string,html:string} */
    public static function plain(string $fromAddr, string $toAddr, string $subject, string $text, string $html = ''): array
    {
        return [
            'from' => $fromAddr,
            'to' => $toAddr,
            'subject' => $subject,
            'text' => $text,
            'html' => $html,
            'attachment' => '',
            'attachment_name' => '',
        ];
    }

    public function mime(array $message): string
    {
        $from = self::sanitizeHeader((string) ($message['from'] ?? ''));
        $to = self::sanitizeHeader((string) ($message['to'] ?? ''));
        $subject = self::encodeHeader((string) ($message['subject'] ?? 'QSL'));
        $plainText = str_replace(["\r\n", "\r"], "\n", (string) ($message['text'] ?? ''));
        $attachment = (string) ($message['attachment'] ?? '');
        if ($attachment === '') {
            $headers = [
                'From: ' . $from,
                'To: ' . $to,
                'Subject: ' . $subject,
                'MIME-Version: 1.0',
                'Date: ' . date(DATE_RFC2822),
            ];
            if (!empty($message['html'])) {
                $htmlText = str_replace(["\r\n", "\r"], "\n", (string) $message['html']);
                $logoBytes = (string) ($message['inline_logo'] ?? '');
                if ($logoBytes === '' && (!empty($message['uses_logo']) || str_contains($htmlText, 'cid:' . MailTemplates::INLINE_LOGO_CID))) {
                    $logoBytes = MailTemplates::logoBytes();
                }
                if ($logoBytes !== '') {
                    $relBoundary = 'qslrel-' . bin2hex(random_bytes(8));
                    $altBoundary = 'qslplain-' . bin2hex(random_bytes(8));
                    $logoCid = self::sanitizeHeader((string) ($message['inline_logo_cid'] ?? MailTemplates::INLINE_LOGO_CID));
                    $headers[] = 'Content-Type: multipart/related; boundary="' . $relBoundary . '"';
                    $body = implode("\r\n", $headers) . "\r\n\r\n";
                    $body .= '--' . $relBoundary . "\r\n";
                    $body .= 'Content-Type: multipart/alternative; boundary="' . $altBoundary . "\"\r\n\r\n";
                    $body .= '--' . $altBoundary . "\r\n";
                    $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
                    $body .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
                    $body .= str_replace("\n", "\r\n", $plainText) . "\r\n";
                    $body .= '--' . $altBoundary . "\r\n";
                    $body .= "Content-Type: text/html; charset=UTF-8\r\n";
                    $body .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
                    $body .= str_replace("\n", "\r\n", $htmlText) . "\r\n";
                    $body .= '--' . $altBoundary . "--\r\n";
                    $body .= '--' . $relBoundary . "\r\n";
                    $body .= "Content-Type: image/png; name=\"qsl-mail-logo.png\"\r\n";
                    $body .= "Content-Transfer-Encoding: base64\r\n";
                    $body .= 'Content-ID: <' . $logoCid . ">\r\n";
                    $body .= "Content-Disposition: inline; filename=\"qsl-mail-logo.png\"\r\n\r\n";
                    $body .= chunk_split(base64_encode($logoBytes)) . "\r\n";
                    $body .= '--' . $relBoundary . "--\r\n";
                    return $body;
                }
                $boundary = 'qslplain-' . bin2hex(random_bytes(8));
                $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
                $body = implode("\r\n", $headers) . "\r\n\r\n";
                $body .= '--' . $boundary . "\r\n";
                $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
                $body .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
                $body .= str_replace("\n", "\r\n", $plainText) . "\r\n";
                $body .= '--' . $boundary . "\r\n";
                $body .= "Content-Type: text/html; charset=UTF-8\r\n";
                $body .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
                $body .= str_replace("\n", "\r\n", $htmlText) . "\r\n";
                $body .= '--' . $boundary . "--\r\n";
                return $body;
            }
            $headers[] = 'Content-Type: text/plain; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: 8bit';
            return implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n", "\r\n", $plainText) . "\r\n";
        }
        $mixedBoundary = 'qslmail-' . bin2hex(random_bytes(8));
        $headers = [
            'From: ' . $from,
            'To: ' . $to,
            'Subject: ' . $subject,
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="' . $mixedBoundary . '"',
        ];
        if (!empty($message['message_id'])) {
            array_splice($headers, 3, 0, [
                'Reply-To: ' . self::sanitizeHeader((string) ($message['reply_to'] ?? '')),
                'Date: ' . date(DATE_RFC2822),
                'Message-ID: <' . self::sanitizeHeader((string) $message['message_id']) . '>',
            ]);
        }
        $plainText = str_replace(["\r\n", "\r"], "\n", (string) ($message['text'] ?? ''));
        $attachmentName = self::sanitizeHeader((string) ($message['attachment_name'] ?? 'qsl.png'));
        $encodedPng = chunk_split(base64_encode($attachment));

        $body = implode("\r\n", $headers) . "\r\n\r\n";

        if (!empty($message['html'])) {
            $altBoundary = 'qslalt-' . bin2hex(random_bytes(8));
            $htmlText = str_replace(["\r\n", "\r"], "\n", (string) $message['html']);
            $inlineParts = [];
            if (!empty($message['uses_inline_card']) || str_contains($htmlText, 'cid:' . MailTemplates::INLINE_CARD_CID)) {
                $inlineParts[] = [
                    'cid' => self::sanitizeHeader((string) ($message['inline_card_cid'] ?? MailTemplates::INLINE_CARD_CID)),
                    'name' => $attachmentName,
                    'data' => $encodedPng,
                ];
            }
            $logoBytes = (string) ($message['inline_logo'] ?? '');
            if ($logoBytes === '' && (!empty($message['uses_logo']) || str_contains($htmlText, 'cid:' . MailTemplates::INLINE_LOGO_CID))) {
                $logoBytes = MailTemplates::logoBytes();
            }
            if ($logoBytes !== '') {
                $inlineParts[] = [
                    'cid' => self::sanitizeHeader((string) ($message['inline_logo_cid'] ?? MailTemplates::INLINE_LOGO_CID)),
                    'name' => 'qsl-mail-logo.png',
                    'data' => chunk_split(base64_encode($logoBytes)),
                ];
            }

            $body .= '--' . $mixedBoundary . "\r\n";
            $body .= 'Content-Type: multipart/alternative; boundary="' . $altBoundary . "\"\r\n\r\n";

            $body .= '--' . $altBoundary . "\r\n";
            $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
            $body .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
            $body .= str_replace("\n", "\r\n", $plainText) . "\r\n";

            if ($inlineParts === []) {
                $body .= '--' . $altBoundary . "\r\n";
                $body .= "Content-Type: text/html; charset=UTF-8\r\n";
                $body .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
                $body .= str_replace("\n", "\r\n", $htmlText) . "\r\n";
            } else {
                $relBoundary = 'qslrel-' . bin2hex(random_bytes(8));
                $body .= '--' . $altBoundary . "\r\n";
                $body .= 'Content-Type: multipart/related; boundary="' . $relBoundary . "\"\r\n\r\n";

                $body .= '--' . $relBoundary . "\r\n";
                $body .= "Content-Type: text/html; charset=UTF-8\r\n";
                $body .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
                $body .= str_replace("\n", "\r\n", $htmlText) . "\r\n";

                foreach ($inlineParts as $part) {
                    $body .= '--' . $relBoundary . "\r\n";
                    $body .= 'Content-Type: image/png; name="' . $part['name'] . "\"\r\n";
                    $body .= "Content-Transfer-Encoding: base64\r\n";
                    $body .= 'Content-ID: <' . $part['cid'] . ">\r\n";
                    $body .= 'Content-Disposition: inline; filename="' . $part['name'] . "\"\r\n\r\n";
                    $body .= $part['data'] . "\r\n";
                }

                $body .= '--' . $relBoundary . "--\r\n";
            }
            $body .= '--' . $altBoundary . "--\r\n";
        } else {
            $body .= '--' . $mixedBoundary . "\r\n";
            $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
            $body .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
            $body .= str_replace("\n", "\r\n", $plainText) . "\r\n";
        }

        $body .= '--' . $mixedBoundary . "\r\n";
        $body .= "Content-Type: image/png; name=\"{$attachmentName}\"\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n";
        $body .= "Content-Disposition: attachment; filename=\"{$attachmentName}\"\r\n\r\n";
        $body .= $encodedPng . "\r\n";
        $body .= '--' . $mixedBoundary . "--\r\n";
        return $body;
    }

    private static function sanitizeHeader(string $value): string
    {
        return trim((string) preg_replace('/[\r\n]+/', ' ', $value));
    }

    private static function encodeHeader(string $value): string
    {
        $clean = self::sanitizeHeader($value);
        if (preg_match('/[^\x20-\x7E]/', $clean) === 1) {
            return '=?UTF-8?B?' . base64_encode($clean) . '?=';
        }
        return $clean;
    }

    private function command($fp, string $command, int $expect): void
    {
        fwrite($fp, $command . "\r\n");
        $this->expect($fp, $expect);
    }

    private function expect($fp, int $code): void
    {
        $response = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        if (!str_starts_with($response, (string) $code)) {
            throw new \RuntimeException(I18n::t('mail.smtp_unexpected', trim($response)));
        }
    }
}
