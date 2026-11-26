<?php

declare(strict_types=1);

namespace Rapord\Rag;

final class FoundChunk
{
    public function __construct(
        public readonly int $id,
        public readonly string $documentId,
        public readonly string $documentName,
        public readonly int $chunkIndex,
        public readonly string $heading,
        public readonly ?int $page,
        public readonly string $content,
        public readonly float $score,
    ) {
    }

    /**
     * Payload shown to the user under the answer (no embeddings, no internal ids).
     *
     * @return array<string, mixed>
     */
    public function toSource(int $position): array
    {
        return [
            'n' => $position,
            'document_id' => $this->documentId,
            'document' => $this->documentName,
            'heading' => $this->heading,
            'page' => $this->page,
            'score' => round($this->score, 3),
            'snippet' => mb_substr(trim(preg_replace('/\s+/u', ' ', $this->content) ?? $this->content), 0, 320),
        ];
    }
}
