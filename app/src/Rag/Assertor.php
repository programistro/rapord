<?php

declare(strict_types=1);

namespace Rapord\Rag;

/**
 * Second, short LLM call that decides whether the retrieved fragments actually answer
 * the question. Cheap models ignore "answer only if present" instructions, so a separate
 * binary check is more reliable than parsing a long answer for a refusal phrase.
 */
final class Assertor
{
    public function __construct(
        private readonly ChatClient $llm,
        private readonly PromptBuilder $prompts,
    ) {
    }

    /**
     * @param list<FoundChunk> $fragments
     */
    public function answers(string $question, array $fragments): bool
    {
        $reply = $this->llm->complete($this->prompts->groundingCheck($question, $fragments), 16);

        return $this->prompts->isGrounded($reply['content']);
    }
}
