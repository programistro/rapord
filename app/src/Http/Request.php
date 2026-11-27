<?php

declare(strict_types=1);

namespace Rapord\Http;

final class Request
{
    /** @var string|resource|null raw request body (JSON, multipart is in $files) */
    public mixed $body = null;

    /**
     * @param array<string, string> $headers normalized lower-case header names
     * @param array<string, mixed> $files
     */
    public static function raw(): string
    {
        $contents = file_get_contents('php://input');

        return $contents === false ? '' : $contents;
    }

    /**
     * @param array<string, string> $headers normalized lower-case header names
     * @param array<string, mixed> $files
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        private readonly array $query = [],
        private readonly array $post = [],
        public readonly array $files = [],
        public readonly array $headers = [],
        private readonly array $cookies = [],
        private readonly ?string $remoteAddress = null,
        ?string $body = null,
    ) {
        $this->body = $body;
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        if (isset($_SERVER['CONTENT_LENGTH'])) {
            $headers['content-length'] = (string) $_SERVER['CONTENT_LENGTH'];
        }
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';

        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            rawurldecode($path),
            $_GET,
            $_POST,
            $_FILES,
            $headers,
            $_COOKIE,
            $_SERVER['REMOTE_ADDR'] ?? null,
            self::raw(),
        );
    }

    public function input(string $key, ?string $default = null): ?string
    {
        $value = $this->post[$key] ?? $this->query[$key] ?? null;

        return is_scalar($value) ? trim((string) $value) : $default;
    }

    /**
     * @return list<string>
     */
    public function postKeys(): array
    {
        return array_keys($this->post);
    }

    /**
     * Repeated form fields / checkboxes (`document_ids[]`).
     *
     * @return list<string>
     */
    public function inputList(string $key): array
    {
        $value = $this->post[$key] ?? $this->query[$key] ?? [];
        if (is_string($value)) {
            $value = preg_split('/[,\s]+/', $value) ?: [];
        }
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(static fn ($item): string => is_scalar($item) ? trim((string) $item) : '', $value), static fn (string $item): bool => $item !== ''));
    }

    public function inputString(string $key, string $default = ''): string
    {
        return $this->input($key, $default) ?? $default;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function cookie(string $name): ?string
    {
        $value = $this->cookies[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    public function isJson(): bool
    {
        return str_contains(strtolower($this->header('content-type') ?? ''), 'application/json');
    }

    /**
     * @return array<string, mixed>|null null when the body is not valid JSON
     */
    public function json(): ?array
    {
        $data = json_decode(is_string($this->body) ? $this->body : '', true);

        return is_array($data) ? $data : null;
    }

    public function remoteAddress(): string
    {
        // Behind nginx the real client is X-Forwarded-For; take the first hop only.
        $forwarded = $this->header('x-forwarded-for');
        if ($forwarded !== null && $forwarded !== '') {
            return trim(explode(',', $forwarded)[0]);
        }

        return $this->remoteAddress ?? 'unknown';
    }

    public function isSecure(): bool
    {
        return strtolower($this->header('x-forwarded-proto') ?? '') === 'https' || $this->header('https') === 'on';
    }

    /**
     * Public base URL derived from the incoming request, so links work on any host
     * (localhost, a LAN IP or a real domain) without editing APP_URL in the code.
     */
    public function baseUrl(): string
    {
        $host = $this->header('x-forwarded-host') ?? $this->header('host') ?? '';
        $host = trim(explode(',', $host)[0]);
        if ($host === '' || !preg_match('/^[A-Za-z0-9.\-]+(:[0-9]+)?$/', $host)) {
            return '';
        }
        $proto = strtolower(trim(explode(',', $this->header('x-forwarded-proto') ?? '')[0]));
        $scheme = $proto === 'https' || $this->isSecure() ? 'https' : 'http';

        return $scheme . '://' . $host;
    }
}
