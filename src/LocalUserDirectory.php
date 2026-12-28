<?php
declare(strict_types=1);

namespace QslMail;

final class LocalUserDirectory implements UserDirectory
{
    public const SOURCE = 'local';
    public const MAX_PASSWORD_LENGTH = 1024;

    public function __construct(private Store $store)
    {
    }

    public function source(): string
    {
        return self::SOURCE;
    }

    public function managesPasswords(): bool
    {
        return true;
    }

    public function lastFailure(): string
    {
        return '';
    }

    public function authenticate(string $username, string $secret): ?AuthUser
    {
        $row = self::usernameProblem($username) === null ? $this->store->getUserByUsername($username) : null;
        if (strlen($secret) > self::MAX_PASSWORD_LENGTH) {
            return null;
        }
        // Verify against a dummy hash for unknown users so response times do not reveal valid usernames.
        $hash = $row['password_hash'] ?? self::dummyHash();
        $valid = password_verify($secret, $hash);
        if ($row === null || !$valid || !$row['active']) {
            return null;
        }
        if (password_needs_rehash($row['password_hash'], self::algorithm())) {
            $this->store->updateUserPassword($row['id'], self::hashPassword($secret), $row['must_change_password']);
        }
        return self::toAuthUser($row);
    }

    public function refresh(string $ref): ?AuthUser
    {
        $row = ctype_digit($ref) ? $this->store->getUserById((int) $ref) : null;
        return $row !== null && $row['active'] ? self::toAuthUser($row) : null;
    }

    public function verifyPassword(int $userId, string $password): bool
    {
        $row = $this->store->getUserById($userId);
        return $row !== null && strlen($password) <= self::MAX_PASSWORD_LENGTH && password_verify($password, $row['password_hash']);
    }

    public static function hashPassword(string $password): string
    {
        return password_hash($password, self::algorithm());
    }

    /** Only for new passwords; existing ones stay valid when the configured minimum changes. */
    public static function passwordProblem(string $password, int $minLength): ?string
    {
        if (mb_strlen($password) < $minLength) {
            return 'Das Passwort muss mindestens ' . $minLength . ' Zeichen lang sein.';
        }
        if (strlen($password) > self::MAX_PASSWORD_LENGTH) {
            return 'Das Passwort ist zu lang.';
        }
        return null;
    }

    public static function usernameProblem(string $username): ?string
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{1,31}$/', $username) !== 1) {
            return 'Der Benutzername muss 2 bis 32 Zeichen lang sein und darf nur Buchstaben, Ziffern, Punkt, Bindestrich und Unterstrich enthalten.';
        }
        return null;
    }

    public static function algorithm(): string|int|null
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    }

    public static function dummyHash(): string
    {
        static $hash = null;
        return $hash ??= password_hash('qsl-mail-dummy-password', self::algorithm());
    }

    private static function toAuthUser(array $row): AuthUser
    {
        return new AuthUser(self::SOURCE, (string) $row['id'], $row['username'], $row['role'], $row['must_change_password']);
    }
}
