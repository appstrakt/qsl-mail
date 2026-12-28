<?php
declare(strict_types=1);

namespace QslMail;

/**
 * Encrypts the personal Wavelog API tokens stored per account.
 *
 * The key comes from [auth] secret_key (QSLMAIL_SECRET_KEY) or, if that is empty, from
 * data_dir/secret.key, which is created once with random bytes. Losing the key only means
 * every user has to enter the token again; the database alone does not reveal the tokens.
 */
final class TokenVault
{
    public const KEY_FILE = 'secret.key';
    private const PREFIX_SODIUM = 's1:';
    private const PREFIX_OPENSSL = 'g1:';

    private string $key;

    public function __construct(string $keyMaterial, private bool $preferSodium = true)
    {
        if ($keyMaterial === '') {
            throw new \InvalidArgumentException('Leerer Schlüssel');
        }
        $this->key = hash_hmac('sha256', 'qsl-mail wavelog token', $keyMaterial, true);
    }

    public static function forDataDir(string $dataDir, string $configuredKey = ''): self
    {
        if (trim($configuredKey) !== '') {
            return new self(trim($configuredKey));
        }
        $path = rtrim($dataDir, '/') . '/' . self::KEY_FILE;
        $key = is_file($path) ? trim((string) file_get_contents($path)) : '';
        if ($key === '') {
            $key = base64_encode(random_bytes(32));
            $previous = umask(0077);
            $written = @file_put_contents($path, $key . "\n", LOCK_EX);
            umask($previous);
            if ($written === false) {
                throw new \RuntimeException('Schlüsseldatei für Wavelog-Token konnte nicht angelegt werden');
            }
            @chmod($path, 0600);
        }
        return new self($key);
    }

    public function encrypt(string $plain): string
    {
        if ($this->preferSodium && function_exists('sodium_crypto_secretbox')) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            return self::PREFIX_SODIUM . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key));
        }
        if (!function_exists('openssl_encrypt')) {
            throw new \RuntimeException('Für gespeicherte Token wird die PHP-Erweiterung sodium oder openssl benötigt');
        }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new \RuntimeException('Token konnte nicht verschlüsselt werden');
        }
        return self::PREFIX_OPENSSL . base64_encode($iv . $tag . $cipher);
    }

    /** Null when the value was written with another key or is damaged. */
    public function decrypt(string $stored): ?string
    {
        if (str_starts_with($stored, self::PREFIX_SODIUM) && function_exists('sodium_crypto_secretbox_open')) {
            $raw = base64_decode(substr($stored, strlen(self::PREFIX_SODIUM)), true);
            if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
                return null;
            }
            $plain = sodium_crypto_secretbox_open(
                substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                $this->key,
            );
            return $plain === false ? null : $plain;
        }
        if (str_starts_with($stored, self::PREFIX_OPENSSL) && function_exists('openssl_decrypt')) {
            $raw = base64_decode(substr($stored, strlen(self::PREFIX_OPENSSL)), true);
            if ($raw === false || strlen($raw) <= 28) {
                return null;
            }
            $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
            return $plain === false ? null : $plain;
        }
        return null;
    }

    /** What the account page may show of a token: its last four characters. */
    public static function hint(string $token): string
    {
        return mb_substr($token, -4);
    }
}
