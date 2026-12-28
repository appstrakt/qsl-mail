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
    /**
     * @param list<string> $types
     * @return array<int, list<string>>
     */
    public function listElectronicConfirmations(
        int $stationId,
        array $types = Selection::ELECTRONIC_CONFIRMATION_TYPES,
        ?string $qsoSince = null,
        ?string $qsoUntil = null,
    ): array;
    public function confirmationListTruncated(): bool;
    /**
     * Looks up separate contact fields via GET /api/v2/lookup?callsign=...&detail=full&callbook=true.
     *
     * @return array{first_name:string,last_name:string,transient_error:bool}|null
     */
    public function lookupCallsignNames(string $callsign, ?float $timeout = null): ?array;
    public function getQso(int $qsoId): array;
    public function patchQso(int $qsoId, array $fields): array;
    /**
     * GET /api/v2/token ("whoami") for the configured token, or for $token when given.
     * Wavelog 3.2.7 answers with id, name, owner (callsign of the token's account), user_id,
     * scopes and expires_at; it does not expose the username or user_type.
     *
     * @return array{owner:?string,user_id:int}
     * @throws WavelogError on any rejection or when Wavelog cannot be reached
     */
    public function tokenInfo(?string $token = null, ?float $timeout = null): array;
}

final class WavelogClient implements WavelogApi
{
    public const VERSION_ERROR = 'Wavelog 3.2.6 oder neuer ist erforderlich. Diese Instanz liefert keine Stationsfelder von 3.2.6 (zum Beispiel qrz_upload). Bitte Wavelog aktualisieren.';
    public const MAX_QSO_PAGES = 10;
    public const QSO_LIST_SECONDS = 6.0;

    private ?string $apiPrefix = null;
    private bool $qsoListTruncated = false;
    private bool $confirmationListTruncated = false;
    private bool $lookupForbidden = false;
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

    public function confirmationListTruncated(): bool
    {
        return $this->confirmationListTruncated;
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

    /**
     * @param list<string> $types
     * @return array<int, list<string>>
     */
    public function listElectronicConfirmations(
        int $stationId,
        array $types = Selection::ELECTRONIC_CONFIRMATION_TYPES,
        ?string $qsoSince = null,
        ?string $qsoUntil = null,
    ): array {
        $this->confirmationListTruncated = false;
        $allowed = array_values(array_intersect(
            array_map(static fn(string $item): string => strtolower(trim($item)), $types),
            Selection::ELECTRONIC_CONFIRMATION_TYPES,
        ));
        if ($allowed === []) {
            return [];
        }
        try {
            return $this->fetchConfirmationsEndpoint($stationId, $allowed, $qsoSince, $qsoUntil);
        } catch (WavelogError $exc) {
            if ($exc->statusCode === 403 || $exc->statusCode === 404) {
                return $this->fetchFilteredQsoConfirmations($stationId, $allowed, $qsoSince, $qsoUntil);
            }
            throw $exc;
        }
    }

    /**
     * @param list<string> $types
     * @return array<int, list<string>>
     */
    private function fetchConfirmationsEndpoint(
        int $stationId,
        array $types,
        ?string $qsoSince,
        ?string $qsoUntil,
    ): array {
        $byQso = [];
        $page = 1;
        $started = ($this->clock)();
        while (true) {
            if ($page > $this->maxQsoPages) {
                $this->confirmationListTruncated = true;
                break;
            }
            $remaining = $this->qsoListSeconds - (($this->clock)() - $started);
            if ($remaining < 0.5) {
                $this->confirmationListTruncated = true;
                break;
            }
            $params = [
                'station_id' => $stationId,
                'type' => implode(',', $types),
                'page' => $page,
                'per_page' => 1000,
            ];
            if ($qsoSince !== null && $qsoSince !== '') {
                $params['qso_since'] = $qsoSince;
            }
            if ($qsoUntil !== null && $qsoUntil !== '') {
                $params['qso_until'] = $qsoUntil;
            }
            $payload = $this->request('GET', 'confirmation', $params, timeout: min(20.0, $remaining));
            $chunk = $payload['data'] ?? [];
            if (is_array($chunk)) {
                foreach ($chunk as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $qsoId = (int) ($row['qso_id'] ?? 0);
                    $type = Selection::normalizeConfirmationType((string) ($row['type'] ?? ''));
                    if ($qsoId > 0 && $type !== null && in_array($type, $types, true)) {
                        $byQso[$qsoId][$type] = true;
                    }
                }
            }
            $meta = $payload['meta'] ?? [];
            if (empty($meta['has_more'])) {
                break;
            }
            $page++;
        }
        $result = [];
        foreach ($byQso as $qsoId => $set) {
            $result[$qsoId] = array_keys($set);
        }
        return $result;
    }

    /**
     * Fallback via GET /api/v2/qso?qsl_filter=lotw,eqsl,clublog,qrz when a token lacks confirmation:read.
     *
     * @param list<string> $types
     * @return array<int, list<string>>
     */
    private function fetchFilteredQsoConfirmations(
        int $stationId,
        array $types,
        ?string $qsoSince,
        ?string $qsoUntil,
    ): array {
        $this->confirmationListTruncated = false;
        $byQso = [];
        $page = 1;
        $started = ($this->clock)();
        while (true) {
            if ($page > $this->maxQsoPages) {
                $this->confirmationListTruncated = true;
                break;
            }
            $remaining = $this->qsoListSeconds - (($this->clock)() - $started);
            if ($remaining < 0.5) {
                $this->confirmationListTruncated = true;
                break;
            }
            $params = [
                'station_id' => $stationId,
                'qsl_filter' => implode(',', $types),
                'page' => $page,
                'per_page' => 500,
            ];
            if ($qsoSince !== null && $qsoSince !== '') {
                $params['qso_since'] = $qsoSince;
            }
            if ($qsoUntil !== null && $qsoUntil !== '') {
                $params['qso_until'] = $qsoUntil;
            }
            $payload = $this->request('GET', 'qso', $params, timeout: min(20.0, $remaining));
            $chunk = $payload['data'] ?? [];
            if (is_array($chunk)) {
                foreach ($chunk as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $qsoId = (int) ($row['id'] ?? 0);
                    if ($qsoId > 0) {
                        $byQso[$qsoId] = ['electronic'];
                    }
                }
            }
            $meta = $payload['meta'] ?? [];
            if (empty($meta['has_more'])) {
                break;
            }
            $page++;
        }
        return $byQso;
    }

    /** @return array{first_name:string,last_name:string,transient_error:bool}|null */
    public function lookupCallsignNames(string $callsign, ?float $timeout = null): ?array
    {
        if ($this->lookupForbidden) {
            return null;
        }
        $call = strtoupper(trim($callsign));
        if ($call === '') {
            return null;
        }
        try {
            $payload = $this->request('GET', 'lookup', [
                'callsign' => $call,
                'detail' => 'full',
                'callbook' => 'true',
            ], timeout: $timeout);
        } catch (WavelogError $exc) {
            if ($exc->statusCode === 403) {
                $this->lookupForbidden = true;
                return null;
            }
            if ($exc->statusCode === 404) {
                return null;
            }
            return [
                'first_name' => '',
                'last_name' => '',
                'transient_error' => true,
            ];
        }
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        $callbook = is_array($data['callbook'] ?? null) ? $data['callbook'] : [];
        $names = Mapping::extractSeparateNames($callbook);
        if ($names['first_name'] === '' && $names['last_name'] === '') {
            $names = Mapping::extractSeparateNames($data);
        }
        $cbError = strtolower(trim((string) ($callbook['error'] ?? '')));
        $transientError = $cbError !== ''
            && $names['first_name'] === ''
            && $names['last_name'] === ''
            && !str_contains($cbError, 'not found')
            && !str_contains($cbError, 'not configured');
        return [
            'first_name' => $names['first_name'],
            'last_name' => $names['last_name'],
            'transient_error' => $transientError,
        ];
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

    public function tokenInfo(?string $token = null, ?float $timeout = null): array
    {
        $payload = $this->request('GET', 'token', [], null, true, $timeout, $token);
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $owner = isset($data['owner']) && is_string($data['owner']) && trim($data['owner']) !== '' ? trim($data['owner']) : null;
        $userId = is_numeric($data['user_id'] ?? null) ? (int) $data['user_id'] : 0;
        if ($userId < 1) {
            throw new WavelogError('Wavelog lieferte keinen Token-Besitzer');
        }
        return ['owner' => $owner, 'user_id' => $userId];
    }

    /**
     * @param ?string $userToken A visitor's own token, used for this one request only. It is sent
     *                           solely as Authorization header: curl drops that header on redirects
     *                           to other hosts, a custom X-API-Key header would be forwarded.
     */
    private function request(
        string $method,
        string $path,
        array $params = [],
        ?array $json = null,
        bool $auth = true,
        ?float $timeout = null,
        ?string $userToken = null,
    ): array {
        $lastError = null;
        $headers = ['Accept' => 'application/json'];
        if ($userToken !== null) {
            $headers['Authorization'] = 'Bearer ' . $userToken;
        } elseif ($auth) {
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
