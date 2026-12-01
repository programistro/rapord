<?php

declare(strict_types=1);

namespace Rapord\Rag;

/**
 * Turns an uploaded file into searchable chunks: extractor -> embedding API -> pgvector.
 *
 * The extractor is either the Python service or the pure-PHP LocalExtractionClient,
 * depending on what the host allows. Vectors come from the embedding API so the server
 * never has to load a local model into RAM.
 */
final class Ingestor
{
    public function __construct(
        private readonly Library $library,
        private readonly ExtractorClient $ml,
        private readonly EmbeddingClient $embeddings,
        private readonly string $storagePath,
    ) {
    }

    public function process(string $documentId): void
    {
        $document = $this->library->findDocument($documentId);
        if ($document === null) {
            throw new \RuntimeException('document not found');
        }
        $path = $this->storagePath . '/' . $document->stored_name;
        if (!is_file($path)) {
            if (in_array($document->status, ['processing', 'ready'], true)) {
                throw new \RuntimeException('uploaded file is missing on disk');
            }
            $this->library->setDocumentStatus($documentId, 'failed', [
                'error' => 'Файл не сохранился на сервере — загрузите его ещё раз.',
            ]);

            return;
        }

        $this->library->setDocumentStatus($documentId, 'processing');
        try {
            $extracted = $this->ml->extract($path, $document->original_name, $document->mime_type);
            $chunks = $extracted['chunks'];
            if ($chunks === []) {
                $this->library->setDocumentStatus($documentId, 'failed', [
                    'error' => 'В файле не найден текст (возможно, это скан без распознавания)',
                    'ocr_used' => $extracted['ocr_used'],
                ]);

                return;
            }

            $vectors = $this->embeddings->embed(array_map(static fn (array $chunk): string => $chunk['text'], $chunks));
            $stored = [];
            foreach ($chunks as $offset => $chunk) {
                $stored[] = [
                    'index' => count($stored),
                    'heading' => $chunk['path'],
                    'page' => $chunk['page'],
                    'content' => $chunk['text'],
                    'embedding' => $vectors[$offset],
                ];
            }

            $pages = array_values(array_filter(array_map(static fn (array $chunk) => $chunk['page'], $chunks), static fn ($page) => $page !== null));
            $this->library->replaceChunks($documentId, $stored);
            $this->library->setDocumentStatus($documentId, 'ready', [
                'ocr_used' => $extracted['ocr_used'],
                'pages' => $pages === [] ? null : max($pages),
            ]);
        } catch (MlException|EmbeddingException $exception) {
            $this->library->setDocumentStatus($documentId, 'failed', ['error' => $exception->getMessage()]);
            if ($exception->isRetryable()) {
                throw $exception;
            }
        } catch (\Throwable $exception) {
            $this->library->setDocumentStatus($documentId, 'failed', ['error' => mb_substr($exception->getMessage(), 0, 500)]);
            throw $exception;
        }
    }
}
