<?php

declare(strict_types=1);

namespace Rapord\Rag;

/** A resubmitted file is already indexed or currently being processed. */
final class DocumentAlreadyPresent extends \RuntimeException
{
    public function __construct(public readonly Document $document)
    {
        parent::__construct('document already present: ' . $document->original_name);
    }
}
