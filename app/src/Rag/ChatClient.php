<?php

declare(strict_types=1);

namespace Rapord\Rag;

interface ChatClient
{
    /**
     * @param list<array{role: string, content: string}> $messages
     * @return array{content: string, model: string}
     */
    public function complete(array $messages, ?int $maxTokens = null): array;

    public function model(): string;

    /**
     * @return array{status: 'ok'|'error', model: string, detail: string}
     */
    public function health(): array;
}
