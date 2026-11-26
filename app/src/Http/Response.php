<?php

declare(strict_types=1);

namespace Rapord\Http;

final class Response
{
    /** @var array<string, string> */
    private array $headers = [];

    public function __construct(
        private readonly string $body = '',
        private readonly int $status = 200,
        private readonly string $contentType = 'text/html; charset=UTF-8',
    ) {
    }

    public static function json(mixed $data, int $status = 200): self
    {
        $response = new self(
            (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
            $status,
            'application/json; charset=UTF-8',
        );

        return $response->header('Cache-Control', 'no-store');
    }

    public static function redirect(string $location, int $status = 303): self
    {
        return (new self('', $status))->header('Location', $location);
    }

    public function header(string $name, string $value): self
    {
        $this->headers[$name] = $value;

        return $this;
    }

    public function status(): int
    {
        return $this->status;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers + [
            'Content-Type' => $this->contentType,
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
            'X-Frame-Options' => 'DENY',
        ];
    }

    public function body(): string
    {
        return $this->body;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers() as $name => $value) {
                header($name . ': ' . $value);
            }
        }
        echo $this->body;
    }
}
