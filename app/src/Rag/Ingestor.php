<?php

declare(strict_types=1);

namespace Rapord\Rag;

/**
 * Turns an uploaded file into searchable chunks: ml /extract -> ml /embed -> pgvector.
 *
 * Embedding is done in batches of 8 (~5 s per batch on CPU) so a 200-page PDF takes
 * minutes rather than hours; the document stays `processing` until the last batch lands.
 */
final class Ingestor
{
    public function __construct(
        private readonly Library $library,
        private readonly MlClient $ml,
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

            $stored = [];
            foreach (array_chunk($chunks, 8) as $batch) {
                $embeddings = $this->ml->embed(array_map(static fn (array $chunk): string => $chunk['text'], $batch), count($batch));
                foreach ($batch as $offset => $chunk) {
                    $stored[] = [
                        'index' => count($stored),
                        'heading' => $chunk['path'],
                        'page' => $chunk['page'],
                        'content' => $chunk['text'],
                        'embedding' => $embeddings[$offset],
                    ];
                }
            }

            $pages = array_values(array_filter(array_map(static fn (array $chunk) => $chunk['page'], $chunks), static fn ($page) => $page !== null));
            $this->library->replaceChunks($documentId, $stored);
            $this->library->setDocumentStatus($documentId, 'ready', [
                'ocr_used' => $extracted['ocr_used'],
                'pages' => $pages === [] ? null : max($pages),
            ]);
        } catch (MlException $exception) {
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
