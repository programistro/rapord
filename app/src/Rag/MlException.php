<?php

declare(strict_types=1);

namespace Rapord\Rag;

final class MlException extends \RuntimeException
{
    public function __construct(string $message, private readonly int $status = 0)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function isRetryable(): bool
    {
        return $this->status === 0 || $this->status === 503 || $this->status >= 500;
    }
}
