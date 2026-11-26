<?php

declare(strict_types=1);

namespace Rapord\Jobs;

use Rapord\Rag\Ingestor;
use Rapord\Rag\Jobs;
use Rapord\Rag\MlException;

/**
 * Polls the `jobs` table and runs one job per iteration.
 *
 * Retries: ml 503/network errors back off (30s, 120s, 480s) and then fail the document.
 * Business errors (unsupported file, no text) fail immediately.
 */
final class Worker
{
    public const MAX_ATTEMPTS = 3;

    /**
     * @param callable(string): void $log
     */
    public function __construct(
        private readonly Jobs $jobs,
        private readonly Ingestor $ingestor,
        private $log,
        private readonly ?\Rapord\Rag\Storage $storage = null,
    ) {
    }

    /**
     * @return bool true when a job was processed
     */
    public function once(): bool
    {
        $job = $this->jobs->reserve();
        if ($job === null) {
            return false;
        }

        ($this->log)(sprintf('job #%d %s attempt %d', $job['id'], $job['type'], $job['attempts']));
        try {
            match ($job['type']) {
                'ingest_document' => $this->ingestor->process((string) ($job['payload']['document_id'] ?? '')),
                default => throw new \RuntimeException('unknown job type ' . $job['type']),
            };
            $this->jobs->complete($job['id']);

            return true;
        } catch (\Throwable $exception) {
            $retryable = $exception instanceof MlException ? $exception->isRetryable() : $exception instanceof \RuntimeException && $exception->getMessage() !== 'unknown job type';
            $final = $job['attempts'] >= self::MAX_ATTEMPTS || !$retryable;
            $delay = $final ? 0 : 30 * (4 ** max(0, $job['attempts'] - 1));
            ($this->log)(sprintf(
                'job #%d %s: %s%s',
                $job['id'],
                $exception::class,
                $exception->getMessage(),
                $final ? ' (giving up)' : sprintf(' (retry in %ds)', $delay),
            ));
            $this->jobs->fail($job['id'], $exception->getMessage(), $delay, $final);

            return true;
        }
    }

    /**
     * @param callable(): bool $shouldStop
     */
    public function run(callable $shouldStop, int $sleepSeconds = 2): void
    {
        $this->storage?->prepare();
        while (!$shouldStop()) {
            $this->jobs->releaseStale();
            if (!$this->once()) {
                sleep($sleepSeconds);
            }
        }
    }
}
