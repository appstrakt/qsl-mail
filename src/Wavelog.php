<?php
declare(strict_types=1);

namespace QslMail;

final class WavelogError extends \RuntimeException
{
    public function __construct(string $message, public ?int $statusCode = null)
    {
        parent::__construct($message);
    }
}

interface WavelogApi
{
    public function listStations(): array;
    public function getStation(int $stationId): array;
    public function ensureSupportedVersion(?array $stations = null): void;
    public function listQsos(int $stationId): array;
    public function qsoListTruncated(): bool;
    public function getQso(int $qsoId): array;
    public function patchQso(int $qsoId, array $fields): array;
}

final class WavelogClient implements WavelogApi
{
    public const VERSION_ERROR = 'Wavelog 3.2.6 oder neuer ist erforderlich. Diese Instanz liefert keine Stationsfelder von 3.2.6 (zum Beispiel qrz_upload). Bitte Wavelog aktualisieren.';
    public const MAX_QSO_PAGES = 10;
    public const QSO_LIST_SECONDS = 6.0;

    private ?string $apiPrefix = null;
    private bool $qsoListTruncated = false;
    /** @var callable():float */
    private $clock;

    public function __construct(
        private string $baseUrl,
        private string $token,
        private HttpClient $http = new CurlHttpClient(),
        private int $maxQsoPages = self::MAX_QSO_PAGES,
        private float $qsoListSeconds = self::QSO_LIST_SECONDS,
        ?callable $clock = null,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    public function qsoListTruncated(): bool
    {
        return $this->qsoListTruncated;
    }

    public function listStations(): array
    {
        $payload = $this->request('GET', 'station');
        $data = $payload['data'] ?? $payload;
        return is_array($data) ? array_values($data) : [];
    }

    public function getStation(int $stationId): array
    {
        $payload = $this->request('GET', 'station/' . $stationId);
        return is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
    }

    public function ensureSupportedVersion(?array $stations = null): void
    {
        $this->request('GET', 'status', auth: false);
        $stations ??= $this->listStations();
        if ($stations === []) {
            throw new WavelogError(
                'Keine Stationsprofile gefunden. Die Version kann erst mit mindestens einem Stationsprofil geprüft werden. Wavelog 3.2.6 oder neuer ist erforderlich.'
            );
        }
        if (!array_key_exists('qrz_upload', $stations[0])) {
            throw new WavelogError(self::VERSION_ERROR);
        }
    }

    public function listQsos(int $stationId): array
    {
        $this->qsoListTruncated = false;
        $rows = [];
        $page = 1;
        $started = ($this->clock)();
        while (true) {
            if ($page > $this->maxQsoPages) {
                $this->qsoListTruncated = true;
                break;
            }
            $remaining = $this->qsoListSeconds - (($this->clock)() - $started);
            if ($remaining < 0.5) {
                $this->qsoListTruncated = true;
                break;
            }
            $payload = $this->request('GET', 'qso', [
                'station_id' => $stationId,
                'page' => $page,
                'per_page' => 500,
            ], timeout: min(20.0, $remaining));
            $chunk = $payload['data'] ?? [];
            if (is_array($chunk)) {
                foreach ($chunk as $row) {
                    $rows[] = $row;
                }
            }
            $meta = $payload['meta'] ?? [];
            if (empty($meta['has_more'])) {
                break;
            }
            $page++;
        }
        return $rows;
    }

    public function getQso(int $qsoId): array
    {
        $payload = $this->request('GET', 'qso/' . $qsoId);
        return is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
    }

    public function patchQso(int $qsoId, array $fields): array
    {
        $payload = $this->request('PATCH', 'qso/' . $qsoId, json: $fields);
        return is_array($payload['data'] ?? null) ? $payload['data'] : [];
    }

    private function request(
        string $method,
        string $path,
        array $params = [],
        ?array $json = null,
        bool $auth = true,
        ?float $timeout = null,
    ): array {
        $lastError = null;
        $headers = ['Accept' => 'application/json'];
        if ($auth) {
            $headers['Authorization'] = 'Bearer ' . $this->token;
            $headers['X-API-Key'] = $this->token;
        }
        $body = null;
        if ($json !== null) {
            $headers['Content-Type'] = 'application/json';
            $body = json_encode($json, JSON_UNESCAPED_SLASHES);
        }
        foreach ($this->candidatePrefixes() as $prefix) {
            $url = $this->baseUrl . $prefix . '/' . ltrim($path, '/');
            if ($params !== []) {
                $url .= '?' . http_build_query($params);
            }
            try {
                $response = $this->http->request($method, $url, $headers, $body, $timeout);
            } catch (\Throwable $exc) {
                $lastError = $exc;
                continue;
            }
            if ($response->status === 404 && $this->apiPrefix === null) {
                $lastError = new WavelogError('API v2 unter ' . $url . ' nicht gefunden', 404);
                continue;
            }
            $this->apiPrefix = $prefix;
            if ($response->status >= 400) {
                throw new WavelogError($this->errorMessage($response), $response->status);
            }
            if ($response->status === 204 || $response->body === '') {
                return [];
            }
            $payload = json_decode($response->body, true);
            return is_array($payload) ? $payload : [];
        }
        if ($lastError !== null) {
            throw new WavelogError('Wavelog API v2 nicht erreichbar: ' . $lastError->getMessage());
        }
        throw new WavelogError('Wavelog API v2 nicht erreichbar');
    }

    private function candidatePrefixes(): array
    {
        return $this->apiPrefix !== null ? [$this->apiPrefix] : ['/index.php/api/v2', '/api/v2'];
    }

    private function errorMessage(HttpResponse $response): string
    {
        $payload = json_decode($response->body, true);
        if (is_array($payload) && isset($payload['error']) && is_array($payload['error'])) {
            return (string) ($payload['error']['message'] ?? ('Wavelog-Fehler ' . ($payload['error']['code'] ?? '')));
        }
        return 'Wavelog antwortete mit HTTP ' . $response->status;
    }
}
