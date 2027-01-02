<?php
declare(strict_types=1);

namespace QslMail;

final class AuthSession
{
    public function __construct(
        public string $idHash,
        public string $csrfToken,
        public AuthUser $user,
        public int $expiresAt,
        public bool $remember = false,
    ) {
    }
}
