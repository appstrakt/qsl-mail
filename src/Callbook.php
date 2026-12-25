<?php
declare(strict_types=1);

namespace QslMail;

final class Callbook
{
    public static function findXmlText(string $xml, string $name): ?string
    {
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($doc === false) {
            return null;
        }
        $wanted = strtolower($name);
        $nodes = $doc->xpath('//*') ?: [];
        foreach ($nodes as $node) {
            if (strtolower($node->getName()) === $wanted) {
                $text = trim((string) $node);
                if ($text !== '') {
                    return $text;
                }
            }
        }
        return null;
    }
}

final class QrzClient
{
    private const LOGIN_URL = 'https://xmldata.qrz.com/xml/current/';
    private ?string $session = null;

    public function __construct(
        private string $username,
        private string $password,
        private HttpClient $http = new CurlHttpClient(),
    ) {
    }

    public function lookupEmail(string $callsign): ?string
    {
        $session = $this->session ?? $this->login();
        return $this->lookup($session, $callsign);
    }

    private function login(): string
    {
        $url = self::LOGIN_URL . '?username=' . rawurlencode($this->username)
            . '&password=' . rawurlencode($this->password) . '&agent=qsl-mail';
        $response = $this->http->request('GET', $url);
        if ($response->status >= 400) {
            throw new \RuntimeException('QRZ-Anmeldung fehlgeschlagen');
        }
        $key = Callbook::findXmlText($response->body, 'Key');
        if ($key === null) {
            throw new \RuntimeException(Callbook::findXmlText($response->body, 'Error') ?: 'QRZ-Anmeldung fehlgeschlagen');
        }
        $this->session = $key;
        return $key;
    }

    private function lookup(string $session, string $callsign): ?string
    {
        $url = self::LOGIN_URL . '?s=' . rawurlencode($session) . '&callsign=' . rawurlencode($callsign);
        $response = $this->http->request('GET', $url);
        if ($response->status >= 400) {
            throw new \RuntimeException('QRZ-Abfrage fehlgeschlagen');
        }
        $error = Callbook::findXmlText($response->body, 'Error');
        if ($error !== null && str_contains(strtolower($error), 'timeout')) {
            $this->session = null;
            return $this->lookup($this->login(), $callsign);
        }
        if ($error !== null && str_contains(strtolower($error), 'not found')) {
            return null;
        }
        return Callbook::findXmlText($response->body, 'email');
    }
}

final class HamQthClient
{
    private const XML_URL = 'https://www.hamqth.com/xml.php';
    private ?string $session = null;

    public function __construct(
        private string $username,
        private string $password,
        private HttpClient $http = new CurlHttpClient(),
    ) {
    }

    public function lookupEmail(string $callsign): ?string
    {
        $session = $this->session ?? $this->login();
        return $this->lookup($session, $callsign);
    }

    private function login(): string
    {
        $url = self::XML_URL . '?u=' . rawurlencode($this->username) . '&p=' . rawurlencode($this->password);
        $response = $this->http->request('GET', $url);
        if ($response->status >= 400) {
            throw new \RuntimeException('HamQTH-Anmeldung fehlgeschlagen');
        }
        $session = Callbook::findXmlText($response->body, 'session_id');
        if ($session === null) {
            throw new \RuntimeException(Callbook::findXmlText($response->body, 'error') ?: 'HamQTH-Anmeldung fehlgeschlagen');
        }
        $this->session = $session;
        return $session;
    }

    private function lookup(string $session, string $callsign): ?string
    {
        $url = self::XML_URL . '?id=' . rawurlencode($session)
            . '&callsign=' . rawurlencode($callsign) . '&prg=qsl-mail';
        $response = $this->http->request('GET', $url);
        if ($response->status >= 400) {
            throw new \RuntimeException('HamQTH-Abfrage fehlgeschlagen');
        }
        $error = Callbook::findXmlText($response->body, 'error');
        if ($error !== null && str_contains(strtolower($error), 'session')) {
            $this->session = null;
            return $this->lookup($this->login(), $callsign);
        }
        if ($error !== null && (str_contains(strtolower($error), 'not found') || str_contains(strtolower($error), 'callsign'))) {
            return null;
        }
        return Callbook::findXmlText($response->body, 'email');
    }
}
