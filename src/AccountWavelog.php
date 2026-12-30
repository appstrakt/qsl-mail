<?php
declare(strict_types=1);

namespace QslMail;

/**
 * Wavelog client running with the token stored for one account. A 401 for the token itself means
 * Wavelog revoked or expired it: the account is flagged so qsl-mail asks for a new token before the
 * next fetch. A 401 "Missing API token" (headers lost on the way) does not touch the stored token.
 */
final class AccountWavelog implements WavelogApi
{
    public const REVOKED_MESSAGE = 'Wavelog hat den hinterlegten API-Token abgelehnt (widerrufen oder abgelaufen). Bitte unter „Konto“ einen neuen Token hinterlegen.';

    /** @var \Closure():void */
    private \Closure $onRevoked;

    public function __construct(private WavelogApi $inner, callable $onRevoked)
    {
        $this->onRevoked = \Closure::fromCallable($onRevoked);
    }

    public function listStations(): array
    {
        return $this->guard(fn() => $this->inner->listStations());
    }

    public function getStation(int $stationId): array
    {
        return $this->guard(fn() => $this->inner->getStation($stationId));
    }

    public function ensureSupportedVersion(?array $stations = null): void
    {
        $this->guard(fn() => $this->inner->ensureSupportedVersion($stations));
    }

    public function listQsos(int $stationId): array
    {
        return $this->guard(fn() => $this->inner->listQsos($stationId));
    }

    public function findQsos(int $stationId, string $callsign, string $since, string $until): array
    {
        return $this->guard(fn() => $this->inner->findQsos($stationId, $callsign, $since, $until));
    }

    public function qsoListTruncated(): bool
    {
        return $this->inner->qsoListTruncated();
    }

    public function listElectronicConfirmations(
        int $stationId,
        array $types = Selection::ELECTRONIC_CONFIRMATION_TYPES,
        ?string $qsoSince = null,
        ?string $qsoUntil = null,
    ): array {
        return $this->guard(fn() => $this->inner->listElectronicConfirmations($stationId, $types, $qsoSince, $qsoUntil));
    }

    public function confirmationListTruncated(): bool
    {
        return $this->inner->confirmationListTruncated();
    }

    public function lookupCallsignNames(string $callsign, ?float $timeout = null): ?array
    {
        return $this->inner->lookupCallsignNames($callsign, $timeout);
    }

    public function getQso(int $qsoId): array
    {
        return $this->guard(fn() => $this->inner->getQso($qsoId));
    }

    public function patchQso(int $qsoId, array $fields): array
    {
        return $this->guard(fn() => $this->inner->patchQso($qsoId, $fields));
    }

    public function tokenInfo(?string $token = null, ?float $timeout = null): array
    {
        return $token === null
            ? $this->guard(fn() => $this->inner->tokenInfo(null, $timeout))
            : $this->inner->tokenInfo($token, $timeout);
    }

    public function verifyLogin(string $username, string $password, ?float $timeout = null): ?array
    {
        return $this->inner->verifyLogin($username, $password, $timeout);
    }

    /**
     * @template T
     * @param \Closure():T $call
     * @return T
     */
    private function guard(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (WavelogError $exc) {
            if ($exc->tokenRevoked()) {
                ($this->onRevoked)();
                throw new WavelogError(self::REVOKED_MESSAGE, 401, $exc->errorCode);
            }
            throw $exc;
        }
    }
}
