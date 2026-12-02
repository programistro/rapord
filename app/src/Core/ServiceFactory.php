<?php

declare(strict_types=1);

namespace Rapord\Core;

use Rapord\Rag\EmbeddingClient;
use Rapord\Rag\ExtractorClient;
use Rapord\Rag\LocalExtractionClient;
use Rapord\Rag\MlClient;
use Rapord\Rag\OpenAiEmbeddingClient;

/**
 * Shared service factory for every entry point (HTTP, worker, console).
 *
 * Kept as a PSR-4 class so Composer autoloads it everywhere without an explicit
 * `require` or a regenerated autoload_files.php.
 *
 * EXTRACTOR_MODE=local switches text extraction to pure PHP (no Python service),
 * which is what alwaysdata Free needs: no long-running processes are allowed.
 */
final class ServiceFactory
{
    public static function extractor(Config $config): ExtractorClient
    {
        if ($config->get('EXTRACTOR_MODE', 'python') === 'local') {
            return new LocalExtractionClient(
                null,
                $config->int('CHUNK_TOKENS', 400),
                $config->int('CHUNK_OVERLAP_TOKENS', 80),
            );
        }

        return new MlClient(
            (string) $config->get('ML_URL'),
            (string) $config->get('ML_TASK_TOKEN'),
            (float) $config->get('ML_TIMEOUT', '180'),
        );
    }

    public static function embeddings(Config $config): EmbeddingClient
    {
        // Config::get() falls back only when the key is absent, not when it is an
        // empty string. The template ships EMBEDDING_API_KEY= (empty), so resolve
        // the reuse of LLM_API_KEY explicitly instead of relying on that default.
        $apiKey = (string) $config->get('EMBEDDING_API_KEY', '');
        if ($apiKey === '') {
            $apiKey = (string) $config->get('LLM_API_KEY', '');
        }

        return new OpenAiEmbeddingClient(
            (string) $config->get('EMBEDDING_URL', 'https://openrouter.ai/api/v1'),
            $apiKey,
            (string) $config->get('EMBEDDING_MODEL', 'nvidia/nemotron-3.5-embed-1b:free'),
            $config->int('EMBEDDING_DIM', 640),
            (float) $config->get('EMBEDDING_TIMEOUT', '60'),
            $config->int('EMBEDDING_BATCH', 64),
        );
    }
}
