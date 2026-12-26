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
    ): array {
        $firstName = Mapping::text($firstName);
        $lastName = Mapping::text($lastName);
        $salutation = $firstName !== '' ? "{$firstName} ({$theirCall})" : $theirCall;
        $text = "Hallo {$salutation},\n\n"
            . "anbei die QSL-Karte von {$stationCall}.\n"
            . "Bitte den Empfang hier bestätigen und optional die eigene Karte hochladen:\n"
            . "{$confirmUrl}\n\n"
            . "Hello {$salutation},\n\n"
            . "please find the QSL card from {$stationCall} attached.\n"
            . "Confirm receipt and optionally upload your card:\n"
            . "{$confirmUrl}\n\n"
            . "73\n";
        return [
            'from' => $fromAddr,
            'to' => $toAddr,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'subject' => "QSL {$stationCall} <> {$theirCall}",
            'text' => $text,
            'attachment_name' => "qsl-{$stationCall}-{$theirCall}.png",
            'attachment' => $cardPng,
        ];
    }

    public function send(array $message): void
    {
        if ($this->sendFn !== null) {
            ($this->sendFn)($message);
            return;
        }
        if (!$this->config->smtpConfigured()) {
            throw new \RuntimeException('SMTP ist nicht konfiguriert');
        }
        $remote = ($this->config->smtpSsl ? 'ssl://' : '') . $this->config->smtpHost . ':' . $this->config->smtpPort;
        $fp = @stream_socket_client($remote, $errno, $errstr, 30);
        if ($fp === false) {
            throw new \RuntimeException('SMTP-Verbindung fehlgeschlagen: ' . $errstr);
        }
        stream_set_timeout($fp, 30);
        try {
            $this->expect($fp, 220);
            $this->command($fp, 'EHLO qsl-mail', 250);
            if ($this->config->smtpStarttls && !$this->config->smtpSsl) {
                $this->command($fp, 'STARTTLS', 220);
                if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new \RuntimeException('SMTP STARTTLS fehlgeschlagen');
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

    private function mime(array $message): string
    {
        $boundary = 'qslmail-' . bin2hex(random_bytes(8));
        $headers = [
            'From: ' . $message['from'],
            'To: ' . $message['to'],
            'Subject: ' . $message['subject'],
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
        ];
        $body = implode("\r\n", $headers) . "\r\n\r\n";
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
        $body .= str_replace("\n", "\r\n", $message['text']) . "\r\n";
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Type: image/png; name=\"" . $message['attachment_name'] . "\"\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n";
        $body .= "Content-Disposition: attachment; filename=\"" . $message['attachment_name'] . "\"\r\n\r\n";
        $body .= chunk_split(base64_encode($message['attachment'])) . "\r\n";
        $body .= '--' . $boundary . "--\r\n";
        return $body;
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
            throw new \RuntimeException('SMTP antwortete unerwartet: ' . trim($response));
        }
    }
}
