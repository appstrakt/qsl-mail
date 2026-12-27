<?php
declare(strict_types=1);

namespace QslMail;

final class Store
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT = 'sent';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_FAILED = 'failed';

    public const EVENT_CARD_SENT = 'card_sent';
    public const EVENT_REPLY_RECEIVED = 'reply_received';
    public const EVENT_WAVELOG_CONFIRMED = 'wavelog_confirmed';
    public const EVENT_TYPES = [
        self::EVENT_CARD_SENT,
        self::EVENT_REPLY_RECEIVED,
        self::EVENT_WAVELOG_CONFIRMED,
    ];

    private \PDO $pdo;
    public string $designDir;
    public string $uploadDir;
    public string $cardDir;

    public function __construct(public string $dataDir)
    {
        foreach ([$dataDir, $dataDir . '/designs', $dataDir . '/uploads', $dataDir . '/cards'] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException('Datenverzeichnis konnte nicht angelegt werden');
            }
        }
        $this->designDir = $dataDir . '/designs';
        $this->uploadDir = $dataDir . '/uploads';
        $this->cardDir = $dataDir . '/cards';
        $this->pdo = new \PDO('sqlite:' . $dataDir . '/qslmail.db');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS sends (
                id INTEGER PRIMARY KEY,
                token TEXT UNIQUE NOT NULL,
                qso_id INTEGER NOT NULL,
                station_id INTEGER NOT NULL,
                callsign TEXT NOT NULL,
                first_name TEXT NOT NULL DEFAULT \'\',
                last_name TEXT NOT NULL DEFAULT \'\',
                email TEXT NOT NULL,
                email_source TEXT,
                sent_at TEXT NOT NULL,
                confirmed_at TEXT,
                uploaded_at TEXT,
                upload_name TEXT,
                card_name TEXT,
                qso_json TEXT NOT NULL,
                template_id INTEGER,
                status TEXT NOT NULL DEFAULT \'sent\',
                error_message TEXT NOT NULL DEFAULT \'\',
                wavelog_uploaded_at TEXT
            )'
        );
        $this->ensureColumn('sends', 'first_name', 'TEXT NOT NULL DEFAULT \'\'');
        $this->ensureColumn('sends', 'last_name', 'TEXT NOT NULL DEFAULT \'\'');
        $this->ensureColumn('sends', 'template_id', 'INTEGER');
        $this->ensureColumn('sends', 'status', 'TEXT NOT NULL DEFAULT \'sent\'');
        $this->ensureColumn('sends', 'error_message', 'TEXT NOT NULL DEFAULT \'\'');
        $this->ensureColumn('sends', 'wavelog_uploaded_at', 'TEXT');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS callbook_lookups (
                qso_id INTEGER PRIMARY KEY,
                callsign TEXT NOT NULL,
                email TEXT,
                email_source TEXT,
                looked_up_at TEXT NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS contact_names (
                qso_id INTEGER PRIMARY KEY,
                callsign TEXT NOT NULL,
                first_name TEXT NOT NULL DEFAULT \'\',
                last_name TEXT NOT NULL DEFAULT \'\',
                source TEXT,
                looked_up_at TEXT NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS card_options (
                qso_id INTEGER PRIMARY KEY,
                pse_qsl INTEGER,
                tnx_qsl INTEGER,
                comment TEXT NOT NULL DEFAULT \'\',
                updated_at TEXT NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS settings (
                key TEXT PRIMARY KEY,
                value TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS mail_templates (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                subject TEXT NOT NULL,
                body TEXT NOT NULL,
                is_default INTEGER NOT NULL DEFAULT 0,
                updated_at TEXT NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS event_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_type TEXT NOT NULL,
                qso_id INTEGER NOT NULL,
                station_id INTEGER NOT NULL DEFAULT 0,
                callsign TEXT NOT NULL,
                qso_summary TEXT NOT NULL DEFAULT \'\',
                detail TEXT NOT NULL DEFAULT \'\',
                created_at TEXT NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_event_log_created ON event_log (created_at DESC, id DESC)'
        );
        $this->ensureDefaultMailTemplate();
    }

    public function getSetting(string $key, ?string $default = null): ?string
    {
        $stmt = $this->pdo->prepare('SELECT value FROM settings WHERE key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? $default : (string) $row['value'];
    }

    public function setSetting(string $key, string $value): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO settings (key, value, updated_at)
             VALUES (?, ?, ?)
             ON CONFLICT(key) DO UPDATE SET
                value = excluded.value,
                updated_at = excluded.updated_at'
        );
        $stmt->execute([$key, $value, gmdate('c')]);
    }

    /** @return list<array{id:int,name:string,subject:string,body:string,is_default:bool,updated_at:string}> */
    public function listMailTemplates(): array
    {
        $this->ensureDefaultMailTemplate();
        $stmt = $this->pdo->query(
            'SELECT id, name, subject, body, is_default, updated_at
             FROM mail_templates
             ORDER BY is_default DESC, id ASC'
        );
        $rows = $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        return array_map([self::class, 'hydrateMailTemplate'], $rows);
    }

    /** @return array{id:int,name:string,subject:string,body:string,is_default:bool,updated_at:string}|null */
    public function getMailTemplate(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT id, name, subject, body, is_default, updated_at FROM mail_templates WHERE id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::hydrateMailTemplate($row);
    }

    /** @return array{id:int,name:string,subject:string,body:string,is_default:bool,updated_at:string} */
    public function defaultMailTemplate(): array
    {
        $templates = $this->listMailTemplates();
        foreach ($templates as $template) {
            if ($template['is_default']) {
                return $template;
            }
        }
        return $templates[0];
    }

    /** @return array{id:int,name:string,subject:string,body:string,is_default:bool,updated_at:string} */
    public function saveMailTemplate(
        ?int $id,
        string $name,
        string $subject,
        string $body,
        bool $makeDefault = false,
    ): array {
        $cleanName = Mapping::text($name);
        if ($cleanName === '') {
            throw new \InvalidArgumentException('Bitte einen Vorlagennamen eingeben.');
        }
        $cleanSubject = trim((string) preg_replace('/[\r\n]+/', ' ', $subject));
        if ($cleanSubject === '') {
            throw new \InvalidArgumentException('Bitte einen Betreff eingeben.');
        }
        $cleanBody = MailTemplates::normalizeLineEndings($body);
        if (trim($cleanBody) === '') {
            throw new \InvalidArgumentException('Bitte einen E-Mail-Text eingeben.');
        }

        $now = gmdate('c');
        $existing = ($id !== null && $id > 0) ? $this->getMailTemplate($id) : null;

        if ($makeDefault) {
            $this->pdo->exec('UPDATE mail_templates SET is_default = 0');
        }

        if ($existing !== null) {
            $isDefault = $makeDefault || $existing['is_default'];
            $stmt = $this->pdo->prepare(
                'UPDATE mail_templates
                 SET name = ?, subject = ?, body = ?, is_default = ?, updated_at = ?
                 WHERE id = ?'
            );
            $stmt->execute([$cleanName, $cleanSubject, $cleanBody, $isDefault ? 1 : 0, $now, $existing['id']]);
            $savedId = $existing['id'];
        } else {
            $count = (int) $this->pdo->query('SELECT COUNT(*) FROM mail_templates')->fetchColumn();
            $isDefault = $makeDefault || $count === 0;
            $stmt = $this->pdo->prepare(
                'INSERT INTO mail_templates (name, subject, body, is_default, updated_at)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([$cleanName, $cleanSubject, $cleanBody, $isDefault ? 1 : 0, $now]);
            $savedId = (int) $this->pdo->lastInsertId();
        }

        return $this->getMailTemplate($savedId) ?? $this->defaultMailTemplate();
    }

    public function deleteMailTemplate(int $id): bool
    {
        $existing = $this->getMailTemplate($id);
        if ($existing === null) {
            return false;
        }
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM mail_templates')->fetchColumn();
        if ($count <= 1) {
            return false;
        }
        $stmt = $this->pdo->prepare('DELETE FROM mail_templates WHERE id = ?');
        $stmt->execute([$id]);
        if ($existing['is_default']) {
            $firstId = $this->pdo->query('SELECT id FROM mail_templates ORDER BY id ASC LIMIT 1')->fetchColumn();
            if ($firstId !== false) {
                $promote = $this->pdo->prepare('UPDATE mail_templates SET is_default = 1 WHERE id = ?');
                $promote->execute([(int) $firstId]);
            }
        }
        return true;
    }

    private function ensureDefaultMailTemplate(): void
    {
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM mail_templates')->fetchColumn();
        if ($count > 0) {
            return;
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO mail_templates (name, subject, body, is_default, updated_at)
             VALUES (?, ?, ?, 1, ?)'
        );
        $stmt->execute([
            MailTemplates::DEFAULT_NAME,
            MailTemplates::DEFAULT_SUBJECT,
            MailTemplates::DEFAULT_BODY,
            gmdate('c'),
        ]);
    }

    /** @return array{id:int,name:string,subject:string,body:string,is_default:bool,updated_at:string} */
    private static function hydrateMailTemplate(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) ($row['name'] ?? ''),
            'subject' => (string) ($row['subject'] ?? ''),
            'body' => (string) ($row['body'] ?? ''),
            'is_default' => ((int) ($row['is_default'] ?? 0)) !== 0,
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    public function contactNames(int $qsoId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT qso_id, callsign, first_name, last_name, source, looked_up_at FROM contact_names WHERE qso_id = ?');
        $stmt->execute([$qsoId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return [
            'qso_id' => (int) $row['qso_id'],
            'callsign' => (string) ($row['callsign'] ?? ''),
            'first_name' => (string) ($row['first_name'] ?? ''),
            'last_name' => (string) ($row['last_name'] ?? ''),
            'source' => $row['source'] === null ? null : (string) $row['source'],
            'looked_up_at' => (string) ($row['looked_up_at'] ?? ''),
        ];
    }

    public function saveContactNames(int $qsoId, string $callsign, string $firstName, string $lastName, ?string $source): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO contact_names (qso_id, callsign, first_name, last_name, source, looked_up_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT(qso_id) DO UPDATE SET
                callsign = excluded.callsign,
                first_name = excluded.first_name,
                last_name = excluded.last_name,
                source = excluded.source,
                looked_up_at = excluded.looked_up_at'
        );
        $stmt->execute([
            $qsoId,
            $callsign,
            Mapping::text($firstName),
            Mapping::text($lastName),
            $source,
            gmdate('c'),
        ]);
    }

    private function ensureColumn(string $table, string $column, string $definition): void
    {
        $stmt = $this->pdo->query('PRAGMA table_info(' . $table . ')');
        $columns = $stmt ? $stmt->fetchAll(\PDO::FETCH_COLUMN, 1) : [];
        if (!in_array($column, $columns, true)) {
            $this->pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $definition);
        }
    }

    public function cardOptions(int $qsoId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT qso_id, pse_qsl, tnx_qsl, comment, updated_at FROM card_options WHERE qso_id = ?');
        $stmt->execute([$qsoId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return [
            'qso_id' => (int) $row['qso_id'],
            'pse_qsl' => $row['pse_qsl'] === null ? null : ((int) $row['pse_qsl'] !== 0),
            'tnx_qsl' => $row['tnx_qsl'] === null ? null : ((int) $row['tnx_qsl'] !== 0),
            'comment' => (string) ($row['comment'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    public function saveCardOptions(int $qsoId, ?bool $pseQsl, ?bool $tnxQsl, string $comment): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO card_options (qso_id, pse_qsl, tnx_qsl, comment, updated_at)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(qso_id) DO UPDATE SET
                pse_qsl = excluded.pse_qsl,
                tnx_qsl = excluded.tnx_qsl,
                comment = excluded.comment,
                updated_at = excluded.updated_at'
        );
        $stmt->execute([
            $qsoId,
            $pseQsl === null ? null : ($pseQsl ? 1 : 0),
            $tnxQsl === null ? null : ($tnxQsl ? 1 : 0),
            Mapping::normalizeComment($comment),
            gmdate('c'),
        ]);
    }

    public function callbookLookup(int $qsoId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT qso_id, callsign, email, email_source, looked_up_at FROM callbook_lookups WHERE qso_id = ?');
        $stmt->execute([$qsoId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function saveCallbookLookup(int $qsoId, string $callsign, ?string $email, ?string $source): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO callbook_lookups (qso_id, callsign, email, email_source, looked_up_at)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(qso_id) DO UPDATE SET
                callsign = excluded.callsign,
                email = excluded.email,
                email_source = excluded.email_source,
                looked_up_at = excluded.looked_up_at'
        );
        $stmt->execute([$qsoId, $callsign, $email, $source, gmdate('c')]);
    }

    public function designPath(int $stationId, string $defaultDesign): string
    {
        $custom = $this->designDir . '/' . $stationId . '.png';
        return is_file($custom) ? $custom : $defaultDesign;
    }

    public function saveDesign(int $stationId, string $pngBytes): string
    {
        $path = $this->designDir . '/' . $stationId . '.png';
        file_put_contents($path, $pngBytes);
        return $path;
    }

    public function hasCustomDesign(int $stationId): bool
    {
        return is_file($this->designDir . '/' . $stationId . '.png');
    }

    public function createSend(
        int $qsoId,
        int $stationId,
        string $callsign,
        string $email,
        ?string $emailSource,
        string $cardPng,
        array $qso,
        string $firstName = '',
        string $lastName = '',
        ?int $templateId = null,
        string $status = self::STATUS_SENT,
        string $errorMessage = '',
    ): array {
        $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $cardName = $token . '.png';
        file_put_contents($this->cardDir . '/' . $cardName, $cardPng);
        $stmt = $this->pdo->prepare(
            'INSERT INTO sends (token, qso_id, station_id, callsign, first_name, last_name, email, email_source, sent_at, card_name, qso_json, template_id, status, error_message)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $token,
            $qsoId,
            $stationId,
            $callsign,
            Mapping::text($firstName),
            Mapping::text($lastName),
            $email,
            $emailSource,
            gmdate('c'),
            $cardName,
            json_encode($qso, JSON_UNESCAPED_SLASHES),
            $templateId,
            $status,
            trim($errorMessage),
        ]);
        return $this->getByToken($token) ?? [];
    }

    public function markSent(string $token): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE sends SET status = ?, error_message = \'\', sent_at = ? WHERE token = ?'
        );
        $stmt->execute([self::STATUS_SENT, gmdate('c'), $token]);
    }

    public function markFailed(string $token, string $errorMessage): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE sends SET status = ?, error_message = ? WHERE token = ?'
        );
        $stmt->execute([self::STATUS_FAILED, trim($errorMessage), $token]);
    }

    public function getByToken(string $token): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sends WHERE token = ?');
        $stmt->execute([$token]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function latestByQso(int $qsoId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sends WHERE qso_id = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$qsoId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function markConfirmed(string $token): void
    {
        $stmt = $this->pdo->prepare('UPDATE sends SET confirmed_at = ?, status = ? WHERE token = ?');
        $stmt->execute([gmdate('c'), self::STATUS_CONFIRMED, $token]);
    }

    public function saveUpload(string $token, string $filename, string $content): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '', $filename) ?: 'upload.png';
        $stored = $token . '-' . $safe;
        $path = $this->uploadDir . '/' . $stored;
        file_put_contents($path, $content);
        $stmt = $this->pdo->prepare('UPDATE sends SET uploaded_at = ?, upload_name = ? WHERE token = ?');
        $stmt->execute([gmdate('c'), $stored, $token]);
        return $path;
    }

    /** @return list<array<string, mixed>> */
    public function listUploadedCards(): array
    {
        $stmt = $this->pdo->query(
            'SELECT * FROM sends
             WHERE uploaded_at IS NOT NULL
               AND uploaded_at != \'\'
               AND upload_name IS NOT NULL
               AND upload_name != \'\'
             ORDER BY uploaded_at DESC, id DESC'
        );
        return $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
    }

    public function setWavelogUploaded(string $token, bool $uploaded): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE sends
             SET wavelog_uploaded_at = ?
             WHERE token = ?
               AND upload_name IS NOT NULL
               AND upload_name != \'\''
        );
        $stmt->execute([$uploaded ? gmdate('c') : null, $token]);
        return $stmt->rowCount() > 0;
    }

    public function cardBytes(string $cardName): string
    {
        return (string) file_get_contents($this->cardDir . '/' . $cardName);
    }

    public function uploadPath(string $uploadName): string
    {
        return $this->uploadDir . '/' . $uploadName;
    }

    public function logEvent(
        string $eventType,
        int $qsoId,
        int $stationId,
        string $callsign,
        string $qsoSummary = '',
        string $detail = '',
        ?string $createdAt = null,
    ): int {
        if (!in_array($eventType, self::EVENT_TYPES, true)) {
            throw new \InvalidArgumentException('Unbekannter Protokoll-Ereignistyp: ' . $eventType);
        }
        $timestamp = ($createdAt !== null && trim($createdAt) !== '') ? trim($createdAt) : gmdate('c');
        $stmt = $this->pdo->prepare(
            'INSERT INTO event_log (event_type, qso_id, station_id, callsign, qso_summary, detail, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $eventType,
            $qsoId,
            $stationId,
            strtoupper(Mapping::text($callsign)),
            Mapping::text($qsoSummary),
            Mapping::text($detail),
            $timestamp,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<array{id:int,event_type:string,qso_id:int,station_id:int,callsign:string,qso_summary:string,detail:string,created_at:string}> */
    public function listEventLogs(?string $eventType = null): array
    {
        if ($eventType !== null && in_array($eventType, self::EVENT_TYPES, true)) {
            $stmt = $this->pdo->prepare(
                'SELECT id, event_type, qso_id, station_id, callsign, qso_summary, detail, created_at
                 FROM event_log
                 WHERE event_type = ?
                 ORDER BY created_at DESC, id DESC'
            );
            $stmt->execute([$eventType]);
        } else {
            $stmt = $this->pdo->query(
                'SELECT id, event_type, qso_id, station_id, callsign, qso_summary, detail, created_at
                 FROM event_log
                 ORDER BY created_at DESC, id DESC'
            );
        }
        $rows = $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        return array_map(static fn(array $row): array => [
            'id' => (int) ($row['id'] ?? 0),
            'event_type' => (string) ($row['event_type'] ?? ''),
            'qso_id' => (int) ($row['qso_id'] ?? 0),
            'station_id' => (int) ($row['station_id'] ?? 0),
            'callsign' => (string) ($row['callsign'] ?? ''),
            'qso_summary' => (string) ($row['qso_summary'] ?? ''),
            'detail' => (string) ($row['detail'] ?? ''),
            'created_at' => (string) ($row['created_at'] ?? ''),
        ], $rows);
    }

    /** @return array{total:int,card_sent:int,reply_received:int,wavelog_confirmed:int} */
    public function countEventLogsByType(): array
    {
        $counts = [
            'total' => 0,
            self::EVENT_CARD_SENT => 0,
            self::EVENT_REPLY_RECEIVED => 0,
            self::EVENT_WAVELOG_CONFIRMED => 0,
        ];
        $stmt = $this->pdo->query('SELECT event_type, COUNT(*) AS cnt FROM event_log GROUP BY event_type');
        $rows = $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        foreach ($rows as $row) {
            $type = (string) ($row['event_type'] ?? '');
            $cnt = (int) ($row['cnt'] ?? 0);
            if (array_key_exists($type, $counts)) {
                $counts[$type] = $cnt;
            }
            $counts['total'] += $cnt;
        }
        return $counts;
    }
}
