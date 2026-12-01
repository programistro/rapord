import logging
import os
import threading
import time
import urllib.request

import numpy as np
import onnxruntime as ort
from tokenizers import Tokenizer

from .config import Settings
from .prompts import DOCUMENT_INSTRUCTION, QUERY_INSTRUCTION

log = logging.getLogger("harrier.embedder")


def download_if_missing(url: str, path: str, retries: int = 5) -> None:
    if not url or os.path.exists(path):
        return
    tmp = path + ".part"
    os.makedirs(os.path.dirname(path), exist_ok=True)
    for attempt in range(1, retries + 1):
        offset = os.path.getsize(tmp) if os.path.exists(tmp) else 0
        req = urllib.request.Request(url)
        if offset:
            req.add_header("Range", f"bytes={offset}-")
        try:
            with urllib.request.urlopen(req, timeout=60) as resp, open(tmp, "ab") as out:
                if offset and resp.status != 206:
                    out.close()
                    open(tmp, "wb").close()
                    offset = 0
                total = resp.headers.get("Content-Length")
                log.info("downloading %s (from %s bytes, total %s)", url, offset, total)
                while True:
                    data = resp.read(1024 * 1024)
                    if not data:
                        break
                    out.write(data)
            os.replace(tmp, path)
            return
        except Exception as exc:  # noqa: BLE001 - network flakiness is expected here
            log.warning("download attempt %s/%s failed: %s", attempt, retries, exc)
            time.sleep(min(2 ** attempt, 20))
    raise RuntimeError(f"could not download {url} to {path}")


class HarrierEmbedder:
    """Runs harrier-oss-v1-270m ONNX (last-token pooling and L2 norm are inside the graph).

    Python has to reproduce tokenization exactly: pad on the left so real tokens end at the
    right edge of the matrix, matching `attention_mask.sum(dim=1) - 1` pooling. Getting the
    padding side wrong silently degrades retrieval instead of raising.
    """

    def __init__(self, settings: Settings):
        self.settings = settings
        self._lock = threading.Lock()
        self._session = None
        self._tokenizer = None

    def load(self) -> None:
        s = self.settings
        os.makedirs(s.model_dir, exist_ok=True)
        model_path = os.path.join(s.model_dir, s.model_file)
        tokenizer_path = os.path.join(s.model_dir, s.tokenizer_file)
        if s.model_data_url:
            data_name = os.path.basename(s.model_data_url)
            data_path = os.path.join(s.model_dir, data_name)
            download_if_missing(s.model_data_url, data_path)
        download_if_missing(s.model_url, model_path)
        download_if_missing(s.tokenizer_url, tokenizer_path)

        opts = ort.SessionOptions()
        opts.intra_op_num_threads = s.intra_threads
        opts.graph_optimization_level = ort.GraphOptimizationLevel.ORT_ENABLE_ALL
        available = ort.get_available_providers()
        providers = [p for p in s.providers if p in available] or ["CPUExecutionProvider"]
        self._session = ort.InferenceSession(model_path, sess_options=opts, providers=providers)
        self._tokenizer = Tokenizer.from_file(tokenizer_path)
        self._tokenizer.enable_truncation(max_length=s.max_seq_length)
        self._tokenizer.enable_padding(pad_id=0, pad_token="<pad>", direction="left")
        log.info(
            "harrier loaded: providers=%s inputs=%s outputs=%s",
            self._session.get_providers(),
            [i.name for i in self._session.get_inputs()],
            [o.name for o in self._session.get_outputs()],
        )

    @property
    def loaded(self) -> bool:
        return self._session is not None

    @property
    def providers(self) -> list[str]:
        return list(self._session.get_providers()) if self._session is not None else []

    @property
    def dim(self) -> int:
        return int(self._session.get_outputs()[0].shape[-1])

    def count_tokens(self, texts: list[str]) -> int:
        return sum(len(enc.ids) for enc in self._tokenizer.encode_batch(texts, add_special_tokens=False))

    def tokenize(self, texts: list[str], max_len: int) -> tuple[np.ndarray, np.ndarray]:
        encodings = self._tokenizer.encode_batch(texts)
        ids = np.asarray([enc.ids for enc in encodings], dtype=np.int64)
        mask = np.asarray([enc.attention_mask for enc in encodings], dtype=np.int64)
        return ids, mask

    def _encode(self, texts: list[str]) -> np.ndarray:
        if not texts:
            return np.zeros((0, self.dim), dtype=np.float32)
        ids, mask = self.tokenize(texts, self.settings.max_seq_length)
        with self._lock:
            vectors = self._session.run(["sentence_embedding"], {"input_ids": ids, "attention_mask": mask})[0]
        vectors = np.asarray(vectors, dtype=np.float32)
        norms = np.linalg.norm(vectors, axis=1, keepdims=True)
        return vectors / np.clip(norms, 1e-12, None)

    def embed_documents(self, texts: list[str], batch_size: int = 8) -> list[list[float]]:
        prepared = [DOCUMENT_INSTRUCTION + t for t in texts]
        out: list[list[float]] = []
        for start in range(0, len(prepared), batch_size):
            batch = prepared[start : start + batch_size]
            out.extend(v.tolist() for v in self._encode(batch))
        return out

    def embed_query(self, text: str) -> list[float]:
        return self._encode([QUERY_INSTRUCTION + text])[0].tolist()
