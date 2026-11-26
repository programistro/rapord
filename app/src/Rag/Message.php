<?php

declare(strict_types=1);

namespace Rapord\Rag;

use Rapord\Core\Model;

final class Message extends Model
{
    protected static array $intCasts = ['latency_ms'];

    public string $id = '';
    public string $chat_link_id = '';
    public string $role = 'user';
    public string $content = '';
    /** @var list<array<string, mixed>>|string decoded in normalize() */
    public array|string $sources = [];
    public ?string $llm_model = null;
    public ?int $latency_ms = null;
    public string $created_at = '';
    public ?string $document_id = null;

    public function normalize(): static
    {
        // PDO assigns raw rows onto the object; JSON columns arrive as strings.
        $raw = isset($this->sources) ? $this->sources : null;
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $this->sources = is_array($decoded) ? $decoded : [];
        }
        if (isset($this->document_id) && $this->document_id === null) {
            unset($this->document_id);
        }

        return parent::normalize();
    }

    public function toArray(): array
    {
        $row = [
            'id' => $this->id,
            'role' => $this->role,
            'content' => $this->content,
            'sources' => $this->sources,
            'llm_model' => $this->llm_model,
            'latency_ms' => $this->latency_ms,
            'created_at' => $this->created_at,
            'html' => $this->role === 'assistant' ? \Rapord\Core\Support::markdownToHtml($this->content) : '',
        ];
        if (isset($this->document_id)) {
            $row['document_id'] = $this->document_id;
        }

        return $row;
    }
}
