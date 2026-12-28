<?php
declare(strict_types=1);

namespace QslMail;

final class AuthUser
{
    public const ROLE_ADMIN = 'admin';
    public const ROLE_OPERATOR = 'operator';
    public const ROLES = [self::ROLE_ADMIN, self::ROLE_OPERATOR];

    public function __construct(
        public string $source,
        public string $ref,
        public string $username,
        public string $role,
        public bool $mustChangePassword = false,
    ) {
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public static function roleLabel(string $role): string
    {
        return $role === self::ROLE_ADMIN ? I18n::t('role.admin') : I18n::t('role.operator');
    }
}
