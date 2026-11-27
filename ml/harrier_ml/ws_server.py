"""Live admin updates over WebSocket.

The PHP app cannot serve WebSockets (it runs on `php -S`), so this small service reads
PostgreSQL directly and pushes a snapshot of the document library + job queue to every
connected admin browser whenever something changes.

Auth: the browser fetches a short-lived HMAC ticket from PHP (`/admin/ws-token`) and
passes it as `?ticket=...`. We verify it with the shared WS_SECRET, so no PHP session
cookie is needed here.

Run: uvicorn harrier_ml.ws_server:app --host 127.0.0.1 --port 8090
"""

from __future__ import annotations

import asyncio
import hashlib
import hmac
import json
import logging
import os
import time
import urllib.parse
from typing import Any

import psycopg
from fastapi import FastAPI, WebSocket, WebSocketDisconnect

logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(name)s %(message)s")
log = logging.getLogger("rapord.ws")

WS_SECRET = os.getenv("WS_SECRET", "")
DATABASE_URL = os.getenv("DATABASE_URL", "")
POLL_SECONDS = float(os.getenv("WS_POLL_SECONDS", "1.5"))

app = FastAPI(title="rapord ws", version="1.0.0")


def _verify_ticket(ticket: str) -> bool:
    if not WS_SECRET or not ticket:
        return False
    parts = ticket.split(".")
    if len(parts) != 3:
        return False
    expires_s, nonce, signature = parts
    try:
        expires = int(expires_s)
    except ValueError:
        return False
    if expires < int(time.time()):
        return False
    payload = f"{expires_s}.{nonce}"
    expected = hmac.new(WS_SECRET.encode(), payload.encode(), hashlib.sha256).hexdigest()
    return hmac.compare_digest(expected, signature)


def _dsn() -> str:
    # psycopg accepts the postgres:// URL form directly.
    return DATABASE_URL


def _fetch_snapshot() -> dict[str, Any]:
    """Read the current library state. Kept in one connection per call for simplicity."""
    with psycopg.connect(_dsn(), autocommit=True) as conn:
        with conn.cursor() as cur:
            cur.execute(
                """
                SELECT d.id, d.original_name, d.mime_type, d.extension, d.size_bytes,
                       d.status, d.error, d.ocr_used, d.chunk_count, d.pages,
                       d.created_at,
                       (SELECT count(*) FROM chat_link_documents s WHERE s.document_id = d.id) AS link_count
                  FROM documents d
                 WHERE d.status <> 'deleted'
                 ORDER BY d.created_at DESC
                 LIMIT 200
                """
            )
            cols = [c.name for c in cur.description]
            documents = []
            for row in cur.fetchall():
                record = dict(zip(cols, row))
                record["id"] = str(record["id"])
                record["size_bytes"] = int(record.get("size_bytes") or 0)
                record["chunk_count"] = int(record.get("chunk_count") or 0)
                record["link_count"] = int(record.get("link_count") or 0)
                record["ocr_used"] = bool(record.get("ocr_used"))
                record["created_at"] = record["created_at"].strftime("%Y-%m-%d %H:%M:%S") if record.get("created_at") else ""
                documents.append(record)

            cur.execute(
                """
                SELECT COALESCE(SUM(chunk_count), 0) AS chunks,
                       COUNT(*) FILTER (WHERE status = 'ready') AS ready_count
                  FROM documents
                 WHERE status <> 'deleted'
                """
            )
            totals = cur.fetchone()
            chunks = int(totals[0] or 0)
            ready_count = int(totals[1] or 0)

            cur.execute("SELECT status, count(*) FROM jobs GROUP BY status")
            jobs = {"pending": 0, "reserved": 0, "done": 0, "failed": 0}
            for status, total in cur.fetchall():
                jobs[str(status)] = int(total)

    return {
        "type": "snapshot",
        "documents": documents,
        "stats": {"chunks": chunks, "ready_count": ready_count},
        "jobs": jobs,
        "at": int(time.time()),
    }


class Hub:
    def __init__(self) -> None:
        self.clients: set[WebSocket] = set()
        self._lock = asyncio.Lock()
        self._last_signature: str | None = None

    async def register(self, ws: WebSocket) -> None:
        async with self._lock:
            self.clients.add(ws)

    async def unregister(self, ws: WebSocket) -> None:
        async with self._lock:
            self.clients.discard(ws)

    async def broadcast(self, message: str) -> None:
        async with self._lock:
            targets = list(self.clients)
        dead = []
        for ws in targets:
            try:
                await ws.send_text(message)
            except Exception:  # noqa: BLE001
                dead.append(ws)
        if dead:
            async with self._lock:
                for ws in dead:
                    self.clients.discard(ws)

    def signature(self, snapshot: dict[str, Any]) -> str:
        docs = [(d["id"], d["status"], d["chunk_count"], d["error"], d["link_count"]) for d in snapshot["documents"]]
        return json.dumps([docs, snapshot["stats"], snapshot["jobs"]], sort_keys=True, default=str)

    async def poll_loop(self) -> None:
        while True:
            try:
                snapshot = await asyncio.to_thread(_fetch_snapshot)
                signature = self.signature(snapshot)
                if signature != self._last_signature:
                    self._last_signature = signature
                    await self.broadcast(json.dumps(snapshot, ensure_ascii=False))
            except Exception as exc:  # noqa: BLE001
                log.warning("snapshot failed: %s", exc)
            await asyncio.sleep(POLL_SECONDS)


hub = Hub()


@app.on_event("startup")
async def _startup() -> None:
    asyncio.create_task(hub.poll_loop())
    log.info("ws service started (poll=%ss)", POLL_SECONDS)


@app.get("/healthz")
def healthz() -> dict[str, str]:
    return {"status": "ok"}


@app.websocket("/ws")
async def ws_endpoint(ws: WebSocket) -> None:
    query = urllib.parse.parse_qs(ws.scope.get("query_string", b"").decode())
    ticket = (query.get("ticket") or [""])[0]
    if not _verify_ticket(ticket):
        await ws.close(code=4401)
        return
    await ws.accept()
    await hub.register(ws)
    try:
        # Send an immediate snapshot so the panel is fresh on connect.
        snapshot = await asyncio.to_thread(_fetch_snapshot)
        await ws.send_text(json.dumps(snapshot, ensure_ascii=False))
        while True:
            # We don't expect client messages; this keeps the connection open and
            # detects disconnects.
            await ws.receive_text()
    except WebSocketDisconnect:
        pass
    except Exception:  # noqa: BLE001
        pass
    finally:
        await hub.unregister(ws)
