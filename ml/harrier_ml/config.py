import os
from dataclasses import dataclass


def _bool(name: str, default: bool) -> bool:
    return os.getenv(name, "true" if default else "false").strip().lower() in {"1", "true", "yes", "on"}


@dataclass(frozen=True)
class Settings:
    model_dir: str
    model_file: str
    tokenizer_file: str
    model_url: str
    model_data_url: str
    tokenizer_url: str
    providers: tuple[str, ...]
    intra_threads: int
    max_seq_length: int
    chunk_tokens: int
    chunk_overlap_tokens: int
    ocr_enabled: bool
    ocr_lang: str
    ocr_dpi: int
    max_upload_mb: int
    task_token: str

    @classmethod
    def from_env(cls) -> "Settings":
        providers = ("CUDAExecutionProvider", "CPUExecutionProvider") if _bool("USE_GPU", False) else ("CPUExecutionProvider",)
        return cls(
            model_dir=os.getenv("MODEL_DIR", "/models/harrier-oss-v1-270m-onnx"),
            model_file=os.getenv("MODEL_FILE", "model_quantized.onnx"),
            tokenizer_file=os.getenv("TOKENIZER_FILE", "tokenizer.json"),
            model_url=os.getenv(
                "MODEL_URL",
                "https://models.curiosity.ai/harrier-oss-v1-270m-onnx/model_quantized.onnx",
            ),
            model_data_url=os.getenv(
                "MODEL_DATA_URL",
                "https://models.curiosity.ai/harrier-oss-v1-270m-onnx/model_quantized.onnx_data",
            ),
            tokenizer_url=os.getenv(
                "TOKENIZER_URL",
                "https://huggingface.co/microsoft/harrier-oss-v1-270m/resolve/main/tokenizer.json",
            ),
            providers=providers,
            intra_threads=int(os.getenv("INTRA_THREADS", "4")),
            max_seq_length=int(os.getenv("MAX_SEQ_LENGTH", "2048")),
            chunk_tokens=int(os.getenv("CHUNK_TOKENS", "400")),
            chunk_overlap_tokens=int(os.getenv("CHUNK_OVERLAP_TOKENS", "80")),
            ocr_enabled=_bool("OCR_ENABLED", True),
            ocr_lang=os.getenv("OCR_LANG", "rus+eng"),
            ocr_dpi=int(os.getenv("OCR_DPI", "250")),
            max_upload_mb=int(os.getenv("MAX_UPLOAD_MB", "100")),
            task_token=os.getenv("ML_TASK_TOKEN", ""),
        )
