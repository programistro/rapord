<?php

declare(strict_types=1);

namespace Rapord\Rag;

/**
 * Produces document and query vectors in the same space.
 *
 * The two kinds must come from the same model: pgvector compares a query vector
 * against vectors stored at index time, so mixing providers silently breaks search.
 */
interface EmbeddingClient
{
    /**
     * @param list<string> $texts
     * @return list<list<float>>
     */
    public function embed(array $texts): array;

    /**
     * @return list<float>
     */
    public function embedQuery(string $query): array;

    /**
     * @return array<string, mixed>
     */
    public function health(): array;

    public function model(): string;

    public function dim(): int;
}
