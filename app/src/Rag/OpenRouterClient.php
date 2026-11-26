<?php

declare(strict_types=1);

namespace Rapord\Rag;

use GuzzleHttp\Client;

/**
 * OpenAI-compatible chat completions (OpenRouter, LM Studio, Ollama's /v1).
 *
 * One model, no fallback: a free `:free` model can be rate limited, so the error is
 * surfaced to the user as "model unavailable" instead of silently switching models.
 */
final class OpenRouterClient implements ChatClient
{
    private Client $http;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly string $modelName,
        private readonly int $maxTokens = 1200,
        private readonly float $timeout = 90.0,
        private readonly int $maxTokensCap = 1200,
    ) {
        $headers = ['Content-Type' => 'application/json'];
        if ($apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $apiKey;
        }
        if (str_contains($baseUrl, 'openrouter.ai')) {
            $headers['HTTP-Referer'] = 'https://localhost';
            $headers['X-Title'] = 'rapord';
        }
        $this->http = new Client([
            'base_uri' => rtrim($baseUrl, '/') . '/',
            'timeout' => $timeout,
            'http_errors' => false,
            'headers' => $headers,
        ]);
    }

    public function model(): string
    {
        return $this->modelName;
    }

    public function complete(array $messages, ?int $maxTokens = null): array
    {
        if ($this->apiKey === '') {
            throw new LlmException('LLM_API_KEY не задан: впишите ключ OpenRouter в .env и перезапустите web/worker.');
        }
        $response = $this->http->post('chat/completions', [
            'json' => [
                'model' => $this->modelName,
                'messages' => $messages,
                'temperature' => 0.2,
                'max_tokens' => max(32, min($maxTokens ?? $this->maxTokens, $this->maxTokensCap)),
            ],
        ]);
        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        $data = json_decode($body, true);

        if ($status >= 400) {
            $detail = is_array($data) ? ($data['error']['message'] ?? $data['error'] ?? $body) : $body;
            if ($status === 429) {
                throw new LlmException('Модель временно перегружена (лимит бесплатных запросов). Попробуйте через минуту.');
            }
            throw new LlmException(sprintf('LLM HTTP %d: %s', $status, is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE)));
        }
        $content = $data['choices'][0]['message']['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            throw new LlmException('Модель вернула пустой ответ');
        }

        return [
            'content' => trim($content),
            'model' => (string) ($data['model'] ?? $this->modelName),
        ];
    }
}
