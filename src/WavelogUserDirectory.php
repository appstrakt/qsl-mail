<?php
declare(strict_types=1);

namespace QslMail;

/**
 * Login with the Wavelog username and the Wavelog password.
 *
 * qsl-mail posts those credentials to the Wavelog login and does not store the password.
 * Wavelog 3.2.7 does not expose user_type on the API. The Wavelog account that owns
 * qsl-mail's own configured token becomes administrator, as do the accounts the installer
 * kept as administrators. Every other account is operator.
 * The personal API token is entered later under Account, not as a condition of sign-in.
 */
final class WavelogUserDirectory implements UserDirectory
{
    public const SOURCE = 'wavelog';
    public const TIMEOUT_SECONDS = 8.0;

    private string $lastFailure = '';
    private bool $grantedOnly = false;

    public function __construct(
        private Store $store,
        private ?WavelogApi $wavelog,
        private bool $appTokenConfigured = true,
    ) {
    }

    public function source(): string
    {
        return self::SOURCE;
    }

    public function managesPasswords(): bool
    {
        return false;
    }

    public function lastFailure(): string
    {
        return $this->lastFailure;
    }

    public function authenticate(string $username, string $secret): ?AuthUser
    {
        $this->lastFailure = '';
        $this->grantedOnly = false;
        $username = trim($username);
        if ($username === '' || mb_strlen($username) > 64 || preg_match('/[\x00-\x1F\x7F]/', $username) === 1) {
            return $this->fail(I18n::t('auth.bad_username'));
        }
        if (strlen($secret) > LocalUserDirectory::MAX_PASSWORD_LENGTH) {
            return $this->fail(I18n::t('auth.password_long'));
        }
        if ($this->wavelog === null) {
            return $this->fail(I18n::t('auth.wavelog_unconfigured'));
        }
        try {
            $identity = $this->wavelog->verifyLogin($username, $secret, self::TIMEOUT_SECONDS);
        } catch (WavelogError $exc) {
            return $this->fail($exc->reason() !== '' ? $exc->reason() : I18n::t('auth.wavelog_unreachable'));
        } catch (\Throwable) {
            return $this->fail(I18n::t('auth.wavelog_unreachable'));
        }
        if ($identity === null) {
            return $this->fail(I18n::t('auth.password_wrong'));
        }
        $userId = (int) $identity['user_id'];
        $callsign = strtoupper(trim((string) $identity['callsign']));
        if ($userId < 1 || $callsign === '') {
            return $this->fail(I18n::t('auth.wavelog_identity'));
        }
        $appOwnerId = $this->appTokenOwnerId();
        $known = $this->store->getWavelogUser($userId);
        $this->grantedOnly = $appOwnerId !== $userId && in_array($userId, $this->store->grantedWavelogAdmins(), true);
        $role = match (true) {
            $appOwnerId === $userId, $this->grantedOnly => AuthUser::ROLE_ADMIN,
            $appOwnerId === null && $known !== null => $known['role'],
            default => AuthUser::ROLE_OPERATOR,
        };
        return new AuthUser(self::SOURCE, (string) $userId, $callsign, $role, false);
    }

    /** True when the latest login is administrator only through the installer's choice. */
    public function grantedOnly(): bool
    {
        return $this->grantedOnly;
    }

    public function refresh(string $ref): ?AuthUser
    {
        $row = ctype_digit($ref) ? $this->store->getWavelogUser((int) $ref) : null;
        if ($row === null) {
            return null;
        }
        return new AuthUser(self::SOURCE, (string) $row['user_id'], $row['callsign'], $row['role'], false);
    }

    public static function looksLikeToken(string $secret): bool
    {
        return preg_match('/^wl2_[A-Za-z0-9_-]{16,200}$/', $secret) === 1;
    }

    private function appTokenOwnerId(): ?int
    {
        if (!$this->appTokenConfigured) {
            return null;
        }
        try {
            return $this->wavelog?->tokenInfo(null, self::TIMEOUT_SECONDS)['user_id'] ?? null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function fail(string $reason): ?AuthUser
    {
        $this->lastFailure = $reason;
        return null;
    }
}
