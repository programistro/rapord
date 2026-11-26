<?php

declare(strict_types=1);

namespace Rapord\Core;

/**
 * Session storage for the admin cookie and flash messages.
 *
 * `CookieStore` keeps state in the process (tests, CLI); `NativeStore` wraps PHP sessions.
 */
final class Session
{
    /** @var array<string, mixed> */
    private array $data = [];

    /**
     * @var callable(): void
     */
    private $regenerator;

    /**
     * @param array<string, mixed> $data
     */
    private function __construct(array $data, private readonly bool $native, ?callable $regenerator = null)
    {
        $this->data = $data;
        $this->regenerator = $regenerator ?? static function (): void {
        };
    }

    public static function native(int $ttl = 43_200, bool $secure = false, ?string $savePath = null): self
    {
        if (session_status() === PHP_SESSION_NONE) {
            // The php:*-cli image ships without session.save_path; left at "no value"
            // sessions silently fail to persist and every request looks logged out.
            if ($savePath !== null) {
                if (!is_dir($savePath)) {
                    @mkdir($savePath, 0770, true);
                }
                // session_save_path() emits "headers already sent" before output; set the
                // INI value instead, which is in time and keeps the cookie/session path.
                ini_set('session.save_path', $savePath);
            }
            session_set_cookie_params([
                'lifetime' => $ttl,
                'path' => '/',
                'httponly' => true,
                'secure' => $secure,
                'samesite' => 'Lax',
            ]);
            session_name('rapord_admin');
            session_start();
        }
        $_SESSION['_expires'] ??= time() + $ttl;

        return new self($_SESSION, true, static function (): void {
            if (!headers_sent()) {
                session_regenerate_id(true);
            }
        });
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function memory(array $data = []): self
    {
        return new self($data, false);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function put(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
        if ($this->native) {
            // $this->data aliases $_SESSION only by constructor reference, not after
            // `$_SESSION = []` elsewhere; write through to the live superglobal too.
            $_SESSION[$key] = $value;
        }
    }

    public function forget(string $key): void
    {
        unset($this->data[$key], $_SESSION[$key]);
    }

    public function flash(string $key, mixed $value): void
    {
        $this->data['_flash'][$key] = $value;
        if ($this->native) {
            $_SESSION['_flash'] = $this->data['_flash'];
        }
    }

    public function pullFlash(string $key, mixed $default = null): mixed
    {
        $value = $this->data['_flash'][$key] ?? $default;
        unset($this->data['_flash'][$key], $_SESSION['_flash'][$key]);

        return $value;
    }

    public function regenerate(): void
    {
        ($this->regenerator)();
    }

    public function destroy(): void
    {
        $this->data = [];
        if ($this->native) {
            session_destroy();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function allFlash(): array
    {
        $flash = $this->data['_flash'] ?? [];
        unset($this->data['_flash']);

        return is_array($flash) ? $flash : [];
    }
}
