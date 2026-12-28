<?php
declare(strict_types=1);

namespace QslMail;

final class HttpResponse
{
    public function __construct(
        public int $status,
        public string $body,
    ) {
    }
}

interface HttpClient
{
    public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse;
}

final class CurlHttpClient implements HttpClient
{
    public const MAX_REDIRECTS = 5;

    /**
     * Redirects are followed by hand. With an API token in Authorization or X-API-Key only on the
     * same host (http may become https, never the reverse), because curl would forward custom headers
     * to any host a redirect points to; other redirects then come back as 3xx response.
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
    {
        $method = strtoupper($method);
        $lowerHeaders = array_change_key_case($headers, CASE_LOWER);
        $carriesToken = isset($lowerHeaders['authorization']) || isset($lowerHeaders['x-api-key']);
        for ($hop = 0; ; $hop++) {
            [$response, $location] = $this->send($method, $url, $headers, $body, $timeout);
            if ($response->status < 300 || $response->status >= 400 || $location === '' || $hop >= self::MAX_REDIRECTS
                || ($carriesToken && !self::mayFollowRedirect($url, $location))) {
                return $response;
            }
            if ($response->status === 303 || ($method === 'POST' && in_array($response->status, [301, 302], true))) {
                $method = 'GET';
                $body = null;
            }
            $url = $location;
        }
    }

    public static function mayFollowRedirect(string $from, string $to): bool
    {
        $a = parse_url($from);
        $b = parse_url($to);
        if (!is_array($a) || !is_array($b) || !isset($a['host'], $b['host'], $a['scheme'], $b['scheme'])) {
            return false;
        }
        $fromScheme = strtolower($a['scheme']);
        $toScheme = strtolower($b['scheme']);
        if (strcasecmp($a['host'], $b['host']) !== 0 || !in_array($toScheme, ['http', 'https'], true)) {
            return false;
        }
        if ($toScheme !== $fromScheme && !($fromScheme === 'http' && $toScheme === 'https')) {
            return false;
        }
        $defaultPort = static fn(string $scheme): int => $scheme === 'https' ? 443 : 80;
        $fromPort = (int) ($a['port'] ?? $defaultPort($fromScheme));
        $toPort = (int) ($b['port'] ?? $defaultPort($toScheme));
        return $toScheme === $fromScheme ? $fromPort === $toPort : !isset($a['port']) && !isset($b['port']);
    }

    /** @return array{0:HttpResponse,1:string} response and redirect target ('' if none) */
    private function send(string $method, string $url, array $headers, ?string $body, ?float $timeout): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('HTTP-Client konnte nicht gestartet werden');
        }
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        $seconds = $timeout ?? 20.0;
        if ($seconds <= 0) {
            $seconds = 1.0;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $seconds,
            CURLOPT_HTTPHEADER => $headerLines,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $responseBody = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $location = (string) (curl_getinfo($ch, CURLINFO_REDIRECT_URL) ?: '');
        $error = curl_error($ch);
        if ($responseBody === false) {
            throw new \RuntimeException($error !== '' ? $error : 'HTTP-Anfrage fehlgeschlagen');
        }
        return [new HttpResponse($status, (string) $responseBody), $location];
    }
}
