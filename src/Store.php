<?php
declare(strict_types=1);

namespace QslMail;

final class Store
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT = 'sent';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    public const EVENT_CARD_SENT = 'card_sent';
    public const EVENT_REPLY_RECEIVED = 'reply_received';
    public const EVENT_WAVELOG_CONFIRMED = 'wavelog_confirmed';
    /** E-mail reply that was not taken over and waits in the review folder. */
    public const EVENT_MAIL_REVIEW = 'mail_review';
    public const EVENT_TYPES = [
        self::EVENT_CARD_SENT,
        self::EVENT_REPLY_RECEIVED,
        self::EVENT_WAVELOG_CONFIRMED,
        self::EVENT_MAIL_REVIEW,
    ];

    /** Data of the former single-operator setup belongs to this account. */
    public const LEGACY_ACCOUNT_ID = 1;
    /** Settings shared by all accounts (e.g. the Wavelog theme cache). */
    public const GLOBAL_ACCOUNT_ID = 0;
    public const MIGRATION_BACKUP_PREFIX = 'qslmail.vor-benutzertrennung-';

    /** Blank card uploaded by an administrator, offered to every account. */
    public const DESIGN_BLANK = 'blank';
    /** Design uploaded by (or migrated for) one account, visible only there. */
    public const DESIGN_OWN = 'own';
    public const DESIGN_ORIGIN_UPLOAD = 'upload';
    public const DESIGN_ORIGIN_MIGRATION = 'migration';
    /** Shared card file read from the repository folder, including cards an administrator placed there. */
    public const DESIGN_ORIGIN_FOLDER = 'folder';
    /** Global setting set once the per-station designs were moved into the design library. */
    public const DESIGN_LIBRARY_FLAG = 'design_library_migrated_at';
    /** Account setting: design preselected for stations without an own last choice (legacy bundled card). */
    public const SETTING_DESIGN_DEFAULT = 'design_choice_default';
    /** Withdrawn bundled card. Missing or leftover copies must not be imported or synced. */
    public const WITHDRAWN_CARD_FILE = 'do4xy-qsl-card.png';
    /** A send run older than this without finish counts as aborted and no longer blocks removing its design. */
    private const ACTIVE_RUN_SECONDS = 7200;

    private \PDO $pdo;
    private int $accountId = self::LEGACY_ACCOUNT_ID;
    public string $designDir;
    public string $uploadDir;
    public string $cardDir;

    public function __construct(public string $dataDir, public string $cardsDir = '')
    {
        if ($this->cardsDir === '') {
            $this->cardsDir = QSLMAIL_ROOT . '/assets/karten';
        }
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
        $this->migrateToAccounts();
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS sends (
                id INTEGER PRIMARY KEY,
                account_id INTEGER NOT NULL DEFAULT 1,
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
        $this->ensureColumn('sends', 'run_id', 'INTEGER');
        $this->ensureColumn('sends', 'design_id', 'INTEGER');
        $this->ensureColumn('sends', 'design_name', 'TEXT NOT NULL DEFAULT \'\'');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_sends_account ON sends (account_id, qso_id)');
        $this->ensureColumn('sends', 'reply_key', 'TEXT');
        $this->ensureColumn('sends', 'tnx_qsl', 'INTEGER NOT NULL DEFAULT 0');
        $this->pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_sends_reply_key ON sends (reply_key)');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS inbox_messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id INTEGER NOT NULL DEFAULT 0,
                send_token TEXT NOT NULL DEFAULT \'\',
                message_key TEXT UNIQUE NOT NULL,
                outcome TEXT NOT NULL,
                target TEXT NOT NULL,
                confirm_pending INTEGER NOT NULL DEFAULT 0,
                confirm_attempts INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS inbox_retention (
                folder TEXT NOT NULL,
                uid INTEGER NOT NULL,
                seen_at INTEGER NOT NULL,
                PRIMARY KEY (folder, uid)
            )'
        );
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS qsl_requests (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id INTEGER NOT NULL,
                token_hash TEXT UNIQUE NOT NULL,
                station_id INTEGER NOT NULL,
                qso_id INTEGER NOT NULL,
                qso_json TEXT NOT NULL,
                input_json TEXT NOT NULL,
                status TEXT NOT NULL,
                reason TEXT NOT NULL DEFAULT '',
                upload_name TEXT NOT NULL DEFAULT '',
                send_token TEXT NOT NULL DEFAULT '',
                created_at INTEGER NOT NULL,
                submitted_at INTEGER NOT NULL DEFAULT 0
            )"
        );
        $this->pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_qsl_requests_qso ON qsl_requests (account_id, qso_id) WHERE status != 'matched'");
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS request_limits (bucket TEXT NOT NULL, at INTEGER NOT NULL)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_request_limits ON request_limits (bucket, at)');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS card_designs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                scope TEXT NOT NULL,
                account_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                file_name TEXT NOT NULL,
                origin TEXT NOT NULL DEFAULT \'upload\',
                station_id INTEGER,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                removed_at TEXT
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS card_layouts (
                account_id INTEGER NOT NULL,
                design_key TEXT NOT NULL,
                layout_json TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                PRIMARY KEY (account_id, design_key)
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS send_runs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id INTEGER NOT NULL,
                station_id INTEGER NOT NULL,
                design_id INTEGER,
                design_name TEXT NOT NULL,
                started_at TEXT NOT NULL,
                finished_at TEXT
            )'
        );
        foreach (self::ACCOUNT_KEYED_TABLES as $table => $definition) {
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $table . ' (' . $definition . ')');
        }
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS mail_templates (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id INTEGER NOT NULL DEFAULT 1,
                name TEXT NOT NULL,
                subject TEXT NOT NULL,
                body TEXT NOT NULL,
                is_default INTEGER NOT NULL DEFAULT 0,
                kind TEXT NOT NULL DEFAULT \'\',
                updated_at TEXT NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS event_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id INTEGER NOT NULL DEFAULT 1,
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
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_event_log_account ON event_log (account_id, created_at DESC)');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL UNIQUE COLLATE NOCASE,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT \'operator\',
                active INTEGER NOT NULL DEFAULT 1,
                must_change_password INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                last_login_at TEXT
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS sessions (
                id_hash TEXT PRIMARY KEY,
                auth_source TEXT NOT NULL,
                user_ref TEXT NOT NULL,
                csrf_token TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                expires_at INTEGER NOT NULL,
                last_activity_at INTEGER NOT NULL DEFAULT 0
            )'
        );
        $this->ensureColumn('sessions', 'last_activity_at', 'INTEGER NOT NULL DEFAULT 0');
        $this->ensureColumn('sessions', 'remember', 'INTEGER NOT NULL DEFAULT 0');
        $this->pdo->exec('UPDATE sessions SET last_activity_at = created_at WHERE last_activity_at = 0');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS login_failures (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username_key TEXT NOT NULL,
                failed_at INTEGER NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_login_failures ON login_failures (username_key, failed_at)'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS wavelog_users (
                user_id INTEGER PRIMARY KEY,
                callsign TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT \'operator\',
                first_login_at TEXT NOT NULL,
                last_login_at TEXT NOT NULL,
                login_count INTEGER NOT NULL DEFAULT 0,
                password_hash TEXT,
                must_set_password INTEGER NOT NULL DEFAULT 1
            )'
        );
        $this->ensureColumn('wavelog_users', 'password_hash', 'TEXT');
        $this->ensureColumn('wavelog_users', 'must_set_password', 'INTEGER NOT NULL DEFAULT 1');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS accounts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                label TEXT NOT NULL DEFAULT \'\',
                wavelog_token_enc TEXT,
                token_hint TEXT NOT NULL DEFAULT \'\',
                token_owner TEXT NOT NULL DEFAULT \'\',
                token_user_id INTEGER,
                token_invalid INTEGER NOT NULL DEFAULT 0,
                token_saved_at TEXT,
                created_at TEXT NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS account_identities (
                auth_source TEXT NOT NULL,
                user_ref TEXT NOT NULL,
                account_id INTEGER NOT NULL,
                linked_at TEXT NOT NULL,
                PRIMARY KEY (auth_source, user_ref)
            )'
        );
        $legacy = $this->pdo->prepare('INSERT OR IGNORE INTO accounts (id, label, created_at) VALUES (?, ?, ?)');
        $legacy->execute([self::LEGACY_ACCOUNT_ID, 'Bisheriger Betrieb', gmdate('c')]);
        $this->migrateLegacyDesigns();
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS auth_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event TEXT NOT NULL,
                username TEXT NOT NULL DEFAULT \'\',
                detail TEXT NOT NULL DEFAULT \'\',
                created_at TEXT NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS account_contact (
                account_id INTEGER PRIMARY KEY,
                email TEXT NOT NULL DEFAULT \'\',
                notify_mode TEXT NOT NULL DEFAULT \'none\',
                daily_sent_on TEXT NOT NULL DEFAULT \'\'
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS password_resets (
                token_hash TEXT PRIMARY KEY,
                user_id INTEGER NOT NULL,
                created_at INTEGER NOT NULL,
                expires_at INTEGER NOT NULL
            )'
        );
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_password_resets_user ON password_resets (user_id)');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS notify_queue (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id INTEGER NOT NULL,
                kind TEXT NOT NULL,
                callsign TEXT NOT NULL DEFAULT \'\',
                created_at INTEGER NOT NULL,
                sent_at INTEGER NOT NULL DEFAULT 0
            )'
        );
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_notify_queue_open ON notify_queue (account_id, sent_at)');
        $this->ensureColumn('mail_templates', 'kind', 'TEXT NOT NULL DEFAULT \'\'');
        $this->ensureAdminMailTemplates();
        $this->migrateBandFrequencyPlaceholders();
        $this->migrateTickedMailTemplates();
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS callsign_locks (
                account_id INTEGER NOT NULL,
                callsign TEXT NOT NULL,
                email TEXT NOT NULL,
                locked INTEGER NOT NULL DEFAULT 1,
                updated_at TEXT NOT NULL,
                PRIMARY KEY (account_id, callsign)
            )'
        );
    }

    /** Tables whose primary key includes the account; old single-operator versions are rebuilt by the migration. */
    private const ACCOUNT_KEYED_TABLES = [
        'callbook_lookups' => 'account_id INTEGER NOT NULL, qso_id INTEGER NOT NULL, callsign TEXT NOT NULL, email TEXT,
            email_source TEXT, looked_up_at TEXT NOT NULL, PRIMARY KEY (account_id, qso_id)',
        'contact_names' => 'account_id INTEGER NOT NULL, qso_id INTEGER NOT NULL, callsign TEXT NOT NULL,
            first_name TEXT NOT NULL DEFAULT \'\', last_name TEXT NOT NULL DEFAULT \'\', source TEXT, looked_up_at TEXT NOT NULL,
            PRIMARY KEY (account_id, qso_id)',
        'card_options' => 'account_id INTEGER NOT NULL, qso_id INTEGER NOT NULL, pse_qsl INTEGER, tnx_qsl INTEGER,
            comment TEXT NOT NULL DEFAULT \'\', updated_at TEXT NOT NULL, PRIMARY KEY (account_id, qso_id)',
        'settings' => 'account_id INTEGER NOT NULL, key TEXT NOT NULL, value TEXT NOT NULL, updated_at TEXT NOT NULL,
            PRIMARY KEY (account_id, key)',
    ];
    private const ACCOUNT_COLUMN_TABLES = ['sends', 'event_log', 'mail_templates'];

    /**
     * One-time move from the single-operator schema: every existing row goes to the legacy account
     * (the Wavelog theme cache becomes global). A copy of the database is written first.
     */
    private function migrateToAccounts(): void
    {
        $pending = [];
        foreach (array_merge(self::ACCOUNT_COLUMN_TABLES, array_keys(self::ACCOUNT_KEYED_TABLES)) as $table) {
            $columns = $this->columns($table);
            if ($columns !== [] && !in_array('account_id', $columns, true)) {
                $pending[$table] = $columns;
            }
        }
        if ($pending === []) {
            return;
        }
        $this->backupDatabase();
        $this->pdo->beginTransaction();
        try {
            foreach ($pending as $table => $columns) {
                if (in_array($table, self::ACCOUNT_COLUMN_TABLES, true)) {
                    $this->pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN account_id INTEGER NOT NULL DEFAULT ' . self::LEGACY_ACCOUNT_ID);
                    continue;
                }
                $accountExpr = $table === 'settings'
                    ? 'CASE WHEN key = ' . $this->pdo->quote(WavelogTheme::CACHE_KEY) . ' THEN ' . self::GLOBAL_ACCOUNT_ID . ' ELSE ' . self::LEGACY_ACCOUNT_ID . ' END'
                    : (string) self::LEGACY_ACCOUNT_ID;
                $list = implode(', ', $columns);
                $this->pdo->exec('ALTER TABLE ' . $table . ' RENAME TO ' . $table . '_einzelbetrieb');
                $this->pdo->exec('CREATE TABLE ' . $table . ' (' . self::ACCOUNT_KEYED_TABLES[$table] . ')');
                $this->pdo->exec(
                    'INSERT INTO ' . $table . ' (account_id, ' . $list . ') SELECT ' . $accountExpr . ', ' . $list . ' FROM ' . $table . '_einzelbetrieb'
                );
                $this->pdo->exec('DROP TABLE ' . $table . '_einzelbetrieb');
            }
            $this->pdo->commit();
        } catch (\Throwable $exc) {
            $this->pdo->rollBack();
            throw $exc;
        }
    }

    private function backupDatabase(): void
    {
        $target = $this->dataDir . '/' . self::MIGRATION_BACKUP_PREFIX . gmdate('Ymd-His') . '.db';
        if (is_file($target)) {
            return;
        }
        try {
            $this->pdo->exec('VACUUM INTO ' . $this->pdo->quote($target));
        } catch (\Throwable) {
            if (!@copy($this->dataDir . '/qslmail.db', $target)) {
                throw new \RuntimeException('Sicherungskopie vor der Umstellung auf Benutzerkonten fehlgeschlagen');
            }
        }
    }

    /** Short-lived rows that neither go into a backup nor survive a restore. */
    private const TRANSIENT_TABLES = ['sessions', 'login_failures', 'request_limits'];

    /** Consistent copy of the database without sessions. */
    public function snapshotDatabase(string $target): void
    {
        $this->pdo->exec('VACUUM INTO ' . $this->pdo->quote($target));
        $copy = self::openDatabase($target);
        $copy->exec('PRAGMA secure_delete = ON');
        foreach (self::TRANSIENT_TABLES as $table) {
            $copy->exec('DELETE FROM ' . $table);
        }
        $copy = null;
    }

    private static function openDatabase(string $path): \PDO
    {
        $pdo = new \PDO('sqlite:' . $path);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA trusted_schema = OFF');
        return $pdo;
    }

    /** @return array<string, list<string>> table => columns */
    private static function schemaOf(\PDO $pdo, string $schema = 'main'): array
    {
        $tables = [];
        foreach ($pdo->query("SELECT name FROM {$schema}.sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' ORDER BY name")->fetchAll(\PDO::FETCH_COLUMN) as $table) {
            $quoted = '"' . str_replace('"', '""', (string) $table) . '"';
            $tables[(string) $table] = array_map('strval', $pdo->query("PRAGMA {$schema}.table_info({$quoted})")->fetchAll(\PDO::FETCH_COLUMN, 1));
        }
        return $tables;
    }

    private static function copyRows(\PDO $pdo, array $tables): void
    {
        foreach ($tables as $table => $columns) {
            $pdo->exec('DELETE FROM main.' . $table);
            if ($columns !== [] && !in_array($table, self::TRANSIENT_TABLES, true)) {
                $list = implode(', ', $columns);
                $pdo->exec("INSERT INTO main.{$table} ({$list}) SELECT {$list} FROM source.{$table}");
            }
        }
        $pdo->exec('DELETE FROM main.sqlite_sequence');
        if ($pdo->query("SELECT 1 FROM source.sqlite_master WHERE name = 'sqlite_sequence'")->fetchColumn() !== false) {
            $names = implode(', ', array_map($pdo->quote(...), array_keys($tables)));
            $pdo->exec("INSERT INTO main.sqlite_sequence (name, seq) SELECT name, seq FROM source.sqlite_sequence WHERE name IN ({$names})");
        }
    }

    /**
     * Loads the rows of a foreign database into this fresh one. Only data is taken over, never schema.
     *
     * @throws \UnexpectedValueException "incomplete" or "newer"
     */
    public function importDatabase(string $source): void
    {
        if (file_get_contents($source, false, null, 0, 16) !== "SQLite format 3\0") {
            throw new \UnexpectedValueException('incomplete');
        }
        try {
            $foreign = self::openDatabase($source);
            $odd = $foreign->query("SELECT COUNT(*) FROM sqlite_master WHERE type IN ('trigger', 'view') OR sql LIKE 'CREATE VIRTUAL%'")->fetchColumn();
            if ((int) $odd > 0 || $foreign->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
                throw new \UnexpectedValueException('incomplete');
            }
            $theirs = self::schemaOf($foreign);
            $foreign = null;
            $ours = self::schemaOf($this->pdo);
            foreach (['sends', 'settings', 'accounts', 'users'] as $needed) {
                if (!isset($theirs[$needed])) {
                    throw new \UnexpectedValueException('incomplete');
                }
            }
            $plan = [];
            foreach ($ours as $table => $columns) {
                $plan[$table] = array_values(array_intersect($columns, $theirs[$table] ?? []));
            }
            foreach ($theirs as $table => $columns) {
                if (!isset($ours[$table]) || array_diff($columns, $ours[$table]) !== []) {
                    throw new \UnexpectedValueException('newer');
                }
            }
            $this->replaceRows($source, $plan);
            $this->pdo->exec('UPDATE send_runs SET finished_at = started_at WHERE finished_at IS NULL');
            $this->migrateTickedMailTemplates();
            foreach (['SELECT card_name FROM sends', 'SELECT upload_name FROM sends', 'SELECT upload_name FROM qsl_requests', 'SELECT file_name FROM card_designs'] as $sql) {
                foreach ($this->pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN) as $name) {
                    $name = (string) $name;
                    if ($name === '.' || $name === '..' || preg_match('#[/\\\\\x00]#', $name) === 1) {
                        throw new \UnexpectedValueException('incomplete');
                    }
                }
            }
        } catch (\PDOException) {
            throw new \UnexpectedValueException('incomplete');
        }
    }

    private function replaceRows(string $source, array $plan): void
    {
        $this->pdo->exec('ATTACH DATABASE ' . $this->pdo->quote($source) . ' AS source');
        try {
            $this->pdo->exec('BEGIN IMMEDIATE');
            try {
                self::copyRows($this->pdo, $plan);
                $this->pdo->exec('COMMIT');
            } catch (\Throwable $exc) {
                $this->pdo->exec('ROLLBACK');
                throw $exc;
            }
        } finally {
            $this->pdo->exec('DETACH DATABASE source');
        }
    }

    /** Replaces every row with those of a database prepared by importDatabase(), in one transaction. */
    public function restoreDatabase(string $prepared): void
    {
        $this->replaceRows($prepared, self::schemaOf($this->pdo));
    }

    public function hasActiveLocalAdmin(): bool
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND active = 1")->fetchColumn() > 0;
    }

    /** @return array{accounts:int,sends:int,received:int,designs:int,layouts:int} */
    public function dataCounts(): array
    {
        $count = fn(string $from): int => (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $from)->fetchColumn();
        return [
            'accounts' => $count('accounts'),
            'sends' => $count('sends'),
            'received' => $count("sends WHERE upload_name IS NOT NULL AND upload_name != ''"),
            'designs' => $count('card_designs WHERE removed_at IS NULL'),
            'layouts' => $count('card_layouts'),
        ];
    }

    /** Card designs used to live directly in designs/; they belong to the legacy account. */
    private function migrateLegacyDesigns(): void
    {
        $legacyFiles = glob($this->designDir . '/*.png') ?: [];
        if ($legacyFiles === []) {
            return;
        }
        $targetDir = $this->accountDesignDir(self::LEGACY_ACCOUNT_ID);
        foreach ($legacyFiles as $file) {
            $target = $targetDir . '/' . basename($file);
            if (!is_file($target)) {
                rename($file, $target);
            }
        }
    }

    /** @return list<string> */
    private function columns(string $table): array
    {
        $stmt = $this->pdo->query('PRAGMA table_info(' . $table . ')');
        return $stmt ? array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN, 1)) : [];
    }

    public function useAccount(int $accountId): void
    {
        $this->accountId = $accountId;
    }

    public function accountId(): int
    {
        return $this->accountId;
    }

    public function getSetting(string $key, ?string $default = null): ?string
    {
        return $this->readSetting($this->accountId, $key, $default);
    }

    public function setSetting(string $key, string $value): void
    {
        $this->writeSetting($this->accountId, $key, $value);
    }

    /**
     * Own QTH entries of the active account per station id.
     *
     * @return array<int, array{qth:string,replace:bool}>
     */
    public function stationQths(): array
    {
        $stmt = $this->pdo->prepare("SELECT key, value FROM settings WHERE account_id = ? AND key LIKE 'station\\_qth\\_%' ESCAPE '\\'");
        $stmt->execute([$this->accountId]);
        $entries = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_KEY_PAIR) as $key => $value) {
            $data = json_decode((string) $value, true);
            if (is_array($data) && is_string($data['qth'] ?? null) && $data['qth'] !== '') {
                $entries[(int) substr((string) $key, strlen('station_qth_'))] = ['qth' => $data['qth'], 'replace' => !empty($data['replace'])];
            }
        }
        return $entries;
    }

    /** An empty QTH removes the entry of that station. */
    public function setStationQth(int $stationId, string $qth, bool $replace): void
    {
        $delete = $this->pdo->prepare('DELETE FROM settings WHERE account_id = ? AND key = ?');
        // Left over from a development version that kept one QTH per account.
        $delete->execute([$this->accountId, 'own_qth']);
        $key = 'station_qth_' . $stationId;
        if ($qth === '') {
            $delete->execute([$this->accountId, $key]);
            return;
        }
        $this->setSetting($key, json_encode(['qth' => $qth, 'replace' => $replace], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function getGlobalSetting(string $key, ?string $default = null): ?string
    {
        return $this->readSetting(self::GLOBAL_ACCOUNT_ID, $key, $default);
    }

    public function setGlobalSetting(string $key, string $value): void
    {
        $this->writeSetting(self::GLOBAL_ACCOUNT_ID, $key, $value);
    }

    public function deleteGlobalSetting(string $key): void
    {
        $this->pdo->prepare('DELETE FROM settings WHERE account_id = ? AND key = ?')
            ->execute([self::GLOBAL_ACCOUNT_ID, $key]);
    }

    private function readSetting(int $accountId, string $key, ?string $default): ?string
    {
        $stmt = $this->pdo->prepare('SELECT value FROM settings WHERE account_id = ? AND key = ?');
        $stmt->execute([$accountId, $key]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? $default : (string) $row['value'];
    }

    private function writeSetting(int $accountId, string $key, string $value): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO settings (account_id, key, value, updated_at)
             VALUES (?, ?, ?, ?)
             ON CONFLICT(account_id, key) DO UPDATE SET
                value = excluded.value,
                updated_at = excluded.updated_at'
        );
        $stmt->execute([$accountId, $key, $value, gmdate('c')]);
    }

    /** @return list<array{id:int,name:string,subject:string,body:string,is_default:bool,kind:string,updated_at:string}> */
    public function listMailTemplates(): array
    {
        $this->ensureAdminMailTemplates();
        $stmt = $this->pdo->prepare(
            'SELECT id, name, subject, body, is_default, kind, updated_at
             FROM mail_templates
             WHERE account_id = ?
             ORDER BY is_default DESC, id ASC'
        );
        $stmt->execute([$this->accountId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        return array_map([self::class, 'hydrateMailTemplate'], $rows);
    }

    /** @return list<array{id:int,name:string,subject:string,body:string,is_default:bool,kind:string,updated_at:string}> */
    public function listAdminMailTemplates(): array
    {
        $this->ensureAdminMailTemplates();
        $stmt = $this->pdo->prepare(
            'SELECT id, name, subject, body, is_default, kind, updated_at
             FROM mail_templates
             WHERE account_id = ? AND kind IN (?, ?)
             ORDER BY CASE kind WHEN ? THEN 0 ELSE 1 END, id ASC'
        );
        $stmt->execute([self::GLOBAL_ACCOUNT_ID, MailTemplates::KIND_PSE, MailTemplates::KIND_TNX, MailTemplates::KIND_PSE]);
        return array_map([self::class, 'hydrateMailTemplate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** @return array{id:int,name:string,subject:string,body:string,is_default:bool,kind:string,updated_at:string}|null */
    public function getMailTemplate(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT id, name, subject, body, is_default, kind, updated_at FROM mail_templates WHERE id = ? AND account_id = ?'
        );
        $stmt->execute([$id, $this->accountId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::hydrateMailTemplate($row);
    }

    /** @return array{id:int,name:string,subject:string,body:string,is_default:bool,kind:string,updated_at:string} */
    public function adminMailTemplate(string $kind): array
    {
        $this->ensureAdminMailTemplates();
        $kind = $kind === MailTemplates::KIND_TNX ? MailTemplates::KIND_TNX : MailTemplates::KIND_PSE;
        $stmt = $this->pdo->prepare(
            'SELECT id, name, subject, body, is_default, kind, updated_at
             FROM mail_templates WHERE account_id = ? AND kind = ? ORDER BY id ASC LIMIT 1'
        );
        $stmt->execute([self::GLOBAL_ACCOUNT_ID, $kind]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? MailTemplates::shippedTemplate($kind) + ['updated_at' => ''] : self::hydrateMailTemplate($row);
    }

    /** Ticked own copy for this kind, otherwise the administrator default. */
    public function sendMailTemplate(string $kind): array
    {
        $kind = $kind === MailTemplates::KIND_TNX ? MailTemplates::KIND_TNX : MailTemplates::KIND_PSE;
        $stmt = $this->pdo->prepare(
            'SELECT id, name, subject, body, is_default, kind, updated_at
             FROM mail_templates
             WHERE account_id = ? AND kind = ? AND is_default = 1
             ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$this->accountId, $kind]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? $this->adminMailTemplate($kind) : self::hydrateMailTemplate($row);
    }

    /** @return array{id:int,name:string,subject:string,body:string,is_default:bool,kind:string,updated_at:string} */
    public function defaultMailTemplate(): array
    {
        return $this->sendMailTemplate(MailTemplates::KIND_PSE);
    }

    /** @return array{id:int,name:string,subject:string,body:string,is_default:bool,kind:string,updated_at:string} */
    public function saveMailTemplate(
        ?int $id,
        string $name,
        string $subject,
        string $body,
        bool $makeDefault = false,
        string $kind = '',
    ): array {
        [$cleanName, $cleanSubject, $cleanBody] = $this->cleanMailTemplate($name, $subject, $body);
        $kind = $this->normalizeTemplateKind($kind);
        $now = gmdate('c');
        $existing = ($id !== null && $id > 0) ? $this->getMailTemplate($id) : null;
        if ($existing !== null && $kind === '') {
            $kind = $existing['kind'];
        }

        if ($makeDefault && $kind !== '') {
            $clear = $this->pdo->prepare('UPDATE mail_templates SET is_default = 0 WHERE account_id = ? AND kind = ?');
            $clear->execute([$this->accountId, $kind]);
        }

        if ($existing !== null) {
            $isDefault = $kind !== '' ? $makeDefault : ($makeDefault || $existing['is_default']);
            $stmt = $this->pdo->prepare(
                'UPDATE mail_templates
                 SET name = ?, subject = ?, body = ?, is_default = ?, kind = ?, updated_at = ?
                 WHERE id = ? AND account_id = ?'
            );
            $stmt->execute([$cleanName, $cleanSubject, $cleanBody, $isDefault ? 1 : 0, $kind, $now, $existing['id'], $this->accountId]);
            $savedId = $existing['id'];
        } else {
            $isDefault = $makeDefault;
            $stmt = $this->pdo->prepare(
                'INSERT INTO mail_templates (account_id, name, subject, body, is_default, kind, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$this->accountId, $cleanName, $cleanSubject, $cleanBody, $isDefault ? 1 : 0, $kind, $now]);
            $savedId = (int) $this->pdo->lastInsertId();
        }

        return $this->getMailTemplate($savedId) ?? $this->defaultMailTemplate();
    }

    /** @return array{id:int,name:string,subject:string,body:string,is_default:bool,kind:string,updated_at:string} */
    public function saveAdminMailTemplate(string $kind, string $name, string $subject, string $body): array
    {
        $kind = $kind === MailTemplates::KIND_TNX ? MailTemplates::KIND_TNX : MailTemplates::KIND_PSE;
        [$cleanName, $cleanSubject, $cleanBody] = $this->cleanMailTemplate($name, $subject, $body);
        $current = $this->adminMailTemplate($kind);
        $now = gmdate('c');
        if (($current['id'] ?? 0) > 0) {
            $stmt = $this->pdo->prepare(
                'UPDATE mail_templates
                 SET name = ?, subject = ?, body = ?, is_default = 1, kind = ?, updated_at = ?
                 WHERE id = ? AND account_id = ?'
            );
            $stmt->execute([$cleanName, $cleanSubject, $cleanBody, $kind, $now, $current['id'], self::GLOBAL_ACCOUNT_ID]);
        } else {
            $stmt = $this->pdo->prepare(
                'INSERT INTO mail_templates (account_id, name, subject, body, is_default, kind, updated_at)
                 VALUES (?, ?, ?, ?, 1, ?, ?)'
            );
            $stmt->execute([self::GLOBAL_ACCOUNT_ID, $cleanName, $cleanSubject, $cleanBody, $kind, $now]);
        }
        return $this->adminMailTemplate($kind);
    }

    public function deleteMailTemplate(int $id): bool
    {
        $existing = $this->getMailTemplate($id);
        if ($existing === null) {
            return false;
        }
        $stmt = $this->pdo->prepare('DELETE FROM mail_templates WHERE id = ? AND account_id = ?');
        $stmt->execute([$id, $this->accountId]);
        return true;
    }

    /**
     * {{band}} used to insert the frequency. Existing texts that wrote "{{band}} MHz"
     * keep showing the frequency through {{freq}}. Other uses of {{band}} stay unchanged.
     */
    private function migrateBandFrequencyPlaceholders(): void
    {
        if ($this->getGlobalSetting('mail_freq_placeholder') === '1') {
            return;
        }
        $rows = $this->pdo->query('SELECT id, subject, body FROM mail_templates')->fetchAll(\PDO::FETCH_ASSOC);
        $update = $this->pdo->prepare('UPDATE mail_templates SET subject = ?, body = ? WHERE id = ?');
        foreach ($rows as $row) {
            $subject = str_replace('{{band}} MHz', '{{freq}} MHz', (string) $row['subject']);
            $body = str_replace('{{band}} MHz', '{{freq}} MHz', (string) $row['body']);
            if ($subject !== (string) $row['subject'] || $body !== (string) $row['body']) {
                $update->execute([$subject, $body, (int) $row['id']]);
            }
        }
        $thanks = $this->pdo->query("SELECT account_id, key, value FROM settings WHERE key IN ('thanks_mail_subject', 'thanks_mail_body')")->fetchAll(\PDO::FETCH_ASSOC);
        $write = $this->pdo->prepare('UPDATE settings SET value = ? WHERE account_id = ? AND key = ?');
        foreach ($thanks as $row) {
            $value = str_replace('{{band}} MHz', '{{freq}} MHz', (string) $row['value']);
            if ($value !== (string) $row['value']) {
                $write->execute([$value, (int) $row['account_id'], (string) $row['key']]);
            }
        }
        $this->setGlobalSetting('mail_freq_placeholder', '1');
    }

    /**
     * Any own template used to win over the administrator default. Tick the one each account
     * was sending with, so that only ticked templates counting changes nothing for them.
     */
    private function migrateTickedMailTemplates(): void
    {
        if ($this->getGlobalSetting('mail_template_ticked_only') === '1') {
            return;
        }
        $this->pdo->prepare(
            "UPDATE mail_templates SET is_default = 1 WHERE id IN (
                SELECT MAX(id) FROM mail_templates
                WHERE account_id != ? AND kind IN ('pse', 'tnx')
                GROUP BY account_id, kind HAVING MAX(is_default) = 0)"
        )->execute([self::GLOBAL_ACCOUNT_ID]);
        $this->setGlobalSetting('mail_template_ticked_only', '1');
    }

    private function ensureAdminMailTemplates(): void
    {
        foreach ([MailTemplates::KIND_PSE, MailTemplates::KIND_TNX] as $kind) {
            $stmt = $this->pdo->prepare('SELECT id FROM mail_templates WHERE account_id = ? AND kind = ? LIMIT 1');
            $stmt->execute([self::GLOBAL_ACCOUNT_ID, $kind]);
            if ($stmt->fetchColumn() !== false) {
                continue;
            }
            $shipped = MailTemplates::shippedTemplate($kind);
            $insert = $this->pdo->prepare(
                'INSERT INTO mail_templates (account_id, name, subject, body, is_default, kind, updated_at)
                 VALUES (?, ?, ?, ?, 1, ?, ?)'
            );
            $insert->execute([
                self::GLOBAL_ACCOUNT_ID,
                $shipped['name'],
                $shipped['subject'],
                $shipped['body'],
                $kind,
                gmdate('c'),
            ]);
        }
    }

    /** @return array{0:string,1:string,2:string} */
    private function cleanMailTemplate(string $name, string $subject, string $body): array
    {
        $cleanName = Mapping::text($name);
        if ($cleanName === '') {
            throw new \InvalidArgumentException(I18n::t('store.template_name'));
        }
        $cleanSubject = MailTemplates::canonicalizePlaceholders(trim((string) preg_replace('/[\r\n]+/', ' ', $subject)));
        if ($cleanSubject === '') {
            throw new \InvalidArgumentException(I18n::t('store.template_subject'));
        }
        $cleanBody = MailTemplates::canonicalizePlaceholders(MailTemplates::normalizeLineEndings($body));
        if (MailHtml::looksLikeHtml($cleanBody)) {
            $cleanBody = MailHtml::sanitize($cleanBody);
        }
        if (MailHtml::isEmpty($cleanBody)) {
            throw new \InvalidArgumentException(I18n::t('store.template_body'));
        }
        return [$cleanName, $cleanSubject, $cleanBody];
    }

    private function normalizeTemplateKind(string $kind): string
    {
        return in_array($kind, [MailTemplates::KIND_PSE, MailTemplates::KIND_TNX], true) ? $kind : '';
    }

    /** @return array{name:string,subject:string,body:string} */
    public function adminThanksMail(): array
    {
        return $this->thanksFromSettings(self::GLOBAL_ACCOUNT_ID, MailTemplates::shippedTexts()['thanks']);
    }

    /** @return array{name:string,subject:string,body:string} */
    public function thanksMail(): array
    {
        $ownBody = $this->readSetting($this->accountId, 'thanks_mail_body', null);
        if ($this->accountId !== self::GLOBAL_ACCOUNT_ID && is_string($ownBody) && trim($ownBody) !== '') {
            return $this->thanksFromSettings($this->accountId, $this->adminThanksMail());
        }
        return $this->adminThanksMail();
    }

    /** @param array{name:string,subject:string,body:string} $fallback
     *  @return array{name:string,subject:string,body:string} */
    private function thanksFromSettings(int $accountId, array $fallback): array
    {
        $name = trim((string) ($this->readSetting($accountId, 'thanks_mail_name', $fallback['name']) ?? $fallback['name']));
        $subject = trim((string) ($this->readSetting($accountId, 'thanks_mail_subject', $fallback['subject']) ?? $fallback['subject']));
        $body = (string) ($this->readSetting($accountId, 'thanks_mail_body', $fallback['body']) ?? $fallback['body']);
        return [
            'name' => $name !== '' ? $name : $fallback['name'],
            'subject' => $subject !== '' ? $subject : $fallback['subject'],
            'body' => $body !== '' ? $body : $fallback['body'],
        ];
    }

    /** @return array{name:string,subject:string,body:string} */
    public function saveThanksMail(string $name, string $subject, string $body): array
    {
        $this->writeThanksMail($this->accountId, $name, $subject, $body);
        return $this->thanksMail();
    }

    /** @return array{name:string,subject:string,body:string} */
    public function saveAdminThanksMail(string $name, string $subject, string $body): array
    {
        $this->writeThanksMail(self::GLOBAL_ACCOUNT_ID, $name, $subject, $body);
        return $this->adminThanksMail();
    }

    private function writeThanksMail(int $accountId, string $name, string $subject, string $body): void
    {
        [$cleanName, $cleanSubject, $cleanBody] = $this->cleanMailTemplate($name, $subject, $body);
        $this->writeSetting($accountId, 'thanks_mail_name', $cleanName);
        $this->writeSetting($accountId, 'thanks_mail_subject', $cleanSubject);
        $this->writeSetting($accountId, 'thanks_mail_body', $cleanBody);
    }

    /**
     * @return array{version:int,default:array{name:string,subject:string,body:string},tnx:array{name:string,subject:string,body:string},thanks:array{name:string,subject:string,body:string}}
     */
    public function exportStandardMailTexts(): array
    {
        $pse = $this->adminMailTemplate(MailTemplates::KIND_PSE);
        $tnx = $this->adminMailTemplate(MailTemplates::KIND_TNX);
        $pack = static fn(array $template): array => [
            'name' => $template['name'],
            'subject' => MailTemplates::canonicalizePlaceholders($template['subject']),
            'body' => MailTemplates::canonicalizePlaceholders($template['body']),
        ];
        return [
            'version' => 1,
            'default' => $pack($pse),
            'tnx' => $pack($tnx),
            'thanks' => $this->adminThanksMail(),
        ];
    }

    /** @param array<string, mixed> $payload */
    public function importStandardMailTexts(array $payload): void
    {
        $default = is_array($payload['default'] ?? null) ? $payload['default'] : null;
        $tnx = is_array($payload['tnx'] ?? null) ? $payload['tnx'] : null;
        $thanks = is_array($payload['thanks'] ?? null) ? $payload['thanks'] : null;
        if ($default === null && $tnx === null && $thanks === null) {
            throw new \InvalidArgumentException(I18n::t('store.mail_texts_invalid'));
        }
        if ($default !== null) {
            $current = $this->adminMailTemplate(MailTemplates::KIND_PSE);
            $this->saveAdminMailTemplate(
                MailTemplates::KIND_PSE,
                (string) ($default['name'] ?? $current['name']),
                (string) ($default['subject'] ?? $current['subject']),
                (string) ($default['body'] ?? $current['body']),
            );
        }
        if ($tnx !== null) {
            $current = $this->adminMailTemplate(MailTemplates::KIND_TNX);
            $this->saveAdminMailTemplate(
                MailTemplates::KIND_TNX,
                (string) ($tnx['name'] ?? $current['name']),
                (string) ($tnx['subject'] ?? $current['subject']),
                (string) ($tnx['body'] ?? $current['body']),
            );
        }
        if ($thanks !== null) {
            $currentThanks = $this->adminThanksMail();
            $this->saveAdminThanksMail(
                (string) ($thanks['name'] ?? $currentThanks['name']),
                (string) ($thanks['subject'] ?? $currentThanks['subject']),
                (string) ($thanks['body'] ?? $currentThanks['body']),
            );
        }
    }

    /** @return array{id:int,name:string,subject:string,body:string,is_default:bool,kind:string,updated_at:string} */
    private static function hydrateMailTemplate(array $row): array
    {
        $kind = (string) ($row['kind'] ?? '');
        return [
            'id' => (int) $row['id'],
            'name' => (string) ($row['name'] ?? ''),
            'subject' => (string) ($row['subject'] ?? ''),
            'body' => (string) ($row['body'] ?? ''),
            'is_default' => ((int) ($row['is_default'] ?? 0)) !== 0,
            'kind' => in_array($kind, [MailTemplates::KIND_PSE, MailTemplates::KIND_TNX], true) ? $kind : '',
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    public function contactNames(int $qsoId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT qso_id, callsign, first_name, last_name, source, looked_up_at FROM contact_names WHERE account_id = ? AND qso_id = ?');
        $stmt->execute([$this->accountId, $qsoId]);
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
            'INSERT INTO contact_names (account_id, qso_id, callsign, first_name, last_name, source, looked_up_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(account_id, qso_id) DO UPDATE SET
                callsign = excluded.callsign,
                first_name = excluded.first_name,
                last_name = excluded.last_name,
                source = excluded.source,
                looked_up_at = excluded.looked_up_at'
        );
        $stmt->execute([
            $this->accountId,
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
        $stmt = $this->pdo->prepare('SELECT qso_id, pse_qsl, tnx_qsl, comment, updated_at FROM card_options WHERE account_id = ? AND qso_id = ?');
        $stmt->execute([$this->accountId, $qsoId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return [
            'qso_id' => (int) $row['qso_id'],
            'pse_qsl' => $row['pse_qsl'] === null ? null : ((int) $row['pse_qsl'] !== 0 && (int) ($row['tnx_qsl'] ?? 0) === 0),
            'tnx_qsl' => $row['tnx_qsl'] === null ? null : ((int) $row['tnx_qsl'] !== 0),
            'comment' => (string) ($row['comment'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    public function saveCardOptions(int $qsoId, ?bool $pseQsl, ?bool $tnxQsl, string $comment): void
    {
        if ($pseQsl === true && $tnxQsl === true) {
            $pseQsl = false;
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO card_options (account_id, qso_id, pse_qsl, tnx_qsl, comment, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT(account_id, qso_id) DO UPDATE SET
                pse_qsl = excluded.pse_qsl,
                tnx_qsl = excluded.tnx_qsl,
                comment = excluded.comment,
                updated_at = excluded.updated_at'
        );
        $stmt->execute([
            $this->accountId,
            $qsoId,
            $pseQsl === null ? null : ($pseQsl ? 1 : 0),
            $tnxQsl === null ? null : ($tnxQsl ? 1 : 0),
            Mapping::normalizeComment($comment),
            gmdate('c'),
        ]);
    }

    public function callbookLookup(int $qsoId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT qso_id, callsign, email, email_source, looked_up_at FROM callbook_lookups WHERE account_id = ? AND qso_id = ?');
        $stmt->execute([$this->accountId, $qsoId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function saveCallbookLookup(int $qsoId, string $callsign, ?string $email, ?string $source): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO callbook_lookups (account_id, qso_id, callsign, email, email_source, looked_up_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT(account_id, qso_id) DO UPDATE SET
                callsign = excluded.callsign,
                email = excluded.email,
                email_source = excluded.email_source,
                looked_up_at = excluded.looked_up_at'
        );
        $stmt->execute([$this->accountId, $qsoId, $callsign, $email, $source, gmdate('c')]);
    }

    public static function callsignKey(string $callsign): string
    {
        return strtoupper(trim($callsign));
    }

    /** @return array{callsign:string,email:string,locked:bool,updated_at:string}|null */
    public function callsignLock(string $callsign): ?array
    {
        $key = self::callsignKey($callsign);
        if ($key === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT callsign, email, locked, updated_at FROM callsign_locks WHERE account_id = ? AND callsign = ?');
        $stmt->execute([$this->accountId, $key]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return [
            'callsign' => (string) $row['callsign'],
            'email' => (string) $row['email'],
            'locked' => ((int) $row['locked']) !== 0,
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    public function isCallsignLocked(string $callsign): bool
    {
        $row = $this->callsignLock($callsign);
        return $row !== null && $row['locked'] && EmailResolve::normalizeEmail($row['email']) !== null;
    }

    public function saveCallsignLock(string $callsign, string $email, bool $locked = true): void
    {
        $key = self::callsignKey($callsign);
        $normalized = EmailResolve::normalizeEmail($email);
        if ($key === '' || $normalized === null) {
            throw new \InvalidArgumentException('Adresse oder Rufzeichen fehlt');
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO callsign_locks (account_id, callsign, email, locked, updated_at)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(account_id, callsign) DO UPDATE SET
                email = excluded.email,
                locked = excluded.locked,
                updated_at = excluded.updated_at'
        );
        $stmt->execute([$this->accountId, $key, $normalized, $locked ? 1 : 0, gmdate('c')]);
    }

    public function clearCallsignLock(string $callsign): void
    {
        $stmt = $this->pdo->prepare('UPDATE callsign_locks SET locked = 0, updated_at = ? WHERE account_id = ? AND callsign = ?');
        $stmt->execute([gmdate('c'), $this->accountId, self::callsignKey($callsign)]);
    }

    /**
     * One-time move from one design per station to the design library. Every uploaded station design
     * (designs/<account>/<station>.png) becomes an own design of its account and stays preselected for
     * that station. A remaining bundled card, if present and not withdrawn, becomes an own design of
     * the legacy account. Missing card files skip that import; the old files stay in place.
     */
    public function migrateDesignLibrary(string $bundledDesign): void
    {
        if ($this->getGlobalSetting(self::DESIGN_LIBRARY_FLAG) !== null) {
            return;
        }
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            if ($this->getGlobalSetting(self::DESIGN_LIBRARY_FLAG) === null) {
                foreach (glob($this->designDir . '/*', GLOB_ONLYDIR) ?: [] as $accountDir) {
                    $accountId = basename($accountDir);
                    if (!ctype_digit($accountId)) {
                        continue;
                    }
                    foreach (glob($accountDir . '/*.png') ?: [] as $file) {
                        $stationId = basename($file, '.png');
                        $bytes = @file_get_contents($file);
                        if (!ctype_digit($stationId) || !is_string($bytes) || $bytes === '') {
                            continue;
                        }
                        $designId = $this->insertDesign(
                            self::DESIGN_OWN,
                            (int) $accountId,
                            'Bisheriges Design Stationsprofil ' . $stationId,
                            $bytes,
                            self::DESIGN_ORIGIN_MIGRATION,
                            (int) $stationId,
                        );
                        $this->writeSetting((int) $accountId, self::designChoiceSetting((int) $stationId), (string) $designId);
                    }
                }
                $bundled = self::readableBundledCard($bundledDesign);
                if ($bundled !== null) {
                    try {
                        $png = Cards::toPng($bundled);
                    } catch (\Throwable) {
                        $png = '';
                    }
                    if ($png !== '') {
                        $designId = $this->insertDesign(
                            self::DESIGN_OWN,
                            self::LEGACY_ACCOUNT_ID,
                            'Bisherige Vorgabe-Karte',
                            $png,
                            self::DESIGN_ORIGIN_MIGRATION,
                            null,
                        );
                        $this->writeSetting(self::LEGACY_ACCOUNT_ID, self::SETTING_DESIGN_DEFAULT, (string) $designId);
                    }
                }
                $this->writeSetting(self::GLOBAL_ACCOUNT_ID, self::DESIGN_LIBRARY_FLAG, gmdate('c'));
            }
            $this->pdo->exec('COMMIT');
        } catch (\Throwable $exc) {
            $this->pdo->exec('ROLLBACK');
            throw $exc;
        }
    }

    public static function designChoiceSetting(int $stationId): string
    {
        return 'design_choice_station_' . max(0, $stationId);
    }

    /** Key of the active account's own copy of a standard card's layout for one station. */
    public static function stationLayoutKey(string $designKey, int $stationId): string
    {
        return $designKey . '@' . $stationId;
    }

    /**
     * Layout key holding the active account's copy of a standard card for this station, or null.
     * Copies saved before they were kept per station use the plain key and apply to every station.
     */
    public function layoutCopyKey(string $designKey, int $stationId): ?string
    {
        if ($stationId > 0 && $this->getLayout(self::stationLayoutKey($designKey, $stationId)) !== null) {
            return self::stationLayoutKey($designKey, $stationId);
        }
        return $this->getLayout($designKey) !== null ? $designKey : null;
    }

    /**
     * Default card chosen for one station of the active account. The send page preselects it and a
     * later automatic send is meant to use the same value. "available" is false once the chosen card,
     * or the chosen copy of a standard card, has been deleted.
     *
     * @return array{key:string,name:string,available:bool}|null
     */
    public function defaultDesign(int $stationId): ?array
    {
        $data = json_decode((string) $this->getSetting('default_design_station_' . $stationId, ''), true);
        if (!is_array($data) || !is_string($data['key'] ?? null) || $data['key'] === '') {
            return null;
        }
        $key = $data['key'];
        $available = empty($data['gone']);
        $name = (string) ($data['name'] ?? '');
        if ($available && $key !== 'station') {
            $design = ctype_digit($key) ? $this->visibleDesign((int) $key) : null;
            $available = $design !== null && is_file($this->designFilePath($design));
            if ($available) {
                $name = (string) $design['name'];
            }
        }
        return ['key' => $key, 'name' => $name, 'available' => $available];
    }

    public function setDefaultDesign(int $stationId, string $key, string $name): void
    {
        $this->setSetting('default_design_station_' . $stationId, json_encode(['key' => $key, 'name' => $name], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function clearDefaultDesign(int $stationId): void
    {
        $this->pdo->prepare('DELETE FROM settings WHERE account_id = ? AND key = ?')
            ->execute([$this->accountId, 'default_design_station_' . $stationId]);
    }

    /** Remembers that the copy behind the default card was deleted, until another default is chosen. */
    public function dropDefaultDesignCopy(int $stationId, string $key): void
    {
        $current = $this->defaultDesign($stationId);
        if ($current !== null && $current['key'] === $key) {
            $this->setSetting('default_design_station_' . $stationId, json_encode(['key' => $key, 'name' => $current['name'], 'gone' => true], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }
    }

    /** Lets every default of one account that named $from follow the card to $to. */
    public function moveDefaultDesign(int $accountId, string $from, string $to, ?int $stationId = null): void
    {
        $previous = $this->accountId;
        $this->accountId = $accountId;
        try {
            $stmt = $this->pdo->prepare("SELECT key FROM settings WHERE account_id = ? AND key LIKE 'default\\_design\\_station\\_%' ESCAPE '\\'");
            $stmt->execute([$accountId]);
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $setting) {
                $id = (int) substr((string) $setting, strlen('default_design_station_'));
                $current = $this->defaultDesign($id);
                if (($stationId === null || $stationId === $id) && $current !== null && $current['available'] && $current['key'] === $from) {
                    $this->setDefaultDesign($id, $to, $current['name']);
                }
            }
        } finally {
            $this->accountId = $previous;
        }
    }

    /** Blank cards for everyone plus the active account's own designs, own first. @return list<array<string, mixed>> */
    public function listDesigns(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM card_designs
             WHERE removed_at IS NULL AND (scope = ? OR (scope = ? AND account_id = ?))
             ORDER BY CASE scope WHEN ? THEN 0 ELSE 1 END, created_at, id'
        );
        $stmt->execute([self::DESIGN_BLANK, self::DESIGN_OWN, $this->accountId, self::DESIGN_OWN]);
        return array_map(self::hydrateDesign(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** A design the active account may use: any blank card or one of its own designs, never removed ones. */
    public function visibleDesign(int $designId): ?array
    {
        $design = $this->getDesign($designId);
        if ($design === null || $design['removed_at'] !== null) {
            return null;
        }
        if ($design['scope'] === self::DESIGN_BLANK || $design['account_id'] === $this->accountId) {
            return $design;
        }
        return null;
    }

    public function getDesign(int $designId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM card_designs WHERE id = ?');
        $stmt->execute([$designId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::hydrateDesign($row);
    }

    /** Visible standard cards, keyed later by file name rather than by the local id. @return list<array<string, mixed>> */
    public function listBlankCards(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM card_designs WHERE scope = ? AND removed_at IS NULL ORDER BY id"
        );
        $stmt->execute([self::DESIGN_BLANK]);
        return array_map(self::hydrateDesign(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function blankCardByFile(string $fileName): ?array
    {
        $wanted = strtolower(basename($fileName));
        foreach ($this->listBlankCards() as $design) {
            if (strtolower(basename((string) $design['file_name'])) === $wanted) {
                return $design;
            }
        }
        return null;
    }

    /** Own designs belong to the active account; blank cards to nobody in particular. */
    public function addDesign(string $scope, string $name, string $pngBytes): int
    {
        if (!in_array($scope, [self::DESIGN_BLANK, self::DESIGN_OWN], true)) {
            throw new \InvalidArgumentException('Unbekannte Design-Art: ' . $scope);
        }
        $accountId = $scope === self::DESIGN_BLANK ? self::GLOBAL_ACCOUNT_ID : $this->accountId;
        return $this->insertDesign($scope, $accountId, $name, $pngBytes, self::DESIGN_ORIGIN_UPLOAD, null);
    }

    public function renameDesign(int $designId, string $name): void
    {
        $stmt = $this->pdo->prepare('UPDATE card_designs SET name = ?, updated_at = ? WHERE id = ? AND removed_at IS NULL');
        $stmt->execute([self::designName($name), gmdate('c'), $designId]);
    }

    /**
     * Hides the design from every selection and deletes its image. The row stays, so sends and
     * protocol entries keep naming the design; their rendered cards are stored separately.
     */
    public function removeDesign(int $designId): void
    {
        $design = $this->getDesign($designId);
        if ($design === null || $design['removed_at'] !== null) {
            return;
        }
        $stmt = $this->pdo->prepare('UPDATE card_designs SET removed_at = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([gmdate('c'), gmdate('c'), $designId]);
        $path = $this->designFilePath($design);
        @unlink($path);
        if (($design['scope'] ?? '') === self::DESIGN_BLANK) {
            $legacy = $this->designDir . '/blanko/' . basename((string) $design['file_name']);
            if ($legacy !== $path) {
                @unlink($legacy);
            }
        }
    }

    /** Layout of the active account for one design key, or null when the card still uses the previous lettering. */
    public function getLayout(string $designKey): ?array
    {
        $stmt = $this->pdo->prepare('SELECT layout_json FROM card_layouts WHERE account_id = ? AND design_key = ?');
        $stmt->execute([$this->accountId, $designKey]);
        $json = $stmt->fetchColumn();
        return CardLayout::decode(is_string($json) ? $json : null);
    }

    public function saveLayout(string $designKey, array $layout): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO card_layouts (account_id, design_key, layout_json, updated_at) VALUES (?, ?, ?, ?)
             ON CONFLICT(account_id, design_key) DO UPDATE SET layout_json = excluded.layout_json, updated_at = excluded.updated_at'
        );
        $stmt->execute([$this->accountId, $designKey, CardLayout::encode($layout), gmdate('c')]);
    }

    public function clearLayout(string $designKey): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM card_layouts WHERE account_id = ? AND design_key = ?');
        $stmt->execute([$this->accountId, $designKey]);
    }

    /** Layout an administrator set for a standard card, used by accounts without their own layout. */
    public function getSharedLayout(string $designKey): ?array
    {
        $stmt = $this->pdo->prepare('SELECT layout_json FROM card_layouts WHERE account_id = ? AND design_key = ?');
        $stmt->execute([self::GLOBAL_ACCOUNT_ID, $designKey]);
        $json = $stmt->fetchColumn();
        return CardLayout::decode(is_string($json) ? $json : null);
    }

    public function saveSharedLayout(string $designKey, array $layout): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO card_layouts (account_id, design_key, layout_json, updated_at) VALUES (?, ?, ?, ?)
             ON CONFLICT(account_id, design_key) DO UPDATE SET layout_json = excluded.layout_json, updated_at = excluded.updated_at'
        );
        $stmt->execute([self::GLOBAL_ACCOUNT_ID, $designKey, CardLayout::encode($layout), gmdate('c')]);
    }

    public function clearSharedLayout(string $designKey): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM card_layouts WHERE account_id = ? AND design_key = ?');
        $stmt->execute([self::GLOBAL_ACCOUNT_ID, $designKey]);
    }

    /**
     * Earlier versions stored an administrator's standard-card layout on that administrator's account.
     * The newest such layout becomes the shared one, once, so existing cards keep their fields.
     */
    public function adoptSharedLayout(string $designKey): ?array
    {
        $existing = $this->getSharedLayout($designKey);
        if ($existing !== null) {
            return $existing;
        }
        $stmt = $this->pdo->prepare(
            "SELECT l.layout_json FROM card_layouts l
             JOIN account_identities i ON i.account_id = l.account_id
             LEFT JOIN users u ON i.auth_source = 'local' AND CAST(u.id AS TEXT) = i.user_ref AND u.role = 'admin'
             LEFT JOIN wavelog_users w ON i.auth_source = 'wavelog' AND CAST(w.user_id AS TEXT) = i.user_ref AND w.role = 'admin'
             WHERE l.design_key = ? AND l.account_id != ? AND (u.id IS NOT NULL OR w.user_id IS NOT NULL)
             ORDER BY l.updated_at DESC LIMIT 1"
        );
        $stmt->execute([$designKey, self::GLOBAL_ACCOUNT_ID]);
        $json = $stmt->fetchColumn();
        $layout = CardLayout::decode(is_string($json) ? $json : null);
        if ($layout === null) {
            $legacy = $this->pdo->prepare(
                "SELECT l.layout_json FROM card_layouts l
                 WHERE l.account_id = ? AND l.design_key = ?
                   AND NOT EXISTS (
                     SELECT 1 FROM account_identities i
                     LEFT JOIN users u ON i.auth_source = 'local' AND CAST(u.id AS TEXT) = i.user_ref
                     LEFT JOIN wavelog_users w ON i.auth_source = 'wavelog' AND CAST(w.user_id AS TEXT) = i.user_ref
                     WHERE i.account_id = l.account_id AND COALESCE(u.role, w.role, '') = 'operator'
                   )"
            );
            $legacy->execute([self::LEGACY_ACCOUNT_ID, $designKey]);
            $legacyJson = $legacy->fetchColumn();
            $layout = CardLayout::decode(is_string($legacyJson) ? $legacyJson : null);
        }
        if ($layout !== null) {
            $this->saveSharedLayout($designKey, $layout);
        }
        return $layout;
    }

    /** @return list<array{account_id:int,design_key:string,layout_json:string}> */
    public function layoutsForDesign(string $designKey): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT account_id, design_key, layout_json FROM card_layouts WHERE (design_key = ? OR design_key LIKE ?) AND account_id != ?'
        );
        $stmt->execute([$designKey, $designKey . '@%', self::GLOBAL_ACCOUNT_ID]);
        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = ['account_id' => (int) $row['account_id'], 'design_key' => (string) $row['design_key'], 'layout_json' => (string) $row['layout_json']];
        }
        return $rows;
    }

    public function moveLayout(int $accountId, string $fromKey, string $toKey): void
    {
        $stmt = $this->pdo->prepare('UPDATE card_layouts SET design_key = ?, updated_at = ? WHERE account_id = ? AND design_key = ?');
        $stmt->execute([$toKey, gmdate('c'), $accountId, $fromKey]);
    }

    /**
     * Copies a standard card into one account as an own design, so a personal layout keeps its image
     * after the administrator removes the shared card.
     */
    public function copyDesignToAccount(int $accountId, string $name, string $pngBytes): int
    {
        $previous = $this->accountId;
        $this->accountId = $accountId;
        try {
            return $this->insertDesign(self::DESIGN_OWN, $accountId, $name, $pngBytes, self::DESIGN_ORIGIN_UPLOAD, null);
        } finally {
            $this->accountId = $previous;
        }
    }

    public function logoPath(int $accountId, string $designKey): string
    {
        $safe = preg_replace('/[^A-Za-z0-9_-]/', '_', $designKey) ?: 'karte';
        return $this->dataDir . '/logos/' . $accountId . '/' . $safe . '.png';
    }

    public function saveLogo(int $accountId, string $designKey, string $pngBytes): void
    {
        $path = $this->logoPath($accountId, $designKey);
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Logo-Verzeichnis konnte nicht angelegt werden');
        }
        if (file_put_contents($path, $pngBytes) === false) {
            throw new \RuntimeException('Logo konnte nicht gespeichert werden');
        }
    }

    public function copyLogo(int $fromAccount, int $toAccount, string $fromKey, string $toKey): void
    {
        $from = $this->logoPath($fromAccount, $fromKey);
        if (!is_file($from)) {
            return;
        }
        $bytes = (string) file_get_contents($from);
        if ($bytes !== '') {
            $this->saveLogo($toAccount, $toKey, $bytes);
        }
    }

    public function deleteLogo(int $accountId, string $designKey): void
    {
        $path = $this->logoPath($accountId, $designKey);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function designFilePath(array $design): string
    {
        $file = basename((string) $design['file_name']);
        if (($design['scope'] ?? '') === self::DESIGN_BLANK) {
            $shared = $this->cardsDir . '/' . $file;
            if (is_file($shared)) {
                return $shared;
            }
            $legacy = $this->designDir . '/blanko/' . $file;
            if (is_file($legacy) || !$this->cardsDirWritable()) {
                return $legacy;
            }
            return $shared;
        }
        return $this->accountDesignDir((int) $design['account_id']) . '/eigene/' . $file;
    }

    /**
     * Copies existing blank cards into the shared folder when that folder is writable,
     * then registers every suitable image in the folder as a card for every account.
     * A file that is already registered, or that belongs to a removed card, is left unchanged.
     */
    public function syncSharedCards(): void
    {
        $this->ensureCardsDir();
        $this->adoptLegacyBlankCards();
        if (!is_dir($this->cardsDir)) {
            return;
        }
        $known = $this->sharedCardFiles();
        foreach (scandir($this->cardsDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || isset($known[strtolower($entry)])) {
                continue;
            }
            if (!$this->isSharedCardFile($entry) || self::isWithdrawnCardFile($entry)) {
                continue;
            }
            $path = $this->cardsDir . '/' . $entry;
            if (!$this->sharedCardIsUsable($path)) {
                continue;
            }
            $name = pathinfo($entry, PATHINFO_FILENAME);
            $this->insertSharedCard($name !== '' ? $name : $entry, $entry);
        }
    }

    public function cardsDirWritable(): bool
    {
        if (is_dir($this->cardsDir)) {
            return is_writable($this->cardsDir);
        }
        $parent = dirname($this->cardsDir);
        return is_dir($parent) && is_writable($parent);
    }

    /** True while a send run that started recently and has not finished uses the design. */
    public function designInActiveRun(int $designId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM send_runs WHERE design_id = ? AND finished_at IS NULL AND started_at >= ?'
        );
        $stmt->execute([$designId, gmdate('c', time() - self::ACTIVE_RUN_SECONDS)]);
        return (int) $stmt->fetchColumn() > 0;
    }

    public function startRun(int $stationId, ?int $designId, string $designName): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO send_runs (account_id, station_id, design_id, design_name, started_at) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$this->accountId, $stationId, $designId, Mapping::text($designName), gmdate('c')]);
        return (int) $this->pdo->lastInsertId();
    }

    public function finishRun(int $runId): void
    {
        $stmt = $this->pdo->prepare('UPDATE send_runs SET finished_at = ? WHERE id = ?');
        $stmt->execute([gmdate('c'), $runId]);
    }

    public function getRun(int $runId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM send_runs WHERE id = ?');
        $stmt->execute([$runId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function insertDesign(string $scope, int $accountId, string $name, string $pngBytes, string $origin, ?int $stationId): int
    {
        $fileName = bin2hex(random_bytes(12)) . '.png';
        $now = gmdate('c');
        if ($scope === self::DESIGN_BLANK) {
            $this->ensureCardsDir();
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO card_designs (scope, account_id, name, file_name, origin, station_id, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$scope, $accountId, self::designName($name), $fileName, $origin, $stationId, $now, $now]);
        $designId = (int) $this->pdo->lastInsertId();
        $path = $this->designFilePath(['scope' => $scope, 'account_id' => $accountId, 'file_name' => $fileName]);
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Designverzeichnis konnte nicht angelegt werden');
        }
        if (file_put_contents($path, $pngBytes) === false) {
            throw new \RuntimeException('Kartendesign konnte nicht gespeichert werden');
        }
        return $designId;
    }

    public static function designName(string $name): string
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', Mapping::text($name)));
        if ($clean === '') {
            throw new \InvalidArgumentException(I18n::t('store.design_name'));
        }
        return function_exists('mb_substr') ? mb_substr($clean, 0, 80, 'UTF-8') : substr($clean, 0, 80);
    }

    private static function hydrateDesign(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'scope' => (string) $row['scope'],
            'account_id' => (int) $row['account_id'],
            'name' => (string) $row['name'],
            'file_name' => (string) $row['file_name'],
            'origin' => (string) $row['origin'],
            'station_id' => $row['station_id'] === null ? null : (int) $row['station_id'],
            'created_at' => (string) $row['created_at'],
            'removed_at' => $row['removed_at'] === null ? null : (string) $row['removed_at'],
        ];
    }

    /**
     * Generated standard card of one station in the active account, cached per profile fingerprint
     * so a changed call sign or QTH in Wavelog yields a fresh card.
     *
     * @param callable():string $generate
     */
    public function standardDesignPath(int $stationId, string $fingerprint, callable $generate): string
    {
        $dir = $this->accountDesignDir($this->accountId) . '/standard';
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Designverzeichnis konnte nicht angelegt werden');
        }
        $prefix = $dir . '/' . max(0, $stationId) . '-';
        $path = $prefix . preg_replace('/[^a-f0-9]/', '', $fingerprint) . '.png';
        if (!is_file($path)) {
            foreach (glob($prefix . '*.png') ?: [] as $old) {
                @unlink($old);
            }
            file_put_contents($path, $generate());
        }
        return $path;
    }

    private function accountDesignDir(int $accountId): string
    {
        $dir = $this->designDir . '/' . $accountId;
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Designverzeichnis konnte nicht angelegt werden');
        }
        return $dir;
    }

    /**
     * One file name per sent card, shared by the stored file, the e-mail attachment and the export:
     * qsl-STATION-CALL-YYYY-MM-DD-<16 hex>.png. The random part is independent of the confirmation token.
     */
    public static function cardFileName(string $stationCall, string $callsign, ?string $date = null, ?string $unique = null): string
    {
        $parts = ['qsl'];
        foreach ([$stationCall, $callsign] as $call) {
            $safe = substr(trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', strtoupper(trim($call))), '_'), 0, 24);
            if ($safe !== '') {
                $parts[] = $safe;
            }
        }
        $parts[] = $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}/', $date, $match) === 1 ? $match[0] : gmdate('Y-m-d');
        $parts[] = $unique ?? bin2hex(random_bytes(8));
        return implode('-', $parts) . '.png';
    }

    /** Cards stored before cardFileName() are named after their token, which must not show up in an export. */
    private static function exportCardName(array $row, string $card): string
    {
        if (preg_match('/^qsl(-[A-Z0-9_]+){0,2}-\d{4}-\d{2}-\d{2}-[0-9a-f]{16}\.png$/', $card) === 1) {
            return $card;
        }
        return self::cardFileName('', (string) $row['callsign'], (string) $row['sent_at'], substr(hash('sha256', $row['id'] . ':' . $card), 0, 16));
    }

    private function writeNewCard(string $stationCall, string $callsign, string $sentAt, string $cardPng): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $name = self::cardFileName($stationCall, $callsign, $sentAt);
            $path = $this->cardDir . '/' . $name;
            $handle = @fopen($path, 'x');
            if ($handle === false) {
                if (file_exists($path)) {
                    continue;
                }
                break;
            }
            $written = fwrite($handle, $cardPng);
            $closed = fclose($handle);
            if ($written === strlen($cardPng) && $closed) {
                return $name;
            }
            @unlink($path);
            break;
        }
        throw new \RuntimeException('QSL-Karte konnte nicht gespeichert werden');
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
        ?int $runId = null,
        ?int $designId = null,
        string $designName = '',
        string $stationCall = '',
        bool $tnxQsl = false,
    ): array {
        $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $sentAt = gmdate('c');
        $cardName = $this->writeNewCard($stationCall, $callsign, $sentAt, $cardPng);
        $stmt = $this->pdo->prepare(
            'INSERT INTO sends (account_id, token, qso_id, station_id, callsign, first_name, last_name, email, email_source, sent_at, card_name, qso_json, template_id, status, error_message, run_id, design_id, design_name, tnx_qsl)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $this->accountId,
            $token,
            $qsoId,
            $stationId,
            $callsign,
            Mapping::text($firstName),
            Mapping::text($lastName),
            $email,
            $emailSource,
            $sentAt,
            $cardName,
            json_encode($qso, JSON_UNESCAPED_SLASHES),
            $templateId,
            $status,
            trim($errorMessage),
            $runId,
            $designId,
            Mapping::text($designName),
            $tnxQsl ? 1 : 0,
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

    /** Any account: the token from the e-mail is the only key the QSL recipient has. */
    public function getByToken(string $token): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sends WHERE token = ?');
        $stmt->execute([$token]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** Only sends of the active account, for operator pages. */
    public function getOwnByToken(string $token): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sends WHERE token = ? AND account_id = ?');
        $stmt->execute([$token, $this->accountId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function latestByQso(int $qsoId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sends WHERE account_id = ? AND qso_id = ? AND status != ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$this->accountId, $qsoId, self::STATUS_CANCELLED]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function markConfirmed(string $token): void
    {
        $stmt = $this->pdo->prepare('UPDATE sends SET confirmed_at = ?, status = ? WHERE token = ?');
        $stmt->execute([gmdate('c'), self::STATUS_CONFIRMED, $token]);
    }

    public function reopenConfirmation(string $token): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE sends SET confirmed_at = NULL, status = ?, tnx_qsl = 0 WHERE token = ? AND account_id = ?'
        );
        $stmt->execute([self::STATUS_SENT, $token, $this->accountId]);
    }

    public function clearUpload(string $token): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE sends SET uploaded_at = NULL, upload_name = NULL, wavelog_uploaded_at = NULL WHERE token = ? AND account_id = ?'
        );
        $stmt->execute([$token, $this->accountId]);
    }

    public function cancelSend(string $token): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE sends SET status = ?, confirmed_at = NULL, tnx_qsl = 0 WHERE token = ? AND account_id = ?'
        );
        $stmt->execute([self::STATUS_CANCELLED, $token, $this->accountId]);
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
        $stmt = $this->pdo->prepare(
            'SELECT * FROM sends
             WHERE account_id = ?
               AND uploaded_at IS NOT NULL
               AND uploaded_at != \'\'
               AND upload_name IS NOT NULL
               AND upload_name != \'\'
             ORDER BY uploaded_at DESC, id DESC'
        );
        $stmt->execute([$this->accountId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function setWavelogUploaded(string $token, bool $uploaded): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE sends
             SET wavelog_uploaded_at = ?
             WHERE token = ?
               AND account_id = ?
               AND upload_name IS NOT NULL
               AND upload_name != \'\''
        );
        $stmt->execute([$uploaded ? gmdate('c') : null, $token, $this->accountId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Sent cards and received replies of the active account, for the account export.
     *
     * @return list<array{folder:string,name:string,path:string}>
     */
    public function accountExportFiles(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, callsign, sent_at, card_name, upload_name FROM sends WHERE account_id = ? ORDER BY id ASC'
        );
        $stmt->execute([$this->accountId]);
        $files = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $call = preg_replace('/[^A-Za-z0-9]/', '', (string) $row['callsign']) ?: 'QSO';
            $card = basename((string) ($row['card_name'] ?? ''));
            if ($card !== '' && is_file($this->cardDir . '/' . $card)) {
                $files[] = ['folder' => 'karten', 'name' => self::exportCardName($row, $card), 'path' => $this->cardDir . '/' . $card];
            }
            $upload = basename((string) ($row['upload_name'] ?? ''));
            if ($upload !== '' && is_file($this->uploadDir . '/' . $upload)) {
                $ext = strtolower(pathinfo($upload, PATHINFO_EXTENSION));
                $suffix = preg_match('/^[a-z0-9]{1,5}$/', $ext) === 1 ? '.' . $ext : '';
                $files[] = ['folder' => 'antworten', 'name' => $row['id'] . '-' . $call . $suffix, 'path' => $this->uploadDir . '/' . $upload];
            }
        }
        foreach ($this->qslRequests(true, 10000) as $request) {
            $upload = basename((string) $request['upload_name']);
            if ($upload !== '' && is_file($this->uploadDir . '/' . $upload)) {
                $files[] = ['folder' => 'anfragen', 'name' => $upload, 'path' => $this->uploadDir . '/' . $upload];
            }
        }
        return $files;
    }

    /**
     * Removes one account's cards, replies, own designs, layouts, settings and the other rows of that
     * account. Shared blank cards stay. The former single-operator account keeps its row, emptied.
     */
    public function purgeAccount(int $accountId): void
    {
        if ($accountId <= self::GLOBAL_ACCOUNT_ID) {
            throw new \InvalidArgumentException('Globale Daten gehören zu keinem Konto');
        }
        $sends = $this->pdo->prepare('SELECT card_name, upload_name FROM sends WHERE account_id = ?');
        $sends->execute([$accountId]);
        foreach ($sends->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $this->deleteStoredFile($this->cardDir, (string) ($row['card_name'] ?? ''));
            $this->deleteStoredFile($this->uploadDir, (string) ($row['upload_name'] ?? ''));
        }
        $requests = $this->pdo->prepare('SELECT upload_name FROM qsl_requests WHERE account_id = ?');
        $requests->execute([$accountId]);
        foreach ($requests->fetchAll(\PDO::FETCH_COLUMN) as $fileName) {
            $this->deleteStoredFile($this->uploadDir, (string) $fileName);
        }
        $designs = $this->pdo->prepare("SELECT file_name FROM card_designs WHERE scope = 'own' AND account_id = ?");
        $designs->execute([$accountId]);
        $ownDir = $this->designDir . '/' . $accountId;
        foreach ($designs->fetchAll(\PDO::FETCH_COLUMN) as $fileName) {
            $this->deleteStoredFile($ownDir . '/eigene', (string) $fileName);
        }
        $logoDir = $this->dataDir . '/logos/' . $accountId;
        foreach (glob($logoDir . '/*') ?: [] as $left) {
            if (is_file($left)) {
                @unlink($left);
            }
        }
        if (is_dir($logoDir)) {
            @rmdir($logoDir);
        }
        foreach ([$ownDir . '/eigene', $ownDir . '/standard', $ownDir] as $dir) {
            foreach (glob($dir . '/*') ?: [] as $left) {
                if (is_file($left)) {
                    @unlink($left);
                }
            }
            if (is_dir($dir)) {
                @rmdir($dir);
            }
        }
        $this->pdo->beginTransaction();
        try {
            foreach (['sends', 'event_log', 'mail_templates', 'callbook_lookups', 'contact_names', 'card_options', 'settings', 'card_layouts', 'send_runs', 'inbox_messages', 'qsl_requests', 'account_contact', 'notify_queue', 'callsign_locks'] as $table) {
                $stmt = $this->pdo->prepare('DELETE FROM ' . $table . ' WHERE account_id = ?');
                $stmt->execute([$accountId]);
            }
            $own = $this->pdo->prepare("DELETE FROM card_designs WHERE scope = 'own' AND account_id = ?");
            $own->execute([$accountId]);
            $unlink = $this->pdo->prepare('DELETE FROM account_identities WHERE account_id = ?');
            $unlink->execute([$accountId]);
            if ($accountId === self::LEGACY_ACCOUNT_ID) {
                $clear = $this->pdo->prepare(
                    "UPDATE accounts SET label = '', wavelog_token_enc = NULL, token_hint = '', token_owner = '', token_user_id = NULL, token_invalid = 0, token_saved_at = NULL WHERE id = ?"
                );
                $clear->execute([$accountId]);
            } else {
                $drop = $this->pdo->prepare('DELETE FROM accounts WHERE id = ?');
                $drop->execute([$accountId]);
            }
            $this->pdo->commit();
        } catch (\Throwable $exc) {
            $this->pdo->rollBack();
            throw $exc;
        }
    }

    /** @return list<array{id:int,call:string}> accounts of active users of this login source */
    public function requestAccounts(string $source): array
    {
        $sql = $source === LocalUserDirectory::SOURCE
            ? "SELECT a.id, a.token_owner, u.username AS name FROM account_identities i
               JOIN accounts a ON a.id = i.account_id
               JOIN users u ON CAST(u.id AS TEXT) = i.user_ref AND u.active = 1
               WHERE i.auth_source = ? ORDER BY a.id"
            : "SELECT a.id, a.token_owner, w.callsign AS name FROM account_identities i
               JOIN accounts a ON a.id = i.account_id
               JOIN wavelog_users w ON CAST(w.user_id AS TEXT) = i.user_ref
               WHERE i.auth_source = ? ORDER BY a.id";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$source]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $owner = QslRequest::callsign((string) $row['token_owner']);
            $out[(int) $row['id']] = ['id' => (int) $row['id'], 'call' => $owner !== '' ? $owner : QslRequest::callsign((string) $row['name'])];
        }
        return array_values($out);
    }

    /** @return array{calls:list<string>,at:int}|null */
    public function knownStationCalls(): ?array
    {
        $data = json_decode((string) $this->getSetting('station_calls', ''), true);
        return is_array($data) && is_array($data['calls'] ?? null) ? ['calls' => $data['calls'], 'at' => (int) ($data['at'] ?? 0)] : null;
    }

    public function rememberStationCalls(array $stations): void
    {
        $calls = [];
        foreach ($stations as $station) {
            $call = is_array($station) ? QslRequest::callsign($station['callsign'] ?? null) : '';
            if ($call !== '') {
                $calls[$call] = true;
            }
        }
        $calls = array_map('strval', array_keys($calls));
        $known = $this->knownStationCalls();
        if ($known === null || $known['calls'] !== $calls || $known['at'] < time() - 3600) {
            $this->setSetting('station_calls', json_encode(['calls' => $calls, 'at' => time()], JSON_THROW_ON_ERROR));
        }
    }

    /**
     * Counts one attempt in every bucket, or none when a bucket is full.
     *
     * @param array<string, string> $buckets limit name => subject
     */
    public function takeRequestQuota(array $buckets, ?int $now = null): bool
    {
        $now ??= time();
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $this->pdo->prepare('DELETE FROM request_limits WHERE at < ?')->execute([$now - 86400]);
            $count = $this->pdo->prepare('SELECT COUNT(*) FROM request_limits WHERE bucket = ? AND at > ?');
            $keys = [];
            foreach ($buckets as $name => $subject) {
                [$limit, $window] = QslRequest::LIMITS[$name];
                $key = hash('sha256', $name . ':' . $subject);
                $count->execute([$key, $now - $window]);
                $used = (int) $count->fetchColumn();
                $count->closeCursor();
                if ($used >= $limit) {
                    $this->pdo->exec('COMMIT');
                    return false;
                }
                $keys[] = $key;
            }
            $insert = $this->pdo->prepare('INSERT INTO request_limits (bucket, at) VALUES (?, ?)');
            foreach ($keys as $key) {
                $insert->execute([$key, $now]);
            }
            $this->pdo->exec('COMMIT');
            return true;
        } catch (\Throwable $exc) {
            $this->pdo->exec('ROLLBACK');
            throw $exc;
        }
    }

    /** Stores a match of the active account and returns the ticket for the requester. */
    public function createQslRequest(int $stationId, array $qso, array $input): string
    {
        $this->pdo->prepare('DELETE FROM qsl_requests WHERE status = ? AND created_at < ?')
            ->execute([QslRequest::STATUS_MATCHED, time() - QslRequest::TICKET_SECONDS]);
        $token = bin2hex(random_bytes(20));
        $this->pdo->prepare(
            'INSERT INTO qsl_requests (account_id, token_hash, station_id, qso_id, qso_json, input_json, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$this->accountId, hash('sha256', $token), $stationId, (int) $qso['id'], json_encode($qso), json_encode($input), QslRequest::STATUS_MATCHED, time()]);
        return $token;
    }

    public function qslRequestByToken(string $token): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM qsl_requests WHERE token_hash = ?');
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::hydrateQslRequest($row);
    }

    public function qslRequest(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM qsl_requests WHERE id = ? AND account_id = ?');
        $stmt->execute([$id, $this->accountId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::hydrateQslRequest($row);
    }

    /** @return list<array<string, mixed>> */
    public function qslRequests(bool $pending, int $limit = 100): array
    {
        $where = $pending ? 'status = ?' : 'status IN (?, ?)';
        $stmt = $this->pdo->prepare("SELECT * FROM qsl_requests WHERE account_id = ? AND {$where} ORDER BY submitted_at DESC, id DESC LIMIT " . max(1, $limit));
        $stmt->execute($pending ? [$this->accountId, QslRequest::STATUS_PENDING] : [$this->accountId, QslRequest::STATUS_SENT, QslRequest::STATUS_REJECTED]);
        return array_map(self::hydrateQslRequest(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function countPendingQslRequests(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM qsl_requests WHERE account_id = ? AND status = ?');
        $stmt->execute([$this->accountId, QslRequest::STATUS_PENDING]);
        return (int) $stmt->fetchColumn();
    }

    public function qslRequestExists(int $accountId, int $qsoId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM qsl_requests WHERE account_id = ? AND qso_id = ? AND status != ?');
        $stmt->execute([$accountId, $qsoId, QslRequest::STATUS_MATCHED]);
        return $stmt->fetchColumn() !== false;
    }

    public function qsoAlreadySent(int $qsoId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM sends WHERE account_id = ? AND qso_id = ? AND status IN (?, ?)');
        $stmt->execute([$this->accountId, $qsoId, self::STATUS_SENT, self::STATUS_CONFIRMED]);
        return $stmt->fetchColumn() !== false;
    }

    /** Moves a request on only from the expected state; false when another request was first or the QSO is taken. */
    public function moveQslRequest(int $id, string $from, string $to, array $extra = []): bool
    {
        $sets = ['status = ?'];
        $values = [$to];
        foreach (['reason', 'send_token', 'submitted_at', 'upload_name'] as $column) {
            if (array_key_exists($column, $extra)) {
                $sets[] = $column . ' = ?';
                $values[] = $extra[$column];
            }
        }
        $stmt = $this->pdo->prepare('UPDATE OR IGNORE qsl_requests SET ' . implode(', ', $sets) . ' WHERE id = ? AND account_id = ? AND status = ?');
        $stmt->execute([...$values, $id, $this->accountId, $from]);
        return $stmt->rowCount() === 1;
    }

    public function storeRequestUpload(string $bytes): string
    {
        $name = 'anfrage-' . bin2hex(random_bytes(12)) . '.' . (QslRequest::imageExtension($bytes) ?: 'png');
        if (file_put_contents($this->uploadDir . '/' . $name, $bytes) !== strlen($bytes)) {
            $this->deleteStoredFile($this->uploadDir, $name);
            throw new \RuntimeException('Gegenkarte konnte nicht gespeichert werden');
        }
        return $name;
    }

    public function dropRequestUpload(int $id): void
    {
        $row = $this->qslRequest($id);
        if ($row !== null && $row['upload_name'] !== '') {
            $this->deleteStoredFile($this->uploadDir, $row['upload_name']);
            $this->pdo->prepare("UPDATE qsl_requests SET upload_name = '' WHERE id = ?")->execute([$id]);
        }
    }

    public function dropStoredUpload(string $name): void
    {
        $this->deleteStoredFile($this->uploadDir, $name);
    }

    /** A send interrupted by a crash goes back to the owner for review. */
    public function releaseStuckQslRequests(): void
    {
        $this->pdo->prepare("UPDATE qsl_requests SET status = ?, reason = 'failed' WHERE status = ? AND submitted_at < ?")
            ->execute([QslRequest::STATUS_PENDING, QslRequest::STATUS_SENDING, time() - 600]);
    }

    private static function hydrateQslRequest(array $row): array
    {
        foreach (['id', 'account_id', 'station_id', 'qso_id', 'created_at', 'submitted_at'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        $row['qso'] = json_decode((string) $row['qso_json'], true) ?: [];
        $row['input'] = json_decode((string) $row['input_json'], true) ?: [];
        unset($row['qso_json'], $row['input_json'], $row['token_hash']);
        return $row;
    }

    private function deleteStoredFile(string $dir, string $name): void
    {
        $file = basename($name);
        if ($file === '' || $file === '.' || $file === '..') {
            return;
        }
        $path = $dir . '/' . $file;
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function cardBytes(string $cardName): string
    {
        return (string) file_get_contents($this->cardDir . '/' . $cardName);
    }

    /** Unguessable key for the Message-ID and plus address of one send; lower case survives any mail server. */
    public function assignReplyKey(string $token): string
    {
        $key = bin2hex(random_bytes(16));
        $this->pdo->prepare('UPDATE sends SET reply_key = ? WHERE token = ?')->execute([$key, $token]);
        return $key;
    }

    public function tokenForReplyKey(string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT token FROM sends WHERE reply_key = ?');
        $stmt->execute([strtolower($key)]);
        $token = $stmt->fetchColumn();
        return $token === false ? null : (string) $token;
    }

    public function inboxMessage(string $messageKey): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM inbox_messages WHERE message_key = ?');
        $stmt->execute([$messageKey]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function recordInboxMessage(string $messageKey, int $accountId, string $sendToken, string $outcome, string $target, bool $confirmPending = false): int
    {
        $this->pdo->prepare(
            'INSERT INTO inbox_messages (account_id, send_token, message_key, outcome, target, confirm_pending, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$accountId, $sendToken, $messageKey, $outcome, $target, $confirmPending ? 1 : 0, gmdate('c')]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<array<string, mixed>> */
    public function pendingInboxConfirmations(int $limit = 50): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM inbox_messages WHERE confirm_pending = 1 ORDER BY confirm_attempts ASC, id ASC LIMIT ?');
        $stmt->bindValue(1, $limit, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function finishInboxConfirmation(int $id, bool $done): void
    {
        $sql = $done
            ? 'UPDATE inbox_messages SET confirm_pending = 0 WHERE id = ?'
            : 'UPDATE inbox_messages SET confirm_attempts = confirm_attempts + 1 WHERE id = ?';
        $this->pdo->prepare($sql)->execute([$id]);
    }

    /**
     * Remembers when each message was first seen in a target folder and returns those older than $cutoff.
     *
     * @param list<int> $uids
     * @return list<int>
     */
    public function expiredInboxUids(string $folder, array $uids, int $now, int $cutoff): array
    {
        return $this->transaction(function () use ($folder, $uids, $now, $cutoff): array {
            $stmt = $this->pdo->prepare('SELECT uid, seen_at FROM inbox_retention WHERE folder = ?');
            $stmt->execute([$folder]);
            $known = array_map('intval', $stmt->fetchAll(\PDO::FETCH_KEY_PAIR));
            $insert = $this->pdo->prepare('INSERT INTO inbox_retention (folder, uid, seen_at) VALUES (?, ?, ?)');
            $expired = [];
            foreach ($uids as $uid) {
                if (!isset($known[$uid])) {
                    $insert->execute([$folder, $uid, $now]);
                } elseif ($known[$uid] < $cutoff) {
                    $expired[] = $uid;
                }
                unset($known[$uid]);
            }
            $this->forgetInboxUids($folder, array_keys($known));
            return $expired;
        });
    }

    /** @param list<int> $uids */
    public function forgetInboxUids(string $folder, array $uids): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM inbox_retention WHERE folder = ? AND uid = ?');
        foreach ($uids as $uid) {
            $stmt->execute([$folder, $uid]);
        }
    }

    /** Stores a card only while the send has none, so a parallel upload over the link is never replaced. */
    public function saveUploadIfMissing(string $token, string $filename, string $content): bool
    {
        $stored = $token . '-' . (preg_replace('/[^A-Za-z0-9._-]/', '', $filename) ?: 'upload.png');
        $path = $this->uploadDir . '/' . $stored;
        $stmt = $this->pdo->prepare(
            'UPDATE sends SET uploaded_at = ?, upload_name = ? WHERE token = ? AND (upload_name IS NULL OR upload_name = \'\')'
        );
        $stmt->execute([gmdate('c'), $stored, $token]);
        if ($stmt->rowCount() === 0) {
            return false;
        }
        if (file_put_contents($path, $content) !== strlen($content)) {
            @unlink($path);
            throw new \RuntimeException('Gegenkarte konnte nicht gespeichert werden');
        }
        return true;
    }

    /** @template T @param callable():T $work @return T */
    public function transaction(callable $work): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $work();
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $exc) {
            $this->pdo->rollBack();
            throw $exc;
        }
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
            'INSERT INTO event_log (account_id, event_type, qso_id, station_id, callsign, qso_summary, detail, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $this->accountId,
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
                 WHERE account_id = ? AND event_type = ?
                 ORDER BY created_at DESC, id DESC'
            );
            $stmt->execute([$this->accountId, $eventType]);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT id, event_type, qso_id, station_id, callsign, qso_summary, detail, created_at
                 FROM event_log
                 WHERE account_id = ?
                 ORDER BY created_at DESC, id DESC'
            );
            $stmt->execute([$this->accountId]);
        }
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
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

    /**
     * One page of the protocol, newest first, each entry with the stored QSO of its latest send.
     * Only these rows are read, however long the protocol has grown.
     *
     * @return list<array{id:int,event_type:string,qso_id:int,station_id:int,callsign:string,qso_summary:string,detail:string,created_at:string,qso:array<string, mixed>}>
     */
    public function listEventLogPage(?string $eventType, int $limit, int $offset): array
    {
        $filtered = $eventType !== null && in_array($eventType, self::EVENT_TYPES, true);
        $stmt = $this->pdo->prepare(
            'SELECT e.id, e.event_type, e.qso_id, e.station_id, e.callsign, e.qso_summary, e.detail, e.created_at,
                    (SELECT s.qso_json FROM sends s
                      WHERE s.account_id = e.account_id AND s.qso_id = e.qso_id
                      ORDER BY s.id DESC LIMIT 1) AS qso_json
             FROM event_log e
             WHERE e.account_id = ?' . ($filtered ? ' AND e.event_type = ?' : '') . '
             ORDER BY e.created_at DESC, e.id DESC
             LIMIT ? OFFSET ?'
        );
        $position = 1;
        $stmt->bindValue($position++, $this->accountId, \PDO::PARAM_INT);
        if ($filtered) {
            $stmt->bindValue($position++, $eventType, \PDO::PARAM_STR);
        }
        $stmt->bindValue($position++, max(1, $limit), \PDO::PARAM_INT);
        $stmt->bindValue($position, max(0, $offset), \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        return array_map(static function (array $row): array {
            $qso = json_decode((string) ($row['qso_json'] ?? ''), true);
            return [
                'id' => (int) ($row['id'] ?? 0),
                'event_type' => (string) ($row['event_type'] ?? ''),
                'qso_id' => (int) ($row['qso_id'] ?? 0),
                'station_id' => (int) ($row['station_id'] ?? 0),
                'callsign' => (string) ($row['callsign'] ?? ''),
                'qso_summary' => (string) ($row['qso_summary'] ?? ''),
                'detail' => (string) ($row['detail'] ?? ''),
                'created_at' => (string) ($row['created_at'] ?? ''),
                'qso' => is_array($qso) ? $qso : [],
            ];
        }, $rows);
    }

    /** @return array{total:int,card_sent:int,reply_received:int,wavelog_confirmed:int} */
    public function countEventLogsByType(): array
    {
        $counts = [
            'total' => 0,
            self::EVENT_CARD_SENT => 0,
            self::EVENT_REPLY_RECEIVED => 0,
            self::EVENT_WAVELOG_CONFIRMED => 0,
            self::EVENT_MAIL_REVIEW => 0,
        ];
        $stmt = $this->pdo->prepare('SELECT event_type, COUNT(*) AS cnt FROM event_log WHERE account_id = ? GROUP BY event_type');
        $stmt->execute([$this->accountId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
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

    /** @return list<array{id:int,username:string,role:string,active:bool,must_change_password:bool,created_at:string,last_login_at:?string}> */
    public function listUsers(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM users ORDER BY username COLLATE NOCASE ASC');
        $rows = $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        return array_map([self::class, 'hydrateUser'], $rows);
    }

    /** @return array{id:int,username:string,password_hash:string,role:string,active:bool,must_change_password:bool,created_at:string,last_login_at:?string}|null */
    public function getUserById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::hydrateUser($row, true);
    }

    /** @return array{id:int,username:string,password_hash:string,role:string,active:bool,must_change_password:bool,created_at:string,last_login_at:?string}|null */
    public function getUserByUsername(string $username): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE username = ? COLLATE NOCASE');
        $stmt->execute([$username]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::hydrateUser($row, true);
    }

    public function countUsers(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    public function countActiveAdmins(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM users WHERE role = ? AND active = 1');
        $stmt->execute([AuthUser::ROLE_ADMIN]);
        return (int) $stmt->fetchColumn();
    }

    public function createUser(string $username, string $passwordHash, string $role, bool $mustChangePassword): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO users (username, password_hash, role, active, must_change_password, created_at)
             VALUES (?, ?, ?, 1, ?, ?)'
        );
        $stmt->execute([$username, $passwordHash, $role, $mustChangePassword ? 1 : 0, gmdate('c')]);
        return (int) $this->pdo->lastInsertId();
    }

    public function updateUserPassword(int $id, string $passwordHash, bool $mustChangePassword): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = ? WHERE id = ?');
        $stmt->execute([$passwordHash, $mustChangePassword ? 1 : 0, $id]);
    }

    public function renameUser(int $id, string $username): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET username = ? WHERE id = ?');
        $stmt->execute([$username, $id]);
    }

    public function updateUserRole(int $id, string $role): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET role = ? WHERE id = ?');
        $stmt->execute([$role, $id]);
    }

    public function setUserActive(int $id, bool $active): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET active = ? WHERE id = ?');
        $stmt->execute([$active ? 1 : 0, $id]);
        if (!$active) {
            $this->deleteSessionsForUser(LocalUserDirectory::SOURCE, (string) $id);
        }
    }

    public function deleteUser(int $id): void
    {
        $this->pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$id]);
        $this->deleteSessionsForUser(LocalUserDirectory::SOURCE, (string) $id);
        $stmt = $this->pdo->prepare('DELETE FROM users WHERE id = ?');
        $stmt->execute([$id]);
    }

    public const NOTIFY_NONE = 'none';
    public const NOTIFY_IMMEDIATE = 'immediate';
    public const NOTIFY_DAILY = 'daily';
    public const NOTIFY_MODES = [self::NOTIFY_NONE, self::NOTIFY_IMMEDIATE, self::NOTIFY_DAILY];
    public const NOTICE_RECEIVED = 'received';
    public const NOTICE_REQUESTED = 'requested';
    public const PASSWORD_RESET_TTL = 3600;

    /** @return array{email:string,notify_mode:string,daily_sent_on:string} */
    public function accountContact(?int $accountId = null): array
    {
        $accountId ??= $this->accountId;
        $stmt = $this->pdo->prepare('SELECT email, notify_mode, daily_sent_on FROM account_contact WHERE account_id = ?');
        $stmt->execute([$accountId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $mode = is_array($row) ? (string) $row['notify_mode'] : self::NOTIFY_NONE;
        if (!in_array($mode, self::NOTIFY_MODES, true)) {
            $mode = self::NOTIFY_NONE;
        }
        return [
            'email' => is_array($row) ? (string) $row['email'] : '',
            'notify_mode' => $mode,
            'daily_sent_on' => is_array($row) ? (string) $row['daily_sent_on'] : '',
        ];
    }

    public function saveAccountContact(string $email, string $notifyMode, ?int $accountId = null): void
    {
        $accountId ??= $this->accountId;
        if (!in_array($notifyMode, self::NOTIFY_MODES, true)) {
            $notifyMode = self::NOTIFY_NONE;
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO account_contact (account_id, email, notify_mode, daily_sent_on)
             VALUES (?, ?, ?, \'\')
             ON CONFLICT(account_id) DO UPDATE SET email = excluded.email, notify_mode = excluded.notify_mode'
        );
        $stmt->execute([$accountId, $email, $notifyMode]);
    }

    public function markDailyNoticeSent(int $accountId, string $day): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO account_contact (account_id, email, notify_mode, daily_sent_on)
             VALUES (?, \'\', ?, ?)
             ON CONFLICT(account_id) DO UPDATE SET daily_sent_on = excluded.daily_sent_on'
        );
        $stmt->execute([$accountId, self::NOTIFY_DAILY, $day]);
    }

    public function queueNotice(int $accountId, string $kind, string $callsign, int $now): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO notify_queue (account_id, kind, callsign, created_at, sent_at) VALUES (?, ?, ?, ?, 0)'
        );
        $stmt->execute([$accountId, $kind, mb_substr($callsign, 0, 32), $now]);
    }

    /** @return list<array{id:int,kind:string,callsign:string,created_at:int}> */
    public function pendingNotices(int $accountId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, kind, callsign, created_at FROM notify_queue WHERE account_id = ? AND sent_at = 0 ORDER BY id ASC'
        );
        $stmt->execute([$accountId]);
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'callsign' => (string) $row['callsign'],
            'created_at' => (int) $row['created_at'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** @param list<int> $ids */
    public function markNoticesSent(array $ids, int $now): void
    {
        if ($ids === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare('UPDATE notify_queue SET sent_at = ? WHERE id IN (' . $placeholders . ')');
        $stmt->execute([$now, ...$ids]);
    }

    /** @return list<int> */
    public function accountsWithPendingNotices(): array
    {
        $stmt = $this->pdo->query('SELECT DISTINCT account_id FROM notify_queue WHERE sent_at = 0 ORDER BY account_id ASC');
        return $stmt ? array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)) : [];
    }

    public function replacePasswordReset(int $userId, string $tokenHash, int $now, int $expiresAt): void
    {
        $this->pdo->prepare('DELETE FROM password_resets WHERE user_id = ? OR expires_at < ?')->execute([$userId, $now]);
        $stmt = $this->pdo->prepare(
            'INSERT INTO password_resets (token_hash, user_id, created_at, expires_at) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$tokenHash, $userId, $now, $expiresAt]);
    }

    /** @return array{user_id:int,expires_at:int}|null */
    public function passwordReset(string $tokenHash, int $now): ?array
    {
        $this->pdo->prepare('DELETE FROM password_resets WHERE expires_at < ?')->execute([$now]);
        $stmt = $this->pdo->prepare('SELECT user_id, expires_at FROM password_resets WHERE token_hash = ?');
        $stmt->execute([$tokenHash]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false || (int) $row['expires_at'] < $now) {
            return null;
        }
        return ['user_id' => (int) $row['user_id'], 'expires_at' => (int) $row['expires_at']];
    }

    public function consumePasswordReset(string $tokenHash): void
    {
        $this->pdo->prepare('DELETE FROM password_resets WHERE token_hash = ?')->execute([$tokenHash]);
    }

    public function clearPasswordResets(int $userId): void
    {
        $this->pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$userId]);
    }

    public function deleteWavelogUser(int $userId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM wavelog_users WHERE user_id = ?');
        $stmt->execute([$userId]);
        $granted = $this->grantedWavelogAdmins();
        if (in_array($userId, $granted, true)) {
            $this->setGrantedWavelogAdmins(array_values(array_diff($granted, [$userId])));
        }
    }

    /** @return list<int> Wavelog user ids the installer kept as administrators. */
    public function grantedWavelogAdmins(): array
    {
        $ids = json_decode((string) $this->getGlobalSetting('wavelog_admin_ids', '[]'), true);
        return is_array($ids) ? array_values(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)) : [];
    }

    /** @param list<int> $ids */
    public function setGrantedWavelogAdmins(array $ids): void
    {
        $this->setGlobalSetting('wavelog_admin_ids', json_encode(array_values(array_unique($ids)), JSON_THROW_ON_ERROR));
    }

    public function touchUserLogin(int $id, int $timestamp): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET last_login_at = ? WHERE id = ?');
        $stmt->execute([gmdate('c', $timestamp), $id]);
    }

    /**
     * Remembers a Wavelog account after a successful login; callsign and role follow the latest login.
     * A token login always asks for a new password, a password login clears that request.
     */
    public function recordWavelogLogin(int $userId, string $callsign, string $role, int $timestamp, bool $mustSetPassword = true): void
    {
        $now = gmdate('c', $timestamp);
        $stmt = $this->pdo->prepare(
            'INSERT INTO wavelog_users (user_id, callsign, role, first_login_at, last_login_at, login_count, must_set_password)
             VALUES (?, ?, ?, ?, ?, 1, ?)
             ON CONFLICT(user_id) DO UPDATE SET
                callsign = excluded.callsign, role = excluded.role,
                last_login_at = excluded.last_login_at, login_count = login_count + 1,
                must_set_password = excluded.must_set_password'
        );
        $stmt->execute([$userId, $callsign, $role, $now, $now, $mustSetPassword ? 1 : 0]);
    }

    /** @return list<array{user_id:int,callsign:string,role:string,password_hash:?string,must_set_password:bool}> */
    public function findWavelogUsersByCallsign(string $callsign): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM wavelog_users WHERE callsign = ? COLLATE NOCASE ORDER BY user_id ASC');
        $stmt->execute([$callsign]);
        return array_map(static fn(array $row): array => [
            'user_id' => (int) $row['user_id'],
            'callsign' => (string) $row['callsign'],
            'role' => (string) $row['role'],
            'password_hash' => $row['password_hash'] !== null && $row['password_hash'] !== '' ? (string) $row['password_hash'] : null,
            'must_set_password' => (int) $row['must_set_password'] === 1,
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function setWavelogPassword(int $userId, string $passwordHash): void
    {
        $stmt = $this->pdo->prepare('UPDATE wavelog_users SET password_hash = ?, must_set_password = 0 WHERE user_id = ?');
        $stmt->execute([$passwordHash, $userId]);
    }

    public function wavelogPasswordHash(int $userId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT password_hash FROM wavelog_users WHERE user_id = ?');
        $stmt->execute([$userId]);
        $hash = $stmt->fetchColumn();
        return is_string($hash) && $hash !== '' ? $hash : null;
    }

    /** @return array{user_id:int,callsign:string,role:string,first_login_at:string,last_login_at:string,login_count:int}|null */
    public function getWavelogUser(int $userId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM wavelog_users WHERE user_id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::hydrateWavelogUser($row);
    }

    /** @return list<array{user_id:int,callsign:string,role:string,first_login_at:string,last_login_at:string,login_count:int}> */
    public function listWavelogUsers(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM wavelog_users ORDER BY last_login_at DESC, user_id ASC');
        $rows = $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        return array_map([self::class, 'hydrateWavelogUser'], $rows);
    }

    private static function hydrateWavelogUser(array $row): array
    {
        return [
            'user_id' => (int) $row['user_id'],
            'callsign' => (string) $row['callsign'],
            'role' => (string) $row['role'],
            'first_login_at' => (string) $row['first_login_at'],
            'last_login_at' => (string) $row['last_login_at'],
            'login_count' => (int) $row['login_count'],
            'has_password' => ($row['password_hash'] ?? null) !== null && $row['password_hash'] !== '',
            'must_set_password' => (int) ($row['must_set_password'] ?? 1) === 1,
        ];
    }

    /** @return list<int> */
    public function listAccountIds(): array
    {
        $rows = $this->pdo->query('SELECT id FROM accounts ORDER BY id ASC');
        $ids = $rows === false ? [] : $rows->fetchAll(\PDO::FETCH_COLUMN);
        return array_map(static fn(mixed $id): int => (int) $id, $ids);
    }

    /** @return array{id:int,label:string,has_token:bool,token_enc:?string,token_hint:string,token_owner:string,token_user_id:?int,token_invalid:bool,token_saved_at:?string}|null */
    public function getAccount(int $accountId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM accounts WHERE id = ?');
        $stmt->execute([$accountId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $enc = $row['wavelog_token_enc'] !== null && $row['wavelog_token_enc'] !== '' ? (string) $row['wavelog_token_enc'] : null;
        return [
            'id' => (int) $row['id'],
            'label' => (string) $row['label'],
            'has_token' => $enc !== null,
            'token_enc' => $enc,
            'token_hint' => (string) $row['token_hint'],
            'token_owner' => (string) $row['token_owner'],
            'token_user_id' => $row['token_user_id'] !== null ? (int) $row['token_user_id'] : null,
            'token_invalid' => (int) $row['token_invalid'] === 1,
            'token_saved_at' => $row['token_saved_at'] !== null ? (string) $row['token_saved_at'] : null,
        ];
    }

    public function createAccount(string $label): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO accounts (label, created_at) VALUES (?, ?)');
        $stmt->execute([mb_substr($label, 0, 64), gmdate('c')]);
        return (int) $this->pdo->lastInsertId();
    }

    public function accountIdForIdentity(string $authSource, string $userRef): ?int
    {
        $stmt = $this->pdo->prepare('SELECT account_id FROM account_identities WHERE auth_source = ? AND user_ref = ?');
        $stmt->execute([$authSource, $userRef]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function linkIdentity(string $authSource, string $userRef, int $accountId): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT OR IGNORE INTO account_identities (auth_source, user_ref, account_id, linked_at) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$authSource, $userRef, $accountId, gmdate('c')]);
    }

    public function unlinkIdentity(string $authSource, string $userRef): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM account_identities WHERE auth_source = ? AND user_ref = ?');
        $stmt->execute([$authSource, $userRef]);
    }

    /** Whether a login of this source already took over the data of the former single-operator setup. */
    public function legacyAccountClaimed(string $authSource): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM account_identities WHERE auth_source = ? AND account_id = ?');
        $stmt->execute([$authSource, self::LEGACY_ACCOUNT_ID]);
        return (int) $stmt->fetchColumn() > 0;
    }

    public function firstUserId(): ?int
    {
        $id = $this->pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        return $id === null || $id === false ? null : (int) $id;
    }

    public function saveAccountToken(int $accountId, string $encryptedToken, string $hint, string $owner, int $wavelogUserId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE accounts SET wavelog_token_enc = ?, token_hint = ?, token_owner = ?, token_user_id = ?, token_invalid = 0, token_saved_at = ?
             WHERE id = ?'
        );
        $stmt->execute([$encryptedToken, $hint, $owner, $wavelogUserId, gmdate('c'), $accountId]);
    }

    public function markAccountTokenInvalid(int $accountId): void
    {
        $stmt = $this->pdo->prepare('UPDATE accounts SET token_invalid = 1 WHERE id = ?');
        $stmt->execute([$accountId]);
    }

    /** @return array<string,int> rows per table for the given account, used to report the migration */
    public function countAccountData(int $accountId): array
    {
        $counts = [];
        foreach (['sends', 'event_log', 'mail_templates', 'callbook_lookups', 'contact_names', 'card_options', 'settings'] as $table) {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE account_id = ?');
            $stmt->execute([$accountId]);
            $counts[$table] = (int) $stmt->fetchColumn();
        }
        return $counts;
    }

    public function createSession(string $idHash, string $authSource, string $userRef, string $csrfToken, int $createdAt, int $expiresAt, int $lastActivityAt = 0, bool $remember = false): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO sessions (id_hash, auth_source, user_ref, csrf_token, created_at, expires_at, last_activity_at, remember) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$idHash, $authSource, $userRef, $csrfToken, $createdAt, $expiresAt, $lastActivityAt > 0 ? $lastActivityAt : $createdAt, $remember ? 1 : 0]);
    }

    /** @return array{id_hash:string,auth_source:string,user_ref:string,csrf_token:string,created_at:int,expires_at:int,last_activity_at:int,remember:bool}|null */
    public function findSession(string $idHash, int $now): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sessions WHERE id_hash = ? AND expires_at > ?');
        $stmt->execute([$idHash, $now]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $createdAt = (int) $row['created_at'];
        $lastActivity = (int) ($row['last_activity_at'] ?? 0);
        return [
            'id_hash' => (string) $row['id_hash'],
            'auth_source' => (string) $row['auth_source'],
            'user_ref' => (string) $row['user_ref'],
            'csrf_token' => (string) $row['csrf_token'],
            'created_at' => $createdAt,
            'expires_at' => (int) $row['expires_at'],
            'last_activity_at' => $lastActivity > 0 ? $lastActivity : $createdAt,
            'remember' => (int) ($row['remember'] ?? 0) === 1,
        ];
    }

    public function touchSession(string $idHash, int $now): void
    {
        $stmt = $this->pdo->prepare('UPDATE sessions SET last_activity_at = ? WHERE id_hash = ?');
        $stmt->execute([$now, $idHash]);
    }

    public function deleteSession(string $idHash): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM sessions WHERE id_hash = ?');
        $stmt->execute([$idHash]);
    }

    public function deleteSessionsForUser(string $authSource, string $userRef, ?string $exceptIdHash = null): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM sessions WHERE auth_source = ? AND user_ref = ? AND id_hash != ?');
        $stmt->execute([$authSource, $userRef, $exceptIdHash ?? '']);
    }

    public function purgeExpiredSessions(int $now): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM sessions WHERE expires_at <= ?');
        $stmt->execute([$now]);
    }

    public function purgeIdleSessions(int $now, int $idleSeconds): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM sessions WHERE remember = 0 AND last_activity_at > 0 AND last_activity_at <= ?');
        $stmt->execute([$now - $idleSeconds]);
    }

    public function addLoginFailure(string $usernameKey, int $timestamp): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO login_failures (username_key, failed_at) VALUES (?, ?)');
        $stmt->execute([$usernameKey, $timestamp]);
    }

    public function countLoginFailures(?string $usernameKey, int $since): int
    {
        if ($usernameKey === null) {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM login_failures WHERE failed_at > ?');
            $stmt->execute([$since]);
        } else {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM login_failures WHERE username_key = ? AND failed_at > ?');
            $stmt->execute([$usernameKey, $since]);
        }
        return (int) $stmt->fetchColumn();
    }

    public function clearLoginFailures(string $usernameKey): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM login_failures WHERE username_key = ?');
        $stmt->execute([$usernameKey]);
    }

    public function purgeLoginFailures(int $before): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM login_failures WHERE failed_at <= ?');
        $stmt->execute([$before]);
    }

    public function logAuthEvent(string $event, string $username, string $detail, int $timestamp): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO auth_log (event, username, detail, created_at) VALUES (?, ?, ?, ?)');
        $stmt->execute([$event, mb_substr($username, 0, 64), mb_substr($detail, 0, 200), gmdate('c', $timestamp)]);
        $this->pdo->exec('DELETE FROM auth_log WHERE id <= (SELECT id FROM auth_log ORDER BY id DESC LIMIT 1 OFFSET 1000)');
    }

    /** @return list<array{id:int,event:string,username:string,detail:string,created_at:string}> */
    public function listAuthLog(int $limit = 50): array
    {
        $stmt = $this->pdo->prepare('SELECT id, event, username, detail, created_at FROM auth_log ORDER BY id DESC LIMIT ?');
        $stmt->bindValue(1, max(1, $limit), \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'event' => (string) $row['event'],
            'username' => (string) $row['username'],
            'detail' => (string) $row['detail'],
            'created_at' => (string) $row['created_at'],
        ], $rows);
    }

    private static function hydrateUser(array $row, bool $withHash = false): array
    {
        $user = [
            'id' => (int) $row['id'],
            'username' => (string) $row['username'],
            'role' => (string) $row['role'],
            'active' => (int) $row['active'] === 1,
            'must_change_password' => (int) $row['must_change_password'] === 1,
            'created_at' => (string) $row['created_at'],
            'last_login_at' => $row['last_login_at'] !== null ? (string) $row['last_login_at'] : null,
        ];
        if ($withHash) {
            $user['password_hash'] = (string) $row['password_hash'];
        }
        return $user;
    }

    private function ensureCardsDir(): void
    {
        if (is_dir($this->cardsDir) || !$this->cardsDirWritable()) {
            return;
        }
        @mkdir($this->cardsDir, 0775, true);
    }

    private function adoptLegacyBlankCards(): void
    {
        if (!$this->cardsDirWritable() || !is_dir($this->cardsDir)) {
            return;
        }
        $stmt = $this->pdo->query(
            "SELECT file_name FROM card_designs WHERE scope = 'blank' AND removed_at IS NULL"
        );
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $fileName) {
            $file = basename((string) $fileName);
            $shared = $this->cardsDir . '/' . $file;
            $legacy = $this->designDir . '/blanko/' . $file;
            if ($file === '' || self::isWithdrawnCardFile($file) || is_file($shared) || !is_file($legacy)) {
                continue;
            }
            @copy($legacy, $shared);
        }
    }

    /** @return array<string, true> */
    private function sharedCardFiles(): array
    {
        $known = [];
        $stmt = $this->pdo->query("SELECT file_name FROM card_designs WHERE scope = 'blank'");
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $fileName) {
            $known[strtolower(basename((string) $fileName))] = true;
        }
        return $known;
    }

    private function isSharedCardFile(string $entry): bool
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.(png|jpe?g|webp)$/i', $entry) !== 1) {
            return false;
        }
        return is_file($this->cardsDir . '/' . $entry);
    }

    public static function isWithdrawnCardFile(string $path): bool
    {
        return strtolower(basename($path)) === self::WITHDRAWN_CARD_FILE;
    }

    /** Card bytes for the one-time library import, or null when the file is missing or withdrawn. */
    private static function readableBundledCard(string $path): ?string
    {
        if ($path === '' || self::isWithdrawnCardFile($path) || !is_file($path)) {
            return null;
        }
        $bytes = @file_get_contents($path);
        return is_string($bytes) && $bytes !== '' ? $bytes : null;
    }

    private function sharedCardIsUsable(string $path): bool
    {
        $bytes = @file_get_contents($path);
        if (!is_string($bytes) || $bytes === '') {
            return false;
        }
        try {
            Cards::normalizeDesignUpload($bytes);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function insertSharedCard(string $name, string $fileName): void
    {
        try {
            $label = self::designName($name);
        } catch (\InvalidArgumentException) {
            return;
        }
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(
            'INSERT INTO card_designs (scope, account_id, name, file_name, origin, station_id, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, NULL, ?, ?)'
        );
        $stmt->execute([
            self::DESIGN_BLANK,
            self::GLOBAL_ACCOUNT_ID,
            $label,
            $fileName,
            self::DESIGN_ORIGIN_FOLDER,
            $now,
            $now,
        ]);
    }

    public const STATS_PERIODS = ['tag', 'monat', 'jahr', 'gesamt'];

    /**
     * Local installation totals for the administrator overview. No Wavelog call and no token values.
     *
     * @return array<string, array{users:int,sent:int,received:int,requests:int,top_user:?array{name:string,count:int}}>
     */
    public function adminOverviewStats(?\DateTimeImmutable $now = null): array
    {
        $out = [];
        foreach (self::STATS_PERIODS as $period) {
            $out[$period] = $this->adminOverviewStatsFor($period, $now);
        }
        return $out;
    }

    /**
     * @return array{users:int,sent:int,received:int,requests:int,top_user:?array{name:string,count:int}}
     */
    public function adminOverviewStatsFor(string $period, ?\DateTimeImmutable $now = null): array
    {
        [$fromIso, $untilIso, $fromUnix, $untilUnix] = $this->statsBounds($period, $now);
        $users = $this->countUsersInPeriod($fromIso, $untilIso);
        $sent = $this->countSendsInPeriod("status IN ('" . self::STATUS_SENT . "', '" . self::STATUS_CONFIRMED . "')", 'sent_at', $fromIso, $untilIso);
        $received = $this->countSendsInPeriod("upload_name IS NOT NULL AND upload_name != ''", 'uploaded_at', $fromIso, $untilIso);
        $requests = $this->countRequestsInPeriod($fromUnix, $untilUnix);
        return [
            'users' => $users,
            'sent' => $sent,
            'received' => $received,
            'requests' => $requests,
            'top_user' => $this->topUserInPeriod($fromIso, $untilIso),
        ];
    }

    /** @return array{0:?string,1:?string,2:?int,3:?int} */
    private function statsBounds(string $period, ?\DateTimeImmutable $now): array
    {
        if ($period === 'gesamt' || !in_array($period, self::STATS_PERIODS, true)) {
            return [null, null, null, null];
        }
        $tz = new \DateTimeZone('Europe/Berlin');
        $now = ($now ?? new \DateTimeImmutable('now', $tz))->setTimezone($tz);
        $start = match ($period) {
            'tag' => $now->setTime(0, 0, 0),
            'monat' => $now->modify('first day of this month')->setTime(0, 0, 0),
            default => $now->setDate((int) $now->format('Y'), 1, 1)->setTime(0, 0, 0),
        };
        $end = match ($period) {
            'tag' => $start->modify('+1 day'),
            'monat' => $start->modify('+1 month'),
            default => $start->modify('+1 year'),
        };
        $utc = new \DateTimeZone('UTC');
        return [
            $start->setTimezone($utc)->format('c'),
            $end->setTimezone($utc)->format('c'),
            $start->getTimestamp(),
            $end->getTimestamp(),
        ];
    }

    private function countUsersInPeriod(?string $fromIso, ?string $untilIso): int
    {
        $local = $this->countIsoRows('users', 'created_at', $fromIso, $untilIso);
        $wavelog = $this->countIsoRows('wavelog_users', 'first_login_at', $fromIso, $untilIso);
        return $local + $wavelog;
    }

    private function countIsoRows(string $table, string $column, ?string $fromIso, ?string $untilIso): int
    {
        if ($fromIso === null || $untilIso === null) {
            return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $column . ' >= ? AND ' . $column . ' < ?');
        $stmt->execute([$fromIso, $untilIso]);
        return (int) $stmt->fetchColumn();
    }

    private function countSendsInPeriod(string $where, string $column, ?string $fromIso, ?string $untilIso): int
    {
        if ($fromIso === null || $untilIso === null) {
            return (int) $this->pdo->query('SELECT COUNT(*) FROM sends WHERE ' . $where)->fetchColumn();
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM sends WHERE ' . $where . ' AND ' . $column . ' >= ? AND ' . $column . ' < ?');
        $stmt->execute([$fromIso, $untilIso]);
        return (int) $stmt->fetchColumn();
    }

    private function countRequestsInPeriod(?int $fromUnix, ?int $untilUnix): int
    {
        $sql = "SELECT COUNT(*) FROM qsl_requests WHERE status != ?";
        if ($fromUnix !== null && $untilUnix !== null) {
            $sql .= ' AND (CASE WHEN submitted_at > 0 THEN submitted_at ELSE created_at END) >= ? AND (CASE WHEN submitted_at > 0 THEN submitted_at ELSE created_at END) < ?';
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(1, QslRequest::STATUS_MATCHED);
        if ($fromUnix !== null && $untilUnix !== null) {
            $stmt->bindValue(2, $fromUnix, \PDO::PARAM_INT);
            $stmt->bindValue(3, $untilUnix, \PDO::PARAM_INT);
        }
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    /** @return array{name:string,count:int}|null */
    private function topUserInPeriod(?string $fromIso, ?string $untilIso): ?array
    {
        $sql = "SELECT account_id, COUNT(*) AS n FROM sends WHERE status IN (?, ?)";
        $params = [self::STATUS_SENT, self::STATUS_CONFIRMED];
        if ($fromIso !== null && $untilIso !== null) {
            $sql .= ' AND sent_at >= ? AND sent_at < ?';
            $params[] = $fromIso;
            $params[] = $untilIso;
        }
        $sql .= ' GROUP BY account_id ORDER BY n DESC, account_id ASC LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false || (int) $row['n'] <= 0) {
            return null;
        }
        $accountId = (int) $row['account_id'];
        return ['name' => $this->accountDisplayName($accountId), 'count' => (int) $row['n']];
    }

    private function accountDisplayName(int $accountId): string
    {
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(NULLIF(u.username, ''), NULLIF(w.callsign, ''), NULLIF(a.label, ''), '') AS name
             FROM accounts a
             LEFT JOIN account_identities i ON i.account_id = a.id
             LEFT JOIN users u ON i.auth_source = 'local' AND CAST(u.id AS TEXT) = i.user_ref
             LEFT JOIN wavelog_users w ON i.auth_source = 'wavelog' AND CAST(w.user_id AS TEXT) = i.user_ref
             WHERE a.id = ?
             ORDER BY i.linked_at ASC
             LIMIT 1"
        );
        $stmt->execute([$accountId]);
        $name = trim((string) $stmt->fetchColumn());
        return $name !== '' ? $name : ('Konto ' . $accountId);
    }
}
