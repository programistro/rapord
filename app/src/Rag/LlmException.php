<?php

declare(strict_types=1);

namespace Rapord\Rag;

final class LlmException extends \RuntimeException
{
    /**
     * @param array<string, mixed> $diagnostics
     */
    public function __construct(string $message, public readonly array $diagnostics = [])
    {
        parent::__construct($message);
    }
}
