<?php
declare(strict_types=1);

namespace QslMail\Tests;

use QslMail\Selection;
use QslMail\WavelogApi;
use QslMail\WavelogError;

final class FakeWavelog implements WavelogApi
{
    public array $stations;
    public array $qsos = [];
    public array $patches = [];
    /** @var array<int, list<string>> */
    public array $confirmations = [];
    public int $confirmationCalls = 0;
    /** @var array<string, array{first_name:string,last_name:string,transient_error?:bool}> */
    public array $callsignLookups = [];
    public int $lookupCalls = 0;
    public ?string $failNextPatchError = null;
    /** @var array<string, array{owner:?string,user_id:int}> GET /api/v2/token answers per token; null key = configured app token */
    public array $tokenOwners = [];
    /** @var array{owner:?string,user_id:int}|null */
    public ?array $appTokenOwner = ['owner' => 'DO4XY', 'user_id' => 1];
    /** HTTP status Wavelog answers /api/v2/token with (e.g. 403 for a revoked club membership); 0 = unreachable */
    public ?int $tokenFailure = null;
    /** error.code Wavelog sends with $tokenFailure, e.g. unauthorized when no token header arrived */
    public ?string $tokenFailureCode = null;
    public int $tokenCalls = 0;
    /** HTTP status listStations fails with, e.g. 401 once the token was revoked */
    public ?int $stationFailure = null;
    public int $stationCalls = 0;
    public int $searchCalls = 0;
    /** @var array<string, array{password:string,user_id:int,callsign:string}> lowercase Wavelog username */
    public array $logins = [];
    public int $loginCalls = 0;
    /** 0 = unreachable; other values throw like an HTTP failure. Null = check the password map. */
    public ?int $loginFailure = null;

    public function __construct(?array $stations = null, array $qsos = [], bool $supported = true, array $confirmations = [], array $callsignLookups = [])
    {
        $this->stations = $stations ?? [[
            'id' => 1,
            'name' => 'DO4XY Kelkheim',
            'callsign' => 'DO4XY',
            'city' => 'Kelkheim',
            'gridsquare' => 'JO40FE',
            'country' => 'FEDERAL REPUBLIC OF GERMANY',
            'active' => true,
            'qrz_upload' => 'disabled',
        ]];
        if (!$supported) {
            unset($this->stations[0]['qrz_upload']);
        }
        foreach ($qsos as $qso) {
            $this->qsos[(int) $qso['id']] = $qso;
        }
        $this->confirmations = $confirmations;
        $this->callsignLookups = $callsignLookups;
    }

    public function listStations(): array
    {
        $this->stationCalls++;
        if ($this->stationFailure !== null) {
            throw new WavelogError('Invalid or revoked API token', $this->stationFailure);
        }
        return $this->stations;
    }

    public function getStation(int $stationId): array
    {
        foreach ($this->stations as $station) {
            if ((int) $station['id'] === $stationId) {
                return $station;
            }
        }
        throw new WavelogError('Station not found', 404);
    }

    public function ensureSupportedVersion(?array $stations = null): void
    {
        $stations ??= $this->listStations();
        if ($stations === [] || !array_key_exists('qrz_upload', $stations[0])) {
            throw new WavelogError(
                'Wavelog 3.2.6 oder neuer ist erforderlich. Diese Instanz liefert keine Stationsfelder von 3.2.6 (zum Beispiel qrz_upload). Bitte Wavelog aktualisieren.'
            );
        }
    }

    public function listQsos(int $stationId): array
    {
        $rows = [];
        foreach ($this->qsos as $qso) {
            if ((int) ($qso['station_id'] ?? 1) === $stationId) {
                $rows[] = $qso;
            }
        }
        return $rows;
    }

    public function findQsos(int $stationId, string $callsign, string $since, string $until): array
    {
        $this->searchCalls++;
        return array_values(array_filter($this->listQsos($stationId), static function (array $qso) use ($callsign, $since, $until): bool {
            $day = substr((string) ($qso['qso_date'] ?? ''), 0, 10);
            return strtoupper((string) ($qso['call'] ?? '')) === strtoupper($callsign) && $day >= $since && $day <= $until;
        }));
    }

    public function qsoListTruncated(): bool
    {
        return false;
    }

    public function listElectronicConfirmations(
        int $stationId,
        array $types = Selection::ELECTRONIC_CONFIRMATION_TYPES,
        ?string $qsoSince = null,
        ?string $qsoUntil = null,
    ): array {
        $this->confirmationCalls++;
        $allowed = array_flip($types);
        $result = [];
        foreach ($this->qsos as $id => $qso) {
            if ((int) ($qso['station_id'] ?? 1) !== $stationId) {
                continue;
            }
            $matched = [];
            foreach ($this->confirmations[$id] ?? [] as $rawType) {
                $norm = Selection::normalizeConfirmationType((string) $rawType);
                if ($norm !== null && isset($allowed[$norm])) {
                    $matched[$norm] = true;
                }
            }
            foreach (Selection::ELECTRONIC_CONFIRMATION_FIELDS as $type => $field) {
                if (isset($allowed[$type]) && strtoupper(trim((string) ($qso[$field] ?? ''))) === 'Y') {
                    $matched[$type] = true;
                }
            }
            if ($matched !== []) {
                $result[$id] = array_keys($matched);
            }
        }
        return $result;
    }

    public function confirmationListTruncated(): bool
    {
        return false;
    }

    public function lookupCallsignNames(string $callsign, ?float $timeout = null): ?array
    {
        $this->lookupCalls++;
        $key = strtoupper(trim($callsign));
        if (!isset($this->callsignLookups[$key])) {
            return null;
        }
        $entry = $this->callsignLookups[$key];
        return [
            'first_name' => (string) ($entry['first_name'] ?? ''),
            'last_name' => (string) ($entry['last_name'] ?? ''),
            'transient_error' => !empty($entry['transient_error']),
        ];
    }

    public function getQso(int $qsoId): array
    {
        if (!isset($this->qsos[$qsoId])) {
            throw new WavelogError('QSO not found', 404);
        }
        return $this->qsos[$qsoId];
    }

    public function tokenInfo(?string $token = null, ?float $timeout = null): array
    {
        $this->tokenCalls++;
        if ($this->tokenFailure !== null) {
            throw new WavelogError($this->tokenFailure === 0 ? 'Wavelog API v2 nicht erreichbar' : 'Wavelog-Fehler', $this->tokenFailure ?: null, $this->tokenFailureCode);
        }
        $info = $token === null ? $this->appTokenOwner : ($this->tokenOwners[$token] ?? null);
        if ($info === null) {
            throw new WavelogError('Invalid or revoked API token', 401, 'invalid_token');
        }
        return $info;
    }

    public function verifyLogin(string $username, string $password, ?float $timeout = null): ?array
    {
        $this->loginCalls++;
        if ($this->loginFailure !== null) {
            throw new WavelogError($this->loginFailure === 0 ? 'Wavelog nicht erreichbar' : 'Wavelog-Fehler', $this->loginFailure ?: null);
        }
        $row = $this->logins[strtolower($username)] ?? null;
        if ($row === null || !hash_equals($row['password'], $password)) {
            return null;
        }
        return [
            'user_id' => $row['user_id'],
            'callsign' => strtoupper($row['callsign']),
            'username' => $username,
        ];
    }

    public function patchQso(int $qsoId, array $fields): array
    {
        if ($this->failNextPatchError !== null) {
            $err = $this->failNextPatchError;
            $this->failNextPatchError = null;
            throw new WavelogError($err, 502);
        }
        $this->patches[] = [$qsoId, $fields];
        $this->qsos[$qsoId] = array_merge($this->qsos[$qsoId], $fields);
        return $this->qsos[$qsoId];
    }
}
