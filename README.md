# rapord

A small RAG service: an admin uploads PDF/DOCX files to one shared knowledge base and
creates a chat link for a person. Each link can read **only** the documents the admin
picked for it. The chat page is public via its unguessable token until the admin closes it.

## Run locally

Requirements: Docker, Python 3, and the PHP image built by the launcher.

```bash
RAPORD_ADMIN_PASSWORD='choose-a-password' ./start.sh up
./start.sh restart   # restart web, worker, ml and ws; PostgreSQL keeps its data
./start.sh stop      # keeps the PostgreSQL data volume
```

Services started by `start.sh`:

| container    | address                  | role                                      |
|--------------|--------------------------|-------------------------------------------|
| `rapord-pg`  | `127.0.0.1:5544`         | PostgreSQL 16 + pgvector                  |
| `rapord-ml`  | `127.0.0.1:7124`         | Python extract/embed service (harrier ONNX, 640d) |
| `rapord-web` | `http://127.0.0.1:8088`  | PHP router + admin UI + chat UI            |
| `rapord-worker` | —                     | PostgreSQL job queue: chunk and embed files |
| `rapord-ws`  | `ws://127.0.0.1:8090/ws` | WebSocket: live document/job updates for the admin panel |

Admin panel: `http://127.0.0.1:8088/admin/login`. Fill `LLM_API_KEY` (OpenRouter) in `.env`
before asking questions; without it the chat returns a setup error rather than an answer.
The `/chat/{token}/upload` endpoint does not exist: uploads are admin-only.

Chat links and the WebSocket URL are built from the request's `Host` / `X-Forwarded-*`
headers, so they follow whatever domain the site is served on — no need to edit `APP_URL`
when hosting. Behind a reverse proxy set `X-Forwarded-Proto`/`X-Forwarded-Host`; if the WS
service is exposed on a different host/port than the web app, set `WS_PUBLIC_URL` (e.g.
`wss://rapord.example.com/ws`). `WS_SECRET` (shared by PHP and the WS service) signs the
short-lived tickets the browser uses to connect.

## What the admin can do

- upload PDF/DOCX into the shared knowledge base (duplicates are detected by SHA-256);
- retry a failed document, delete it, and see how many chats use it;
- pick documents when creating a chat link, then change that set later from the *Чаты* table;
- close a link (the page shows «Доступ закрыт», questions return HTTP 410).

## Retrieval and re-indexing

`document_chunks` stores one row per chunk with a `vector(640)` embedding. A search joins
`chat_link_documents`, so a chat can never retrieve text from documents outside its set.
`RAG_MIN_SCORE` filters candidates and a second, 24-token LLM check rejects fragments that
do not answer the question. `RAG_GROUNDING_CHECK=false` disables that check.

`LLM_REASONING=0` turns off hidden reasoning in OpenRouter. Without it a reasoning model
such as `nvidia/nemotron-3.5-lightning:free` can spend the whole `LLM_MAX_TOKENS` budget on
its private draft and return no visible text («Модель вернула пустой ответ»).

After changing extraction, chunking or the embedding model, re-index existing files:

```bash
docker exec rapord-web php bin/console documents:reindex
```

`documents:list`, `link:list` and `queue:stats` show the current state; `bin/console`
without arguments lists every command.

## Configuration

`.env` mirrors `.env.example`. The important knobs are `DATABASE_URL`, `STORAGE_PATH`
(a container path: `/project/storage/uploads`), `ML_URL`, `LLM_MODEL`, `LLM_API_KEY`,
`LLM_MAX_TOKENS_CAP`, `LLM_REASONING`, `RAG_TOP_K`, `RAG_MIN_SCORE` and `LINK_QUESTIONS_PER_DAY`.

Migrations live in `app/db/migrations` and are applied by `./start.sh up`; the scoped-link
tables were introduced by `0002_link_documents.sql`.
