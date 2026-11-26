import io
import logging
import re

log = logging.getLogger("harrier.extract")

SUPPORTED_PDF = "application/pdf"
SUPPORTED_DOCX = "application/vnd.openxmlformats-officedocument.wordprocessingml.document"


class UnsupportedFile(ValueError):
    pass


def detect_kind(filename: str, content_type: str | None) -> str:
    name = (filename or "").lower()
    if name.endswith(".pdf") or content_type == SUPPORTED_PDF:
        return "pdf"
    if name.endswith(".docx") or content_type == SUPPORTED_DOCX:
        return "docx"
    if name.endswith(".doc"):
        raise UnsupportedFile("legacy .doc is not supported; save the file as .docx")
    raise UnsupportedFile("only PDF and DOCX files are supported")


def _clean(text: str) -> str:
    text = text.replace("\u00ad", "").replace("\r\n", "\n").replace("\r", "\n")
    text = re.sub(r"[ \t]+\n", "\n", text)
    text = re.sub(r"\n{3,}", "\n\n", text)
    return text.strip()


def extract_docx(data: bytes) -> list[dict]:
    import docx

    document = docx.Document(io.BytesIO(data))
    blocks: list[dict] = []
    headings: dict[int, str] = {}
    from docx.table import Table
    from docx.text.paragraph import Paragraph

    for item in document.iter_inner_content():
        if isinstance(item, Paragraph):
            text = item.text.strip()
            if not text:
                continue
            style = (item.style.name or "") if item.style is not None else ""
            match = re.match(r"(?:Heading|Заголовок)\s*(\d)", style)
            if match:
                level = int(match.group(1))
                headings = {lvl: title for lvl, title in headings.items() if lvl < level}
                headings[level] = text
                blocks.append({"path": " > ".join(headings.values()), "text": "", "page": None})
            else:
                blocks.append({"path": " > ".join(headings.values()), "text": text, "page": None})
        elif isinstance(item, Table):
            rows = []
            for row in item.rows:
                cells = [cell.text.strip().replace("\n", " ") for cell in row.cells]
                if any(cells):
                    rows.append(" | ".join(cells))
            if rows:
                blocks.append({"path": " > ".join(headings.values()), "text": "\n".join(rows), "page": None})
    return _merge(blocks)


def extract_pdf(data: bytes, ocr_enabled: bool, ocr_lang: str, ocr_dpi: int) -> tuple[list[dict], bool]:
    import pdfplumber

    blocks: list[dict] = []
    used_ocr = False
    with pdfplumber.open(io.BytesIO(data)) as pdf:
        page_count = len(pdf.pages)
        for number, page in enumerate(pdf.pages, start=1):
            text = _clean(page.extract_text(x_tolerance=2, y_tolerance=3) or "")
            if len(text) < 30 and ocr_enabled:
                text = _ocr_page(data, number, ocr_lang, ocr_dpi) or text
                used_ocr = used_ocr or bool(text)
            if not text:
                continue
            # The heading is embedded with the body; a "page N" prefix only adds noise
            # (every document starts with "Стр. 1") and dilutes the actual content.
            blocks.append({"path": _page_title(text), "text": text, "page": number})
    if not blocks and page_count:
        log.warning("pdf produced no text")
    return _merge(blocks), used_ocr


def _ocr_page(data: bytes, number: int, lang: str, dpi: int) -> str:
    try:
        import pytesseract
        from pdf2image import convert_from_bytes

        images = convert_from_bytes(data, dpi=dpi, first_page=number, last_page=number, fmt="png")
        return _clean(pytesseract.image_to_string(images[0], lang=lang))
    except Exception as exc:  # noqa: BLE001 - OCR is best effort
        log.warning("ocr failed on page %s: %s", number, exc)
        return ""


def _page_title(text: str) -> str:
    for line in text.split("\n")[:5]:
        candidate = line.strip(" .-–—\t")
        if 8 <= len(candidate) <= 110 and not candidate.endswith((".", ",", ";", ":")):
            return candidate
    return ""


def _merge(blocks: list[dict]) -> list[dict]:
    merged: list[dict] = []
    for block in blocks:
        if not block["text"]:
            if merged and merged[-1]["text"] == "":
                continue
            merged.append(block)
            continue
        if merged and merged[-1]["text"] and merged[-1]["path"] == block["path"] and merged[-1]["page"] == block["page"]:
            merged[-1]["text"] = merged[-1]["text"] + "\n" + block["text"]
        else:
            merged.append(dict(block))
    return merged


def extract(filename: str, content_type: str | None, data: bytes, settings) -> dict:
    kind = detect_kind(filename, content_type)
    ocr_used = False
    if kind == "docx":
        try:
            blocks = extract_docx(data)
        except Exception as exc:  # noqa: BLE001
            raise UnsupportedFile(f"cannot read DOCX: {exc}") from exc
    else:
        if not data.startswith(b"%PDF"):
            raise UnsupportedFile("file does not look like a PDF")
        blocks = []
        try:
            blocks, ocr_used = extract_pdf(data, settings.ocr_enabled, settings.ocr_lang, settings.ocr_dpi)
        except Exception as exc:  # noqa: BLE001
            log.warning("pdfplumber failed (%s), falling back to pypdf", exc)
            from pypdf import PdfReader

            reader = PdfReader(io.BytesIO(data))
            for number, page in enumerate(reader.pages, start=1):
                text = _clean(page.extract_text() or "")
                if text:
                    blocks.append({"path": f"Стр. {number}", "text": text, "page": number})
    return {"kind": kind, "blocks": blocks, "ocr_used": ocr_used}
