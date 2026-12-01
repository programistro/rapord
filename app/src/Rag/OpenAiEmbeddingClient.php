<?php

declare(strict_types=1);

namespace Rapord\Rag;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * OpenAI-compatible embeddings (OpenRouter /api/v1/embeddings, OpenAI, Ollama /v1).
 *
 * `dimensions` keeps the stored vector size at 640, so the existing pgvector schema
 * and HNSW index stay valid. The model itself still has to stay the same for every
 * document and every query — changing EMBEDDING_MODEL requires documents:reindex.
 */
final class OpenAiEmbeddingClient implements EmbeddingClient
{
    private Client $http;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly string $modelName,
        private readonly int $dimensions = 640,
        private readonly float $timeout = 60.0,
        private readonly int $batchSize = 64,
    ) {
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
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

    public function dim(): int
    {
        return $this->dimensions;
    }

    /**
     * @return array<string, mixed>
     */
    public function health(): array
    {
        if ($this->apiKey === '') {
            return [
                'status' => 'error',
                'model' => $this->modelName,
                'dim' => $this->dimensions,
                'detail' => 'EMBEDDING_API_KEY пустой',
            ];
        }

        return [
            'status' => 'ok',
            'model' => $this->modelName,
            'dim' => $this->dimensions,
            'detail' => 'ключ задан; первый запрос проверит доступ к модели',
        ];
    }

    public function embed(array $texts): array
    {
        $vectors = [];
        foreach (array_chunk(array_values($texts), max(1, $this->batchSize)) as $batch) {
            foreach ($this->request($batch) as $vector) {
                $vectors[] = $vector;
            }
        }

        return $vectors;
    }

    public function embedQuery(string $query): array
    {
        $vectors = $this->embed([$query]);
        if ($vectors === []) {
            throw new EmbeddingException('embedding API returned no vector for the query');
        }

        return $vectors[0];
    }

    /**
     * @param list<string> $texts
     * @return list<list<float>>
     */
    private function request(array $texts): array
    {
        if ($texts === []) {
            return [];
        }
        $payload = [
            'model' => $this->modelName,
            'input' => $texts,
            'encoding_format' => 'float',
        ];
        if ($this->dimensions > 0) {
            $payload['dimensions'] = $this->dimensions;
        }

        try {
            $response = $this->http->post('embeddings', ['json' => $payload]);
        } catch (GuzzleException $exception) {
            throw new EmbeddingException('Не удалось связаться с embedding API: ' . $exception->getMessage());
        }

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        $data = json_decode($body, true);
        if ($status >= 400) {
            $detail = is_array($data) ? ($data['error']['message'] ?? $data['error'] ?? $body) : $body;
            throw new EmbeddingException(
                sprintf('embedding API HTTP %d: %s', $status, is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE)),
                $status,
            );
        }
        if (!is_array($data) || !is_array($data['data'] ?? null)) {
            throw new EmbeddingException('embedding API returned invalid JSON');
        }

        $byIndex = [];
        foreach ($data['data'] as $position => $item) {
            if (!is_array($item) || !is_array($item['embedding'] ?? null)) {
                throw new EmbeddingException('embedding API returned an item without a vector');
            }
            $index = is_numeric($item['index'] ?? null) ? (int) $item['index'] : $position;
            $byIndex[$index] = $item['embedding'];
        }
        ksort($byIndex);

        $vectors = [];
        foreach ($byIndex as $embedding) {
            if ($this->dimensions > 0 && count($embedding) !== $this->dimensions) {
                throw new EmbeddingException(sprintf(
                    'embedding API returned %d dimensions, expected %d (model %s)',
                    count($embedding),
                    $this->dimensions,
                    $this->modelName,
                ));
            }
            $vectors[] = array_map(static fn ($value): float => (float) $value, $embedding);
        }
        if (count($vectors) !== count($texts)) {
            throw new EmbeddingException(sprintf('embedding API returned %d vectors for %d texts', count($vectors), count($texts)));
        }

        return $vectors;
    }
}
