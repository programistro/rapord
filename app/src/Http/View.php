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

        return (new Response($html))->header(
            'Content-Security-Policy',
            "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
        );
    }

    public function version(): string
    {
        $file = $this->assetsPath . '/app.css';
        $mtime = is_file($file) ? filemtime($file) : 0;

        return (string) $mtime;
    }
}
