<?php
declare(strict_types=1);

namespace QslMail;

final class Response
{
    /** @var list<string> Set-Cookie header values */
    public array $cookies = [];
    /** Temporary file sent instead of $body and deleted afterwards. */
    public ?string $tempFile = null;

    public function __construct(
        public int $status = 200,
        public string $body = '',
        public array $headers = [],
    ) {
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($status, $body, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public static function redirect(string $location): self
    {
        return new self(303, '', ['Location' => $location]);
    }

    public static function bytes(string $body, string $type, int $status = 200): self
    {
        return new self($status, $body, ['Content-Type' => $type]);
    }

    public function withCookie(string $setCookie): self
    {
        $this->cookies[] = $setCookie;
        return $this;
    }

    public function emit(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        foreach ($this->cookies as $cookie) {
            header('Set-Cookie: ' . $cookie, false);
        }
        if ($this->tempFile !== null) {
            while (ob_get_level() > 0 && @ob_end_clean()) {
            }
            ignore_user_abort(true);
            readfile($this->tempFile);
            @unlink($this->tempFile);
            return;
        }
        echo $this->body;
    }
}
