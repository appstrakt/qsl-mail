<?php
declare(strict_types=1);

namespace QslMail;

/**
 * Source of operator accounts: "local" is the closed user list in SQLite, "wavelog" checks a personal
 * Wavelog API v2 token via GET /api/v2/token and lets every Wavelog user in.
 */
interface UserDirectory
{
    /** Value stored in sessions.auth_source; sessions of another source are ignored. */
    public function source(): string;

    /** Returns the user for valid credentials, null otherwise. Must not reveal why a login failed. */
    public function authenticate(string $username, string $secret): ?AuthUser;

    /** Re-reads the user behind a session; null ends the session (deleted, deactivated, …). */
    public function refresh(string $ref): ?AuthUser;

    /** Whether operators manage accounts and passwords inside qsl-mail. */
    public function managesPasswords(): bool;

    /** Reason of the last failed authenticate() for the admin-only login log; never contains credentials. */
    public function lastFailure(): string;
}
