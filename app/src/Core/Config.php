<?php

declare(strict_types=1);

namespace Rapord\Core;

final class Config
{
    /** @var array<string, string> */
    private array $env;

    /**
     * @param array<string, string> $env
     */
    public function __construct(array $env)
    {
        $this->env = $env;
    }

    public static function fromEnvironment(string $rootPath, ?string $envFile = null, ?array $env = null): self
    {
        if ($env === null) {
            $_ENV = [];
            $env = [];
            $skip = ['argc', 'argv', 'PHP_SELF', 'SCRIPT_NAME', 'SCRIPT_FILENAME', 'PATH_TRANSLATED', 'REQUEST_TIME', 'REQUEST_TIME_FLOAT'];
            // getenv() must be merged explicitly: with variables_order="GPCS" (common
            // on shared hosting) $_SERVER does NOT contain process environment, so
            // variables set in the alwaysdata admin panel would be invisible.
            foreach (array_merge(getenv() ?: [], $_ENV, $_SERVER) as $key => $value) {
                $key = (string) $key;
                if (!in_array($key, $skip, true) && !str_starts_with($key, 'argv') && is_scalar($value)) {
                    $env[$key] = (string) $value;
                }
            }
        }

        $file = $envFile ?? $rootPath . '/.env';
        if ($envFile === null && !is_file($file) && is_file(dirname($rootPath) . '/.env')) {
            // app/ lives inside the project but deploys as its own build context.
            $file = dirname($rootPath) . '/.env';
        }
        $loaded = EnvFile::load($file);
        // Explicit process environment (alwaysdata admin panel, `docker -e`, CI)
        // wins over the .env file. Locally the .env is still the only source,
        // since start.sh sets no config variables in the environment.
        $env = $env + $loaded;

        $defaults = [
            'APP_ENV' => 'local',
            'APP_NAME' => 'rapord',
            'APP_TIMEZONE' => 'Europe/Moscow',
            'APP_URL' => 'http://localhost:8088',
            'DATABASE_URL' => 'postgres://rapord:rapord@db:5432/rapord',
            'STORAGE_PATH' => dirname($rootPath) . '/storage',
            'ADMIN_PASSWORD' => '',
            'ML_URL' => 'http://ml:8000',
            'ML_TASK_TOKEN' => '',
            'ML_TIMEOUT' => '180',
            // 'python' = HTTP ml service (Docker/Plus); 'local' = pure PHP, no service
            // (alwaysdata Free, where background processes are forbidden).
            'EXTRACTOR_MODE' => 'python',
            'CHUNK_TOKENS' => '400',
            'CHUNK_OVERLAP_TOKENS' => '80',
            // 'ws' = WebSocket service; 'poll' = short GET /admin/snapshot requests.
            // Polling is the safe choice on hosts that kill idle/idling processes.
            'LIVE_MODE' => 'ws',
            'SNAPSHOT_INTERVAL_MS' => '5000',
            'EMBEDDING_URL' => 'https://openrouter.ai/api/v1',
            'EMBEDDING_API_KEY' => '',
            'EMBEDDING_MODEL' => 'nvidia/nemotron-3.5-embed-1b:free',
            'EMBEDDING_DIM' => '640',
            'EMBEDDING_TIMEOUT' => '60',
            'EMBEDDING_BATCH' => '64',
            'LLM_PROVIDER' => 'openrouter',
            'LLM_URL' => 'https://openrouter.ai/api/v1',
            'LLM_MODEL' => 'nvidia/nemotron-3.5-lightning:free',
            'LLM_API_KEY' => '',
            'LLM_TIMEOUT' => '90',
            'LLM_MAX_TOKENS' => '1200',
            'LLM_MAX_TOKENS_CAP' => '1200',
            'LLM_REASONING' => 'false',
            'RAG_TOP_K' => '8',
            'RAG_MIN_SCORE' => '0.20',
            'RAG_GROUNDING_CHECK' => 'true',
            'RAG_HISTORY_MESSAGES' => '6',
            'UPLOAD_MAX_MB' => '100',
            'LINK_QUESTIONS_PER_DAY' => '150',
            'QUEUE_LOG' => '',
            'WS_PORT' => '8090',
            'WS_PUBLIC_URL' => '',
            'WS_SECRET' => '',
        ];

        foreach ($defaults as $key => $value) {
            $env[$key] ??= $value;
        }

        $scalars = array_filter($env, static fn ($value): bool => is_scalar($value) || $value === null);

        return new self(array_map(static fn ($value): string => (string) $value, $scalars));
    }

    public function get(string $key, ?string $default = null): ?string
    {
        return $this->env[$key] ?? $default;
    }

    public function int(string $key, int $default): int
    {
        $value = $this->env[$key] ?? null;

        return is_numeric($value) ? (int) $value : $default;
    }

    public function float(string $key, float $default): float
    {
        $value = $this->env[$key] ?? null;

        return is_numeric($value) ? (float) $value : $default;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = strtolower(trim($this->env[$key] ?? ''));

        return match ($value) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => $default,
        };
    }

    public function rootPath(): string
    {
        return dirname(__DIR__, 2);
    }

    public function isTesting(): bool
    {
        return $this->get('APP_ENV') === 'test';
    }
}
