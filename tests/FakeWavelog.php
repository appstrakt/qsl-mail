<?php
declare(strict_types=1);

namespace QslMail\Tests;

use QslMail\WavelogApi;
use QslMail\WavelogError;

final class FakeWavelog implements WavelogApi
{
    public array $stations;
    public array $qsos = [];
    public array $patches = [];

    public function __construct(?array $stations = null, array $qsos = [], bool $supported = true)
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
    }

    public function listStations(): array
    {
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

    public function qsoListTruncated(): bool
    {
        return false;
    }

    public function getQso(int $qsoId): array
    {
        return $this->qsos[$qsoId];
    }

    public function patchQso(int $qsoId, array $fields): array
    {
        $this->patches[] = [$qsoId, $fields];
        $this->qsos[$qsoId] = array_merge($this->qsos[$qsoId], $fields);
        return $this->qsos[$qsoId];
    }
}
