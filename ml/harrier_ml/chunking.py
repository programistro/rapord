import re

_SPLIT = re.compile(r"(?<=[.!?…])\s+(?=[A-ZА-ЯЁ0-9«\"(\[])|\n+")


def split_sentences(text: str) -> list[str]:
    return [re.sub(r"\s+", " ", part).strip() for part in _SPLIT.split(text) if part and part.strip()]


def estimate_tokens(text: str) -> float:
    # Cyrillic is denser than English: ~3 characters per token on average.
    return max(1.0, len(text) / 3.0)


def chunk_blocks(blocks: list[dict], target_tokens: int = 400, overlap_tokens: int = 80) -> list[dict]:
    """Split extracted blocks into overlapping sentence-aligned chunks.

    Every chunk carries its heading path and page so the answer can cite the source.
    """
    units: list[tuple[str, int | None, str]] = []
    for block in blocks:
        path = block.get("path") or ""
        page = block.get("page")
        for sentence in split_sentences(block.get("text") or ""):
            units.append((path, page, sentence))
    if not units:
        return []

    chunks: list[dict] = []
    index = 0
    total = len(units)
    while index < total:
        path, page, _ = units[index]
        current = [units[index]]
        tokens = estimate_tokens(units[index][2])
        end = index + 1
        while end < total and tokens + estimate_tokens(units[end][2]) <= target_tokens:
            current.append(units[end])
            tokens += estimate_tokens(units[end][2])
            end += 1

        heading = path
        body = "\n".join(unit[2] for unit in current)
        text = f"{heading}\n\n{body}" if heading else body
        chunks.append(
            {
                "index": len(chunks),
                "path": heading,
                "page": page,
                "text": text,
                "tokens": int(round(tokens)),
            }
        )
        if end >= total:
            break

        # Step back by up to half a chunk to keep the overlap, but always make progress.
        overlap: list[tuple[str, int | None, str]] = []
        overlap_size = 0.0
        cursor = end - 1
        while (
            cursor > index
            and overlap_size < overlap_tokens
            and len(overlap) < (end - index) // 2
        ):
            overlap.insert(0, units[cursor])
            overlap_size += estimate_tokens(units[cursor][2])
            cursor -= 1
        index = end - len(overlap) if overlap else index + 1
    return chunks
