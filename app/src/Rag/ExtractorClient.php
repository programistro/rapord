<?php

declare(strict_types=1);

namespace Rapord\Rag;

/**
 * Contract used by Ingestor. Two implementations: MlClient (Python service via HTTP)
 * and LocalExtractionClient (pure PHP, for shared hosting without Python).
 */
interface ExtractorClient
{
    /**
     * @return array{chunks: list<array{index:int, path:string, page:?int, text:string, tokens:int}>, ocr_used: bool, warnings: list<string>}
     */
    public function extract(string $absolutePath, string $filename, string $mimeType): array;

    /**
     * @return array<string, mixed>
     */
    public function health(): array;
}
