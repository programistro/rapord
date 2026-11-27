<?php

declare(strict_types=1);

namespace Rapord\Http;

use Rapord\Rag\LlmException;

/**
 * Shared authentication and error helpers for the admin and chat controllers.
 */
abstract class Controller
{
    protected function failurePage(string $title, string $message, int $status = 500): Response
    {
        return (new Response(sprintf(
            '<!doctype html><html lang="ru"><meta charset="utf-8"><title>%1$s · rapord</title>'
            . '<body style="font:16px system-ui;margin:3rem auto;max-width:40rem;line-height:1.5">'
            . '<h1>%1$s</h1><p>%2$s</p></body></html>',
            htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        ), $status))->header('Content-Type', 'text/html; charset=utf-8')->header('Cache-Control', 'no-store');
    }

    /**
     * @param array<string, mixed> $meta
     */
    protected function llmFailure(LlmException $exception, array $meta = []): Response
    {
        return Response::json([
            'error' => $exception->getMessage(),
            'diagnostics' => $exception->diagnostics,
        ] + $meta, 502);
    }
}
