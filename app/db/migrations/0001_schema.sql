CREATE EXTENSION IF NOT EXISTS vector;

CREATE TABLE admins (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    password_hash text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE app_settings (
    key text PRIMARY KEY,
    value text NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE chat_links (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    token text NOT NULL UNIQUE,
    label text NOT NULL DEFAULT '',
    is_active boolean NOT NULL DEFAULT true,
    last_seen_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    revoked_at timestamptz
);

CREATE INDEX chat_links_active_idx ON chat_links (is_active) WHERE is_active;

CREATE TABLE chat_messages (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    chat_link_id uuid NOT NULL REFERENCES chat_links (id) ON DELETE CASCADE,
    role text NOT NULL CHECK (role IN ('user', 'assistant', 'system')),
    content text NOT NULL,
    sources jsonb NOT NULL DEFAULT '[]'::jsonb,
    llm_model text,
    latency_ms integer,
    created_at timestamptz NOT NULL DEFAULT now()
);

CREATE INDEX chat_messages_link_idx ON chat_messages (chat_link_id, created_at);

CREATE TABLE documents (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    chat_link_id uuid REFERENCES chat_links (id) ON DELETE SET NULL,
    original_name text NOT NULL,
    stored_name text NOT NULL,
    mime_type text NOT NULL,
    extension text NOT NULL,
    size_bytes bigint NOT NULL,
    sha256 char(64) NOT NULL,
    status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'processing', 'ready', 'failed', 'deleted')),
    error text,
    ocr_used boolean NOT NULL DEFAULT false,
    chunk_count integer NOT NULL DEFAULT 0,
    pages integer,
    processed_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);

CREATE INDEX documents_status_idx ON documents (status);
CREATE UNIQUE INDEX documents_sha256_idx ON documents (sha256) WHERE status <> 'deleted';

CREATE TABLE document_chunks (
    id bigserial PRIMARY KEY,
    document_id uuid NOT NULL REFERENCES documents (id) ON DELETE CASCADE,
    chunk_index integer NOT NULL,
    heading text NOT NULL DEFAULT '',
    page integer,
    content text NOT NULL,
    embedding vector(640) NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (document_id, chunk_index)
);

CREATE INDEX document_chunks_embedding_idx
    ON document_chunks USING hnsw (embedding vector_cosine_ops) WITH (m = 16, ef_construction = 64);

CREATE TABLE jobs (
    id bigserial PRIMARY KEY,
    type text NOT NULL,
    payload jsonb NOT NULL DEFAULT '{}'::jsonb,
    status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'reserved', 'done', 'failed')),
    attempts integer NOT NULL DEFAULT 0,
    available_at timestamptz NOT NULL DEFAULT now(),
    reserved_at timestamptz,
    error text,
    created_at timestamptz NOT NULL DEFAULT now(),
    finished_at timestamptz
);

CREATE INDEX jobs_pending_idx ON jobs (available_at) WHERE status = 'pending';

CREATE TABLE rate_events (
    id bigserial PRIMARY KEY,
    chat_link_id uuid NOT NULL REFERENCES chat_links (id) ON DELETE CASCADE,
    kind text NOT NULL CHECK (kind IN ('upload', 'question')),
    created_at timestamptz NOT NULL DEFAULT now()
);

CREATE INDEX rate_events_lookup_idx ON rate_events (chat_link_id, kind, created_at);
