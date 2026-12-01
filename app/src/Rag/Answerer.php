<?php

declare(strict_types=1);

namespace Rapord\Rag;

/**
 * Question -> embedding -> pgvector search -> LLM answer with source list.
 */
final class Answerer
{
    public function __construct(
        private readonly Library $library,
        private readonly EmbeddingClient $embeddings,
        private readonly ChatClient $llm,
        private readonly PromptBuilder $prompts,
        private readonly bool $checkGrounding = true,
        private readonly int $topK = 8,
        private readonly float $minScore = 0.20,
        private readonly int $historyMessages = 6,
    ) {
    }

    /**
     * @return array{answer: string, sources: list<array<string, mixed>>, model: string, latency_ms: int, chunks_found: int}
     */
    public function answer(string $linkId, string $question): array
    {
        $started = hrtime(true);
        $question = trim($question);
        if ($question === '') {
            throw new \InvalidArgumentException('empty question');
        }

        $embedding = $this->embeddings->embedQuery($question);
        $found = $this->library->search($embedding, $this->topK, $linkId);
        $relevant = array_values(array_filter($found, fn (FoundChunk $chunk) => $chunk->score >= $this->minScore));
        error_log(sprintf(
            '[rag] top scores: %s (min %.2f)',
            implode(', ', array_map(static fn (FoundChunk $chunk) => sprintf('%.3f', $chunk->score), array_slice($found, 0, 5))) ?: 'none',
            $this->minScore,
        ));

        if ($relevant === []) {
            return [
                'answer' => PromptBuilder::NO_ANSWER,
                'sources' => [],
                'model' => 'none',
                'latency_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
                'chunks_found' => count($found),
            ];
        }

        $history = array_map(
            static fn (Message $message): array => ['role' => $message->role, 'content' => $message->content],
            array_filter(
                $this->library->recentTurns($linkId, $this->historyMessages),
                static fn (Message $message): bool => $message->content !== PromptBuilder::NO_ANSWER,
            ),
        );

        if ($this->checkGrounding && !(new Assertor($this->llm, $this->prompts))->answers($question, $relevant)) {
            return [
                'answer' => PromptBuilder::NO_ANSWER,
                'sources' => [],
                'model' => 'none',
                'latency_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
                'chunks_found' => count($found),
            ];
        }

        $completion = $this->llm->complete($this->prompts->build($question, $relevant, $history));

        return [
            'answer' => $completion['content'],
            'sources' => array_map(
                static fn (FoundChunk $chunk, int $position): array => $chunk->toSource($position),
                $relevant,
                array_keys($relevant),
            ),
            'model' => $completion['model'],
            'latency_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            'chunks_found' => count($found),
        ];
    }
}
