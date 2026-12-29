<?php
declare(strict_types=1);

namespace QslMail;

/** Error messages are fixed texts, so no credential or server echo reaches a log. */
final class ImapError extends \RuntimeException
{
}

/** Minimal IMAP4rev1 client over a stream socket; needs no PHP IMAP extension. */
final class ImapClient
{
    private const MAX_LINE = 8 * 1024 * 1024;

    /** @var resource|null */
    private $fp = null;
    private int $tag = 0;
    /** @var list<string> */
    private array $capabilities = [];
    private int $literalLimit = 1024 * 1024;
    private string $selected = '';
    private bool $readOnly = true;
    private string $lastStatus = '';
    /** @var array{0:string,1:string}|null */
    private ?array $namespace = null;
    /** @var array<string,string> configured target folder => actual folder on the server */
    private array $resolved = [];

    public function __construct(private Config $config, private int $timeout = 30)
    {
    }

    public function connect(): void
    {
        $security = $this->config->inboxSecurity;
        if ($security === 'none' && !in_array(strtolower($this->config->inboxHost), ['127.0.0.1', 'localhost'], true)) {
            throw new ImapError('Unverschlüsseltes IMAP ist nur lokal erlaubt');
        }
        $context = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $this->config->inboxHost,
        ]]);
        $remote = ($security === 'ssl' ? 'ssl://' : 'tcp://') . $this->config->inboxHost . ':' . $this->config->inboxPort;
        $fp = @stream_socket_client($remote, $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $context);
        if ($fp === false) {
            throw new ImapError('IMAP-Server nicht erreichbar oder TLS-Verbindung fehlgeschlagen');
        }
        $this->fp = $fp;
        stream_set_timeout($fp, $this->timeout);
        try {
            $greeting = $this->readLine();
            if (preg_match('/^\* OK\b/i', $greeting) !== 1) {
                throw new ImapError('Unerwartete Begrüßung des IMAP-Servers');
            }
            if ($security === 'starttls') {
                $this->command('STARTTLS', 'STARTTLS');
                if (@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) {
                    throw new ImapError('STARTTLS mit dem IMAP-Server fehlgeschlagen');
                }
            }
            $this->loadCapabilities();
            $this->login();
            $this->loadCapabilities();
            if (!$this->can('MOVE') && !$this->can('UIDPLUS')) {
                throw new ImapError('Der IMAP-Server kann einzelne Mails nicht verschieben (weder MOVE noch UIDPLUS)');
            }
        } catch (\Throwable $exc) {
            $this->close();
            throw $exc;
        }
    }

    public function close(): void
    {
        if ($this->fp === null) {
            return;
        }
        try {
            $this->command('LOGOUT', 'LOGOUT', true);
        } catch (\Throwable) {
        }
        fclose($this->fp);
        $this->fp = null;
    }

    /** @return array{exists:int,validity:string} */
    public function select(string $folder, bool $readOnly = false): array
    {
        $folder = $this->resolved[$folder] ?? $folder;
        $this->selected = $folder;
        $this->readOnly = $readOnly;
        $info = ['exists' => 0, 'validity' => ''];
        foreach ($this->command(($readOnly ? 'EXAMINE ' : 'SELECT ') . $this->quote(self::encodeFolder($folder)), 'Öffnen des IMAP-Ordners') as $response) {
            if (preg_match('/^\* (\d+) EXISTS/i', $response['text'], $match) === 1) {
                $info['exists'] = (int) $match[1];
            }
            if (preg_match('/\[UIDVALIDITY (\d+)\]/i', $response['text'], $match) === 1) {
                $info['validity'] = $match[1];
            }
        }
        return $info;
    }

    /** @return array{count:int,bytes:int}|null null when the folder does not exist yet */
    public function folderUsage(string $folder): ?array
    {
        if ($folder !== $this->config->inboxFolder) {
            $folder = $this->resolveTarget($folder);
        }
        if (!$this->folderExists($folder)) {
            return null;
        }
        $count = $this->select($folder, true)['exists'];
        $bytes = 0;
        if ($count > 0) {
            foreach ($this->command('FETCH 1:* (RFC822.SIZE)', 'Abfrage der Ordnergröße') as $response) {
                if (preg_match('/RFC822\.SIZE (\d+)/i', $response['text'], $match) === 1) {
                    $bytes += (int) $match[1];
                }
            }
        }
        return ['count' => $count, 'bytes' => $bytes];
    }

    /** @return array{used:int,limit:int}|null storage quota in bytes, null when the server reports none */
    public function quota(string $folder): ?array
    {
        if (!$this->can('QUOTA') && array_filter($this->capabilities, static fn(string $c): bool => str_starts_with($c, 'QUOTA=')) === []) {
            return null;
        }
        foreach ($this->command('GETQUOTAROOT ' . $this->quote(self::encodeFolder($folder)), 'Abfrage des Kontingents', true) as $response) {
            if (preg_match('/^\* QUOTA .*\bSTORAGE (\d+) (\d+)/i', $response['text'], $match) === 1 && (int) $match[2] > 0) {
                return ['used' => (int) $match[1] * 1024, 'limit' => (int) $match[2] * 1024];
            }
        }
        return null;
    }

    public function canDelete(): bool
    {
        return $this->can('UIDPLUS');
    }

    /** Permanently removes single messages of the selected target folder. @param list<int> $uids */
    public function delete(array $uids): void
    {
        $allowed = [];
        foreach ([$this->config->inboxProcessedFolder, $this->config->inboxReviewFolder] as $target) {
            $allowed[] = strtolower($this->resolved[$target] ?? $target);
        }
        $current = strtolower($this->selected);
        if ($this->readOnly || !$this->canDelete() || $current === strtolower($this->config->inboxFolder) || !in_array($current, $allowed, true)) {
            throw new ImapError('Löschen in diesem IMAP-Ordner ist nicht erlaubt');
        }
        foreach (array_chunk($uids, 100) as $chunk) {
            $set = implode(',', array_map('intval', $chunk));
            $this->command("UID STORE {$set} +FLAGS.SILENT (\\Deleted)", 'Löschen alter Mails');
            $this->command("UID EXPUNGE {$set}", 'Löschen alter Mails');
        }
    }

    private function folderExists(string $folder): bool
    {
        $quoted = $this->quote(self::encodeFolder($folder));
        foreach ($this->command('LIST "" ' . $quoted, 'Suche nach Ordner', true) as $response) {
            if (stripos($response['text'], '* LIST ') === 0
                && preg_match('/^\* LIST \([^)]*\\\\(Noselect|NonExistent)\b/i', $response['text']) !== 1) {
                return true;
            }
        }
        // Some servers hide existing folders from LIST.
        $this->command("STATUS {$quoted} (MESSAGES)", 'Suche nach Ordner', true);
        return $this->lastOk();
    }

    /** @return array{0:string,1:string} prefix and delimiter of the personal namespace */
    private function namespace(): array
    {
        if ($this->namespace !== null) {
            return $this->namespace;
        }
        $string = '("(?:[^"\\\\]|\\\\.)*"|NIL)';
        $decode = static fn(string $v): string => strtoupper($v) === 'NIL' ? '' : stripcslashes(substr($v, 1, -1));
        if ($this->can('NAMESPACE') || $this->can('IMAP4REV2')) {
            foreach ($this->command('NAMESPACE', 'NAMESPACE', true) as $response) {
                if (preg_match('/^\* NAMESPACE \(\(' . $string . ' ' . $string . '/i', $response['text'], $m) === 1) {
                    $prefix = (string) mb_convert_encoding($decode($m[1]), 'UTF-8', 'UTF7-IMAP');
                    return $this->namespace = [$prefix, $decode($m[2])];
                }
            }
        }
        foreach ($this->command('LIST "" ""', 'Abfrage des Ordnertrennzeichens', true) as $response) {
            if (preg_match('/^\* LIST \([^)]*\) ' . $string . '/i', $response['text'], $m) === 1) {
                return $this->namespace = ['', $decode($m[1])];
            }
        }
        return $this->namespace = ['', ''];
    }

    /** Name under which a target folder can live on this server, e.g. "INBOX.QSL-Verarbeitet". */
    private function namespaced(string $folder): string
    {
        [$prefix, $delim] = $this->namespace();
        if ($delim !== '' && $delim !== '/') {
            $folder = str_replace('/', $delim, $folder);
        }
        if ($prefix === '' || strncasecmp($folder, $prefix, strlen($prefix)) === 0) {
            return $folder;
        }
        return $prefix . $folder;
    }

    private function resolveTarget(string $folder): string
    {
        if (isset($this->resolved[$folder])) {
            return $this->resolved[$folder];
        }
        $actual = $folder;
        if (!$this->folderExists($folder)) {
            $actual = $this->namespaced($folder);
            $fallback = $this->fallbackFolder($actual);
            if ($fallback !== null && !$this->folderExists($actual) && $this->folderExists($fallback)) {
                $actual = $fallback;
            }
        }
        $taken = array_merge([$this->config->inboxFolder], array_values($this->resolved));
        if (in_array(strtolower($actual), array_map('strtolower', $taken), true)) {
            throw new ImapError("Der Zielordner \"{$folder}\" fällt auf dem Server mit einem anderen verwendeten Ordner zusammen");
        }
        return $this->resolved[$folder] = $actual;
    }

    /** Actual name of a target folder after ensureFolder() or folderUsage(). */
    public function actualFolder(string $folder): string
    {
        return $this->resolved[$folder] ?? $folder;
    }

    public function ensureFolder(string $folder): void
    {
        $actual = $this->resolveTarget($folder);
        if ($this->folderExists($actual)) {
            return;
        }
        $quoted = $this->quote(self::encodeFolder($actual));
        $this->command('CREATE ' . $quoted, 'Anlegen eines Zielordners', true);
        if (!$this->lastOk()) {
            $answer = $this->safeAnswer();
            if (stripos($this->lastStatus, '[ALREADYEXISTS]') !== false || $this->folderExists($actual)) {
                return;
            }
            $fallback = $this->fallbackFolder($actual);
            if ($fallback !== null && strcasecmp($fallback, $this->config->inboxFolder) !== 0
                && !in_array(strtolower($fallback), array_map('strtolower', $this->resolved), true)) {
                $quotedFallback = $this->quote(self::encodeFolder($fallback));
                if (!$this->folderExists($fallback)) {
                    $this->command('CREATE ' . $quotedFallback, 'Anlegen eines Zielordners', true);
                    $created = $this->lastOk();
                } else {
                    $created = true;
                }
                if ($created) {
                    $this->resolved[$folder] = $fallback;
                    $this->command('SUBSCRIBE ' . $quotedFallback, 'Abonnieren eines Zielordners', true);
                    return;
                }
            }
            throw new ImapError("Anlegen des Zielordners \"{$actual}\" fehlgeschlagen. Antwort des Servers: {$answer}");
        }
        $this->command('SUBSCRIBE ' . $quoted, 'Abonnieren eines Zielordners', true);
    }

    /** Older servers without NAMESPACE may still keep every folder below INBOX. */
    private function fallbackFolder(string $actual): ?string
    {
        [$prefix, $delim] = $this->namespace();
        if ($prefix !== '' || $delim === '' || $this->can('NAMESPACE') || $this->can('IMAP4REV2')
            || strncasecmp($actual, 'INBOX' . $delim, 6) === 0) {
            return null;
        }
        return 'INBOX' . $delim . $actual;
    }

    private function lastOk(): bool
    {
        return preg_match('/^OK\b/i', $this->lastStatus) === 1;
    }

    private function safeAnswer(): string
    {
        $answer = $this->lastStatus;
        foreach ([$this->config->inboxPassword, $this->config->inboxUsername] as $secret) {
            if ($secret !== '') {
                $answer = str_ireplace($secret, '***', $answer);
            }
        }
        $answer = (string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', mb_scrub($answer, 'UTF-8'));
        return mb_substr(trim($answer), 0, 200);
    }

    /** @return list<int> */
    public function search(string $since = ''): array
    {
        $criteria = 'UNDELETED';
        if ($since !== '') {
            $criteria .= ' SINCE ' . (new \DateTimeImmutable($since))->format('d-M-Y');
        }
        $uids = [];
        foreach ($this->command('UID SEARCH ' . $criteria, 'Suche nach Mails') as $response) {
            if (preg_match('/^\* SEARCH\b(.*)$/i', $response['text'], $match) === 1) {
                foreach (preg_split('/\s+/', trim($match[1]), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $uid) {
                    if (ctype_digit($uid)) {
                        $uids[] = (int) $uid;
                    }
                }
            }
        }
        sort($uids);
        return $uids;
    }

    public function size(int $uid): ?int
    {
        foreach ($this->command("UID FETCH {$uid} (RFC822.SIZE)", 'Abfrage der Mailgröße') as $response) {
            if (preg_match('/\bUID ' . $uid . '\b/i', $response['text']) === 1
                && preg_match('/RFC822\.SIZE (\d+)/i', $response['text'], $match) === 1) {
                return (int) $match[1];
            }
        }
        return null;
    }

    public function fetch(int $uid, int $limit, bool $headersOnly = false): ?string
    {
        $this->literalLimit = $limit + 65536;
        $item = $headersOnly ? 'BODY.PEEK[HEADER]' : 'BODY.PEEK[]';
        try {
            foreach ($this->command("UID FETCH {$uid} ({$item})", 'Abruf einer Mail') as $response) {
                if ($response['literals'] !== [] && preg_match('/\bUID ' . $uid . '\b/i', $response['text']) === 1) {
                    return $response['literals'][0];
                }
            }
            return null;
        } finally {
            $this->literalLimit = 1024 * 1024;
        }
    }

    public function move(int $uid, string $folder): void
    {
        $folder = $this->resolved[$folder] ?? $folder;
        $quoted = $this->quote(self::encodeFolder($folder));
        if ($this->can('MOVE')) {
            $this->command("UID MOVE {$uid} {$quoted}", 'Verschieben einer Mail');
            return;
        }
        $this->command("UID COPY {$uid} {$quoted}", 'Kopieren einer Mail');
        $this->command("UID STORE {$uid} +FLAGS.SILENT (\\Deleted)", 'Verschieben einer Mail');
        $this->command("UID EXPUNGE {$uid}", 'Verschieben einer Mail');
    }

    /** Modified UTF-7 of RFC 3501. */
    public static function encodeFolder(string $folder): string
    {
        return (string) preg_replace_callback(
            '/&|[^\x20-\x7e]+/',
            static function (array $match): string {
                if ($match[0] === '&') {
                    return '&-';
                }
                $utf16 = (string) mb_convert_encoding($match[0], 'UTF-16BE', 'UTF-8');
                return '&' . str_replace('/', ',', rtrim(base64_encode($utf16), '=')) . '-';
            },
            $folder,
        );
    }

    private function login(): void
    {
        $user = $this->config->inboxUsername;
        $pass = $this->config->inboxPassword;
        if ($this->can('AUTH=PLAIN')) {
            $secret = base64_encode("\0" . $user . "\0" . $pass);
            $tag = $this->nextTag();
            if ($this->can('SASL-IR')) {
                $this->write("{$tag} AUTHENTICATE PLAIN {$secret}\r\n");
            } else {
                $this->write("{$tag} AUTHENTICATE PLAIN\r\n");
                $this->awaitContinuation();
                $this->write($secret . "\r\n");
            }
            $this->collect($tag, 'IMAP-Anmeldung');
            return;
        }
        $tag = $this->nextTag();
        $this->write("{$tag} LOGIN ");
        $this->writeArgument($user);
        $this->write(' ');
        $this->writeArgument($pass);
        $this->write("\r\n");
        $this->collect($tag, 'IMAP-Anmeldung');
    }

    private function writeArgument(string $value): void
    {
        if (preg_match('/^[\x20-\x7e]*$/', $value) === 1) {
            $this->write($this->quote($value));
            return;
        }
        $this->write('{' . strlen($value) . "}\r\n");
        $this->awaitContinuation();
        $this->write($value);
    }

    private function awaitContinuation(): void
    {
        if (!str_starts_with($this->readLine(), '+')) {
            throw new ImapError('IMAP-Anmeldung fehlgeschlagen');
        }
    }

    private function loadCapabilities(): void
    {
        $this->capabilities = [];
        foreach ($this->command('CAPABILITY', 'CAPABILITY') as $response) {
            if (preg_match('/^\* CAPABILITY (.*)$/i', $response['text'], $match) === 1) {
                $this->capabilities = preg_split('/\s+/', strtoupper(trim($match[1]))) ?: [];
            }
        }
    }

    private function can(string $capability): bool
    {
        return in_array($capability, $this->capabilities, true)
            || (in_array($capability, ['MOVE', 'UIDPLUS'], true) && in_array('IMAP4REV2', $this->capabilities, true));
    }

    private function quote(string $value): string
    {
        return '"' . addcslashes($value, '"\\') . '"';
    }

    private function nextTag(): string
    {
        return 'Q' . (++$this->tag);
    }

    /** @return list<array{text:string,literals:list<string>}> */
    private function command(string $command, string $label, bool $tolerate = false): array
    {
        $tag = $this->nextTag();
        $this->write("{$tag} {$command}\r\n");
        return $this->collect($tag, $label, $tolerate);
    }

    /** @return list<array{text:string,literals:list<string>}> */
    private function collect(string $tag, string $label, bool $tolerate = false): array
    {
        $responses = [];
        while (true) {
            $text = '';
            $literals = [];
            $line = $this->readLine();
            if (str_starts_with($line, $tag . ' ')) {
                $this->lastStatus = substr($line, strlen($tag) + 1);
                if (preg_match('/^\S+ OK\b/i', $line) !== 1 && !$tolerate) {
                    throw new ImapError($label . ' fehlgeschlagen');
                }
                return $responses;
            }
            while (preg_match('/\{(\d{1,12})\}$/', $line, $match) === 1) {
                $text .= substr($line, 0, -strlen($match[0]));
                $literals[] = $this->readBytes((int) $match[1]);
                $line = $this->readLine();
            }
            $responses[] = ['text' => $text . $line, 'literals' => $literals];
        }
    }

    private function write(string $data): void
    {
        while ($data !== '') {
            $written = $this->fp !== null ? @fwrite($this->fp, $data) : false;
            if ($written === false || $written === 0) {
                throw new ImapError('Verbindung zum IMAP-Server unterbrochen');
            }
            $data = substr($data, $written);
        }
    }

    private function readLine(): string
    {
        $line = $this->fp !== null ? @fgets($this->fp, self::MAX_LINE) : false;
        if ($line === false || !str_ends_with($line, "\n")) {
            throw new ImapError('Keine vollständige Antwort vom IMAP-Server');
        }
        return rtrim($line, "\r\n");
    }

    private function readBytes(int $length): string
    {
        if ($length > $this->literalLimit) {
            throw new ImapError('Antwort des IMAP-Servers ist größer als erlaubt');
        }
        $data = '';
        while (strlen($data) < $length) {
            $chunk = @fread($this->fp, min(65536, $length - strlen($data)));
            if ($chunk === false || $chunk === '') {
                throw new ImapError('Keine vollständige Antwort vom IMAP-Server');
            }
            $data .= $chunk;
        }
        return $data;
    }
}
