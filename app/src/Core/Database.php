<?php

declare(strict_types=1);

namespace Rapord\Core;

use PDO;
use PDOStatement;

final class Database
{
    /** @var list<string> */
    public static array $queries = [];

    private function __construct(private readonly PDO $pdo)
    {
    }

    public static function fromUrl(string $url): self
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['host'])) {
            throw new \InvalidArgumentException('DATABASE_URL must look like postgres://user:pass@host:5432/db');
        }
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s',
            $parts['host'],
            $parts['port'] ?? 5432,
            ltrim($parts['path'] ?? '/rapord', '/') ?: 'rapord',
        );
        $pdo = new PDO($dsn, rawurldecode($parts['user'] ?? 'rapord'), rawurldecode($parts['pass'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        return new self($pdo);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $params
     * @return list<T>
     */
    public function select(string $sql, array $params, string $class): array
    {
        // FETCH_CLASS bypasses Model::fill(), and typed JSON columns would receive strings.
        // Plain stdClass rows (migrations, console helpers) keep the normal PDO shape.
        if (!is_subclass_of($class, \Rapord\Core\Model::class)) {
            return $this->execute($sql, $params)->fetchAll(PDO::FETCH_CLASS, $class);
        }

        return array_map(
            static fn (array $row): object => $class::fromRow($row),
            $this->execute($sql, $params)->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    public function first(string $sql, array $params = []): array|false
    {
        return $this->execute($sql, $params)->fetch();
    }

    /**
     * @param array<string, mixed> $params
     */
    public function value(string $sql, array $params = []): mixed
    {
        $row = $this->first($sql, $params);

        return $row === false ? null : reset($row);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|false
     */
    public function insertReturning(string $sql, array $params = []): array|false
    {
        return $this->execute($sql, $params)->fetch();
    }

    /**
     * @param array<string, mixed> $params
     */
    public function execute(string $sql, array $params = []): PDOStatement
    {
        self::$queries[] = $sql;
        $statement = $this->pdo->prepare($sql);
        foreach ($params as $name => $value) {
            $name = str_starts_with($name, ':') ? $name : ':' . $name;
            $type = match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $statement->bindValue($name, $value, $type);
        }
        $statement->execute();

        return $statement;
    }

    public function transaction(callable $callback): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $callback();
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * Whether the `vector` extension is installed in this database.
     *
     * alwaysdata exposes pgvector as a checkbox when creating the database; this
     * check decides which schema to create at bootstrap time. Runtime reads and
     * writes use hasVectorColumn() instead (column type is the source of truth).
     */
    public function hasVectorExtension(): bool
    {
        try {
            return $this->value("SELECT 1 FROM pg_extension WHERE extname = 'vector'") !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Fallback detection for hosts without CREATE EXTENSION rights (or when the
     * pgvector checkbox was not ticked). Detect by the *column type*, not by
     * pg_extension: the extension can be enabled later, but an already-created
     * `embedding text` column would then make CAST(... AS vector) fail.
     */
    public function hasVectorColumn(): bool
    {
        try {
            return $this->value(
                "SELECT 1 FROM information_schema.columns
                  WHERE table_schema = current_schema()
                    AND table_name = 'document_chunks'
                    AND column_name = 'embedding'
                    AND udt_name = 'vector'"
            ) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    public function migrate(string $directory): void
    {
        $this->execute("SELECT pg_advisory_lock(hashtext('rapord:migrate'))");
        try {
            $this->execute(
                'CREATE TABLE IF NOT EXISTS schema_migrations (
                    filename varchar(255) PRIMARY KEY,
                    applied_at timestamptz NOT NULL DEFAULT now()
                )',
            );
            $applied = array_column($this->select('SELECT filename FROM schema_migrations', [], \stdClass::class), 'filename');
            $files = glob($directory . '/*.sql') ?: [];
            sort($files);
            foreach ($files as $file) {
                $name = basename($file);
                if (in_array($name, $applied, true)) {
                    continue;
                }
                $this->transaction(function () use ($file, $name): void {
                    $this->pdo->exec((string) file_get_contents($file));
                    $this->execute('INSERT INTO schema_migrations (filename) VALUES (:filename)', ['filename' => $name]);
                });
            }
        } finally {
            $this->execute("SELECT pg_advisory_unlock(hashtext('rapord:migrate'))");
        }
    }
}
