<?php

declare(strict_types=1);

namespace Rapord\Rag;

use Rapord\Core\Database;

/**
 * SQL over the document library and chat links.
 *
 * Documents form one library (only the admin uploads), but each chat link reads just the
 * documents the admin attached to it (`chat_link_documents`). The search query joins that
 * table, so a link can never reach chunks it was not given. Scope and `documents.status`
 * are re-checked on every question, so revoking a document from a chat takes effect at once.
 */
final class Library
{
    private bool $vectorAvailable;

    public function __construct(private readonly Database $db, ?bool $vectorAvailable = null)
    {
        $this->vectorAvailable = $vectorAvailable ?? $db->hasVectorColumn();
    }

    public function vectorAvailable(): bool
    {
        return $this->vectorAvailable;
    }

    public function findLink(string $token): ?ChatLink
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $row = $this->db->first(
            'SELECT l.*,
                    (SELECT count(*) FROM chat_messages m WHERE m.chat_link_id = l.id) AS message_count,
                    (SELECT count(*) FROM chat_link_documents s
                       JOIN documents d ON d.id = s.document_id
                      WHERE s.chat_link_id = l.id AND d.status <> \'deleted\') AS document_count,
                    COALESCE((
                        SELECT json_agg(json_build_object(\'id\', d.id, \'original_name\', d.original_name, \'status\', d.status)
                                        ORDER BY d.original_name)
                        FROM chat_link_documents s
                        JOIN documents d ON d.id = s.document_id
                        WHERE s.chat_link_id = l.id AND d.status <> \'deleted\'
                    ), \'[]\'::json) AS documents
             FROM chat_links l
             WHERE l.token = :token',
            ['token' => $token],
        );

        return $row === false ? null : ChatLink::fromRow($row)->normalize();
    }

    /**
     * @return list<ChatLink>
     */
    public function links(): array
    {
        $rows = $this->db->select(
            'SELECT l.*,
                    (SELECT count(*) FROM chat_messages m WHERE m.chat_link_id = l.id) AS message_count,
                    (SELECT count(*) FROM chat_link_documents s
                       JOIN documents d ON d.id = s.document_id
                      WHERE s.chat_link_id = l.id AND d.status <> \'deleted\') AS document_count,
                    COALESCE((
                        SELECT json_agg(json_build_object(\'id\', d.id, \'original_name\', d.original_name, \'status\', d.status)
                                        ORDER BY d.original_name)
                        FROM chat_link_documents s
                        JOIN documents d ON d.id = s.document_id
                        WHERE s.chat_link_id = l.id AND d.status <> \'deleted\'
                    ), \'[]\'::json) AS documents
             FROM chat_links l
             ORDER BY COALESCE(l.last_seen_at, l.created_at) DESC
             LIMIT 200',
            [],
            ChatLink::class,
        );

        return array_map(static fn (ChatLink $link) => $link->normalize(), $rows);
    }

    public function createLink(string $label): ChatLink
    {
        $row = $this->db->insertReturning(
            "INSERT INTO chat_links (token, label) VALUES (:token, :label)
             RETURNING *, 0 AS message_count, 0 AS document_count, '[]'::json AS documents",
            ['token' => \Rapord\Core\Support::randomToken(32), 'label' => mb_substr($label, 0, 120)],
        );
        if ($row === false) {
            throw new \RuntimeException('could not create chat link');
        }

        return ChatLink::fromRow($row);
    }

    public function findLinkById(string $id): ?ChatLink
    {
        $row = $this->db->first('SELECT id, token, label, is_active FROM chat_links WHERE id = :id', ['id' => $id]);
        if ($row === false) {
            return null;
        }
        $link = ChatLink::fromRow($row)->normalize();
        $link->documents = array_map(
            static fn (Document $document): array => ['id' => $document->id, 'original_name' => $document->original_name, 'status' => $document->status],
            $this->documentsForLink($link->id),
        );
        $link->document_count = count($link->documents);

        return $link;
    }

    public function adminId(): ?string
    {
        $id = $this->db->value('SELECT id FROM admins LIMIT 1');

        return is_string($id) ? $id : null;
    }

    public function adminExists(string $id): bool
    {
        return $this->db->value('SELECT 1 FROM admins WHERE id = :id', ['id' => $id]) !== null;
    }

    public function revokeLink(string $id): void
    {
        $this->db->execute(
            'UPDATE chat_links SET is_active = false, revoked_at = now() WHERE id = :id',
            ['id' => $id],
        );
    }

    public function touchLink(string $id): void
    {
        $this->db->execute('UPDATE chat_links SET last_seen_at = now() WHERE id = :id', ['id' => $id]);
    }

    /**
     * @return list<Message>
     */
    public function messages(string $linkId, int $limit = 100): array
    {
        $rows = $this->db->select(
            'SELECT * FROM chat_messages
             WHERE chat_link_id = :id
             ORDER BY created_at ASC
             LIMIT ' . max(1, min($limit, 500)),
            ['id' => $linkId],
            Message::class,
        );

        return array_map(static fn (Message $message) => $message->normalize(), $rows);
    }

    /**
     * @return list<Message>
     */
    public function recentTurns(string $linkId, int $limit): array
    {
        $rows = $this->db->select(
            'SELECT * FROM (
                SELECT * FROM chat_messages
                WHERE chat_link_id = :id AND role IN (\'user\', \'assistant\') AND content <> \'\'
                ORDER BY created_at DESC
                LIMIT ' . max(1, min($limit, 50)) . '
             ) recent ORDER BY created_at ASC',
            ['id' => $linkId],
            Message::class,
        );

        return array_map(static fn (Message $message) => $message->normalize(), $rows);
    }

    public function addMessage(
        string $linkId,
        string $role,
        string $content,
        array $sources = [],
        ?string $llmModel = null,
        ?int $latencyMs = null,
    ): Message {
        $row = $this->db->insertReturning(
            'INSERT INTO chat_messages (chat_link_id, role, content, sources, llm_model, latency_ms)
             VALUES (:link_id, :role, :content, CAST(:sources AS jsonb), :model, :latency)
             RETURNING *',
            [
                'link_id' => $linkId,
                'role' => $role,
                'content' => $content,
                'sources' => json_encode($sources, JSON_UNESCAPED_UNICODE),
                'model' => $llmModel,
                'latency' => $latencyMs,
            ],
        );
        if ($row === false) {
            throw new \RuntimeException('could not store message');
        }

        return Message::fromRow($row);
    }

    public function findDocument(string $id): ?Document
    {
        $row = $this->db->first(
            'SELECT d.*, l.label AS chat_link_label
             FROM documents d LEFT JOIN chat_links l ON l.id = d.chat_link_id
             WHERE d.id = :id',
            ['id' => $id],
        );

        return $row === false ? null : Document::fromRow($row);
    }

    /**
     * @return list<Document>
     */
    public function documents(int $limit = 200): array
    {
        $rows = $this->db->select(
            'SELECT d.*, COALESCE(l.label, \'\') AS chat_link_label,
                    (SELECT count(*) FROM chat_link_documents s WHERE s.document_id = d.id) AS link_count
             FROM documents d LEFT JOIN chat_links l ON l.id = d.chat_link_id
             ORDER BY d.created_at DESC LIMIT ' . max(1, min($limit, 500)),
            [],
            Document::class,
        );

        return array_map(static fn (Document $document) => $document->normalize(), $rows);
    }

    /**
     * @return list<Document>
     */
    public function documentsForLink(string $linkId, int $limit = 50): array
    {
        $rows = $this->db->select(
            'SELECT d.* FROM documents d
               JOIN chat_link_documents s ON s.document_id = d.id
              WHERE s.chat_link_id = :id AND d.status <> \'deleted\'
              ORDER BY d.original_name ASC LIMIT ' . max(1, min($limit, 200)),
            ['id' => $linkId],
            Document::class,
        );

        return array_map(static fn (Document $document) => $document->normalize(), $rows);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function executeRaw(string $sql, array $params = []): void
    {
        $this->db->execute($sql, $params);
    }

    public function findDocumentByHash(string $sha256): ?Document
    {
        $row = $this->db->first(
            'SELECT * FROM documents WHERE sha256 = :hash AND status <> \'deleted\'',
            ['hash' => $sha256],
        );

        return $row === false ? null : Document::fromRow($row);
    }

    /**
     * One upload -> one document. Failed\/pending rows are retried with the new file;
     * an indexed duplicate is reported through DocumentAlreadyPresent.
     *
     * @param array<string, mixed> $accepted
     * @return array{document: Document, requeued: bool}
     */
    public function insertOrRequeueUpload(array $accepted, ?string $uploadedBy): array
    {
        return $this->db->transaction(function () use ($accepted, $uploadedBy): array {
            $row = $this->db->first(
                'SELECT * FROM documents WHERE sha256 = :hash AND status <> \'deleted\' FOR UPDATE',
                ['hash' => $accepted['sha256']],
            );
            if ($row === false) {
                return ['document' => $this->insertDocument($accepted + ['chat_link_id' => null, 'uploaded_by' => $uploadedBy]), 'requeued' => false];
            }
            $existing = Document::fromRow($row);
            if (!in_array($existing->status, ['failed', 'pending'], true)) {
                throw new DocumentAlreadyPresent($existing);
            }
            $this->db->execute(
                "UPDATE documents SET status = 'pending', error = NULL, stored_name = :stored,
                        processed_at = NULL, updated_at = now() WHERE id = :id",
                ['stored' => $accepted['stored_name'], 'id' => $existing->id],
            );
            $existing->status = 'pending';
            $existing->error = null;
            $existing->stored_name = (string) $accepted['stored_name'];

            return ['document' => $existing, 'requeued' => true];
        });
    }

    /**
     * @param array<string, mixed> $data
     */
    public function insertDocument(array $data): Document
    {
        $row = $this->db->insertReturning(
            'INSERT INTO documents (chat_link_id, uploaded_by, original_name, stored_name, mime_type, extension, size_bytes, sha256, status)
             VALUES (:chat_link_id, :uploaded_by, :original_name, :stored_name, :mime_type, :extension, :size_bytes, :sha256, :status)
             RETURNING *',
            $data + ['status' => 'pending'],
        );
        if ($row === false) {
            throw new \RuntimeException('could not store document');
        }

        return Document::fromRow($row);
    }

    public function setDocumentStatus(string $id, string $status, array $extra = []): void
    {
        $sets = ['status = :status', 'updated_at = now()'];
        $params = ['id' => $id, 'status' => $status];
        foreach ($extra as $column => $value) {
            $sets[] = sprintf('%s = :%s', $column, $column);
            $params[$column] = $value;
        }
        $this->db->execute('UPDATE documents SET ' . implode(', ', $sets) . ' WHERE id = :id', $params);
    }

    public function deleteDocument(string $id): void
    {
        $this->db->execute(
            'UPDATE documents SET status = \'deleted\', updated_at = now(), error = NULL WHERE id = :id',
            ['id' => $id],
        );
    }

    /**
     * Insert chunks with embeddings in one round trip.
     *
     * @param list<array{index:int, heading:string, page:?int, content:string, embedding:list<float>}> $chunks
     */
    public function replaceChunks(string $documentId, array $chunks): void
    {
        $vectorAvailable = $this->vectorAvailable;
        $this->db->transaction(function () use ($documentId, $chunks, $vectorAvailable): void {
            $this->db->execute('DELETE FROM document_chunks WHERE document_id = :id', ['id' => $documentId]);
            foreach (array_chunk($chunks, 100) as $batch) {
                $values = [];
                $params = ['document_id' => $documentId];
                foreach ($batch as $offset => $chunk) {
                    $key = 'c' . $offset;
                    $cast = $vectorAvailable ? 'CAST(:%1$s_embedding AS vector)' : ':%1$s_embedding';
                    $values[] = sprintf('(:document_id, :%1$s_index, :%1$s_heading, :%1$s_page, :%1$s_content, ' . $cast . ')', $key);
                    $params[$key . '_index'] = $chunk['index'];
                    $params[$key . '_heading'] = $chunk['heading'];
                    $params[$key . '_page'] = $chunk['page'];
                    $params[$key . '_content'] = $chunk['content'];
                    $params[$key . '_embedding'] = self::vectorLiteral($chunk['embedding']);
                }
                $this->db->execute(
                    'INSERT INTO document_chunks (document_id, chunk_index, heading, page, content, embedding) VALUES '
                    . implode(', ', $values),
                    $params,
                );
            }
            $this->db->execute(
                'UPDATE documents SET chunk_count = :count, status = \'ready\', error = NULL,
                        processed_at = now(), updated_at = now() WHERE id = :id',
                ['count' => count($chunks), 'id' => $documentId],
            );
        });
    }

    /**
     * @param list<float> $embedding
     */
    public static function vectorLiteral(array $embedding): string
    {
        return '[' . implode(',', array_map(static fn (float $value): string => rtrim(rtrim(sprintf('%.7F', $value), '0'), '.'), $embedding)) . ']';
    }

    /**
     * @param list<float> $embedding
     * @return list<FoundChunk>
     */
    public function search(array $embedding, int $limit, string $linkId): array
    {
        if (!$this->vectorAvailable) {
            return $this->searchBruteForce($embedding, $limit, $linkId);
        }
        $sql = 'SELECT c.id, c.document_id, c.chunk_index, c.heading, c.page, c.content,
                       d.original_name,
                       1 - (c.embedding <=> CAST(:embedding AS vector)) AS score
                FROM document_chunks c
                JOIN documents d ON d.id = c.document_id
                JOIN chat_link_documents s ON s.document_id = d.id AND s.chat_link_id = :link
                WHERE d.status = \'ready\'
                ORDER BY c.embedding <=> CAST(:embedding AS vector)';
        $params = ['embedding' => self::vectorLiteral($embedding), 'link' => $linkId];
        if ($this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $sql .= ' LIMIT :limit';
            $params['limit'] = $limit;
        } else {
            $sql .= sprintf(' LIMIT %d', $limit);
        }

        $found = [];
        foreach ($this->db->execute($sql, $params)->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $found[] = $this->foundChunk($row);
        }

        return $found;
    }

    /**
     * Exact cosine search used when the pgvector extension is unavailable (shared
     * hosting without CREATE EXTENSION rights). Embeddings are stored as text in the
     * same column, so no schema change is needed — only the CAST(:embedding AS vector)
     * in replaceChunks() and this query are skipped.
     *
     * Small libraries only: O(number of chunks) per question, in PHP.
     */
    private function searchBruteForce(array $embedding, int $limit, string $linkId): array
    {
        $sql = 'SELECT c.id, c.document_id, c.chunk_index, c.heading, c.page, c.content,
                       d.original_name, c.embedding::text AS embedding_text
                FROM document_chunks c
                JOIN documents d ON d.id = c.document_id
                JOIN chat_link_documents s ON s.document_id = d.id AND s.chat_link_id = :link
                WHERE d.status = \'ready\'';
        $rows = $this->db->execute($sql, ['link' => $linkId])->fetchAll(\PDO::FETCH_ASSOC);
        $norm = sqrt(array_sum(array_map(static fn (float $v): float => $v * $v, $embedding))) ?: 1.0;
        $scored = [];
        foreach ($rows as $row) {
            $stored = self::parseVectorLiteral((string) ($row['embedding_text'] ?? ''));
            if ($stored === []) {
                continue;
            }
            $dot = 0.0;
            $mag = 0.0;
            foreach ($stored as $i => $value) {
                $dot += $value * ($embedding[$i] ?? 0.0);
                $mag += $value * $value;
            }
            $denom = (sqrt($mag) ?: 1.0) * $norm;
            // Cosine similarity, not distance: Answerer filters on score >= RAG_MIN_SCORE
            // and pgvector path returns 1 - distance, so the two must match.
            $row['score'] = $denom > 0 ? $dot / $denom : 0.0;
            $scored[] = $row;
        }
        usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $found = [];
        foreach (array_slice($scored, 0, max(1, $limit)) as $row) {
            $found[] = $this->foundChunk($row);
        }

        return $found;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function foundChunk(array $row): FoundChunk
    {
        return new FoundChunk(
            (int) $row['id'],
            (string) $row['document_id'],
            (string) $row['original_name'],
            (int) $row['chunk_index'],
            (string) $row['heading'],
            $row['page'] === null ? null : (int) $row['page'],
            (string) $row['content'],
            (float) ($row['score'] ?? 0),
        );
    }

    /**
     * @return list<float>
     */
    public static function parseVectorLiteral(string $literal): array
    {
        $trimmed = trim($literal, "[] \t\n\r");
        if ($trimmed === '') {
            return [];
        }
        return array_map('floatval', explode(',', $trimmed));
    }

    /**
     * Replace the whole document scope of a link (admin edit of "из каких документов читать").
     *
     * @param list<string> $documentIds
     */
    public function setLinkDocuments(string $linkId, array $documentIds): int
    {
        return (int) $this->db->transaction(function () use ($linkId, $documentIds): int {
            $this->db->execute('DELETE FROM chat_link_documents WHERE chat_link_id = :id', ['id' => $linkId]);
            $attached = 0;
            foreach (array_values(array_unique(array_filter($documentIds))) as $documentId) {
                $statement = $this->db->execute(
                    "INSERT INTO chat_link_documents (chat_link_id, document_id)
                     SELECT :link, d.id FROM documents d
                      WHERE d.id = :document AND d.status <> 'deleted'
                     ON CONFLICT DO NOTHING",
                    ['link' => $linkId, 'document' => $documentId],
                );
                $attached += $statement->rowCount();
            }

            return $attached;
        });
    }

    /**
     * @param list<string> $documentIds
     */
    public function attachDocuments(string $linkId, array $documentIds): int
    {
        $attached = 0;
        foreach (array_values(array_unique(array_filter($documentIds))) as $documentId) {
            $statement = $this->db->execute(
                "INSERT INTO chat_link_documents (chat_link_id, document_id)
                 SELECT :link, d.id FROM documents d
                  WHERE d.id = :document AND d.status <> 'deleted'
                 ON CONFLICT DO NOTHING",
                ['link' => $linkId, 'document' => $documentId],
            );
            $attached += $statement->rowCount();
        }

        return $attached;
    }

    /**
     * Documents attached to any (or one) chat, for the admin's scope editor.
     *
     * @return list<string>
     */
    public function attachedDocumentIds(?string $linkId = null): array
    {
        if ($linkId === null) {
            return [];
        }

        return $this->linkDocumentIds($linkId);
    }

    /**
     * Documents the admin can pick from when creating a chat (ready ones only).
     *
     * @return list<Document>
     */
    public function readyDocuments(): array
    {
        $rows = $this->db->select(
            "SELECT d.*, '' AS chat_link_label,
                    (SELECT count(*) FROM chat_link_documents s WHERE s.document_id = d.id) AS link_count
             FROM documents d
             WHERE d.status = 'ready'
             ORDER BY d.original_name ASC",
            [],
            Document::class,
        );

        return array_map(static fn (Document $document) => $document->normalize(), $rows);
    }

    /**
     * @return list<string> ids of documents currently attached to a link
     */
    public function linkDocumentIds(string $linkId): array
    {
        return array_map(
            static fn (array $row): string => (string) $row['document_id'],
            $this->db->execute('SELECT document_id FROM chat_link_documents WHERE chat_link_id = :id', ['id' => $linkId])
                ->fetchAll(\PDO::FETCH_ASSOC),
        );
    }

    public function linkHasDocument(string $linkId, string $documentId): bool
    {
        return (bool) $this->db->value(
            'SELECT 1 FROM chat_link_documents WHERE chat_link_id = :link AND document_id = :document',
            ['link' => $linkId, 'document' => $documentId],
        );
    }

    public function librarySize(): int
    {
        return (int) $this->db->value('SELECT count(*) FROM document_chunks');
    }

    public function readyDocumentCount(): int
    {
        return (int) $this->db->value('SELECT count(*) FROM documents WHERE status = \'ready\'');
    }

    public function countEvents(string $linkId, string $kind, \DateTimeInterface $since): int
    {
        return (int) $this->db->value(
            'SELECT count(*) FROM rate_events WHERE chat_link_id = :id AND kind = :kind AND created_at >= :since',
            ['id' => $linkId, 'kind' => $kind, 'since' => $since->format('Y-m-d H:i:sP')],
        );
    }

    public function recordEvent(string $linkId, string $kind): void
    {
        $this->db->execute(
            'INSERT INTO rate_events (chat_link_id, kind) VALUES (:id, :kind)',
            ['id' => $linkId, 'kind' => $kind],
        );
    }

}
