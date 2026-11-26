ALTER TABLE documents ADD COLUMN uploaded_by uuid REFERENCES admins (id) ON DELETE SET NULL;

CREATE TABLE chat_link_documents (
    chat_link_id uuid NOT NULL REFERENCES chat_links (id) ON DELETE CASCADE,
    document_id uuid NOT NULL REFERENCES documents (id) ON DELETE CASCADE,
    added_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (chat_link_id, document_id)
);

CREATE INDEX chat_link_documents_document_idx ON chat_link_documents (document_id);

-- Existing links predate selection: give each one the documents that were uploaded from it
-- so nothing disappears silently; links without documents start with an empty scope.
INSERT INTO chat_link_documents (chat_link_id, document_id)
SELECT chat_link_id, id FROM documents
WHERE chat_link_id IS NOT NULL AND status <> 'deleted'
ON CONFLICT DO NOTHING;

UPDATE documents SET uploaded_by = (SELECT id FROM admins LIMIT 1) WHERE uploaded_by IS NULL;
