import logging
import os
import threading
from contextlib import asynccontextmanager
from typing import Literal

from fastapi import Depends, FastAPI, File, Form, Header, HTTPException, UploadFile
from pydantic import BaseModel, Field

from .chunking import chunk_blocks
from .config import Settings
from .embedder import HarrierEmbedder
from .extract import UnsupportedFile, extract

logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(name)s %(message)s")
log = logging.getLogger("harrier.api")


class ChunkOut(BaseModel):
    index: int
    path: str
    page: int | None
    text: str
    tokens: int


class ExtractResponse(BaseModel):
    kind: str
    filename: str
    text_length: int
    ocr_used: bool
    warnings: list[str]
    chunks: list[ChunkOut]


class EmbedRequest(BaseModel):
    texts: list[str] = Field(min_length=1, max_length=256)
    batch_size: int = Field(default=8, ge=1, le=32)


class EmbedResponse(BaseModel):
    model: str
    dim: int
    embeddings: list[list[float]]


class HealthResponse(BaseModel):
    status: Literal["ok", "loading", "error"]
    model_loaded: bool
    dim: int | None
    providers: list[str]
    detail: str | None = None


settings = Settings.from_env()
embedder = HarrierEmbedder(settings)
PRELOAD = os.getenv("PRELOAD_ON_STARTUP", "true").lower() in {"1", "true", "yes"}
state: dict = {"status": "loading", "error": None}


def _load_model() -> None:
    try:
        embedder.load()
        state["status"] = "ok"
    except Exception as exc:  # noqa: BLE001
        state["status"] = "error"
        state["error"] = str(exc)
        log.exception("model load failed")


@asynccontextmanager
async def lifespan(_: FastAPI):
    if PRELOAD:
        thread = threading.Thread(target=_load_model, name="harrier-load", daemon=True)
        thread.start()
        yield
        thread.join(timeout=1)
    else:
        # Embeddings now come from the API: this service only extracts text.
        state["status"] = "ok"
        yield


app = FastAPI(title="rapord ml", version="1.0.0", lifespan=lifespan)


def require_token(x_ml_token: str | None = Header(default=None)) -> None:
    if settings.task_token and x_ml_token != settings.task_token:
        raise HTTPException(status_code=401, detail="invalid ml token")


@app.get("/healthz", response_model=HealthResponse)
def healthz() -> HealthResponse:
    loaded = embedder.loaded
    return HealthResponse(
        status=state["status"],
        model_loaded=loaded,
        dim=embedder.dim if loaded else None,
        providers=embedder.providers if loaded else [],
        detail=state["error"],
    )


@app.post("/extract", response_model=ExtractResponse, dependencies=[Depends(require_token)])
async def extract_endpoint(
    file: UploadFile = File(...),
    filename: str | None = Form(default=None),
    content_type: str | None = Form(default=None),
) -> ExtractResponse:
    name = filename or file.filename or "document"
    data = await file.read()
    if not data:
        raise HTTPException(status_code=422, detail="empty file")
    if len(data) > settings.max_upload_mb * 1024 * 1024:
        raise HTTPException(status_code=413, detail="file too large")
    try:
        result = extract(name, content_type or file.content_type, data, settings)
    except UnsupportedFile as exc:
        raise HTTPException(status_code=422, detail=str(exc)) from exc

    chunks = chunk_blocks(result["blocks"], settings.chunk_tokens, settings.chunk_overlap_tokens)
    warnings: list[str] = []
    if result["ocr_used"]:
        warnings.append("ocr")
    if not chunks:
        warnings.append("no_text")
    return ExtractResponse(
        kind=result["kind"],
        filename=name,
        text_length=sum(len(b["text"]) for b in result["blocks"]),
        ocr_used=result["ocr_used"],
        warnings=warnings,
        chunks=[ChunkOut(**chunk) for chunk in chunks],
    )


@app.post("/embed", response_model=EmbedResponse, dependencies=[Depends(require_token)])
def embed_endpoint(request: EmbedRequest) -> EmbedResponse:
    if not embedder.loaded:
        raise HTTPException(status_code=503, detail="local model disabled; embeddings are served by the API")
    texts = [text for text in request.texts if text.strip()]
    if not texts:
        raise HTTPException(status_code=422, detail="no non-empty texts")
    vectors = embedder.embed_documents(texts, batch_size=request.batch_size)
    return EmbedResponse(model="harrier-oss-v1-270m", dim=embedder.dim, embeddings=vectors)


@app.post("/embed-query", response_model=EmbedResponse, dependencies=[Depends(require_token)])
def embed_query_endpoint(request: EmbedRequest) -> EmbedResponse:
    if not embedder.loaded:
        raise HTTPException(status_code=503, detail="local model disabled; embeddings are served by the API")
    query = request.texts[0].strip()
    if not query:
        raise HTTPException(status_code=422, detail="empty query")
    return EmbedResponse(model="harrier-oss-v1-270m", dim=embedder.dim, embeddings=[embedder.embed_query(query)])
