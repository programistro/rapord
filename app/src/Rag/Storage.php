<?php

declare(strict_types=1);

namespace Rapord\Rag;

/**
 * Upload directory handling.
 *
 * The app and the worker may run as different users (and the PHP container may be
 * root). Subdirectories created inside the shared mount then belong to one uid and the
 * other side cannot read the file back, which surfaced as "uploaded file is missing on
 * disk". Create the date folders up front with group read/execute and fix them on start.
 */
final class Storage
{
    public function __construct(private readonly string $root)
    {
    }

    public function prepare(): void
    {
        $this->ensureDirectory($this->root);
        // The worker runs ahead of uploads too (queued files), so cover a year of months.
        $now = new \DateTimeImmutable('now');
        foreach ([$now->modify('+1 month'), $now, $now->modify('-1 month')] as $date) {
            $this->ensureDirectory($this->root . '/' . $date->format('Y') . '/' . $date->format('m'));
        }
    }

    public function path(string $storedName): string
    {
        return $this->root . '/' . $storedName;
    }

    public function directoryFor(string $storedName): string
    {
        return dirname($this->path($storedName));
    }

    private function ensureDirectory(string $path): void
    {
        if (!is_dir($path)) {
            @mkdir($path, 0775, true);
        }
        // Process umask (022 in the php image) would turn 0775 into 0755, so chmod explicitly.
        @chmod($path, 0775);
    }
}
