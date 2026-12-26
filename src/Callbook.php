<?php
declare(strict_types=1);

namespace QslMail;

final class Callbook
{
    public const MAX_ATTEMPTS = 3;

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

    public static function findCallsignXmlText(string $xml, string $name): ?string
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
            if (strtolower($node->getName()) !== 'callsign') {
                continue;
            }
            foreach ($node->children() as $child) {
                if (strtolower($child->getName()) === $wanted) {
                    $text = trim((string) $child);
                    if ($text !== '') {
                        return $text;
                    }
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
    private ?float $timeout = null;

    public function __construct(
        private string $username,
        private string $password,
        private HttpClient $http = new CurlHttpClient(),
    ) {
    }

    public function setTimeout(?float $timeout): void
    {
        $this->timeout = $timeout;
    }

    public function lookupEmail(string $callsign): ?string
    {
        $contact = $this->lookupContact($callsign);
        return $contact['email'] ?? null;
    }

    /** @return array{email:?string,first_name:string,last_name:string}|null */
    public function lookupContact(string $callsign): ?array
    {
        $attempt = 0;
        while (true) {
            $attempt++;
            $session = $this->session ?? $this->login();
            $result = $this->lookup($session, $callsign);
            if ($result !== false) {
                return $result;
            }
            $this->session = null;
            if ($attempt >= Callbook::MAX_ATTEMPTS) {
                throw new \RuntimeException('QRZ-Abfrage nach mehreren Versuchen abgebrochen');
            }
        }
    }

    private function login(): string
    {
        $url = self::LOGIN_URL . '?username=' . rawurlencode($this->username)
            . '&password=' . rawurlencode($this->password) . '&agent=qsl-mail';
        $response = $this->http->request('GET', $url, timeout: $this->timeout);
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

    /** @return array{email:?string,first_name:string,last_name:string}|null|false false means the session timed out and the lookup should be retried */
    private function lookup(string $session, string $callsign): array|null|false
    {
        $url = self::LOGIN_URL . '?s=' . rawurlencode($session) . '&callsign=' . rawurlencode($callsign);
        $response = $this->http->request('GET', $url, timeout: $this->timeout);
        if ($response->status >= 400) {
            throw new \RuntimeException('QRZ-Abfrage fehlgeschlagen');
        }
        $error = Callbook::findXmlText($response->body, 'Error');
        if ($error !== null && str_contains(strtolower($error), 'timeout')) {
            return false;
        }
        if ($error !== null && str_contains(strtolower($error), 'not found')) {
            return null;
        }
        $email = Callbook::findCallsignXmlText($response->body, 'email') ?? Callbook::findXmlText($response->body, 'email');
        $firstName = Callbook::findCallsignXmlText($response->body, 'fname') ?? '';
        $lastName = Callbook::findCallsignXmlText($response->body, 'name') ?? '';
        return [
            'email' => $email,
            'first_name' => $firstName,
            'last_name' => $lastName,
        ];
    }
}

final class HamQthClient
{
    private const XML_URL = 'https://www.hamqth.com/xml.php';
    private ?string $session = null;
    private ?float $timeout = null;

    public function __construct(
        private string $username,
        private string $password,
        private HttpClient $http = new CurlHttpClient(),
    ) {
    }

    public function setTimeout(?float $timeout): void
    {
        $this->timeout = $timeout;
    }

    public function lookupEmail(string $callsign): ?string
    {
        $attempt = 0;
        while (true) {
            $attempt++;
            $session = $this->session ?? $this->login();
            $result = $this->lookup($session, $callsign);
            if ($result !== false) {
                return $result;
            }
            $this->session = null;
            if ($attempt >= Callbook::MAX_ATTEMPTS) {
                throw new \RuntimeException('HamQTH-Abfrage nach mehreren Versuchen abgebrochen');
            }
        }
    }

    private function login(): string
    {
        $url = self::XML_URL . '?u=' . rawurlencode($this->username) . '&p=' . rawurlencode($this->password);
        $response = $this->http->request('GET', $url, timeout: $this->timeout);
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

    /** @return string|null|false false means the session is invalid and the lookup should be retried */
    private function lookup(string $session, string $callsign): string|null|false
    {
        $url = self::XML_URL . '?id=' . rawurlencode($session)
            . '&callsign=' . rawurlencode($callsign) . '&prg=qsl-mail';
        $response = $this->http->request('GET', $url, timeout: $this->timeout);
        if ($response->status >= 400) {
            throw new \RuntimeException('HamQTH-Abfrage fehlgeschlagen');
        }
        $error = Callbook::findXmlText($response->body, 'error');
        if ($error !== null && str_contains(strtolower($error), 'session')) {
            return false;
        }
        if ($error !== null && (str_contains(strtolower($error), 'not found') || str_contains(strtolower($error), 'callsign'))) {
            return null;
        }
        return Callbook::findXmlText($response->body, 'email');
    }
}
