<?php

declare(strict_types=1);

namespace Rapord\Rag;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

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
        private readonly bool $reasoning = false,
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

    public function health(): array
    {
        if ($this->apiKey === '') {
            return ['status' => 'error', 'model' => $this->modelName, 'detail' => 'LLM_API_KEY пустой'];
        }

        return ['status' => 'ok', 'model' => $this->modelName, 'detail' => 'ключ записан; первый вопрос проверит модель'];
    }

    public function complete(array $messages, ?int $maxTokens = null): array
    {
        if ($this->apiKey === '') {
            throw new LlmException('LLM_API_KEY не задан: впишите ключ OpenRouter в .env и перезапустите web/worker.', ['configured' => false]);
        }
        $limit = max(64, min($maxTokens ?? $this->maxTokens, $this->maxTokensCap));
        $request = [
            'model' => $this->modelName,
            'messages' => $messages,
            'temperature' => 0.2,
            'max_tokens' => $limit,
        ];
        if (!$this->reasoning) {
            // OpenRouter: a reasoning model spends the same max_tokens on an invisible
            // monologue; on a RAG question it can use all of them and return no text.
            $request['reasoning'] = ['enabled' => false];
        }
        try {
            $response = $this->http->post('chat/completions', ['json' => $request]);
        } catch (GuzzleException $exception) {
            throw new LlmException('Не удалось связаться с LLM: ' . $exception->getMessage(), ['model' => $this->modelName]);
        }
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
        $choice = is_array($data) ? ($data['choices'][0] ?? []) : [];
        $content = $choice['message']['content'] ?? null;
        $reasoningTokens = (int) ($data['usage']['completion_tokens_details']['reasoning_tokens'] ?? 0);
        $completionTokens = (int) ($data['usage']['completion_tokens'] ?? 0);
        $finish = (string) ($choice['finish_reason'] ?? '');
        $model = (string) ($data['model'] ?? $this->modelName);
        $diagnostics = [
            'model' => $model,
            'finish_reason' => $finish !== '' ? $finish : null,
            'completion_tokens' => $completionTokens,
            'reasoning_tokens' => $reasoningTokens,
            'requested_max_tokens' => $limit,
        ];

        if ($finish === 'length') {
            throw new LlmException(sprintf(
                'Модель «%s» не уложилась в лимит %d токенов (из них рассуждения: %d). %s',
                $model,
                $limit,
                $reasoningTokens,
                $reasoningTokens > 0
                    ? 'Задайте LLM_REASONING=0 в .env или выберите не-reasoning модель.'
                    : 'Увеличьте LLM_MAX_TOKENS в .env.',
            ), $diagnostics);
        }
        if (!is_string($content) || trim($content) === '') {
            throw new LlmException(sprintf('Модель «%s» вернула пустой ответ (finish_reason: %s).', $model, $finish !== '' ? $finish : '—'), $diagnostics);
        }

        return [
            'content' => trim($content),
            'model' => $model,
        ];
    }
}
