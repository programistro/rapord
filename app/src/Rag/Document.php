<?php

declare(strict_types=1);

namespace Rapord\Rag;

use Rapord\Core\Model;

final class Document extends Model
{
    protected static array $boolCasts = ['ocr_used'];

    protected static array $intCasts = ['size_bytes', 'chunk_count', 'pages', 'link_count'];

    public string $id = '';
    public ?string $chat_link_id = null;
    public ?string $chat_link_label = null;
    public ?string $uploaded_by = null;
    public string $original_name = '';
    public string $stored_name = '';
    public string $mime_type = '';
    public string $extension = '';
    public int $size_bytes = 0;
    public string $sha256 = '';
    public string $status = 'pending';
    public ?string $error = null;
    public bool $ocr_used = false;
    public int $chunk_count = 0;
    /** number of chat links allowed to read this document */
    public int $link_count = 0;
    public ?int $pages = null;
    public ?string $processed_at = null;
    public string $created_at = '';
    public string $updated_at = '';

    public function isReady(): bool
    {
        return $this->status === 'ready';
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'pending' => 'В очереди',
            'processing' => 'Индексируется',
            'ready' => 'В базе знаний',
            'failed' => 'Ошибка',
            'deleted' => 'Удалён',
            default => $this->status,
        };
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'original_name' => $this->original_name,
            'mime_type' => $this->mime_type,
            'extension' => $this->extension,
            'size_bytes' => $this->size_bytes,
            'size_human' => \Rapord\Core\Support::formatBytes($this->size_bytes),
            'status' => $this->status,
            'status_label' => $this->statusLabel(),
            'error' => $this->error,
            'ocr_used' => $this->ocr_used,
            'chunk_count' => $this->chunk_count,
            'link_count' => $this->link_count,
            'pages' => $this->pages,
            'chat_link_id' => $this->chat_link_id,
            'chat_link_label' => $this->chat_link_label,
            'processed_at' => $this->processed_at,
            'created_at' => $this->created_at,
        ];
    }
}
