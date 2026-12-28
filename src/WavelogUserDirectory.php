<?php
declare(strict_types=1);

namespace QslMail;

/**
 * Login with the callsign of a Wavelog account.
 *
 * The first login (and any later "forgot password" or lockout) uses a personal Wavelog API v2 token,
 * checked via GET /api/v2/token. The token is then kept encrypted for that account and the user has to
 * set a qsl-mail password; afterwards callsign and password are enough.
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
    /** @var array{token:string,owner:string,user_id:int}|null */
    private ?array $verifiedToken = null;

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
        return true;
    }

    public function lastFailure(): string
    {
        return $this->lastFailure;
    }

    /** The token of the last successful token login, handed out once so the account can store it encrypted. */
    public function takeVerifiedToken(): ?array
    {
        $token = $this->verifiedToken;
        $this->verifiedToken = null;
        return $token;
    }

    public function authenticate(string $username, string $secret): ?AuthUser
    {
        $this->lastFailure = '';
        $this->verifiedToken = null;
        $callsign = strtoupper(trim($username));
        if (preg_match('#^[A-Z0-9][A-Z0-9/._-]{1,31}$#', $callsign) !== 1) {
            return $this->fail('Rufzeichen ungültig');
        }
        return self::looksLikeToken($secret) ? $this->authenticateToken($callsign, $secret) : $this->authenticatePassword($callsign, $secret);
    }

    public function refresh(string $ref): ?AuthUser
    {
        $row = ctype_digit($ref) ? $this->store->getWavelogUser((int) $ref) : null;
        if ($row === null) {
            return null;
        }
        $mustSetPassword = $row['must_set_password'] || !$row['has_password'];
        return new AuthUser(self::SOURCE, (string) $row['user_id'], $row['callsign'], $row['role'], $mustSetPassword);
    }

    public static function looksLikeToken(string $secret): bool
    {
        return preg_match('/^wl2_[A-Za-z0-9_-]{16,200}$/', $secret) === 1;
    }

    /** @return array{owner:string,user_id:int} */
    public function checkToken(string $token): array
    {
        if ($this->wavelog === null) {
            throw new WavelogError('Wavelog ist in qsl-mail nicht konfiguriert');
        }
        $info = $this->wavelog->tokenInfo($token, self::TIMEOUT_SECONDS);
        return ['owner' => strtoupper(trim((string) ($info['owner'] ?? ''))), 'user_id' => (int) $info['user_id']];
    }

    private function authenticateToken(string $callsign, string $token): ?AuthUser
    {
        if ($this->wavelog === null) {
            return $this->fail('Wavelog ist in qsl-mail nicht konfiguriert');
        }
        try {
            $info = $this->checkToken($token);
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
        if ($info['owner'] === '' || !hash_equals($info['owner'], $callsign)) {
            return $this->fail('Rufzeichen passt nicht zum Token');
        }
        $userId = $info['user_id'];
        $appOwnerId = $this->appTokenOwnerId();
        $unlinked = $this->store->accountIdForIdentity(self::SOURCE, (string) $userId) === null;
        if ($unlinked && $appOwnerId === null && $this->appTokenConfigured && !$this->store->legacyAccountClaimed(self::SOURCE)) {
            // Without the owner of qsl-mail's token the existing data could end up with the wrong account.
            return $this->fail('Besitzer des qsl-mail-Tokens nicht ermittelbar, bisherige Daten nicht zuordenbar');
        }
        $known = $this->store->getWavelogUser($userId);
        $role = match (true) {
            $appOwnerId === $userId => AuthUser::ROLE_ADMIN,
            $appOwnerId === null && $known !== null => $known['role'],
            default => AuthUser::ROLE_OPERATOR,
        };
        $this->verifiedToken = ['token' => $token, 'owner' => $info['owner'], 'user_id' => $userId];
        return new AuthUser(self::SOURCE, (string) $userId, $info['owner'], $role, true);
    }

    private function authenticatePassword(string $callsign, string $password): ?AuthUser
    {
        if (strlen($password) > LocalUserDirectory::MAX_PASSWORD_LENGTH) {
            return $this->fail('Passwort zu lang');
        }
        $match = null;
        $checked = false;
        foreach ($this->store->findWavelogUsersByCallsign($callsign) as $row) {
            if ($row['password_hash'] === null) {
                continue;
            }
            $checked = true;
            if (password_verify($password, $row['password_hash'])) {
                $match = $row;
                break;
            }
        }
        if (!$checked) {
            // Same work as a real check, so the response time does not reveal which callsigns have a password.
            password_verify($password, LocalUserDirectory::dummyHash());
        }
        if ($match === null) {
            return $this->fail($checked ? 'Passwort falsch' : 'Noch kein Passwort festgelegt (erste Anmeldung mit Token)');
        }
        if (password_needs_rehash((string) $match['password_hash'], LocalUserDirectory::algorithm())) {
            $this->store->setWavelogPassword($match['user_id'], LocalUserDirectory::hashPassword($password));
        }
        return new AuthUser(self::SOURCE, (string) $match['user_id'], $match['callsign'], $match['role'], false);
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
