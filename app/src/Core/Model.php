<?php

declare(strict_types=1);

namespace Rapord\Core;

/**
 * Read model populated with PDO::FETCH_CLASS.
 *
 * PostgreSQL returns booleans as 't'/'f' and timestamps as strings; this class
 * normalizes them so the HTTP layer can emit proper JSON types.
 */
abstract class Model
{
    protected static array $boolCasts = [];

    protected static array $intCasts = [];

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): static
    {
        return (new static())->fill($row)->normalize();
    }

    /**
     * Assigns raw PDO values before subclasses normalize them (JSON columns are strings
     * here, so typed array properties must receive the normalized value after this step).
     *
     * @param array<string, mixed> $row
     */
    public function fill(array $row): static
    {
        foreach ($row as $key => $value) {
            if (property_exists($this, $key)) {
                $this->$key = $value;
            }
        }

        return $this;
    }

    public function normalize(): static
    {
        // Keep properties declared here typed: PHP 8.2+ deprecates dynamic ones.

        foreach (static::$boolCasts as $key) {
            if (isset($this->$key)) {
                $this->$key = $this->$key === true || $this->$key === 't' || $this->$key === 'true' || $this->$key === 1 || $this->$key === '1';
            }
        }
        foreach (static::$intCasts as $key) {
            if (isset($this->$key)) {
                $this->$key = (int) $this->$key;
            }
        }

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    abstract public function toArray(): array;

    /**
     * @param list<self> $items
     * @return list<array<string, mixed>>
     */
    public static function toArrayList(array $items): array
    {
        return array_map(static fn (self $item): array => $item->toArray(), $items);
    }
}
