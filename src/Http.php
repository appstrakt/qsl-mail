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
    public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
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
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => $seconds,
            CURLOPT_HTTPHEADER => $headerLines,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $responseBody = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        if ($responseBody === false) {
            throw new \RuntimeException($error !== '' ? $error : 'HTTP-Anfrage fehlgeschlagen');
        }
        return new HttpResponse($status, (string) $responseBody);
    }
}
