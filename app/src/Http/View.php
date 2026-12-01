<?php

declare(strict_types=1);

namespace Rapord\Http;

final class View
{
    public function __construct(private readonly string $viewsPath, private readonly string $assetsPath = 'assets')
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = []): Response
    {
        $file = $this->viewsPath . '/' . $template . '.php';
        $html = (function () use ($file, $data, $template): string {
            extract($data, EXTR_SKIP);
            ob_start();
            require $file;

            return (string) ob_get_clean();
        })();

        // Polling (LIVE_MODE=poll) uses same-origin /admin/snapshot and needs no extra
        // origin. WebSocket mode (Docker/Plus) may sit on another host/port, so its
        // origin must be listed explicitly or the browser blocks the connection.
        $connectSrc = "'self'";
        $wsUrl = $data['ws_url'] ?? '';
        if (is_string($wsUrl) && $wsUrl !== '') {
            $parts = parse_url($wsUrl);
            if ($parts !== false && isset($parts['scheme'], $parts['host'])) {
                $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
                $connectSrc .= ' ' . $origin;
            }
        }

        return (new Response($html))->header(
            'Content-Security-Policy',
            "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; connect-src " . $connectSrc . "; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
        );
    }

    public function version(): string
    {
        $file = $this->assetsPath . '/app.css';
        $mtime = is_file($file) ? filemtime($file) : 0;

        return (string) $mtime;
    }
}
