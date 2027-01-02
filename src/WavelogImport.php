<?php
declare(strict_types=1);

namespace QslMail;

/**
 * Reads a local Wavelog installation. Only config.php, database.php, SELECT on options and SELECT on users.
 * Never writes files or database rows in Wavelog. Password hashes are not read.
 */
final class WavelogImport
{
    /**
     * @return array{ok:bool,error:?string,values:array<string,string>,readonly:bool}
     */
    public static function read(string $relativePath, string $appRoot): array
    {
        $relativePath = trim($relativePath);
        if ($relativePath === '' || str_contains($relativePath, "\0")) {
            return ['ok' => false, 'error' => 'unreadable', 'values' => [], 'readonly' => true];
        }
        $root = realpath($appRoot);
        if ($root === false) {
            return ['ok' => false, 'error' => 'unreadable', 'values' => [], 'readonly' => true];
        }
        $candidate = $relativePath[0] === '/' ? $relativePath : $root . '/' . $relativePath;
        $resolved = realpath($candidate);
        if ($resolved === false || !is_dir($resolved) || !is_readable($resolved)) {
            return ['ok' => false, 'error' => 'unreadable', 'values' => [], 'readonly' => true];
        }
        $configFile = $resolved . '/application/config/config.php';
        if (!is_readable($configFile)) {
            return ['ok' => false, 'error' => 'unreadable', 'values' => [], 'readonly' => true];
        }
        $configText = (string) file_get_contents($configFile);
        $values = [
            'wavelog_url' => rtrim(self::phpString($configText, 'base_url') ?? '', '/'),
            'qrz_username' => self::phpString($configText, 'qrz_username') ?? '',
            'qrz_password' => self::phpString($configText, 'qrz_password') ?? '',
            'hamqth_username' => self::phpString($configText, 'hamqth_username') ?? '',
            'hamqth_password' => self::phpString($configText, 'hamqth_password') ?? '',
            'callbook' => self::phpString($configText, 'callbook') ?? '',
        ];
        $smtp = self::readSmtp($resolved . '/application/config/database.php');
        $values += $smtp['values'];
        if ($smtp['error'] !== null) {
            $values['smtp_import_error'] = $smtp['error'];
        }
        return ['ok' => true, 'error' => null, 'values' => $values, 'readonly' => true];
    }

    /** @return array{values:array<string,string>,error:?string} */
    private static function readSmtp(string $databaseFile): array
    {
        if (!is_readable($databaseFile)) {
            return ['values' => [], 'error' => 'smtp_db_unreadable'];
        }
        if (!extension_loaded('mysqli')) {
            return ['values' => [], 'error' => 'smtp_mysqli_missing'];
        }
        $text = (string) file_get_contents($databaseFile);
        $host = self::dbString($text, 'hostname') ?? 'localhost';
        $user = self::dbString($text, 'username') ?? '';
        $pass = self::dbString($text, 'password') ?? '';
        $name = self::dbString($text, 'database') ?? '';
        $prefix = self::dbString($text, 'dbprefix') ?? '';
        if ($user === '' || $name === '' || preg_match('/^[A-Za-z0-9_]*$/', $prefix) !== 1) {
            return ['values' => [], 'error' => 'smtp_db_incomplete'];
        }
        mysqli_report(MYSQLI_REPORT_OFF);
        $port = self::dbString($text, 'port');
        $portNumber = is_string($port) && ctype_digit($port) ? (int) $port : 0;
        $db = $portNumber > 0 ? @new \mysqli($host, $user, $pass, $name, $portNumber) : @new \mysqli($host, $user, $pass, $name);
        if ($db->connect_errno) {
            return ['values' => [], 'error' => 'smtp_db_connect'];
        }
        $db->set_charset('utf8mb4');
        @$db->query('SET SESSION TRANSACTION READ ONLY');
        $table = '`' . $prefix . 'options`';
        $names = ['smtpHost', 'smtpPort', 'smtpUsername', 'smtpPassword', 'smtpEncryption', 'emailAddress', 'emailProtocol'];
        $in = "'" . implode("','", $names) . "'";
        $result = $db->query('SELECT option_name, option_value FROM ' . $table . ' WHERE option_name IN (' . $in . ')');
        if ($result === false) {
            $db->close();
            return ['values' => [], 'error' => 'smtp_options_unreadable'];
        }
        $options = [];
        while ($row = $result->fetch_assoc()) {
            $options[(string) $row['option_name']] = (string) $row['option_value'];
        }
        $db->close();
        $encryption = strtolower($options['smtpEncryption'] ?? '');
        return ['values' => [
            'smtp_host' => $options['smtpHost'] ?? '',
            'smtp_port' => $options['smtpPort'] ?? '587',
            'smtp_username' => $options['smtpUsername'] ?? '',
            'smtp_password' => $options['smtpPassword'] ?? '',
            'smtp_from' => $options['emailAddress'] ?? '',
            'smtp_starttls' => $encryption === 'tls' ? '1' : '0',
            'smtp_ssl' => $encryption === 'ssl' ? '1' : '0',
        ], 'error' => null];
    }

    /**
     * Reads Wavelog accounts without passwords. Access is read-only.
     *
     * @return array{ok:bool,error:?string,users:list<array{username:string,callsign:string,role:string,user_id:int}>,readonly:bool}
     */
    public static function readUsers(string $relativePath, string $appRoot): array
    {
        $root = self::resolvedRoot($relativePath, $appRoot);
        if ($root === null) {
            return ['ok' => false, 'error' => 'users_path_unreadable', 'users' => [], 'readonly' => true];
        }
        $databaseFile = $root . '/application/config/database.php';
        if (!is_readable($databaseFile)) {
            return ['ok' => false, 'error' => 'users_db_unreadable', 'users' => [], 'readonly' => true];
        }
        if (!extension_loaded('mysqli')) {
            return ['ok' => false, 'error' => 'users_mysqli_missing', 'users' => [], 'readonly' => true];
        }
        $opened = self::openDatabase($databaseFile);
        if ($opened['db'] === null) {
            return ['ok' => false, 'error' => $opened['error'] ?? 'users_db_connect', 'users' => [], 'readonly' => true];
        }
        $db = $opened['db'];
        $table = '`' . $opened['prefix'] . 'users`';
        $result = $db->query('SELECT user_id, user_name, user_callsign, user_type FROM ' . $table . ' ORDER BY user_name ASC');
        if ($result === false) {
            $result = $db->query('SELECT user_name, user_callsign, user_type FROM ' . $table . ' ORDER BY user_name ASC');
        }
        if ($result === false) {
            $db->close();
            return ['ok' => false, 'error' => 'users_unreadable', 'users' => [], 'readonly' => true];
        }
        $users = [];
        while ($row = $result->fetch_assoc()) {
            $username = trim((string) ($row['user_name'] ?? ''));
            $callsign = strtoupper(trim((string) ($row['user_callsign'] ?? '')));
            if ($username === '' && $callsign === '') {
                continue;
            }
            $users[] = [
                'username' => $username,
                'callsign' => $callsign,
                'role' => ((string) ($row['user_type'] ?? '')) === '99' ? AuthUser::ROLE_ADMIN : AuthUser::ROLE_OPERATOR,
                'user_id' => (int) ($row['user_id'] ?? 0),
            ];
        }
        $db->close();
        if ($users === []) {
            return ['ok' => false, 'error' => 'users_empty', 'users' => [], 'readonly' => true];
        }
        return ['ok' => true, 'error' => null, 'users' => $users, 'readonly' => true];
    }

    /** @return array{db:?\mysqli,prefix:string,error:?string} */
    private static function openDatabase(string $databaseFile): array
    {
        $text = (string) file_get_contents($databaseFile);
        $host = self::dbString($text, 'hostname') ?? 'localhost';
        $user = self::dbString($text, 'username') ?? '';
        $pass = self::dbString($text, 'password') ?? '';
        $name = self::dbString($text, 'database') ?? '';
        $prefix = self::dbString($text, 'dbprefix') ?? '';
        if ($user === '' || $name === '' || preg_match('/^[A-Za-z0-9_]*$/', $prefix) !== 1) {
            return ['db' => null, 'prefix' => '', 'error' => 'users_db_incomplete'];
        }
        mysqli_report(MYSQLI_REPORT_OFF);
        $port = self::dbString($text, 'port');
        $portNumber = is_string($port) && ctype_digit($port) ? (int) $port : 0;
        $db = $portNumber > 0 ? @new \mysqli($host, $user, $pass, $name, $portNumber) : @new \mysqli($host, $user, $pass, $name);
        if ($db->connect_errno) {
            return ['db' => null, 'prefix' => $prefix, 'error' => 'users_db_connect'];
        }
        $db->set_charset('utf8mb4');
        @$db->query('SET SESSION TRANSACTION READ ONLY');
        return ['db' => $db, 'prefix' => $prefix, 'error' => null];
    }

    /** Local Wavelog installer minimum, or null when that file is absent. */
    public static function localPhpMinimum(string $wavelogRoot): ?string
    {
        $file = rtrim($wavelogRoot, '/') . '/install/includes/install_config/install_config.php';
        if (!is_readable($file)) {
            return null;
        }
        $text = (string) file_get_contents($file);
        if (preg_match('/\$min_php_version\s*=\s*\'([0-9]+(?:\.[0-9]+){1,2})\'/', $text, $match) !== 1) {
            return null;
        }
        return $match[1];
    }

    public static function resolvedRoot(string $relativePath, string $appRoot): ?string
    {
        $relativePath = trim($relativePath);
        if ($relativePath === '' || str_contains($relativePath, "\0")) {
            return null;
        }
        $root = realpath($appRoot);
        if ($root === false) {
            return null;
        }
        $candidate = $relativePath[0] === '/' ? $relativePath : $root . '/' . $relativePath;
        $resolved = realpath($candidate);
        if ($resolved === false || !is_dir($resolved) || !is_readable($resolved)) {
            return null;
        }
        return $resolved;
    }

    private static function phpString(string $text, string $key): ?string
    {
        $pattern = '/\$config\[\'' . preg_quote($key, '/') . '\'\]\s*=\s*\'((?:\\\\\'|[^\'])*)\'/';
        if (preg_match($pattern, $text, $match) !== 1) {
            return null;
        }
        return stripcslashes($match[1]);
    }

    private static function dbString(string $text, string $key): ?string
    {
        $pattern = '/\'' . preg_quote($key, '/') . '\'\s*=>\s*\'((?:\\\\\'|[^\'])*)\'/';
        if (preg_match($pattern, $text, $match) !== 1) {
            return null;
        }
        return stripcslashes($match[1]);
    }
}
