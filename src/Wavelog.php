<?php
declare(strict_types=1);

namespace QslMail;

final class WavelogError extends \RuntimeException
{
    /** @param ?string $errorCode error.code of a Wavelog API v2 error, e.g. invalid_token or insufficient_scope */
    public function __construct(string $message, public ?int $statusCode = null, public ?string $errorCode = null)
    {
        parent::__construct($message);
    }

    /** A revoked, expired or unknown token, as opposed to a request on which Wavelog never saw a token. */
    public function tokenRevoked(): bool
    {
        return $this->statusCode === 401 && $this->errorCode !== 'unauthorized';
    }

    /** Why Wavelog refused a token, in words for the account page and the log. Never contains the token. */
    public function reason(): string
    {
        return match (true) {
            $this->errorCode === 'unauthorized' => I18n::t('wavelog.reason.unauthorized'),
            $this->errorCode === 'token_expired' => I18n::t('wavelog.reason.expired'),
            $this->errorCode === 'club_access_revoked' => I18n::t('wavelog.reason.club'),
            $this->errorCode === 'insufficient_scope' => $this->getMessage(),
            $this->statusCode === 401 => I18n::t('wavelog.reason.unknown'),
            $this->statusCode === 403 => I18n::t('wavelog.reason.forbidden'),
            $this->statusCode === 429 => I18n::t('wavelog.reason.throttled'),
            $this->statusCode === 404 => I18n::t('wavelog.reason.api_missing'),
            $this->statusCode !== null && $this->statusCode >= 300 && $this->statusCode < 400 => $this->getMessage(),
            $this->statusCode !== null && $this->statusCode >= 500 => I18n::t('wavelog.reason.server', $this->statusCode),
            default => I18n::t('wavelog.reason.unreachable'),
        };
    }
}

interface WavelogApi
{
    public function listStations(): array;
    public function getStation(int $stationId): array;
    public function ensureSupportedVersion(?array $stations = null): void;
    public function listQsos(int $stationId): array;
    /** QSOs of one station with this callsign between two UTC dates (Y-m-d, inclusive). */
    public function findQsos(int $stationId, string $callsign, string $since, string $until): array;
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
     * @return array{owner:?string,user_id:int,scopes?:?list<string>} scopes null when Wavelog does not list them
     * @throws WavelogError on any rejection or when Wavelog cannot be reached
     */
    public function tokenInfo(?string $token = null, ?float $timeout = null): array;

    /**
     * Checks a Wavelog username and password against the Wavelog login form.
     * The password is sent to Wavelog for this check only and is not stored.
     * Null means Wavelog rejected the credentials.
     *
     * @return array{user_id:int,callsign:string,username:string}|null
     * @throws WavelogError when Wavelog cannot be reached or the signed-in account cannot be read
     */
    public function verifyLogin(string $username, string $password, ?float $timeout = null): ?array;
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
            throw new WavelogError(I18n::t('wavelog.no_stations'));
        }
        if (!array_key_exists('qrz_upload', $stations[0])) {
            throw new WavelogError(I18n::t('wavelog.version'));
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
        return $this->withQsoCountries($rows, $stationId, $started);
    }

    public function findQsos(int $stationId, string $callsign, string $since, string $until): array
    {
        $rows = [];
        $started = ($this->clock)();
        for ($page = 1; $page <= $this->maxQsoPages; $page++) {
            $remaining = $this->qsoListSeconds - (($this->clock)() - $started);
            if ($remaining < 0.5) {
                break;
            }
            $payload = $this->request('GET', 'qso', [
                'station_id' => $stationId,
                'callsign' => $callsign,
                'qso_since' => $since,
                'qso_until' => $until,
                'page' => $page,
                'per_page' => 500,
            ], timeout: min(20.0, $remaining));
            foreach (is_array($payload['data'] ?? null) ? $payload['data'] : [] as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
            if (empty($payload['meta']['has_more'])) {
                return $rows;
            }
        }
        throw new WavelogError('QSO search incomplete');
    }

    /**
     * Die JSON-Liste von Wavelog API v2 enthält weder DXCC noch Land.
     * Dieselbe QSO-Menge als ADIF-Export liefert beides. Schlägt der Export fehl,
     * bleiben die Zeilen ohne Land; die Übersicht zeigt dann keine Flagge.
     *
     * @param list<mixed> $rows
     * @return list<mixed>
     */
    private function withQsoCountries(array $rows, int $stationId, float $started): array
    {
        $missing = false;
        foreach ($rows as $row) {
            if (is_array($row) && !OriginCountry::hasCountry($row)) {
                $missing = true;
                break;
            }
        }
        if (!$missing) {
            return $rows;
        }
        try {
            $records = $this->fetchAdifCountries($stationId, $started);
        } catch (\Throwable) {
            return $rows;
        }
        if ($records === []) {
            return $rows;
        }
        foreach ($rows as $index => $row) {
            if (is_array($row)) {
                $rows[$index] = OriginCountry::attachAdif($row, $records);
            }
        }
        return $rows;
    }

    /**
     * @return list<array{call:string,date:string,time:string,band:string,dxcc:string,country:string}>
     */
    private function fetchAdifCountries(int $stationId, float $started): array
    {
        $records = [];
        $page = 1;
        while (true) {
            if ($page > $this->maxQsoPages) {
                break;
            }
            $remaining = $this->qsoListSeconds - (($this->clock)() - $started);
            if ($remaining < 0.5) {
                break;
            }
            $payload = $this->request('GET', 'qso', [
                'station_id' => $stationId,
                'page' => $page,
                'per_page' => 500,
                'format' => 'adif',
            ], timeout: min(20.0, $remaining));
            $data = $payload['data'] ?? [];
            $adif = is_array($data) ? (string) ($data['adif'] ?? '') : '';
            if ($adif !== '') {
                foreach (OriginCountry::adifCountries($adif) as $record) {
                    $records[] = $record;
                }
            }
            $meta = $payload['meta'] ?? [];
            if (empty($meta['has_more'])) {
                break;
            }
            $page++;
        }
        return $records;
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
        $qso = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        if (!is_array($qso) || OriginCountry::hasCountry($qso)) {
            return is_array($qso) ? $qso : [];
        }
        $call = strtoupper(trim((string) ($qso['call'] ?? '')));
        if ($call === '') {
            return $qso;
        }
        try {
            $params = [
                'format' => 'adif',
                'callsign' => $call,
                'per_page' => 500,
            ];
            $stationId = (int) ($qso['station_id'] ?? 0);
            if ($stationId > 0) {
                $params['station_id'] = $stationId;
            }
            $export = $this->request('GET', 'qso', $params);
            $data = $export['data'] ?? [];
            $adif = is_array($data) ? (string) ($data['adif'] ?? '') : '';
            if ($adif !== '') {
                $qso = OriginCountry::attachAdif($qso, OriginCountry::adifCountries($adif));
            }
        } catch (\Throwable) {
            // Ohne Land bleibt die Flagge weg; der QSO-Abruf selbst ist gelungen.
        }
        return $qso;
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
            throw new WavelogError(I18n::t('wavelog.no_owner'));
        }
        $scopes = is_array($data['scopes'] ?? null)
            ? array_values(array_filter($data['scopes'], 'is_string'))
            : null;
        return ['owner' => $owner, 'user_id' => $userId, 'scopes' => $scopes];
    }

    /**
     * @param ?string $userToken A visitor's own token, used for this one request only. Like the app
     *                           token it goes as Authorization and as X-API-Key: Plesk/Apache in front
     *                           of Wavelog may strip Authorization. The HTTP client only follows
     *                           redirects on the same host, so neither header can leave it.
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
        $token = $userToken ?? ($auth ? $this->token : null);
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
            $headers['X-API-Key'] = $token;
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
                $lastError = new WavelogError(I18n::t('wavelog.api_missing_url', $url), 404);
                continue;
            }
            if ($response->status >= 300 && $response->status < 400) {
                throw new WavelogError(
                    I18n::t('wavelog.redirect', $response->status),
                    $response->status,
                );
            }
            $this->apiPrefix = $prefix;
            if ($response->status >= 400) {
                [$message, $code] = $this->errorDetails($response);
                throw new WavelogError($message, $response->status, $code);
            }
            if ($response->status === 204 || $response->body === '') {
                return [];
            }
            $payload = json_decode($response->body, true);
            return is_array($payload) ? $payload : [];
        }
        if ($lastError !== null) {
            throw new WavelogError(I18n::t('wavelog.unreachable_detail', $lastError->getMessage()));
        }
        throw new WavelogError(I18n::t('wavelog.unreachable'));
    }

    private function candidatePrefixes(): array
    {
        return $this->apiPrefix !== null ? [$this->apiPrefix] : ['/index.php/api/v2', '/api/v2'];
    }

    /** @return array{0:string,1:?string} message and Wavelog error code */
    private function errorDetails(HttpResponse $response): array
    {
        $payload = json_decode($response->body, true);
        if (is_array($payload) && isset($payload['error']) && is_array($payload['error'])) {
            $error = $payload['error'];
            $code = is_string($error['code'] ?? null) ? $error['code'] : null;
            $required = $error['details']['required_scope'] ?? null;
            if ($code === 'insufficient_scope' && is_string($required) && preg_match('/^[a-z_]+:(read|write)$/', $required) === 1) {
                return [
                    I18n::t('wavelog.missing_scope', $required),
                    $code,
                ];
            }
            return [(string) ($error['message'] ?? I18n::t('wavelog.api_error', (string) ($code ?? ''))), $code];
        }
        return [I18n::t('wavelog.http_status', $response->status), null];
    }

    public function verifyLogin(string $username, string $password, ?float $timeout = null): ?array
    {
        $seconds = $timeout ?? 8.0;
        if ($seconds <= 0) {
            $seconds = 1.0;
        }
        $jar = tempnam(sys_get_temp_dir(), 'qslwl');
        if ($jar === false) {
            throw new WavelogError(I18n::t('wavelog.unreachable'));
        }
        try {
            $lastError = null;
            foreach (['/index.php', ''] as $prefix) {
                $loginUrl = $this->baseUrl . $prefix . '/user/login';
                try {
                    $page = $this->loginHop('GET', $loginUrl, null, $jar, $seconds);
                } catch (\Throwable $exc) {
                    $lastError = $exc;
                    continue;
                }
                if ($page['status'] === 404) {
                    continue;
                }
                if ($page['status'] < 200 || $page['status'] >= 400 || !str_contains($page['body'], 'user_password')) {
                    $lastError = new WavelogError(I18n::t('wavelog.http_status', $page['status']), $page['status']);
                    continue;
                }
                $fields = ['user_name' => $username, 'user_password' => $password] + $this->csrfFields($page['body']);
                $posted = $this->loginHop('POST', $loginUrl, $fields, $jar, $seconds);
                if ($this->loginRejected($posted)) {
                    return null;
                }
                if (!$this->loginAccepted($posted)) {
                    throw new WavelogError(I18n::t('auth.wavelog_identity'), $posted['status']);
                }
                $dashboard = $posted['location'] !== ''
                    ? $this->sameHostUrl($loginUrl, $posted['location'])
                    : $this->baseUrl . $prefix . '/dashboard';
                if ($dashboard === null) {
                    throw new WavelogError(I18n::t('wavelog.redirect', $posted['status']), $posted['status']);
                }
                $home = $this->loginHop('GET', $dashboard, null, $jar, $seconds);
                if ($home['status'] >= 300 && $home['status'] < 400 && $home['location'] !== '') {
                    $next = $this->sameHostUrl($dashboard, $home['location']);
                    if ($next === null) {
                        throw new WavelogError(I18n::t('wavelog.redirect', $home['status']), $home['status']);
                    }
                    $home = $this->loginHop('GET', $next, null, $jar, $seconds);
                }
                $identity = $this->identityFromDashboard($home['body'], $username);
                if ($identity === null) {
                    throw new WavelogError(I18n::t('auth.wavelog_identity'));
                }
                return $identity;
            }
            if ($lastError instanceof WavelogError) {
                throw $lastError;
            }
            throw new WavelogError(I18n::t('wavelog.unreachable_detail', $lastError?->getMessage() ?? ''));
        } finally {
            @unlink($jar);
        }
    }

    /** @return array{status:int,body:string,location:string} */
    private function loginHop(string $method, string $url, ?array $fields, string $jar, float $timeout): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException(I18n::t('http.start_failed'));
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_COOKIEJAR => $jar,
            CURLOPT_COOKIEFILE => $jar,
            CURLOPT_HTTPHEADER => ['Accept: text/html'],
        ]);
        if ($fields !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
        }
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $location = (string) (curl_getinfo($ch, CURLINFO_REDIRECT_URL) ?: '');
        $error = curl_error($ch);
        if ($body === false) {
            throw new \RuntimeException($error !== '' ? $error : I18n::t('http.request_failed'));
        }
        return ['status' => $status, 'body' => (string) $body, 'location' => $location];
    }

    /** @return array<string, string> */
    private function csrfFields(string $html): array
    {
        $fields = [];
        if (preg_match_all('/<input\b[^>]*>/i', $html, $inputs) !== false) {
            foreach ($inputs[0] as $input) {
                if (preg_match('/\bname="([^"]*csrf[^"]*)"/i', $input, $name) !== 1) {
                    continue;
                }
                if (preg_match('/\bvalue="([^"]*)"/', $input, $value) === 1) {
                    $fields[html_entity_decode($name[1], ENT_QUOTES)] = html_entity_decode($value[1], ENT_QUOTES);
                }
            }
        }
        return $fields;
    }

    /** @param array{status:int,body:string,location:string} $posted */
    private function loginAccepted(array $posted): bool
    {
        if ($posted['status'] < 300 || $posted['status'] >= 400 || $posted['location'] === '') {
            return false;
        }
        $path = (string) (parse_url($posted['location'], PHP_URL_PATH) ?? '');
        return str_contains($path, '/dashboard');
    }

    /** @param array{status:int,body:string,location:string} $posted */
    private function loginRejected(array $posted): bool
    {
        $path = (string) (parse_url($posted['location'], PHP_URL_PATH) ?? '');
        if ($posted['status'] >= 300 && $posted['status'] < 400 && str_contains($path, '/user/login')) {
            return true;
        }
        return $posted['status'] === 200 && str_contains($posted['body'], 'user_password');
    }

    private function sameHostUrl(string $from, string $location): ?string
    {
        if (!preg_match('#^https?://#i', $location)) {
            $parts = parse_url($from);
            if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
                return null;
            }
            $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
            $location = str_starts_with($location, '/') ? $origin . $location : $origin . '/' . $location;
        }
        return CurlHttpClient::mayFollowRedirect($from, $location) || $this->sameLoginHost($from, $location) ? $location : null;
    }

    private function sameLoginHost(string $from, string $to): bool
    {
        $a = parse_url($from);
        $b = parse_url($to);
        return is_array($a) && is_array($b) && isset($a['host'], $b['host'], $a['scheme'], $b['scheme'])
            && strcasecmp((string) $a['host'], (string) $b['host']) === 0
            && in_array(strtolower((string) $b['scheme']), ['http', 'https'], true);
    }

    /** @return array{user_id:int,callsign:string,username:string}|null */
    private function identityFromDashboard(string $html, string $username): ?array
    {
        if (preg_match('#/user/edit/(\d+)#', $html, $id) !== 1) {
            return null;
        }
        $callsign = '';
        if (preg_match('#class="callsign">\s*([A-Za-z0-9/._-]+)\s*<#', $html, $call) === 1) {
            $callsign = strtoupper($call[1]);
        }
        if ($callsign === '') {
            return null;
        }
        $name = $username;
        if (preg_match("/var userName = '([^']*)'/", $html, $user) === 1 && $user[1] !== '') {
            $name = html_entity_decode($user[1], ENT_QUOTES);
        }
        return ['user_id' => (int) $id[1], 'callsign' => $callsign, 'username' => $name];
    }
}
