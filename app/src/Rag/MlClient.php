<?php

declare(strict_types=1);

namespace Rapord\Rag;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\MultipartStream;
use GuzzleHttp\Psr7\Utils;

/**
 * Client for the Python `ml` service (PDF/DOCX extraction).
 *
 * Embeddings are no longer produced here — they come from an embedding API.
 */
final class MlClient implements ExtractorClient
{
    private Client $http;

    public function __construct(private readonly string $baseUrl, private readonly string $token, private readonly float $timeout = 180.0)
    {
        $this->http = new Client([
            'base_uri' => rtrim($baseUrl, '/') . '/',
            'timeout' => $timeout,
            'http_errors' => false,
            'headers' => $token !== '' ? ['X-ML-Token' => $token] : [],
        ]);
    }

    /**
     * @param list<string> $texts
     * @return list<list<float>>
     */
    public function embed(array $texts, int $batchSize = 8): array
    {
        $response = $this->http->post('embed', [
            'json' => ['texts' => array_values($texts), 'batch_size' => $batchSize],
        ]);

        return $this->decode($response, 'embed')['embeddings'];
    }

    /**
     * @return list<float>
     */
    public function embedQuery(string $query): array
    {
        $response = $this->http->post('embed-query', ['json' => ['texts' => [$query]]]);

        return $this->decode($response, 'embed-query')['embeddings'][0];
    }

    /**
     * @return array{chunks: list<array{index:int, path:string, page:?int, text:string, tokens:int}>, ocr_used: bool, warnings: list<string>}
     */
    public function extract(string $absolutePath, string $filename, string $mimeType): array
    {
        $body = new MultipartStream([
            ['name' => 'filename', 'contents' => $filename],
            ['name' => 'content_type', 'contents' => $mimeType],
            [
                'name' => 'file',
                'contents' => Utils::tryFopen($absolutePath, 'rb'),
                'filename' => $filename,
                'headers' => ['Content-Type' => $mimeType],
            ],
        ]);
        $response = $this->http->post('extract', [
            'body' => $body,
            'headers' => [
                'Content-Type' => 'multipart/form-data; boundary=' . $body->getBoundary(),
                'Expect' => '',
            ],
        ]);
        $data = $this->decode($response, 'extract');

        return [
            'chunks' => array_map(static fn (array $chunk): array => [
                'index' => (int) $chunk['index'],
                'path' => (string) $chunk['path'],
                'page' => isset($chunk['page']) ? (int) $chunk['page'] : null,
                'text' => (string) $chunk['text'],
                'tokens' => (int) ($chunk['tokens'] ?? 0),
            ], $data['chunks'] ?? []),
            'ocr_used' => (bool) ($data['ocr_used'] ?? false),
            'warnings' => array_values(array_map('strval', $data['warnings'] ?? [])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function health(): array
    {
        try {
            $response = $this->http->get('healthz');

            return $this->decode($response, 'healthz');
        } catch (\Throwable $exception) {
            return ['status' => 'unreachable', 'detail' => $exception->getMessage()];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(\Psr\Http\Message\ResponseInterface $response, string $operation): array
    {
        $body = (string) $response->getBody();
        $data = json_decode($body, true);
        if ($response->getStatusCode() >= 400) {
            $detail = is_array($data) ? ($data['detail'] ?? $body) : $body;
            throw new MlException(
                sprintf('ml %s failed with HTTP %d: %s', $operation, $response->getStatusCode(), is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE)),
                $response->getStatusCode(),
            );
        }
        if (!is_array($data)) {
            throw new MlException('ml ' . $operation . ' returned invalid JSON');
        }

        return $data;
    }
}
