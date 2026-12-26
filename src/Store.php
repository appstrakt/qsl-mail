<?php
declare(strict_types=1);

namespace QslMail;

final class Store
{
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
                qso_json TEXT NOT NULL
            )'
        );
        $this->ensureColumn('sends', 'first_name', 'TEXT NOT NULL DEFAULT \'\'');
        $this->ensureColumn('sends', 'last_name', 'TEXT NOT NULL DEFAULT \'\'');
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
    ): array {
        $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $cardName = $token . '.png';
        file_put_contents($this->cardDir . '/' . $cardName, $cardPng);
        $stmt = $this->pdo->prepare(
            'INSERT INTO sends (token, qso_id, station_id, callsign, first_name, last_name, email, email_source, sent_at, card_name, qso_json)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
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
        ]);
        return $this->getByToken($token) ?? [];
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
        $stmt = $this->pdo->prepare('UPDATE sends SET confirmed_at = ? WHERE token = ?');
        $stmt->execute([gmdate('c'), $token]);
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

    public function cardBytes(string $cardName): string
    {
        return (string) file_get_contents($this->cardDir . '/' . $cardName);
    }

    public function uploadPath(string $uploadName): string
    {
        return $this->uploadDir . '/' . $uploadName;
    }
}
