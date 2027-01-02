<?php
declare(strict_types=1);

namespace QslMail;

final class Auth
{
    public const MODE_OFF = 'off';
    public const MODE_LOCAL = 'local';
    public const MODE_WAVELOG = 'wavelog';

    public const SESSION_COOKIE = 'qslmail_session';
    public const LOGIN_CSRF_COOKIE = 'qslmail_login_csrf';
    public const SESSION_LIFETIME = 12 * 3600;
    /** Fixed lifetime of a session started with "stay signed in"; the idle timeout does not apply. */
    public const REMEMBER_LIFETIME = 30 * 86400;
    public const LOGIN_FORM_LIFETIME = 3600;
    public const THROTTLE_WINDOW = 15 * 60;
    public const THROTTLE_MAX_PER_USER = 5;
    public const THROTTLE_MAX_TOTAL = 50;

    public bool $endedForInactivity = false;

    /** @var \Closure():int */
    private \Closure $clock;

    public function __construct(
        private Store $store,
        public string $mode,
        ?callable $clock = null,
        private ?UserDirectory $directory = null,
        public int $minPasswordLength = Config::DEFAULT_MIN_PASSWORD_LENGTH,
        private ?LocalUserDirectory $localAlso = null,
        public int $idleTimeoutMinutes = Config::DEFAULT_IDLE_TIMEOUT_MINUTES,
    ) {
        $this->minPasswordLength = Config::normalizeMinPasswordLength($minPasswordLength);
        $this->idleTimeoutMinutes = Config::normalizeIdleTimeoutMinutes($idleTimeoutMinutes);
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : static fn(): int => time();
        if ($this->directory === null && $mode === self::MODE_LOCAL) {
            $this->directory = new LocalUserDirectory($store);
        }
    }

    /**
     * Local administrator first, then the configured directory.
     * In Wavelog mode the installer password stays a local login; other users are checked by Wavelog.
     */
    public function authenticate(string $username, string $secret): ?AuthUser
    {
        if ($this->localAlso !== null) {
            $local = $this->localAlso->authenticate($username, $secret);
            if ($local !== null) {
                return $local;
            }
        }
        return $this->directory?->authenticate($username, $secret);
    }

    public function lastFailure(): string
    {
        return $this->directory?->lastFailure() ?? '';
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    /** Null when the configured mode has no directory (e.g. mode "wavelog" without a Wavelog client). */
    public function directory(): ?UserDirectory
    {
        return $this->directory;
    }

    public function localDirectory(): ?LocalUserDirectory
    {
        if ($this->directory instanceof LocalUserDirectory) {
            return $this->directory;
        }
        return $this->localAlso;
    }

    public function wavelogDirectory(): ?WavelogUserDirectory
    {
        return $this->directory instanceof WavelogUserDirectory ? $this->directory : null;
    }

    public function sessionFromCookie(?string $cookieValue, bool $countsAsActivity = true): ?AuthSession
    {
        $this->endedForInactivity = false;
        if ($this->directory === null || $cookieValue === null || preg_match('/^[A-Za-z0-9_-]{43}$/', $cookieValue) !== 1) {
            return null;
        }
        $idHash = self::hashToken($cookieValue);
        $now = $this->now();
        $row = $this->store->findSession($idHash, $now);
        if ($row === null) {
            return null;
        }
        $lastActivity = $row['last_activity_at'] > 0 ? $row['last_activity_at'] : $row['created_at'];
        if (!$row['remember'] && $now - $lastActivity >= $this->idleTimeoutMinutes * 60) {
            $this->store->deleteSession($idHash);
            $this->endedForInactivity = true;
            return null;
        }
        $refresher = match ($row['auth_source']) {
            LocalUserDirectory::SOURCE => $this->localDirectory(),
            default => $row['auth_source'] === $this->directory->source() ? $this->directory : null,
        };
        if ($refresher === null) {
            return null;
        }
        $user = $refresher->refresh($row['user_ref']);
        if ($user === null) {
            $this->store->deleteSession($idHash);
            return null;
        }
        if ($countsAsActivity) {
            $this->store->touchSession($idHash, $now);
        }
        return new AuthSession($idHash, $row['csrf_token'], $user, $row['expires_at'], $row['remember']);
    }

    /** @return array{0:string,1:AuthSession} Cookie value and the stored session. */
    public function startSession(AuthUser $user, bool $remember = false): array
    {
        $now = $this->now();
        $this->store->purgeExpiredSessions($now);
        $this->store->purgeIdleSessions($now, $this->idleTimeoutMinutes * 60);
        $cookieValue = self::randomToken();
        $session = new AuthSession(self::hashToken($cookieValue), self::randomToken(), $user, $now + ($remember ? self::REMEMBER_LIFETIME : self::SESSION_LIFETIME), $remember);
        $this->store->createSession($session->idHash, $user->source, $user->ref, $session->csrfToken, $now, $session->expiresAt, $now, $remember);
        if ($user->source === LocalUserDirectory::SOURCE && ctype_digit($user->ref)) {
            $this->store->touchUserLogin((int) $user->ref, $now);
        } elseif ($user->source === WavelogUserDirectory::SOURCE && ctype_digit($user->ref)) {
            $this->store->recordWavelogLogin((int) $user->ref, $user->username, $user->role, $now, $user->mustChangePassword);
        }
        return [$cookieValue, $session];
    }

    public function endSession(AuthSession $session): void
    {
        $this->store->deleteSession($session->idHash);
    }

    public function endSessionsOf(AuthUser $user, ?AuthSession $keep = null): void
    {
        $this->store->deleteSessionsForUser($user->source, $user->ref, $keep?->idHash);
    }

    public function isThrottled(string $username): bool
    {
        $since = $this->now() - self::THROTTLE_WINDOW;
        return $this->store->countLoginFailures(self::usernameKey($username), $since) >= self::THROTTLE_MAX_PER_USER
            || $this->store->countLoginFailures(null, $since) >= self::THROTTLE_MAX_TOTAL;
    }

    public function recordFailure(string $username): void
    {
        $now = $this->now();
        $this->store->purgeLoginFailures($now - self::THROTTLE_WINDOW);
        $this->store->addLoginFailure(self::usernameKey($username), $now);
    }

    public function clearFailures(string $username): void
    {
        $this->store->clearLoginFailures(self::usernameKey($username));
    }

    public function log(string $event, string $username, string $detail = ''): void
    {
        $this->store->logAuthEvent($event, $username, $detail, $this->now());
    }

    public static function cookieHeader(string $name, string $value, string $path, int $maxAge): string
    {
        return $name . '=' . $value
            . '; Path=' . ($path !== '' ? $path : '/')
            . '; Max-Age=' . max(0, $maxAge)
            . '; HttpOnly; Secure; SameSite=Lax';
    }

    public static function randomToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function usernameKey(string $username): string
    {
        return mb_strtolower(mb_substr(trim($username), 0, 64));
    }
}
