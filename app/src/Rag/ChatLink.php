<?php

declare(strict_types=1);

namespace Rapord\Rag;

use Rapord\Core\Model;

final class ChatLink extends Model
{
    protected static array $boolCasts = ['is_active'];

    public string $id = '';
    public string $token = '';
    public string $label = '';
    public bool $is_active = true;
    public ?string $last_seen_at = null;
    public string $created_at = '';
    public ?string $revoked_at = null;
    public int $message_count = 0;
    public int $document_count = 0;
    /** @var list<array{id: string, original_name: string, status: string}> documents this chat may read */
    public array $documents = [];

    public function fill(array $row): static
    {
        if (isset($row['documents']) && is_string($row['documents'])) {
            $row['documents'] = json_decode($row['documents'], true) ?: [];
        }

        return parent::fill($row);
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'is_active' => $this->is_active,
            'last_seen_at' => $this->last_seen_at,
            'created_at' => $this->created_at,
            'revoked_at' => $this->revoked_at,
            'message_count' => $this->message_count,
            'document_count' => $this->document_count,
            'documents' => $this->documents,
        ];
    }
}
