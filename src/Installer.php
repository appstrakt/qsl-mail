<?php
declare(strict_types=1);

namespace QslMail;

final class Installer
{
    /** Current Wavelog installer refuses PHP below this. A local Wavelog may require more. */
    public const MIN_PHP = '8.2.0';
    private const STEPS = ['welcome', 'requirements', 'same', 'wavelog', 'users', 'public', 'services', 'admin', 'finish'];

    public function __construct(
        private ?string $configPath = null,
        private ?string $dataDir = null,
        private ?HttpClient $http = null,
    ) {
        $this->configPath = $configPath ?? (getenv('QSLMAIL_CONFIG') ?: (QSLMAIL_ROOT . '/config.toml'));
        $this->dataDir = $dataDir ?? (getenv('QSLMAIL_DATA') ?: (QSLMAIL_ROOT . '/data'));
        $this->http = $http ?? new CurlHttpClient();
    }

    public function finished(): bool
    {
        return is_file($this->configPath);
    }

    public function handleGlobals(): Response
    {
        if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
            session_name('qslmail_install');
            session_start();
        }
        $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        [$base] = Application::detectBases(
            $requestPath,
            isset($_SERVER['DOCUMENT_ROOT']) ? (string) $_SERVER['DOCUMENT_ROOT'] : null,
            QSLMAIL_ROOT,
            (string) ($_SERVER['SCRIPT_NAME'] ?? ''),
        );
        $path = Application::stripBase($requestPath, $base);
        return $this->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $path, $_GET, $_POST, $base);
    }

    /** @param array<string,mixed> $query @param array<string,mixed> $post */
    public function handle(string $method, string $path, array $query, array $post, string $base = ''): Response
    {
        if ($this->finished()) {
            $lang = InstallI18n::normalize(isset($query['lang']) && is_string($query['lang']) ? $query['lang'] : null);
            return Response::html($this->page($lang, '<p>' . $this->h(InstallI18n::t($lang, 'locked')) . '</p><p><a href="' . $this->h($base . '/') . '">QSL-Mail</a></p>'), 404);
        }
        if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
            session_name('qslmail_install');
            session_start();
        }
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }
        $lang = InstallI18n::normalize(
            (isset($query['lang']) && is_string($query['lang']) ? $query['lang'] : null)
            ?? (isset($_SESSION['install_lang']) && is_string($_SESSION['install_lang']) ? $_SESSION['install_lang'] : null)
        );
        $_SESSION['install_lang'] = $lang;
        $this->ensureAdmin();
        $step = isset($_SESSION['install_step']) && is_string($_SESSION['install_step']) ? $_SESSION['install_step'] : 'welcome';
        $error = '';
        if (strtoupper($method) === 'POST') {
            $result = $this->advance($step, $post, $lang);
            $step = $result['step'];
            $error = $result['error'];
            $_SESSION['install_step'] = $step;
        }
        return Response::html($this->render($lang, $step, $error, $base));
    }

    private function ensureAdmin(): void
    {
        if (!is_dir($this->dataDir)) {
            @mkdir($this->dataDir, 0775, true);
        }
        $store = new Store($this->dataDir);
        if ($store->getUserByUsername('admin') === null && $store->listUsers() === []) {
            $store->createUser('admin', LocalUserDirectory::hashPassword('admin'), AuthUser::ROLE_ADMIN, true);
        }
    }

    /** @param array<string,mixed> $post @return array{step:string,error:string} */
    private function advance(string $step, array $post, string $lang): array
    {
        $draft = is_array($_SESSION['install_draft'] ?? null) ? $_SESSION['install_draft'] : [];
        if (($post['back'] ?? '') === '1') {
            $index = array_search($step, self::STEPS, true);
            return ['step' => self::STEPS[max(0, (int) $index - 1)], 'error' => ''];
        }
        if ($step === 'welcome') {
            return ['step' => 'requirements', 'error' => ''];
        }
        if ($step === 'requirements') {
            return $this->requirementsPass() ? ['step' => 'same', 'error' => ''] : ['step' => 'requirements', 'error' => InstallI18n::t($lang, 'hard_fail')];
        }
        if ($step === 'same') {
            $same = ($post['same_server'] ?? '') === 'yes';
            $draft['same_server'] = $same ? 'yes' : 'no';
            $draft['wavelog_path'] = trim((string) ($post['wavelog_path'] ?? ''));
            $draft['import_note'] = '';
            if ($same) {
                $imported = WavelogImport::read($draft['wavelog_path'], QSLMAIL_ROOT);
                if (!$imported['ok']) {
                    $draft['import_note'] = InstallI18n::t($lang, 'path_unreadable');
                } else {
                    foreach ($imported['values'] as $key => $value) {
                        if ($value !== '' && !isset($draft[$key])) {
                            $draft[$key] = $value;
                        }
                    }
                    $draft['import_note'] = InstallI18n::t($lang, 'imported') . ' ' . InstallI18n::t($lang, 'readonly');
                    $root = WavelogImport::resolvedRoot($draft['wavelog_path'], QSLMAIL_ROOT);
                    $localMin = $root !== null ? WavelogImport::localPhpMinimum($root) : null;
                    if (is_string($localMin) && version_compare($localMin, self::MIN_PHP, '>')) {
                        $draft['php_minimum'] = $localMin;
                    }
                    if (version_compare(PHP_VERSION, $this->requiredPhp($draft), '<')) {
                        $_SESSION['install_draft'] = $draft;
                        return ['step' => 'requirements', 'error' => InstallI18n::t($lang, 'hard_fail')];
                    }
                    if (($imported['values']['smtp_host'] ?? '') !== '') {
                        $draft['smtp_ask'] = 'yes';
                        $draft['smtp_imported'] = '1';
                    }
                    if (($imported['values']['qrz_username'] ?? '') !== '') {
                        $draft['qrz_ask'] = 'yes';
                    }
                    if (($imported['values']['hamqth_username'] ?? '') !== '') {
                        $draft['ham_ask'] = 'yes';
                    }
                }
            }
            $_SESSION['install_draft'] = $draft;
            return ['step' => 'wavelog', 'error' => ''];
        }
        if ($step === 'wavelog') {
            $draft['wavelog_url'] = rtrim(trim((string) ($post['wavelog_url'] ?? '')), '/');
            $draft['wavelog_token'] = trim((string) ($post['wavelog_token'] ?? ''));
            $_SESSION['install_draft'] = $draft;
            $problem = $this->checkWavelog($draft['wavelog_url'], $draft['wavelog_token'], $lang);
            return $problem === null ? ['step' => 'users', 'error' => ''] : ['step' => 'wavelog', 'error' => $problem];
        }
        if ($step === 'users') {
            $choice = (string) ($post['users_from'] ?? '');
            if ($choice !== 'wavelog' && $choice !== 'local') {
                return ['step' => 'users', 'error' => InstallI18n::t($lang, 'users_choice_missing')];
            }
            $draft['users_from'] = $choice;
            if ($choice === 'local') {
                $draft['imported_users'] = '';
                $draft['users_listed'] = '';
                $_SESSION['install_draft'] = $draft;
                return ['step' => 'public', 'error' => ''];
            }
            if (($draft['same_server'] ?? '') !== 'yes') {
                $_SESSION['install_draft'] = $draft;
                return ['step' => 'users', 'error' => InstallI18n::t($lang, 'users_need_same_server')];
            }
            $listed = WavelogImport::readUsers((string) ($draft['wavelog_path'] ?? ''), QSLMAIL_ROOT);
            if (!$listed['ok']) {
                $draft['imported_users'] = '';
                $draft['users_listed'] = '';
                $_SESSION['install_draft'] = $draft;
                $code = (string) ($listed['error'] ?? 'users_unreadable');
                return ['step' => 'users', 'error' => InstallI18n::t($lang, $code)];
            }
            $draft['imported_users'] = json_encode($listed['users'], JSON_UNESCAPED_UNICODE) ?: '[]';
            $alreadyListed = ($draft['users_listed'] ?? '') === '1' && ($post['users_accept'] ?? '') === '1';
            $draft['users_listed'] = '1';
            $_SESSION['install_draft'] = $draft;
            return $alreadyListed ? ['step' => 'public', 'error' => ''] : ['step' => 'users', 'error' => ''];
        }
        if ($step === 'public') {
            $draft['public_base_url'] = rtrim(trim((string) ($post['public_base_url'] ?? '')), '/');
            $draft['language'] = InstallI18n::normalize((string) ($post['language'] ?? 'en'));
            $draft['auth_mode'] = ($post['auth_mode'] ?? '') === Auth::MODE_WAVELOG ? Auth::MODE_WAVELOG : Auth::MODE_LOCAL;
            $_SESSION['install_draft'] = $draft;
            if (Config::resolvePublicBaseUrl($draft['public_base_url']) !== $draft['public_base_url']) {
                return ['step' => 'public', 'error' => InstallI18n::t($lang, 'bad_input') . ' ' . InstallI18n::t($lang, 'public_help')];
            }
            return ['step' => 'services', 'error' => ''];
        }
        if ($step === 'services') {
            foreach (['qrz_ask', 'ham_ask', 'smtp_ask', 'inbox_ask', 'qrz_username', 'qrz_password', 'hamqth_username', 'hamqth_password', 'smtp_host', 'smtp_port', 'smtp_username', 'smtp_password', 'smtp_from', 'inbox_reply', 'inbox_host', 'inbox_port', 'inbox_username', 'inbox_password'] as $key) {
                $draft[$key] = trim((string) ($post[$key] ?? ($draft[$key] ?? '')));
            }
            $draft['smtp_starttls'] = isset($post['smtp_starttls']) ? '1' : '0';
            $draft['smtp_ssl'] = isset($post['smtp_ssl']) ? '1' : '0';
            $_SESSION['install_draft'] = $draft;
            $problem = $this->checkServices($draft, $lang);
            return $problem === null ? ['step' => 'admin', 'error' => ''] : ['step' => 'services', 'error' => $problem];
        }
        if ($step === 'admin') {
            if (($draft['users_from'] ?? '') === 'wavelog' && ($draft['users_listed'] ?? '') !== '1') {
                return ['step' => 'users', 'error' => InstallI18n::t($lang, 'users_choice_missing')];
            }
            $draft['new_username'] = trim((string) ($post['new_username'] ?? ''));
            $_SESSION['install_draft'] = $draft;
            $problem = $this->changeAdmin($post, $lang);
            return $problem === null ? ['step' => 'finish', 'error' => ''] : ['step' => 'admin', 'error' => $problem];
        }
        if ($step === 'finish') {
            $this->writeInstall($draft);
            return ['step' => 'done', 'error' => ''];
        }
        return ['step' => $step, 'error' => ''];
    }

    private function requirementsPass(): bool
    {
        $draft = is_array($_SESSION['install_draft'] ?? null) ? $_SESSION['install_draft'] : [];
        foreach ($this->requirementRows('en', $draft) as $row) {
            if ($row['hard'] && !$row['ok']) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string,string> $draft */
    private function requiredPhp(array $draft): string
    {
        $local = (string) ($draft['php_minimum'] ?? '');
        if ($local !== '' && version_compare($local, self::MIN_PHP, '>')) {
            return $local;
        }
        return self::MIN_PHP;
    }

    /**
     * @param array<string,string> $draft
     * @return list<array{ok:bool,hard:bool,text:string}>
     */
    private function requirementRows(string $lang, array $draft = []): array
    {
        $rows = [];
        $minimum = $this->requiredPhp($draft);
        $phpOk = version_compare(PHP_VERSION, $minimum, '>=');
        $source = $minimum === self::MIN_PHP ? 'php' : 'php_local';
        $rows[] = ['ok' => $phpOk, 'hard' => true, 'text' => InstallI18n::t($lang, $source, $minimum, PHP_VERSION)];
        $extensions = [
            'curl' => 'reach Wavelog, QRZ and HamQTH',
            'gd' => 'render cards',
            'pdo_sqlite' => 'store its data',
            'mbstring' => 'handle text',
            'fileinfo' => 'check uploads',
            'openssl' => 'use TLS',
            'zip' => 'export cards',
        ];
        if (!extension_loaded('sodium') && !extension_loaded('openssl')) {
            $rows[] = ['ok' => false, 'hard' => true, 'text' => InstallI18n::t($lang, 'ext_missing', 'sodium', 'store tokens')];
        }
        foreach ($extensions as $ext => $why) {
            $ok = extension_loaded($ext);
            $rows[] = ['ok' => $ok, 'hard' => true, 'text' => InstallI18n::t($lang, $ok ? 'ext_ok' : 'ext_missing', $ext, $why)];
        }
        $mysqli = extension_loaded('mysqli');
        $rows[] = ['ok' => $mysqli, 'hard' => false, 'text' => InstallI18n::t($lang, $mysqli ? 'mysqli_ok' : 'mysqli_warn')];
        $configDir = dirname($this->configPath);
        $configOk = is_dir($configDir) && is_writable($configDir);
        $dataOk = (is_dir($this->dataDir) && is_writable($this->dataDir)) || (!is_dir($this->dataDir) && is_writable(dirname($this->dataDir)));
        $rows[] = ['ok' => $configOk, 'hard' => true, 'text' => InstallI18n::t($lang, $configOk ? 'write_ok' : 'write_fail', $configDir)];
        $rows[] = ['ok' => $dataOk, 'hard' => true, 'text' => InstallI18n::t($lang, $dataOk ? 'write_ok' : 'write_fail', $this->dataDir)];
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $host = preg_replace('/:\d+$/', '', $host) ?? $host;
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || in_array($host, ['localhost', '127.0.0.1'], true) || PHP_SAPI === 'cli';
        $rows[] = ['ok' => $https, 'hard' => false, 'text' => InstallI18n::t($lang, $https ? 'https_ok' : 'https_warn')];
        return $rows;
    }

    private function checkWavelog(string $url, string $token, string $lang): ?string
    {
        $localHttp = str_starts_with($url, 'http://localhost') || str_starts_with($url, 'http://127.0.0.1');
        if ($url === '' || $token === '' || (!str_starts_with($url, 'https://') && !$localHttp)) {
            return InstallI18n::t($lang, 'bad_input') . ' ' . InstallI18n::t($lang, 'fail_http');
        }
        try {
            $client = new WavelogClient($url, $token, $this->http);
            $info = $client->tokenInfo(null, 8.0);
            if (($info['user_id'] ?? 0) < 1) {
                return InstallI18n::t($lang, 'fail_token');
            }
        } catch (\Throwable $exc) {
            $parts = parse_url($url);
            $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
            $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? 'https')) : 'https';
            $port = is_array($parts) && isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'http' ? 80 : 443);
            $kind = $this->failureKind($host, $exc->getMessage());
            if ($kind === 'fail_token') {
                return InstallI18n::t($lang, 'fail_token') . ' ' . InstallI18n::t($lang, 'fail_http');
            }
            return $this->targetFailure($lang, 'Wavelog', $host, $port, $exc->getMessage()) . ' ' . InstallI18n::t($lang, 'wavelog_url_help');
        }
        return null;
    }

    /** @param array<string,string> $draft */
    private function checkServices(array $draft, string $lang): ?string
    {
        if (($draft['qrz_ask'] ?? '') === 'yes') {
            if (($draft['qrz_username'] ?? '') === '' || ($draft['qrz_password'] ?? '') === '') {
                return InstallI18n::t($lang, 'bad_input') . ' ' . InstallI18n::t($lang, 'qrz_help');
            }
            try {
                $response = $this->http->request('GET', 'https://xmldata.qrz.com/xml/current/?username=' . rawurlencode($draft['qrz_username']) . '&password=' . rawurlencode($draft['qrz_password']) . '&agent=qsl-mail', timeout: 8.0);
            } catch (\Throwable $exc) {
                return $this->targetFailure($lang, 'QRZ', 'xmldata.qrz.com', 443, $exc->getMessage());
            }
            if ($response->status === 0) {
                return $this->targetFailure($lang, 'QRZ', 'xmldata.qrz.com', 443, '');
            }
            if (Callbook::findXmlText($response->body, 'Key') === null) {
                return InstallI18n::t($lang, 'fail_auth') . ' QRZ: ' . (Callbook::findXmlText($response->body, 'Error') ?: '');
            }
        }
        if (($draft['ham_ask'] ?? '') === 'yes') {
            if (($draft['hamqth_username'] ?? '') === '' || ($draft['hamqth_password'] ?? '') === '') {
                return InstallI18n::t($lang, 'bad_input') . ' ' . InstallI18n::t($lang, 'ham_help');
            }
            try {
                $response = $this->http->request('GET', 'https://www.hamqth.com/xml.php?u=' . rawurlencode($draft['hamqth_username']) . '&p=' . rawurlencode($draft['hamqth_password']), timeout: 8.0);
            } catch (\Throwable $exc) {
                return $this->targetFailure($lang, 'HamQTH', 'www.hamqth.com', 443, $exc->getMessage());
            }
            if ($response->status === 0) {
                return $this->targetFailure($lang, 'HamQTH', 'www.hamqth.com', 443, '');
            }
            if (Callbook::findXmlText($response->body, 'session_id') === null) {
                return InstallI18n::t($lang, 'fail_auth') . ' HamQTH.';
            }
        }
        if (($draft['smtp_ask'] ?? '') === 'yes') {
            $problem = $this->checkSmtp($draft, $lang);
            if ($problem !== null) {
                return $problem;
            }
        }
        if (($draft['inbox_ask'] ?? '') === 'yes') {
            $host = $draft['inbox_host'] ?? '';
            $port = (int) ($draft['inbox_port'] ?? 993);
            if ($host === '' || ($draft['inbox_username'] ?? '') === '' || ($draft['inbox_password'] ?? '') === '' || filter_var($draft['inbox_reply'] ?? '', FILTER_VALIDATE_EMAIL) === false) {
                return InstallI18n::t($lang, 'bad_input') . ' ' . InstallI18n::t($lang, 'inbox_help');
            }
            $fp = @stream_socket_client('ssl://' . $host . ':' . $port, $errno, $errstr, 8);
            if ($fp === false) {
                return $this->targetFailure($lang, 'IMAP', $host, $port, (string) $errstr);
            }
            fclose($fp);
        }
        return null;
    }

    /** @param array<string,string> $draft */
    private function checkSmtp(array $draft, string $lang): ?string
    {
        $host = $draft['smtp_host'] ?? '';
        $port = (int) ($draft['smtp_port'] ?? 0);
        if ($host === '' || $port < 1 || filter_var($draft['smtp_from'] ?? '', FILTER_VALIDATE_EMAIL) === false) {
            return InstallI18n::t($lang, 'bad_input') . ' ' . InstallI18n::t($lang, 'smtp_help');
        }
        $remote = (($draft['smtp_ssl'] ?? '') === '1' ? 'ssl://' : '') . $host . ':' . $port;
        $fp = @stream_socket_client($remote, $errno, $errstr, 8);
        if ($fp === false) {
            return $this->targetFailure($lang, 'SMTP', $host, $port, (string) $errstr);
        }
        stream_set_timeout($fp, 8);
        $banner = (string) fgets($fp, 512);
        fclose($fp);
        if (!str_starts_with($banner, '220')) {
            return $this->targetFailure($lang, 'SMTP', $host, $port, 'no SMTP greeting');
        }
        return null;
    }

    /** @param array<string,mixed> $post */
    private function changeAdmin(array $post, string $lang): ?string
    {
        $current = (string) ($post['current_password'] ?? '');
        $username = trim((string) ($post['new_username'] ?? ''));
        $password = (string) ($post['new_password'] ?? '');
        $repeat = (string) ($post['new_password2'] ?? '');
        $store = new Store($this->dataDir);
        $admin = $store->getUserByUsername('admin') ?? ($store->listUsers()[0] ?? null);
        if ($admin === null || !password_verify($current, (string) $admin['password_hash'])) {
            return InstallI18n::t($lang, 'current_bad');
        }
        if (LocalUserDirectory::usernameProblem($username) !== null) {
            return InstallI18n::t($lang, 'user_bad');
        }
        if (strcasecmp($password, 'admin') === 0) {
            return InstallI18n::t($lang, 'password_admin');
        }
        if ($password !== $repeat) {
            return InstallI18n::t($lang, 'password_mismatch');
        }
        if (LocalUserDirectory::passwordProblem($password, Config::DEFAULT_MIN_PASSWORD_LENGTH) !== null) {
            return InstallI18n::t($lang, 'password_short');
        }
        if ($username !== (string) $admin['username']) {
            $taken = $store->getUserByUsername($username);
            if ($taken !== null && (int) $taken['id'] !== (int) $admin['id']) {
                return InstallI18n::t($lang, 'user_bad');
            }
            $store->renameUser((int) $admin['id'], $username);
        }
        $store->updateUserPassword((int) $admin['id'], LocalUserDirectory::hashPassword($password), false);
        return null;
    }

    /** @param array<string,string> $draft */
    private function writeInstall(array $draft): void
    {
        $yes = static fn(string $key): bool => ($draft[$key] ?? '') === 'yes';
        $lines = [
            'wavelog_url = ' . $this->toml($draft['wavelog_url'] ?? ''),
            'wavelog_token = ' . $this->toml($draft['wavelog_token'] ?? ''),
            'public_base_url = ' . $this->toml($draft['public_base_url'] ?? ''),
            'language = ' . $this->toml($draft['language'] ?? 'en'),
            '',
            '[qrz]',
            'username = ' . $this->toml($yes('qrz_ask') ? ($draft['qrz_username'] ?? '') : ''),
            'password = ' . $this->toml($yes('qrz_ask') ? ($draft['qrz_password'] ?? '') : ''),
            '',
            '[hamqth]',
            'username = ' . $this->toml($yes('ham_ask') ? ($draft['hamqth_username'] ?? '') : ''),
            'password = ' . $this->toml($yes('ham_ask') ? ($draft['hamqth_password'] ?? '') : ''),
            '',
            '[smtp]',
            'host = ' . $this->toml($yes('smtp_ask') ? ($draft['smtp_host'] ?? '') : ''),
            'port = ' . (int) ($yes('smtp_ask') ? ($draft['smtp_port'] ?? 587) : 587),
            'username = ' . $this->toml($yes('smtp_ask') ? ($draft['smtp_username'] ?? '') : ''),
            'password = ' . $this->toml($yes('smtp_ask') ? ($draft['smtp_password'] ?? '') : ''),
            'from_addr = ' . $this->toml($yes('smtp_ask') ? ($draft['smtp_from'] ?? '') : ''),
            'starttls = ' . (($draft['smtp_starttls'] ?? '1') === '1' ? 'true' : 'false'),
            'use_ssl = ' . (($draft['smtp_ssl'] ?? '0') === '1' ? 'true' : 'false'),
            '',
            '[inbox]',
            'enabled = ' . ($yes('inbox_ask') ? 'true' : 'false'),
            'reply_addr = ' . $this->toml($yes('inbox_ask') ? ($draft['inbox_reply'] ?? '') : ''),
            'imap_host = ' . $this->toml($yes('inbox_ask') ? ($draft['inbox_host'] ?? '') : ''),
            'imap_port = ' . (int) ($yes('inbox_ask') ? ($draft['inbox_port'] ?? 993) : 993),
            'imap_username = ' . $this->toml($yes('inbox_ask') ? ($draft['inbox_username'] ?? '') : ''),
            'imap_password = ' . $this->toml($yes('inbox_ask') ? ($draft['inbox_password'] ?? '') : ''),
            'imap_security = "ssl"',
            'plus_addressing = false',
            'folder = "INBOX"',
            'processed_folder = "QSL-Verarbeitet"',
            'review_folder = "QSL-Pruefen"',
            'max_message_mb = 25',
            'max_per_run = 50',
            'since = ""',
            'processed_retention_days = 90',
            'review_retention_days = 0',
            '',
            '[auth]',
            'mode = ' . $this->toml($draft['auth_mode'] ?? Auth::MODE_LOCAL),
            'min_password_length = 8',
            '',
        ];
        if (!is_dir($this->dataDir)) {
            mkdir($this->dataDir, 0775, true);
        }
        $store = new Store($this->dataDir);
        $this->importUsers($store, $draft);
        $store->migrateDesignLibrary(QSLMAIL_ROOT . '/assets/clean-install-no-bundled-card');
        $secret = $this->dataDir . '/secret.key';
        if (!is_file($secret)) {
            file_put_contents($secret, bin2hex(random_bytes(32)));
            @chmod($secret, 0600);
        }
        file_put_contents($this->configPath, implode("\n", $lines));
        @chmod($this->configPath, 0640);
        file_put_contents($this->dataDir . '/install.lock', gmdate('c') . "\n");
    }

    private function render(string $lang, string $step, string $error, string $base): string
    {
        $draft = is_array($_SESSION['install_draft'] ?? null) ? $_SESSION['install_draft'] : [];
        $t = fn(string $key, mixed ...$args): string => InstallI18n::t($lang, $key, ...$args);
        $html = '<p class="lang"><a href="?lang=en">English</a> · <a href="?lang=de">Deutsch</a></p>';
        $html .= '<h1>' . $this->h($t('title')) . '</h1>';
        if ($error !== '') {
            $html .= '<p class="error">' . $this->h($error) . '</p>';
        }
        if ($step === 'done' || $this->finished()) {
            return $this->page($lang, $html . '<p>' . $this->h($t('done')) . '</p><p>' . $this->h($t('cron')) . '</p><p><a href="' . $this->h($base . '/') . '">QSL-Mail</a></p>');
        }
        $html .= '<form method="post">';
        if ($step === 'welcome') {
            $html .= '<p>' . $this->h($t('welcome')) . '</p>';
        } elseif ($step === 'requirements') {
            $html .= '<h2>' . $this->h($t('requirements')) . '</h2><p>' . $this->h($t('requirements_intro')) . '</p><ul>';
            foreach ($this->requirementRows($lang, $draft) as $row) {
                $html .= '<li class="' . ($row['ok'] ? 'ok' : ($row['hard'] ? 'bad' : 'warn')) . '">' . $this->h($row['text']) . '</li>';
            }
            $html .= '</ul>';
        } elseif ($step === 'same') {
            $html .= '<h2>' . $this->h($t('same')) . '</h2><p>' . $this->h($t('same_intro')) . '</p>';
            $html .= '<p><label class="choice"><input type="radio" name="same_server" value="yes"> ' . $this->h($t('same_yes')) . '</label>';
            $html .= '<label class="choice"><input type="radio" name="same_server" value="no" checked> ' . $this->h($t('same_no')) . '</label></p>';
            $html .= '<p><label>' . $this->h($t('path')) . '<input name="wavelog_path" value="' . $this->h((string) ($draft['wavelog_path'] ?? '../Wavelog')) . '"></label></p>';
            $html .= '<p class="help">' . $this->h($t('path_help')) . '</p>';
        } elseif ($step === 'wavelog') {
            if (($draft['import_note'] ?? '') !== '') {
                $html .= '<p class="help">' . $this->h((string) $draft['import_note']) . '</p>';
            }
            $html .= '<h2>' . $this->h($t('wavelog')) . '</h2>';
            $html .= $this->field('wavelog_url', $t('wavelog_url'), (string) ($draft['wavelog_url'] ?? ''), $t('wavelog_url_help'));
            $html .= $this->field('wavelog_token', $t('token'), (string) ($draft['wavelog_token'] ?? ''), $t('token_help'), 'password');
        } elseif ($step === 'users') {
            $html .= '<h2>' . $this->h($t('users')) . '</h2>';
            $html .= '<p>' . $this->h($t('users_ask')) . '</p>';
            $html .= '<p class="help">' . $this->h($t('users_help')) . '</p>';
            $from = (string) ($draft['users_from'] ?? '');
            $html .= '<p><label class="choice"><input type="radio" name="users_from" value="wavelog"' . ($from === 'wavelog' ? ' checked' : '') . '> ' . $this->h($t('users_from_wavelog')) . '</label>';
            $html .= '<label class="choice"><input type="radio" name="users_from" value="local"' . ($from === 'local' ? ' checked' : '') . '> ' . $this->h($t('users_from_local')) . '</label></p>';
            $html .= '<p class="help">' . $this->h($t('users_wavelog_help')) . '</p>';
            $html .= '<p class="help">' . $this->h($t('users_local_help')) . '</p>';
            $html .= '<p class="help">' . $this->h($t('users_auth_separate')) . '</p>';
            if ($from === 'wavelog' && ($draft['users_listed'] ?? '') === '1') {
                $html .= '<input type="hidden" name="users_accept" value="1">';
                $html .= '<p>' . $this->h($t('users_listed')) . '</p><ul>';
                foreach ($this->importedUsers($draft) as $user) {
                    $role = $user['role'] === AuthUser::ROLE_ADMIN ? $t('users_role_admin') : $t('users_role_operator');
                    $html .= '<li>' . $this->h($user['callsign'] . ' · ' . $user['username'] . ' · ' . $role) . '</li>';
                }
                $html .= '</ul><p class="help">' . $this->h($t('readonly')) . '</p>';
            }
        } elseif ($step === 'public') {
            $html .= '<h2>' . $this->h($t('public')) . '</h2>';
            $html .= $this->field('public_base_url', $t('public_url'), (string) ($draft['public_base_url'] ?? ''), $t('public_help'));
            $html .= '<p><label>' . $this->h($t('app_language')) . '<select name="language"><option value="en">English</option><option value="de"' . (($draft['language'] ?? '') === 'de' ? ' selected' : '') . '>Deutsch</option></select></label></p><p class="help">' . $this->h($t('app_language_help')) . '</p>';
            $html .= '<p>' . $this->h($t('auth')) . '</p><p class="help">' . $this->h($t('auth_help')) . '</p>';
            $html .= '<p><label class="choice"><input type="radio" name="auth_mode" value="local"' . (($draft['auth_mode'] ?? 'local') !== 'wavelog' ? ' checked' : '') . '> ' . $this->h($t('auth_local')) . '</label>';
            $html .= '<label class="choice"><input type="radio" name="auth_mode" value="wavelog"' . (($draft['auth_mode'] ?? '') === 'wavelog' ? ' checked' : '') . '> ' . $this->h($t('auth_wavelog')) . '</label></p>';
        } elseif ($step === 'services') {
            $html .= '<h2>' . $this->h($t('services')) . '</h2>';
            if (($draft['smtp_import_error'] ?? '') !== '') {
                $code = (string) $draft['smtp_import_error'];
                $html .= '<p class="help">' . $this->h($t($code)) . '</p>';
            } elseif (($draft['smtp_imported'] ?? '') === '1') {
                $html .= '<p class="help">' . $this->h($t('smtp_imported')) . '</p>';
            }
            $html .= $this->ask('qrz_ask', $t('qrz_ask'), $t('qrz_help'), (string) ($draft['qrz_ask'] ?? 'no'));
            $html .= $this->field('qrz_username', 'QRZ ' . $t('username'), (string) ($draft['qrz_username'] ?? ''), '');
            $html .= $this->field('qrz_password', 'QRZ ' . $t('password'), (string) ($draft['qrz_password'] ?? ''), '', 'password');
            $html .= $this->ask('ham_ask', $t('ham_ask'), $t('ham_help'), (string) ($draft['ham_ask'] ?? 'no'));
            $html .= $this->field('hamqth_username', 'HamQTH ' . $t('username'), (string) ($draft['hamqth_username'] ?? ''), '');
            $html .= $this->field('hamqth_password', 'HamQTH ' . $t('password'), (string) ($draft['hamqth_password'] ?? ''), '', 'password');
            $html .= $this->ask('smtp_ask', $t('smtp_ask'), $t('smtp_help'), (string) ($draft['smtp_ask'] ?? 'no'));
            $html .= $this->field('smtp_host', 'SMTP ' . $t('host'), (string) ($draft['smtp_host'] ?? ''), '');
            $html .= $this->field('smtp_port', 'SMTP ' . $t('port'), (string) ($draft['smtp_port'] ?? '587'), '');
            $html .= $this->field('smtp_username', 'SMTP ' . $t('username'), (string) ($draft['smtp_username'] ?? ''), '');
            $html .= $this->field('smtp_password', 'SMTP ' . $t('password'), (string) ($draft['smtp_password'] ?? ''), '', 'password');
            $html .= $this->field('smtp_from', $t('from'), (string) ($draft['smtp_from'] ?? ''), '');
            $html .= '<p><label class="choice"><input type="checkbox" name="smtp_starttls" value="1"' . (($draft['smtp_starttls'] ?? '1') === '1' ? ' checked' : '') . '> ' . $this->h($t('starttls')) . '</label>';
            $html .= '<label class="choice"><input type="checkbox" name="smtp_ssl" value="1"' . (($draft['smtp_ssl'] ?? '') === '1' ? ' checked' : '') . '> ' . $this->h($t('ssl')) . '</label></p>';
            $html .= $this->ask('inbox_ask', $t('inbox_ask'), $t('inbox_help'), (string) ($draft['inbox_ask'] ?? 'no'));
            $html .= $this->field('inbox_reply', $t('from'), (string) ($draft['inbox_reply'] ?? ''), '');
            $html .= $this->field('inbox_host', 'IMAP ' . $t('host'), (string) ($draft['inbox_host'] ?? ''), '');
            $html .= $this->field('inbox_port', 'IMAP ' . $t('port'), (string) ($draft['inbox_port'] ?? '993'), '');
            $html .= $this->field('inbox_username', 'IMAP ' . $t('username'), (string) ($draft['inbox_username'] ?? ''), '');
            $html .= $this->field('inbox_password', 'IMAP ' . $t('password'), (string) ($draft['inbox_password'] ?? ''), '', 'password');
        } elseif ($step === 'admin') {
            $html .= '<h2>' . $this->h($t('admin')) . '</h2><p>' . $this->h($t('admin_intro')) . '</p>';
            if (($draft['users_from'] ?? '') === 'wavelog') {
                $html .= '<p class="help">' . $this->h($t('admin_after_import')) . '</p><ul>';
                foreach ($this->importedUsers($draft) as $user) {
                    $role = $user['role'] === AuthUser::ROLE_ADMIN ? $t('users_role_admin') : $t('users_role_operator');
                    $html .= '<li>' . $this->h($user['callsign'] . ' · ' . $user['username'] . ' · ' . $role) . '</li>';
                }
                $html .= '</ul>';
            }
            $html .= $this->field('current_password', $t('current_password'), '', '', 'password');
            $html .= $this->field('new_username', $t('new_username'), (string) ($draft['new_username'] ?? 'admin'), '');
            $html .= $this->field('new_password', $t('new_password'), '', $t('password_help', Config::DEFAULT_MIN_PASSWORD_LENGTH), 'password');
            $html .= $this->field('new_password2', $t('new_password2'), '', '', 'password');
        } elseif ($step === 'finish') {
            $html .= '<h2>' . $this->h($t('finish')) . '</h2><p>' . $this->h($t('finish_intro')) . '</p><ul>';
            foreach (['wavelog_url', 'public_base_url', 'language', 'users_from', 'auth_mode', 'qrz_ask', 'ham_ask', 'smtp_ask', 'inbox_ask', 'new_username'] as $key) {
                $html .= '<li>' . $this->h($key . ': ' . (string) ($draft[$key] ?? '')) . '</li>';
            }
            $html .= '</ul><p class="help">' . $this->h($t('readonly')) . '</p>';
        }
        if ($step !== 'welcome') {
            $html .= '<p><button type="submit" name="back" value="1">' . $this->h($t('back')) . '</button> ';
        } else {
            $html .= '<p>';
        }
        $html .= '<button type="submit">' . $this->h($step === 'finish' ? $t('finish') : $t('continue')) . '</button></p></form>';
        return $this->page($lang, $html);
    }

    /** @param array<string,string> $draft */
    private function importUsers(Store $store, array $draft): void
    {
        if (($draft['users_from'] ?? '') !== 'wavelog') {
            return;
        }
        foreach ($this->importedUsers($draft) as $user) {
            $username = $this->localUsername($user);
            if ($username === null || $store->getUserByUsername($username) !== null) {
                continue;
            }
            $store->createUser($username, LocalUserDirectory::hashPassword(bin2hex(random_bytes(16))), $user['role'], true);
        }
    }

    /**
     * @param array<string,string> $draft
     * @return list<array{username:string,callsign:string,role:string}>
     */
    private function importedUsers(array $draft): array
    {
        $decoded = json_decode((string) ($draft['imported_users'] ?? ''), true);
        if (!is_array($decoded)) {
            return [];
        }
        $users = [];
        foreach ($decoded as $row) {
            if (!is_array($row)) {
                continue;
            }
            $users[] = [
                'username' => (string) ($row['username'] ?? ''),
                'callsign' => (string) ($row['callsign'] ?? ''),
                'role' => (($row['role'] ?? '') === AuthUser::ROLE_ADMIN) ? AuthUser::ROLE_ADMIN : AuthUser::ROLE_OPERATOR,
            ];
        }
        return $users;
    }

    /** @param array{username:string,callsign:string,role:string} $user */
    private function localUsername(array $user): ?string
    {
        foreach ([$user['callsign'], $user['username']] as $candidate) {
            $candidate = trim($candidate);
            if ($candidate !== '' && LocalUserDirectory::usernameProblem($candidate) === null) {
                return $candidate;
            }
        }
        return null;
    }

    private function field(string $name, string $label, string $value, string $help, string $type = 'text'): string
    {
        $html = '<p><label>' . $this->h($label) . '<input type="' . $this->h($type) . '" name="' . $this->h($name) . '" value="' . $this->h($value) . '"></label></p>';
        if ($help !== '') {
            $html .= '<p class="help">' . $this->h($help) . '</p>';
        }
        return $html;
    }

    private function ask(string $name, string $question, string $help, string $value): string
    {
        return '<p>' . $this->h($question) . '</p><p class="help">' . $this->h($help) . '</p>'
            . '<p><label class="choice"><input type="radio" name="' . $this->h($name) . '" value="yes"' . ($value === 'yes' ? ' checked' : '') . '> ' . $this->h(InstallI18n::t($_SESSION['install_lang'] ?? 'en', 'yes')) . '</label>'
            . '<label class="choice"><input type="radio" name="' . $this->h($name) . '" value="no"' . ($value !== 'yes' ? ' checked' : '') . '> ' . $this->h(InstallI18n::t($_SESSION['install_lang'] ?? 'en', 'no')) . '</label></p>';
    }

    private function page(string $lang, string $body): string
    {
        return '<!DOCTYPE html><html lang="' . $this->h($lang) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $this->h(InstallI18n::t($lang, 'title')) . '</title><style>
body{font-family:sans-serif;max-width:46rem;margin:2rem auto;padding:0 1rem;line-height:1.45;color:#1b1b1b;background:#f7f7f5}
label{display:block} input,select{width:100%;max-width:28rem;padding:.35rem;margin:.2rem 0 .6rem}
input[type=radio],input[type=checkbox]{width:auto;margin:0 .35rem 0 0}
label.choice{display:inline-block;margin:0 1rem .4rem 0}
.help{color:#444;font-size:.95rem} .error,.bad{color:#8a1f1f} .ok{color:#1d5c32} .warn{color:#7a5b00}
button{padding:.4rem .8rem;margin-right:.4rem}
ul{padding-left:1.2rem}
</style></head><body>' . $body . '</body></html>';
    }

    private function targetFailure(string $lang, string $service, string $host, int $port, string $detail): string
    {
        $kind = $this->failureKind($host, $detail);
        $hint = match ($kind) {
            'fail_dns' => InstallI18n::t($lang, $kind, $host),
            'fail_connect', 'fail_refused', 'fail_timeout', 'fail_greeting' => InstallI18n::t($lang, $kind, (string) $port),
            default => InstallI18n::t($lang, $kind),
        };
        $text = $service . ' ' . $host . ':' . $port . '. ' . $hint;
        $detail = trim($detail);
        return $detail === '' ? $text : $text . ' ' . $detail;
    }

    private function failureKind(string $host, string $detail): string
    {
        $text = strtolower($detail);
        $bareHost = trim($host, '[]');
        $namedHost = $bareHost !== '' && filter_var($bareHost, FILTER_VALIDATE_IP) === false;
        if ($namedHost && (
            str_contains($text, 'could not resolve')
            || str_contains($text, 'getaddrinfo')
            || str_contains($text, 'name or service not known')
            || str_contains($text, 'nodename nor servname')
            || str_contains($text, 'temporary failure in name resolution')
            || str_contains($text, 'no address associated')
        )) {
            return 'fail_dns';
        }
        if (str_contains($text, 'no smtp greeting')) {
            return 'fail_greeting';
        }
        if (
            str_contains($text, 'certificate')
            || str_contains($text, 'handshake')
            || str_contains($text, 'ssl operation failed')
            || str_contains($text, 'unable to enable crypto')
            || preg_match('/\b(?:ssl|tls)\b.{0,48}\b(?:fail|failed|error|wrong)\b/', $text) === 1
        ) {
            return 'fail_tls';
        }
        if (str_contains($text, 'timed out') || str_contains($text, 'timeout')) {
            return 'fail_timeout';
        }
        if (str_contains($text, 'refused') || str_contains($text, 'could not connect') || str_contains($text, 'failed to connect')) {
            return 'fail_refused';
        }
        if (str_contains($text, 'token') || str_contains($text, 'unauthorized') || str_contains($text, '401') || str_contains($text, '403')) {
            return 'fail_token';
        }
        return 'fail_connect';
    }

    private function toml(string $value): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }

    private function h(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
