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
        if (!in_array($step, self::STEPS, true)) {
            $step = 'welcome';
        }
        $error = '';
        $notice = '';
        if (strtoupper($method) === 'POST') {
            $result = $this->advance($step, $post, $lang);
            $step = $result['step'];
            $error = $result['error'];
            $notice = $result['notice'] ?? '';
            $this->rememberStep($step);
        } elseif (isset($query['step']) && is_string($query['step']) && $this->canVisit($query['step'])) {
            $step = $query['step'];
            $this->rememberStep($step);
        }
        return Response::html($this->render($lang, $step, $error, $base, $notice));
    }

    private function rememberStep(string $step): void
    {
        $_SESSION['install_step'] = $step;
        $index = array_search($step, self::STEPS, true);
        if ($index === false) {
            return;
        }
        $reached = (int) ($_SESSION['install_reached'] ?? 0);
        if ($index > $reached) {
            $_SESSION['install_reached'] = $index;
        }
    }

    private function canVisit(string $step): bool
    {
        $index = array_search($step, self::STEPS, true);
        if ($index === false) {
            return false;
        }
        return $index <= (int) ($_SESSION['install_reached'] ?? 0);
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

    /** @param array<string,mixed> $post @return array{step:string,error:string,notice?:string} */
    private function advance(string $step, array $post, string $lang): array
    {
        $draft = is_array($_SESSION['install_draft'] ?? null) ? $_SESSION['install_draft'] : [];
        $goto = isset($post['goto']) && is_string($post['goto']) ? $post['goto'] : '';
        if (($post['back'] ?? '') === '1' || $goto !== '') {
            $this->persistDraft($step, $post);
            if ($goto !== '') {
                return $this->canVisit($goto) ? ['step' => $goto, 'error' => ''] : ['step' => $step, 'error' => ''];
            }
            $index = array_search($step, self::STEPS, true);
            return ['step' => self::STEPS[max(0, (int) $index - 1)], 'error' => ''];
        }
        $check = $this->requestedCheck($post);
        if ($step === 'services' && $check !== '') {
            $this->persistServices($draft, $post);
            $_SESSION['install_draft'] = $draft;
            $result = $this->runCheck($check, $draft, $lang);
            return ['step' => 'services', 'error' => $result['ok'] ? '' : $result['text'], 'notice' => $result['ok'] ? $result['text'] : ''];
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
            $problem = $this->checkWavelog($draft['wavelog_url'], $draft['wavelog_token'], $lang, ($draft['same_server'] ?? '') === 'yes');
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
                $draft['admin_keep'] = '';
                $draft['admin_seen'] = '';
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
                $draft['admin_keep'] = '';
                $draft['admin_seen'] = '';
                $_SESSION['install_draft'] = $draft;
                $code = (string) ($listed['error'] ?? 'users_unreadable');
                return ['step' => 'users', 'error' => InstallI18n::t($lang, $code)];
            }
            $draft['imported_users'] = json_encode($listed['users'], JSON_UNESCAPED_UNICODE) ?: '[]';
            $this->rememberAdminKeep($draft, $listed['users'], $post);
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
            $this->persistServices($draft, $post);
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
            $problem = $this->changeAdmin($post, $lang, $draft);
            $_SESSION['install_draft'] = $draft;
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

    private function checkWavelog(string $url, string $token, string $lang, bool $tokenOptional): ?string
    {
        $localHttp = str_starts_with($url, 'http://localhost') || str_starts_with($url, 'http://127.0.0.1');
        if ($url === '' || (!str_starts_with($url, 'https://') && !$localHttp)) {
            return InstallI18n::t($lang, 'bad_input') . ' ' . InstallI18n::t($lang, 'fail_http');
        }
        if ($token === '') {
            return $tokenOptional ? null : InstallI18n::t($lang, 'bad_input') . ' ' . InstallI18n::t($lang, 'fail_http');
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
                return $this->targetFailure($lang, 'QRZ', 'xmldata.qrz.com', 443, $this->redact($exc->getMessage(), $draft));
            }
            if ($response->status === 0) {
                return $this->targetFailure($lang, 'QRZ', 'xmldata.qrz.com', 443, '');
            }
            if (Callbook::findXmlText($response->body, 'Key') === null) {
                return $this->redact(InstallI18n::t($lang, 'fail_auth') . ' QRZ: ' . (Callbook::findXmlText($response->body, 'Error') ?: ''), $draft);
            }
        }
        if (($draft['ham_ask'] ?? '') === 'yes') {
            if (($draft['hamqth_username'] ?? '') === '' || ($draft['hamqth_password'] ?? '') === '') {
                return InstallI18n::t($lang, 'bad_input') . ' ' . InstallI18n::t($lang, 'ham_help');
            }
            try {
                $response = $this->http->request('GET', 'https://www.hamqth.com/xml.php?u=' . rawurlencode($draft['hamqth_username']) . '&p=' . rawurlencode($draft['hamqth_password']), timeout: 8.0);
            } catch (\Throwable $exc) {
                return $this->targetFailure($lang, 'HamQTH', 'www.hamqth.com', 443, $this->redact($exc->getMessage(), $draft));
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
            $problem = $this->inboxDraftProblem($draft, $lang);
            if ($problem !== null) {
                return $problem;
            }
            $host = $draft['inbox_host'] ?? '';
            $port = (int) ($draft['inbox_port'] ?? 993);
            $opened = $this->openImap($draft, 8);
            if ($opened['fp'] === null) {
                return $this->targetFailure($lang, 'IMAP', $host, $port, $this->redact($opened['error'], $draft));
            }
            fclose($opened['fp']);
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
            return $this->targetFailure($lang, 'SMTP', $host, $port, $this->redact((string) $errstr, $draft));
        }
        stream_set_timeout($fp, 8);
        $banner = (string) fgets($fp, 512);
        fclose($fp);
        if (!str_starts_with($banner, '220')) {
            return $this->targetFailure($lang, 'SMTP', $host, $port, 'no SMTP greeting');
        }
        return null;
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,string> $draft
     */
    private function changeAdmin(array $post, string $lang, array &$draft): ?string
    {
        $username = trim((string) ($post['new_username'] ?? ''));
        $password = (string) ($post['new_password'] ?? '');
        $repeat = (string) ($post['new_password2'] ?? '');
        $store = new Store($this->dataDir);
        $admin = $this->currentAdmin($store, $draft);
        if ($admin === null) {
            return InstallI18n::t($lang, 'user_bad');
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
        $draft['admin_user_id'] = (string) $admin['id'];
        $draft['new_username'] = $username;
        return null;
    }

    /** @param array<string,string> $draft */
    private function currentAdmin(Store $store, array $draft): ?array
    {
        $id = (int) ($draft['admin_user_id'] ?? 0);
        if ($id > 0) {
            $row = $store->getUserById($id);
            if ($row !== null) {
                return $row;
            }
        }
        $named = trim((string) ($draft['new_username'] ?? ''));
        if ($named !== '') {
            $row = $store->getUserByUsername($named);
            if ($row !== null) {
                return $row;
            }
        }
        return $store->getUserByUsername('admin') ?? ($store->listUsers()[0] ?? null);
    }

    /** @param array<string,mixed> $post */
    private function persistDraft(string $step, array $post): void
    {
        $draft = is_array($_SESSION['install_draft'] ?? null) ? $_SESSION['install_draft'] : [];
        if ($step === 'same') {
            if (isset($post['same_server'])) {
                $draft['same_server'] = ($post['same_server'] ?? '') === 'yes' ? 'yes' : 'no';
            }
            if (array_key_exists('wavelog_path', $post)) {
                $draft['wavelog_path'] = trim((string) $post['wavelog_path']);
            }
        } elseif ($step === 'wavelog') {
            if (array_key_exists('wavelog_url', $post)) {
                $draft['wavelog_url'] = rtrim(trim((string) $post['wavelog_url']), '/');
            }
            if (array_key_exists('wavelog_token', $post)) {
                $draft['wavelog_token'] = trim((string) $post['wavelog_token']);
            }
        } elseif ($step === 'users') {
            $choice = (string) ($post['users_from'] ?? '');
            if ($choice === 'wavelog' || $choice === 'local') {
                $draft['users_from'] = $choice;
            }
            if (($post['admin_keep_present'] ?? '') === '1') {
                $this->rememberAdminKeep($draft, $this->importedUsers($draft), $post);
            }
        } elseif ($step === 'public') {
            if (array_key_exists('public_base_url', $post)) {
                $draft['public_base_url'] = rtrim(trim((string) $post['public_base_url']), '/');
            }
            if (array_key_exists('language', $post)) {
                $draft['language'] = InstallI18n::normalize((string) $post['language']);
            }
            if (isset($post['auth_mode'])) {
                $draft['auth_mode'] = ($post['auth_mode'] ?? '') === Auth::MODE_WAVELOG ? Auth::MODE_WAVELOG : Auth::MODE_LOCAL;
            }
        } elseif ($step === 'services') {
            $this->persistServices($draft, $post);
        } elseif ($step === 'admin' && array_key_exists('new_username', $post)) {
            $draft['new_username'] = trim((string) $post['new_username']);
        }
        $_SESSION['install_draft'] = $draft;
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
            'imap_port = ' . (int) ($yes('inbox_ask') ? ($draft['inbox_port'] ?? ($this->inboxSecurity($draft) === 'starttls' ? 143 : 993)) : 993),
            'imap_username = ' . $this->toml($yes('inbox_ask') ? ($draft['inbox_username'] ?? '') : ''),
            'imap_password = ' . $this->toml($yes('inbox_ask') ? ($draft['inbox_password'] ?? '') : ''),
            'imap_security = ' . $this->toml($yes('inbox_ask') ? $this->inboxSecurity($draft) : 'ssl'),
            'plus_addressing = ' . ($yes('inbox_ask') && ($draft['inbox_plus'] ?? '') === '1' ? 'true' : 'false'),
            'folder = ' . $this->toml($yes('inbox_ask') ? $this->draftOr($draft, 'inbox_folder', 'INBOX') : 'INBOX'),
            'processed_folder = ' . $this->toml($yes('inbox_ask') ? $this->draftOr($draft, 'inbox_processed_folder', 'QSL-Verarbeitet') : 'QSL-Verarbeitet'),
            'review_folder = ' . $this->toml($yes('inbox_ask') ? $this->draftOr($draft, 'inbox_review_folder', 'QSL-Pruefen') : 'QSL-Pruefen'),
            'max_message_mb = ' . (int) ($yes('inbox_ask') ? $this->draftOr($draft, 'inbox_max_message_mb', '25') : 25),
            'max_per_run = ' . (int) ($yes('inbox_ask') ? $this->draftOr($draft, 'inbox_max_per_run', '50') : 50),
            'since = ' . $this->toml($yes('inbox_ask') ? ($draft['inbox_since'] ?? '') : ''),
            'processed_retention_days = ' . (int) ($yes('inbox_ask') ? $this->draftOr($draft, 'inbox_processed_retention_days', '90') : 90),
            'review_retention_days = ' . (int) ($yes('inbox_ask') ? $this->draftOr($draft, 'inbox_review_retention_days', '0') : 0),
            '',
            '[auth]',
            'mode = ' . $this->toml($draft['auth_mode'] ?? Auth::MODE_LOCAL),
            'min_password_length = 8',
            'idle_timeout_minutes = 10',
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

    private function render(string $lang, string $step, string $error, string $base, string $notice = ''): string
    {
        $draft = is_array($_SESSION['install_draft'] ?? null) ? $_SESSION['install_draft'] : [];
        $t = fn(string $key, mixed ...$args): string => InstallI18n::t($lang, $key, ...$args);
        $html = '<p class="lang"><a href="?lang=en">English</a> · <a href="?lang=de">Deutsch</a></p>';
        $html .= '<h1>' . $this->h($t('title')) . '</h1>';
        if ($error !== '') {
            $html .= '<p class="error">' . $this->h($error) . '</p>';
        }
        if ($notice !== '') {
            $html .= '<p class="ok">' . $this->h($notice) . '</p>';
        }
        if ($step === 'done' || $this->finished()) {
            $adminName = (string) (($draft['new_username'] ?? '') !== '' ? $draft['new_username'] : 'admin');
            $signIn = (($draft['auth_mode'] ?? '') === Auth::MODE_WAVELOG)
                ? $t('done_wavelog', $adminName)
                : $t('done_local', $adminName);
            return $this->page($lang, $html . '<section class="block"><p>' . $this->h($t('done')) . '</p><p>' . $this->h($signIn) . '</p><p><a href="' . $this->h($base . '/') . '">QSL-Mail</a></p></section>' . $this->cronHtml($lang));
        }
        $html .= $this->stepNav($lang, $step, $base);
        $html .= '<form method="post">';
        $html .= '<section class="block">';
        if ($step === 'welcome') {
            $html .= '<h2>' . $this->h($t('welcome_step')) . '</h2><p>' . $this->h($t('welcome')) . '</p>';
        } elseif ($step === 'requirements') {
            $html .= '<h2>' . $this->h($t('requirements')) . '</h2><p>' . $this->h($t('requirements_intro')) . '</p><ul>';
            foreach ($this->requirementRows($lang, $draft) as $row) {
                $html .= '<li class="' . ($row['ok'] ? 'ok' : ($row['hard'] ? 'bad' : 'warn')) . '">' . $this->h($row['text']) . '</li>';
            }
            $html .= '</ul>';
        } elseif ($step === 'same') {
            $same = (string) ($draft['same_server'] ?? 'no');
            $html .= '<h2>' . $this->h($t('same')) . '</h2><p>' . $this->h($t('same_intro')) . '</p>';
            $html .= '<p><label class="choice"><input type="radio" name="same_server" value="yes"' . ($same === 'yes' ? ' checked' : '') . '> ' . $this->h($t('same_yes')) . '</label>';
            $html .= '<label class="choice"><input type="radio" name="same_server" value="no"' . ($same !== 'yes' ? ' checked' : '') . '> ' . $this->h($t('same_no')) . '</label></p>';
            $html .= '<p><label>' . $this->h($t('path')) . '<input name="wavelog_path" value="' . $this->h((string) ($draft['wavelog_path'] ?? '../Wavelog')) . '"></label></p>';
            $html .= '<p class="help">' . $this->h($t('path_help')) . '</p>';
        } elseif ($step === 'wavelog') {
            if (($draft['import_note'] ?? '') !== '') {
                $html .= '<p class="help">' . $this->h((string) $draft['import_note']) . '</p>';
            }
            $html .= '<h2>' . $this->h($t('wavelog')) . '</h2>';
            $html .= $this->field('wavelog_url', $t('wavelog_url'), (string) ($draft['wavelog_url'] ?? ''), $t('wavelog_url_help'));
            $tokenHelp = (($draft['same_server'] ?? '') === 'yes') ? $t('token_help_same') : $t('token_help');
            $html .= $this->field('wavelog_token', $t('token'), (string) ($draft['wavelog_token'] ?? ''), $tokenHelp, 'password');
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
                $html .= '<p>' . $this->h($t('users_listed')) . '</p>';
                $html .= '<div class="user-window"><ul>';
                $admins = [];
                foreach ($this->importedUsers($draft) as $user) {
                    $role = $user['role'] === AuthUser::ROLE_ADMIN ? $t('users_role_admin') : $t('users_role_operator');
                    $adminClass = $user['role'] === AuthUser::ROLE_ADMIN ? ' class="wavelog-admin"' : '';
                    $html .= '<li' . $adminClass . '>' . $this->h($user['callsign'] . ' · ' . $user['username'] . ' · ' . $role) . '</li>';
                    if ($user['role'] === AuthUser::ROLE_ADMIN) {
                        $admins[] = $user;
                    }
                }
                $html .= '</ul></div>';
                if ($admins !== []) {
                    $html .= '<input type="hidden" name="admin_keep_present" value="1">';
                    $html .= '<p>' . $this->h($t('users_admins_keep')) . '</p>';
                    $html .= '<p class="help">' . $this->h($t('users_admins_keep_help')) . '</p>';
                    foreach ($admins as $user) {
                        $checked = $this->keepsAdmin($draft, $user) ? ' checked' : '';
                        $html .= '<p><label class="choice"><input type="checkbox" name="admin_keep[]" value="' . $this->h($this->adminKey($user)) . '"' . $checked . '> ' . $this->h($user['callsign'] . ' · ' . $user['username']) . '</label></p>';
                    }
                }
                $html .= '<p class="help">' . $this->h($t('readonly')) . '</p>';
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
            $html .= '</section><section class="block">';
            $html .= $this->ask('qrz_ask', $t('qrz_ask'), $t('qrz_help'), (string) ($draft['qrz_ask'] ?? 'no'));
            $html .= $this->field('qrz_username', 'QRZ ' . $t('username'), (string) ($draft['qrz_username'] ?? ''), '');
            $html .= $this->field('qrz_password', 'QRZ ' . $t('password'), (string) ($draft['qrz_password'] ?? ''), '', 'password');
            $html .= '<p><button type="submit" name="check_qrz" value="1">' . $this->h($t('check_qrz')) . '</button></p>';
            $html .= '<p class="help">' . $this->h($t('check_optional')) . '</p>';
            $html .= '</section><section class="block">';
            $html .= $this->ask('ham_ask', $t('ham_ask'), $t('ham_help'), (string) ($draft['ham_ask'] ?? 'no'));
            $html .= $this->field('hamqth_username', 'HamQTH ' . $t('username'), (string) ($draft['hamqth_username'] ?? ''), '');
            $html .= $this->field('hamqth_password', 'HamQTH ' . $t('password'), (string) ($draft['hamqth_password'] ?? ''), '', 'password');
            $html .= '<p><button type="submit" name="check_hamqth" value="1">' . $this->h($t('check_hamqth')) . '</button></p>';
            $html .= '</section><section class="block">';
            $html .= $this->ask('smtp_ask', $t('smtp_ask'), $t('smtp_help'), (string) ($draft['smtp_ask'] ?? 'no'));
            $html .= $this->field('smtp_host', 'SMTP ' . $t('host'), (string) ($draft['smtp_host'] ?? ''), '');
            $smtpSecurity = $this->smtpSecurity($draft);
            $html .= $this->encryptionChoice('smtp_security', $smtpSecurity, $t('encryption'), $t('encryption_help'));
            $html .= $this->field('smtp_port', 'SMTP ' . $t('port'), (string) ($draft['smtp_port'] ?? $this->defaultPort('smtp', $smtpSecurity)), $t('port_help'));
            $html .= $this->field('smtp_username', 'SMTP ' . $t('username'), (string) ($draft['smtp_username'] ?? ''), '');
            $html .= $this->field('smtp_password', 'SMTP ' . $t('password'), (string) ($draft['smtp_password'] ?? ''), '', 'password');
            $html .= $this->field('smtp_from', $t('from'), (string) ($draft['smtp_from'] ?? ''), '');
            $html .= '<p><button type="submit" name="check_smtp" value="1">' . $this->h($t('check_smtp')) . '</button></p>';
            $html .= '</section><section class="block">';
            $html .= $this->ask('inbox_ask', $t('inbox_ask'), $t('inbox_help'), (string) ($draft['inbox_ask'] ?? 'no'));
            $html .= $this->field('inbox_reply', $t('inbox_reply'), (string) ($draft['inbox_reply'] ?? ''), '');
            $html .= $this->field('inbox_host', 'IMAP ' . $t('host'), (string) ($draft['inbox_host'] ?? ''), '');
            $inboxSecurity = $this->inboxSecurity($draft);
            $html .= $this->encryptionChoice('inbox_security', $inboxSecurity, $t('encryption'), $t('inbox_security_help'));
            $html .= $this->field('inbox_port', 'IMAP ' . $t('port'), (string) ($draft['inbox_port'] ?? $this->defaultPort('inbox', $inboxSecurity)), $t('port_help'));
            $html .= $this->field('inbox_username', 'IMAP ' . $t('username'), (string) ($draft['inbox_username'] ?? ''), '');
            $html .= $this->field('inbox_password', 'IMAP ' . $t('password'), (string) ($draft['inbox_password'] ?? ''), '', 'password');
            $html .= '<p><label class="choice"><input type="checkbox" name="inbox_plus" value="1"' . (($draft['inbox_plus'] ?? '') === '1' ? ' checked' : '') . '> ' . $this->h($t('inbox_plus')) . '</label></p>';
            $html .= '<p class="help">' . $this->h($t('inbox_plus_help')) . '</p>';
            $html .= $this->field('inbox_folder', $t('inbox_folder'), $this->draftOr($draft, 'inbox_folder', 'INBOX'), $t('inbox_folder_help'));
            $html .= $this->field('inbox_processed_folder', $t('inbox_processed'), $this->draftOr($draft, 'inbox_processed_folder', 'QSL-Verarbeitet'), '');
            $html .= $this->field('inbox_review_folder', $t('inbox_review'), $this->draftOr($draft, 'inbox_review_folder', 'QSL-Pruefen'), '');
            $html .= $this->field('inbox_max_message_mb', $t('inbox_max_mb'), $this->draftOr($draft, 'inbox_max_message_mb', '25'), $t('inbox_max_mb_help'));
            $html .= $this->field('inbox_max_per_run', $t('inbox_max_run'), $this->draftOr($draft, 'inbox_max_per_run', '50'), $t('inbox_max_run_help'));
            $html .= $this->field('inbox_since', $t('inbox_since'), (string) ($draft['inbox_since'] ?? ''), $t('inbox_since_help'), 'date');
            $html .= $this->field('inbox_processed_retention_days', $t('inbox_keep_processed'), $this->draftOr($draft, 'inbox_processed_retention_days', '90'), $t('inbox_keep_help'));
            $html .= $this->field('inbox_review_retention_days', $t('inbox_keep_review'), $this->draftOr($draft, 'inbox_review_retention_days', '0'), '');
            $html .= '<p id="imap-check"' . (($draft['inbox_ask'] ?? '') === 'yes' ? '' : ' hidden') . '><button type="submit" name="check_imap" value="1">' . $this->h($t('check_imap')) . '</button></p>';
            $html .= $this->portScript();
        } elseif ($step === 'admin') {
            $html .= '<h2>' . $this->h($t('admin')) . '</h2><p>' . $this->h($t('admin_intro')) . '</p>';
            if (($draft['users_from'] ?? '') === 'wavelog') {
                $html .= '<p class="help">' . $this->h($t(($draft['auth_mode'] ?? '') === Auth::MODE_WAVELOG ? 'admin_after_import_wavelog' : 'admin_after_import')) . '</p><ul>';
                foreach ($this->importedUsers($draft) as $user) {
                    $role = $this->effectiveRole($draft, $user) === AuthUser::ROLE_ADMIN ? $t('users_role_admin') : $t('users_role_operator');
                    $html .= '<li>' . $this->h($user['callsign'] . ' · ' . $user['username'] . ' · ' . $role) . '</li>';
                }
                $html .= '</ul>';
            }
            $html .= $this->field('new_username', $t('new_username'), (string) ($draft['new_username'] ?? 'admin'), '');
            $passwordHelp = (($draft['auth_mode'] ?? '') === Auth::MODE_WAVELOG) ? 'password_help_wavelog' : 'password_help';
            $html .= $this->field('new_password', $t('new_password'), '', $t($passwordHelp, Config::DEFAULT_MIN_PASSWORD_LENGTH), 'password');
            $html .= $this->field('new_password2', $t('new_password2'), '', '', 'password');
        } elseif ($step === 'finish') {
            $html .= '<h2>' . $this->h($t('finish')) . '</h2><p>' . $this->h($t('finish_intro')) . '</p><ul>';
            foreach (['wavelog_url', 'public_base_url', 'language', 'users_from', 'auth_mode', 'qrz_ask', 'ham_ask', 'smtp_ask', 'inbox_ask', 'new_username'] as $key) {
                $html .= '<li>' . $this->h($key . ': ' . (string) ($draft[$key] ?? '')) . '</li>';
            }
            $html .= '</ul><p class="help">' . $this->h($t('readonly')) . '</p>';
        }
        $html .= '</section>';
        if ($step !== 'welcome') {
            $html .= '<p><button type="submit" name="back" value="1">' . $this->h($t('back')) . '</button> ';
        } else {
            $html .= '<p>';
        }
        $html .= '<button type="submit">' . $this->h($step === 'finish' ? $t('finish') : $t('continue')) . '</button></p></form>';
        return $this->page($lang, $html);
    }

    private function stepNav(string $lang, string $step, string $base): string
    {
        $html = '<nav class="steps" aria-label="' . $this->h(InstallI18n::t($lang, 'steps')) . '">';
        foreach (self::STEPS as $name) {
            $label = $this->stepLabel($lang, $name);
            $current = $name === $step;
            if ($this->canVisit($name) && !$current) {
                $href = $base . '/install?lang=' . rawurlencode($lang) . '&step=' . rawurlencode($name);
                $html .= '<a class="step" href="' . $this->h($href) . '">' . $this->h($label) . '</a>';
            } else {
                $html .= '<span class="step' . ($current ? ' current' : '') . '">' . $this->h($label) . '</span>';
            }
        }
        return $html . '</nav>';
    }

    private function stepLabel(string $lang, string $step): string
    {
        $key = match ($step) {
            'welcome' => 'welcome_step',
            'requirements' => 'requirements',
            'same' => 'same',
            'wavelog' => 'wavelog',
            'users' => 'users',
            'public' => 'public',
            'services' => 'services',
            'admin' => 'admin',
            default => 'finish',
        };
        return InstallI18n::t($lang, $key);
    }

    private function cronHtml(string $lang): string
    {
        $root = realpath(QSLMAIL_ROOT) ?: QSLMAIL_ROOT;
        $addr = 'php ' . $this->shellPath($root . '/bin/adressen.php');
        $inbox = 'php ' . $this->shellPath($root . '/bin/posteingang.php');
        $notes = 'php ' . $this->shellPath($root . '/bin/hinweise.php');
        $t = fn(string $key, mixed ...$args): string => InstallI18n::t($lang, $key, ...$args);
        return '<section class="block"><h2>' . $this->h($t('cron')) . '</h2>'
            . '<p>' . $this->h($t('cron_intro')) . '</p>'
            . '<p>' . $this->h($t('cron_addr')) . '</p>'
            . '<pre class="cron">*/15 * * * * ' . $this->h($addr) . '</pre>'
            . '<p>' . $this->h($t('cron_inbox')) . '</p>'
            . '<pre class="cron">*/10 * * * * ' . $this->h($inbox) . '</pre>'
            . '<p>' . $this->h($t('cron_notes')) . '</p>'
            . '<pre class="cron">15 7 * * * ' . $this->h($notes) . '</pre></section>';
    }

    private function shellPath(string $path): string
    {
        if (preg_match('/^[A-Za-z0-9_\\/.+-]+$/', $path) === 1) {
            return $path;
        }
        return "'" . str_replace("'", "'\\''", $path) . "'";
    }

    /** @param array<string,string> $draft */
    private function importUsers(Store $store, array $draft): void
    {
        if (($draft['users_from'] ?? '') !== 'wavelog') {
            return;
        }
        if (($draft['auth_mode'] ?? '') === Auth::MODE_WAVELOG) {
            $admins = [];
            foreach ($this->importedUsers($draft) as $user) {
                if ($user['user_id'] > 0 && $this->keepsAdmin($draft, $user)) {
                    $admins[] = $user['user_id'];
                }
            }
            $store->setGrantedWavelogAdmins($admins);
        }
        foreach ($this->importedUsers($draft) as $user) {
            $username = $this->localUsername($user);
            if ($username === null || $store->getUserByUsername($username) !== null) {
                continue;
            }
            $store->createUser($username, LocalUserDirectory::hashPassword(bin2hex(random_bytes(16))), $this->effectiveRole($draft, $user), true);
        }
    }

    /**
     * @param array<string,string> $draft
     * @return list<array{username:string,callsign:string,role:string,user_id:int}>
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
                'user_id' => (int) ($row['user_id'] ?? 0),
            ];
        }
        return $users;
    }

    /**
     * Wavelog marks an administrator with user_type 99. WavelogImport stores that as role admin.
     *
     * @param array<string,string> $draft
     * @param list<array{username:string,callsign:string,role:string}> $users
     * @param array<string,mixed> $post
     */
    private function rememberAdminKeep(array &$draft, array $users, array $post): void
    {
        $admins = [];
        foreach ($users as $user) {
            if ($user['role'] === AuthUser::ROLE_ADMIN) {
                $admins[] = $this->adminKey($user);
            }
        }
        if (($post['admin_keep_present'] ?? '') === '1') {
            $posted = $post['admin_keep'] ?? [];
            if (!is_array($posted)) {
                $posted = [$posted];
            }
            $keep = [];
            foreach ($posted as $key) {
                if (!is_string($key) && !is_int($key)) {
                    continue;
                }
                $key = (string) $key;
                if (in_array($key, $admins, true) && !in_array($key, $keep, true)) {
                    $keep[] = $key;
                }
            }
            $draft['admin_keep'] = json_encode($keep, JSON_UNESCAPED_UNICODE) ?: '[]';
            $draft['admin_seen'] = json_encode($admins, JSON_UNESCAPED_UNICODE) ?: '[]';
            return;
        }
        $previous = json_decode((string) ($draft['admin_keep'] ?? ''), true);
        if (!is_array($previous)) {
            $draft['admin_keep'] = json_encode($admins, JSON_UNESCAPED_UNICODE) ?: '[]';
            $draft['admin_seen'] = json_encode($admins, JSON_UNESCAPED_UNICODE) ?: '[]';
            return;
        }
        $previousKeys = [];
        foreach ($previous as $key) {
            if (is_string($key) || is_int($key)) {
                $previousKeys[] = (string) $key;
            }
        }
        $seen = json_decode((string) ($draft['admin_seen'] ?? ''), true);
        $seenKeys = [];
        if (is_array($seen)) {
            foreach ($seen as $key) {
                if (is_string($key) || is_int($key)) {
                    $seenKeys[] = (string) $key;
                }
            }
        } else {
            $seenKeys = $previousKeys;
        }
        $keep = [];
        foreach ($admins as $id) {
            if (!in_array($id, $seenKeys, true) || in_array($id, $previousKeys, true)) {
                $keep[] = $id;
            }
        }
        $draft['admin_keep'] = json_encode($keep, JSON_UNESCAPED_UNICODE) ?: '[]';
        $draft['admin_seen'] = json_encode($admins, JSON_UNESCAPED_UNICODE) ?: '[]';
    }

    /** @param array{username:string,callsign:string,role:string} $user */
    private function adminKey(array $user): string
    {
        $username = trim($user['username']);
        return $username !== '' ? $username : trim($user['callsign']);
    }

    /** @param array<string,string> $draft @param array{username:string,callsign:string,role:string} $user */
    private function keepsAdmin(array $draft, array $user): bool
    {
        if ($user['role'] !== AuthUser::ROLE_ADMIN) {
            return false;
        }
        $decoded = json_decode((string) ($draft['admin_keep'] ?? ''), true);
        if (!is_array($decoded)) {
            return true;
        }
        return in_array($this->adminKey($user), $decoded, true);
    }

    /** @param array<string,string> $draft @param array{username:string,callsign:string,role:string} $user */
    private function effectiveRole(array $draft, array $user): string
    {
        return $this->keepsAdmin($draft, $user) ? AuthUser::ROLE_ADMIN : AuthUser::ROLE_OPERATOR;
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
        $input = '<input type="' . $this->h($type) . '" name="' . $this->h($name) . '" value="' . $this->h($value) . '">';
        $icon = $this->fieldIcon($name, $type);
        if ($icon !== null) {
            $input = '<span class="auth-field">' . $this->fieldIconSvg($icon) . $input . '</span>';
        }
        $html = '<p><label>' . $this->h($label) . $input . '</label></p>';
        if ($help !== '') {
            $html .= '<p class="help">' . $this->h($help) . '</p>';
        }
        return $html;
    }

    private function fieldIcon(string $name, string $type): ?string
    {
        if ($name === 'wavelog_token') {
            return 'key';
        }
        if ($type === 'password' || str_ends_with($name, '_password') || str_starts_with($name, 'new_password')) {
            return 'lock';
        }
        if (str_contains($name, 'username') || $name === 'new_username') {
            return 'user';
        }
        if ($type === 'email' || str_contains($name, 'from') || str_contains($name, 'reply')) {
            return 'envelope';
        }
        return null;
    }

    private function fieldIconSvg(string $icon): string
    {
        $icons = [
            'user' => ['0 0 448 512', 'M224 256A128 128 0 1 0 224 0a128 128 0 1 0 0 256zm-45.7 48C79.8 304 0 383.8 0 482.3C0 498.7 13.3 512 29.7 512l388.6 0c16.4 0 29.7-13.3 29.7-29.7C448 383.8 368.2 304 269.7 304l-91.4 0z'],
            'lock' => ['0 0 448 512', 'M144 144v48H304V144c0-44.2-35.8-80-80-80s-80 35.8-80 80zM80 192V144C80 64.5 144.5 0 224 0s144 64.5 144 144v48h16c35.3 0 64 28.7 64 64V448c0 35.3-28.7 64-64 64H64c-35.3 0-64-28.7-64-64V256c0-35.3 28.7-64 64-64H80z'],
            'envelope' => ['0 0 512 512', 'M48 64C21.5 64 0 85.5 0 112c0 15.1 7.1 29.3 19.2 38.4L236.8 313.6c11.4 8.5 27 8.5 38.4 0L492.8 150.4c12.1-9.1 19.2-23.3 19.2-38.4c0-26.5-21.5-48-48-48H48zM0 176V384c0 35.3 28.7 64 64 64H448c35.3 0 64-28.7 64-64V176L294.4 339.2c-22.8 17.1-54 17.1-76.8 0L0 176z'],
            'key' => ['0 0 512 512', 'M336 352c97.2 0 176-78.8 176-176S433.2 0 336 0S160 78.8 160 176c0 18.7 2.9 36.8 8.3 53.7L7 391c-4.5 4.5-7 10.6-7 17v80c0 13.3 10.7 24 24 24h80c13.3 0 24-10.7 24-24V448h40c13.3 0 24-10.7 24-24V384h40c6.4 0 12.5-2.5 17-7l33.3-33.3c16.9 5.4 35 8.3 53.7 8.3zM376 176a40 40 0 1 1 80 0 40 40 0 1 1 -80 0z'],
        ];
        [$box, $path] = $icons[$icon] ?? $icons['user'];
        return '<svg class="auth-field-icon" viewBox="' . $this->h($box) . '" aria-hidden="true" focusable="false"><path d="' . $this->h($path) . '"/></svg>';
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
.auth-field{position:relative;display:block;max-width:28rem}
.auth-field input{padding-left:2rem}
.auth-field-icon{position:absolute;left:.55rem;top:50%;width:.9rem;height:.9rem;margin-top:-.15rem;transform:translateY(-50%);fill:#666;pointer-events:none}
input[type=radio],input[type=checkbox]{width:auto;margin:0 .35rem 0 0}
label.choice{display:inline-block;margin:0 1rem .4rem 0}
.help{color:#444;font-size:.95rem} .error,.bad{color:#8a1f1f} .ok{color:#1d5c32} .warn{color:#7a5b00}
button{padding:.4rem .8rem;margin-right:.4rem}
ul{padding-left:1.2rem}
.user-window{border:1px solid #c8c8c4;border-radius:8px;height:11rem;overflow:auto;margin:.4rem 0 .8rem;padding:.15rem .7rem;background:#fff}
.user-window ul{margin:.45rem 0}
li.wavelog-admin{color:#8a1f1f}
.block{border:1px solid #c8c8c4;border-radius:8px;padding:1rem 1.1rem;margin:0 0 1rem;background:#fff}
.block h2{margin-top:0}
nav.steps{display:flex;flex-wrap:wrap;gap:.35rem;margin:0 0 1rem}
nav.steps .step{display:inline-block;border:1px solid #c8c8c4;border-radius:4px;padding:.2rem .45rem;font-size:.85rem;background:#fff;color:inherit;text-decoration:none}
nav.steps .step.current{border-color:#1b1b1b;font-weight:600}
pre.cron{margin:.2rem 0 .8rem;padding:.7rem .8rem;border:1px solid #c8c8c4;border-radius:6px;background:#fff;overflow:auto;user-select:all;white-space:pre-wrap}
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

    /** @param array<string,mixed> $post */
    private function requestedCheck(array $post): string
    {
        foreach (['check_qrz' => 'qrz', 'check_hamqth' => 'hamqth', 'check_smtp' => 'smtp', 'check_imap' => 'imap'] as $name => $kind) {
            if (($post[$name] ?? '') !== '') {
                return $kind;
            }
        }
        return '';
    }

    /**
     * @param array<string,string> $draft
     * @param array<string,mixed> $post
     */
    private function persistServices(array &$draft, array $post): void
    {
        $previousSmtp = $this->smtpSecurity($draft);
        $previousInbox = $this->inboxSecurity($draft);
        foreach ([
            'qrz_ask', 'ham_ask', 'smtp_ask', 'inbox_ask', 'qrz_username', 'qrz_password',
            'hamqth_username', 'hamqth_password', 'smtp_host', 'smtp_port', 'smtp_username',
            'smtp_password', 'smtp_from', 'inbox_reply', 'inbox_host', 'inbox_port',
            'inbox_username', 'inbox_password', 'inbox_folder', 'inbox_processed_folder',
            'inbox_review_folder', 'inbox_max_message_mb', 'inbox_max_per_run', 'inbox_since',
            'inbox_processed_retention_days', 'inbox_review_retention_days',
        ] as $key) {
            if (array_key_exists($key, $post) || $this->servicesPosted($post)) {
                $draft[$key] = trim((string) ($post[$key] ?? ($draft[$key] ?? '')));
            }
        }
        if ($this->servicesPosted($post) || isset($post['smtp_security']) || isset($post['smtp_starttls']) || isset($post['smtp_ssl'])) {
            $security = $this->postedSmtpSecurity($post, $draft);
            $draft['smtp_starttls'] = $security === 'starttls' ? '1' : '0';
            $draft['smtp_ssl'] = $security === 'ssl' ? '1' : '0';
            $draft['smtp_port'] = $this->suggestPort((string) ($draft['smtp_port'] ?? ''), $previousSmtp, $security, 'smtp');
        }
        if ($this->servicesPosted($post) || isset($post['inbox_security'])) {
            $security = (($post['inbox_security'] ?? ($draft['inbox_security'] ?? 'ssl')) === 'starttls') ? 'starttls' : 'ssl';
            $draft['inbox_security'] = $security;
            $draft['inbox_port'] = $this->suggestPort((string) ($draft['inbox_port'] ?? ''), $previousInbox, $security, 'inbox');
            $draft['inbox_plus'] = isset($post['inbox_plus']) ? '1' : '0';
        }
    }

    /** @param array<string,mixed> $post */
    private function servicesPosted(array $post): bool
    {
        foreach (['qrz_ask', 'ham_ask', 'smtp_ask', 'inbox_ask', 'smtp_security', 'inbox_security', 'check_qrz', 'check_hamqth', 'check_smtp', 'check_imap'] as $key) {
            if (array_key_exists($key, $post)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $post @param array<string,string> $draft */
    private function postedSmtpSecurity(array $post, array $draft): string
    {
        $posted = (string) ($post['smtp_security'] ?? '');
        if ($posted === 'ssl' || $posted === 'starttls') {
            return $posted;
        }
        if (isset($post['smtp_ssl']) || isset($post['smtp_starttls'])) {
            return isset($post['smtp_ssl']) ? 'ssl' : 'starttls';
        }
        return $this->smtpSecurity($draft);
    }

    private function suggestPort(string $port, string $previousSecurity, string $security, string $kind): string
    {
        $previousDefault = $this->defaultPort($kind, $previousSecurity);
        $nextDefault = $this->defaultPort($kind, $security);
        if ($port === '' || $port === $previousDefault) {
            return $nextDefault;
        }
        return $port;
    }

    private function defaultPort(string $kind, string $security): string
    {
        if ($kind === 'inbox') {
            return $security === 'starttls' ? '143' : '993';
        }
        return $security === 'ssl' ? '465' : '587';
    }

    /** @param array<string,string> $draft */
    private function smtpSecurity(array $draft): string
    {
        if (($draft['smtp_ssl'] ?? '') === '1') {
            return 'ssl';
        }
        if (($draft['smtp_starttls'] ?? '1') === '0' && ($draft['smtp_ssl'] ?? '') !== '1') {
            return 'starttls';
        }
        return 'starttls';
    }

    /** @param array<string,string> $draft */
    private function inboxSecurity(array $draft): string
    {
        return (($draft['inbox_security'] ?? 'ssl') === 'starttls') ? 'starttls' : 'ssl';
    }

    /** @param array<string,string> $draft */
    private function draftOr(array $draft, string $key, string $default): string
    {
        $value = trim((string) ($draft[$key] ?? ''));
        return $value !== '' ? $value : $default;
    }

    private function encryptionChoice(string $name, string $value, string $label, string $help): string
    {
        $lang = (string) ($_SESSION['install_lang'] ?? 'en');
        $html = '<p>' . $this->h($label) . '</p><p class="help">' . $this->h($help) . '</p>';
        $html .= '<p><label class="choice"><input type="radio" name="' . $this->h($name) . '" value="starttls"' . ($value !== 'ssl' ? ' checked' : '') . '> ' . $this->h(InstallI18n::t($lang, 'starttls')) . '</label>';
        $html .= '<label class="choice"><input type="radio" name="' . $this->h($name) . '" value="ssl"' . ($value === 'ssl' ? ' checked' : '') . '> ' . $this->h(InstallI18n::t($lang, 'ssl')) . '</label></p>';
        return $html;
    }

    private function portScript(): string
    {
        return '<script>
(function () {
  function bind(radioName, portName, ports) {
    var radios = document.querySelectorAll(\'input[name="\' + radioName + \'"]\');
    var port = document.querySelector(\'input[name="\' + portName + \'"]\');
    var previous = null;
    radios.forEach(function (radio) { if (radio.checked) previous = radio.value; });
    radios.forEach(function (radio) {
      radio.addEventListener("change", function () {
        if (!port) return;
        var oldPort = ports[previous] || "";
        if (port.value === "" || port.value === oldPort) port.value = ports[radio.value] || port.value;
        previous = radio.value;
      });
    });
  }
  bind("smtp_security", "smtp_port", {starttls: "587", ssl: "465"});
  bind("inbox_security", "inbox_port", {starttls: "143", ssl: "993"});
  var inboxAsk = document.querySelectorAll(\'input[name="inbox_ask"]\');
  var imapCheck = document.getElementById("imap-check");
  function showImap() {
    if (!imapCheck) return;
    var on = false;
    inboxAsk.forEach(function (radio) { if (radio.checked && radio.value === "yes") on = true; });
    imapCheck.hidden = !on;
  }
  inboxAsk.forEach(function (radio) { radio.addEventListener("change", showImap); });
  showImap();
})();
</script>';
    }

    /**
     * @param array<string,string> $draft
     * @return array{ok:bool,text:string}
     */
    private function runCheck(string $kind, array $draft, string $lang): array
    {
        if ($kind === 'qrz') {
            $problem = $this->checkQrz($draft, $lang);
            return $problem === null
                ? ['ok' => true, 'text' => InstallI18n::t($lang, 'check_ok', 'QRZ')]
                : ['ok' => false, 'text' => $problem];
        }
        if ($kind === 'hamqth') {
            $problem = $this->checkHamqth($draft, $lang);
            return $problem === null
                ? ['ok' => true, 'text' => InstallI18n::t($lang, 'check_ok', 'HamQTH')]
                : ['ok' => false, 'text' => $problem];
        }
        if ($kind === 'smtp') {
            $problem = $this->checkSmtpLogin($draft, $lang);
            return $problem === null
                ? ['ok' => true, 'text' => InstallI18n::t($lang, 'check_ok', 'SMTP')]
                : ['ok' => false, 'text' => $problem];
        }
        if (($draft['inbox_ask'] ?? '') !== 'yes') {
            return ['ok' => false, 'text' => InstallI18n::t($lang, 'check_need_inbox')];
        }
        $problem = $this->checkImapLogin($draft, $lang);
        return $problem === null
            ? ['ok' => true, 'text' => InstallI18n::t($lang, 'check_ok', 'IMAP')]
            : ['ok' => false, 'text' => $problem];
    }

    /** @param array<string,string> $draft */
    private function checkQrz(array $draft, string $lang): ?string
    {
        if (($draft['qrz_username'] ?? '') === '' || ($draft['qrz_password'] ?? '') === '') {
            return InstallI18n::t($lang, 'bad_input') . ' ' . InstallI18n::t($lang, 'qrz_help');
        }
        try {
            $response = $this->http->request('GET', 'https://xmldata.qrz.com/xml/current/?username=' . rawurlencode($draft['qrz_username']) . '&password=' . rawurlencode($draft['qrz_password']) . '&agent=qsl-mail', timeout: 8.0);
        } catch (\Throwable $exc) {
            return $this->targetFailure($lang, 'QRZ', 'xmldata.qrz.com', 443, $this->redact($exc->getMessage(), $draft));
        }
        if ($response->status === 0) {
            return $this->targetFailure($lang, 'QRZ', 'xmldata.qrz.com', 443, '');
        }
        if (Callbook::findXmlText($response->body, 'Key') === null) {
            return $this->redact(InstallI18n::t($lang, 'fail_auth') . ' QRZ: ' . (Callbook::findXmlText($response->body, 'Error') ?: ''), $draft);
        }
        return null;
    }

    /** @param array<string,string> $draft */
    private function checkHamqth(array $draft, string $lang): ?string
    {
        if (($draft['hamqth_username'] ?? '') === '' || ($draft['hamqth_password'] ?? '') === '') {
            return InstallI18n::t($lang, 'bad_input') . ' ' . InstallI18n::t($lang, 'ham_help');
        }
        try {
            $response = $this->http->request('GET', 'https://www.hamqth.com/xml.php?u=' . rawurlencode($draft['hamqth_username']) . '&p=' . rawurlencode($draft['hamqth_password']), timeout: 8.0);
        } catch (\Throwable $exc) {
            return $this->targetFailure($lang, 'HamQTH', 'www.hamqth.com', 443, $this->redact($exc->getMessage(), $draft));
        }
        if ($response->status === 0) {
            return $this->targetFailure($lang, 'HamQTH', 'www.hamqth.com', 443, '');
        }
        if (Callbook::findXmlText($response->body, 'session_id') === null) {
            return InstallI18n::t($lang, 'fail_auth') . ' HamQTH.';
        }
        return null;
    }

    /** @param array<string,string> $draft */
    private function checkSmtpLogin(array $draft, string $lang): ?string
    {
        $host = $draft['smtp_host'] ?? '';
        $port = (int) ($draft['smtp_port'] ?? 0);
        if ($host === '' || $port < 1 || filter_var($draft['smtp_from'] ?? '', FILTER_VALIDATE_EMAIL) === false) {
            return InstallI18n::t($lang, 'bad_input') . ' ' . InstallI18n::t($lang, 'smtp_help');
        }
        $ssl = ($draft['smtp_ssl'] ?? '') === '1';
        $fp = @stream_socket_client(($ssl ? 'ssl://' : '') . $host . ':' . $port, $errno, $errstr, 8);
        if ($fp === false) {
            return $this->targetFailure($lang, 'SMTP', $host, $port, $this->redact((string) $errstr, $draft));
        }
        stream_set_timeout($fp, 8);
        try {
            $banner = $this->smtpRead($fp);
            if (!str_starts_with($banner, '220')) {
                return $this->targetFailure($lang, 'SMTP', $host, $port, 'no SMTP greeting');
            }
            $ehlo = $this->smtpCmd($fp, 'EHLO qsl-mail');
            if (!str_starts_with($ehlo, '250')) {
                return $this->targetFailure($lang, 'SMTP', $host, $port, 'no SMTP greeting');
            }
            if (($draft['smtp_starttls'] ?? '') === '1' && !$ssl) {
                $start = $this->smtpCmd($fp, 'STARTTLS');
                if (!str_starts_with($start, '220') || @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    return InstallI18n::t($lang, 'fail_tls');
                }
                $ehlo = $this->smtpCmd($fp, 'EHLO qsl-mail');
                if (!str_starts_with($ehlo, '250')) {
                    return $this->targetFailure($lang, 'SMTP', $host, $port, 'no SMTP greeting');
                }
            }
            if (($draft['smtp_username'] ?? '') !== '') {
                $auth = $this->smtpCmd($fp, 'AUTH LOGIN');
                if (!str_starts_with($auth, '334')) {
                    return InstallI18n::t($lang, 'fail_smtp_login');
                }
                $user = $this->smtpCmd($fp, base64_encode((string) $draft['smtp_username']));
                if (!str_starts_with($user, '334')) {
                    return InstallI18n::t($lang, 'fail_smtp_login');
                }
                $pass = $this->smtpCmd($fp, base64_encode((string) ($draft['smtp_password'] ?? '')));
                if (!str_starts_with($pass, '235')) {
                    return InstallI18n::t($lang, 'fail_smtp_login');
                }
            }
            $this->smtpCmd($fp, 'QUIT');
        } finally {
            fclose($fp);
        }
        return null;
    }

    /** @param resource $fp */
    private function smtpCmd($fp, string $command): string
    {
        fwrite($fp, $command . "\r\n");
        return $this->smtpRead($fp);
    }

    /** @param resource $fp */
    private function smtpRead($fp): string
    {
        $response = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        return $response;
    }

    /** @param array<string,string> $draft */
    private function checkImapLogin(array $draft, string $lang): ?string
    {
        $problem = $this->inboxDraftProblem($draft, $lang);
        if ($problem !== null) {
            return $problem;
        }
        $config = new Config(
            inboxEnabled: true,
            inboxReplyAddr: (string) ($draft['inbox_reply'] ?? ''),
            inboxHost: (string) ($draft['inbox_host'] ?? ''),
            inboxPort: (int) ($draft['inbox_port'] ?? 993),
            inboxSecurity: $this->inboxSecurity($draft),
            inboxUsername: (string) ($draft['inbox_username'] ?? ''),
            inboxPassword: (string) ($draft['inbox_password'] ?? ''),
            inboxFolder: $this->draftOr($draft, 'inbox_folder', 'INBOX'),
            inboxProcessedFolder: $this->draftOr($draft, 'inbox_processed_folder', 'QSL-Verarbeitet'),
            inboxReviewFolder: $this->draftOr($draft, 'inbox_review_folder', 'QSL-Pruefen'),
        );
        $client = new ImapClient($config, 8);
        try {
            $client->connect();
            $client->close();
        } catch (\Throwable $exc) {
            $message = $exc->getMessage();
            if (str_contains($message, 'Anmeldung')) {
                return InstallI18n::t($lang, 'fail_imap_login');
            }
            if (str_contains($message, 'MOVE') || str_contains($message, 'UIDPLUS')) {
                return InstallI18n::t($lang, 'fail_imap_caps');
            }
            if (str_contains($message, 'Begrüßung')) {
                return 'IMAP ' . $config->inboxHost . ':' . $config->inboxPort . '. ' . InstallI18n::t($lang, 'fail_imap_greeting');
            }
            if (str_contains($message, 'STARTTLS')) {
                return 'IMAP ' . $config->inboxHost . ':' . $config->inboxPort . '. ' . InstallI18n::t($lang, 'fail_tls');
            }
            if (str_contains($message, 'nicht erreichbar')) {
                return $this->targetFailure($lang, 'IMAP', $config->inboxHost, $config->inboxPort, '');
            }
            return $this->targetFailure($lang, 'IMAP', $config->inboxHost, $config->inboxPort, $this->redact($message, $draft));
        }
        return null;
    }

    /** @param array<string,string> $draft */
    private function inboxDraftProblem(array $draft, string $lang): ?string
    {
        $host = $draft['inbox_host'] ?? '';
        $port = (int) ($draft['inbox_port'] ?? 0);
        if ($host === '' || $port < 1 || ($draft['inbox_username'] ?? '') === '' || ($draft['inbox_password'] ?? '') === '' || filter_var($draft['inbox_reply'] ?? '', FILTER_VALIDATE_EMAIL) === false) {
            return InstallI18n::t($lang, 'bad_input') . ' ' . InstallI18n::t($lang, 'inbox_help');
        }
        $folders = [
            strtolower($this->draftOr($draft, 'inbox_folder', 'INBOX')),
            strtolower($this->draftOr($draft, 'inbox_processed_folder', 'QSL-Verarbeitet')),
            strtolower($this->draftOr($draft, 'inbox_review_folder', 'QSL-Pruefen')),
        ];
        if (count(array_unique($folders)) !== 3 || preg_match('/[\x00-\x1f*%]/', implode('', $folders)) === 1) {
            return InstallI18n::t($lang, 'inbox_bad_folder');
        }
        $since = trim((string) ($draft['inbox_since'] ?? ''));
        if ($since !== '') {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $since);
            if ($date === false || $date->format('Y-m-d') !== $since) {
                return InstallI18n::t($lang, 'inbox_bad_since');
            }
        }
        $mb = (int) $this->draftOr($draft, 'inbox_max_message_mb', '25');
        $run = (int) $this->draftOr($draft, 'inbox_max_per_run', '50');
        $keepProcessed = $this->draftOr($draft, 'inbox_processed_retention_days', '90');
        $keepReview = $this->draftOr($draft, 'inbox_review_retention_days', '0');
        if ($mb < 1 || $mb > 50 || $run < 1 || $run > 500 || !ctype_digit($keepProcessed) || !ctype_digit($keepReview) || (int) $keepProcessed > 3650 || (int) $keepReview > 3650) {
            return InstallI18n::t($lang, 'inbox_bad_number');
        }
        return null;
    }

    /**
     * @param array<string,string> $draft
     * @return array{fp:resource|null,error:string}
     */
    private function openImap(array $draft, int $timeout): array
    {
        $host = (string) ($draft['inbox_host'] ?? '');
        $port = (int) ($draft['inbox_port'] ?? 993);
        $security = $this->inboxSecurity($draft);
        $remote = ($security === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $fp = @stream_socket_client($remote, $errno, $errstr, $timeout);
        if ($fp === false) {
            return ['fp' => null, 'error' => (string) $errstr];
        }
        stream_set_timeout($fp, $timeout);
        $greeting = (string) fgets($fp, 512);
        if (!str_starts_with(strtoupper($greeting), '* OK')) {
            fclose($fp);
            return ['fp' => null, 'error' => 'no IMAP greeting'];
        }
        if ($security === 'starttls') {
            fwrite($fp, "a1 STARTTLS\r\n");
            $answer = (string) fgets($fp, 512);
            if (!str_contains(strtoupper($answer), ' OK') || @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) {
                fclose($fp);
                return ['fp' => null, 'error' => 'STARTTLS failed'];
            }
        }
        return ['fp' => $fp, 'error' => ''];
    }

    /** @param array<string,string> $draft */
    private function redact(string $text, array $draft): string
    {
        foreach (['qrz_password', 'hamqth_password', 'smtp_password', 'inbox_password', 'wavelog_token'] as $key) {
            $secret = (string) ($draft[$key] ?? '');
            if ($secret === '') {
                continue;
            }
            $text = str_replace([$secret, rawurlencode($secret), base64_encode($secret)], '…', $text);
        }
        return $text;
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
