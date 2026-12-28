<?php
declare(strict_types=1);

namespace QslMail;

/**
 * Login with the callsign of a Wavelog account and a personal Wavelog API v2 token.
 *
 * The token is checked once via GET /api/v2/token and then dropped: it is not stored, logged or
 * written to the session. Sessions afterwards rely on the wavelog_users row written at login.
 *
 * Wavelog 3.2.7 returns only owner (callsign) and user_id for a token, so the login name is
 * matched against the owner callsign. user_type is not exposed; instead the Wavelog account that
 * owns qsl-mail's own configured token becomes administrator, every other account operator.
 * Club tokens identify as their clubstation (owner and user_id of the club); Wavelog itself
 * rejects them with 403 once the member behind them left the club.
 */
final class WavelogUserDirectory implements UserDirectory
{
    public const SOURCE = 'wavelog';
    public const TIMEOUT_SECONDS = 8.0;

    private string $lastFailure = '';

    public function __construct(private Store $store, private ?WavelogApi $wavelog)
    {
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
        $callsign = strtoupper(trim($username));
        if (preg_match('#^[A-Z0-9][A-Z0-9/._-]{1,31}$#', $callsign) !== 1) {
            return $this->fail('Rufzeichen ungültig');
        }
        if (!self::looksLikeToken($secret)) {
            return $this->fail('Kein gültiges API-v2-Token-Format');
        }
        if ($this->wavelog === null) {
            return $this->fail('Wavelog ist in qsl-mail nicht konfiguriert');
        }
        try {
            $info = $this->wavelog->tokenInfo($secret, self::TIMEOUT_SECONDS);
        } catch (WavelogError $exc) {
            return $this->fail(match (true) {
                $exc->statusCode === 401 => 'Token von Wavelog abgelehnt',
                $exc->statusCode === 403 => 'Token von Wavelog gesperrt (z. B. Club-Mitgliedschaft beendet)',
                $exc->statusCode === 429 => 'Wavelog drosselt Anmeldungen',
                default => 'Wavelog nicht erreichbar',
            });
        } catch (\Throwable) {
            return $this->fail('Wavelog nicht erreichbar');
        }
        $owner = strtoupper(trim((string) ($info['owner'] ?? '')));
        if ($owner === '' || !hash_equals($owner, $callsign)) {
            return $this->fail('Rufzeichen passt nicht zum Token');
        }
        $userId = (int) $info['user_id'];
        $role = $this->appTokenOwnerId() === $userId ? AuthUser::ROLE_ADMIN : AuthUser::ROLE_OPERATOR;
        return new AuthUser(self::SOURCE, (string) $userId, $owner, $role);
    }

    public function refresh(string $ref): ?AuthUser
    {
        $row = ctype_digit($ref) ? $this->store->getWavelogUser((int) $ref) : null;
        return $row === null ? null : new AuthUser(self::SOURCE, (string) $row['user_id'], $row['callsign'], $row['role']);
    }

    public static function looksLikeToken(string $secret): bool
    {
        return preg_match('/^wl2_[A-Za-z0-9_-]{16,200}$/', $secret) === 1;
    }

    private function appTokenOwnerId(): ?int
    {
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
