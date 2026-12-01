<?php

declare(strict_types=1);

namespace Rapord\Rag;

/**
 * Local text extraction for shared hosting (no Python/ML service available).
 *
 * PDF  -> smalot/pdfparser (pure PHP) or `pdftotext -layout` when installed.
 * DOCX -> word/document.xml via ZipArchive, with a pure-PHP ZIP reader fallback
 *         for hosts where ext-zip is not enabled.
 *
 * There is no OCR: Tesseract is a system binary that is not guaranteed on the
 * host. A scanned PDF without a text layer fails with a clear "no text" warning
 * instead of silently indexing garbage.
 */
final class LocalExtractor
{
    private const MAX_PDF_BYTES = 20 * 1024 * 1024;

    /** @var list<string> */
    private array $warnings = [];

    /**
     * @return array{kind:string, blocks:list<array{path:string,text:string,page:?int}>, ocr_used:bool, warnings:list<string>}
     */
    public function extract(string $absolutePath, string $filename, string $mimeType): array
    {
        $this->warnings = [];
        $name = strtolower($filename);
        $isDocx = str_ends_with($name, '.docx')
            || $mimeType === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        $kind = $isDocx ? 'docx' : 'pdf';

        $blocks = $isDocx
            ? $this->extractDocx($absolutePath)
            : $this->extractPdf($absolutePath);

        if ($blocks === []) {
            $this->warnings[] = 'no_text';
        }

        return [
            'kind' => $kind,
            'blocks' => $this->merge($blocks),
            'ocr_used' => false,
            'warnings' => $this->warnings,
        ];
    }

    /**
     * Split the extracted blocks into overlapping chunks (~targetTokens each).
     *
     * @return list<array{index:int, path:string, page:?int, text:string, tokens:int}>
     */
    public function chunk(array $blocks, int $targetTokens = 400, int $overlapTokens = 80): array
    {
        $units = [];
        foreach ($blocks as $block) {
            $path = (string) ($block['path'] ?? '');
            $page = isset($block['page']) ? (int) $block['page'] : null;
            foreach ($this->splitSentences((string) ($block['text'] ?? '')) as $sentence) {
                $units[] = [$path, $page, $sentence];
            }
        }
        if ($units === []) {
            return [];
        }

        $estimate = static fn (string $text): float => max(1.0, mb_strlen($text) / 3.0);
        $chunks = [];
        $index = 0;
        $total = count($units);
        while ($index < $total) {
            [$path, $page] = $units[$index];
            $current = [$units[$index]];
            $tokens = $estimate($units[$index][2]);
            $end = $index + 1;
            while ($end < $total && $tokens + $estimate($units[$end][2]) <= $targetTokens) {
                $current[] = $units[$end];
                $tokens += $estimate($units[$end][2]);
                ++$end;
            }
            $body = implode("\n", array_column($current, 2));
            $text = $path !== '' ? $path . "\n\n" . $body : $body;
            $chunks[] = [
                'index' => count($chunks),
                'path' => $path,
                'page' => $page,
                'text' => $text,
                'tokens' => (int) round($tokens),
            ];
            if ($end >= $total) {
                break;
            }
            $overlap = [];
            $overlapSize = 0.0;
            $cursor = $end - 1;
            while ($cursor > $index && $overlapSize < $overlapTokens && count($overlap) < intdiv($end - $index, 2)) {
                array_unshift($overlap, $units[$cursor]);
                $overlapSize += $estimate($units[$cursor][2]);
                --$cursor;
            }
            $index = $overlap !== [] ? $end - count($overlap) : $index + 1;
        }

        return $chunks;
    }

    /**
     * @return list<string>
     */
    private function splitSentences(string $text): array
    {
        $parts = preg_split('/(?<=[.!?…])\s+(?=[A-ZА-ЯЁ0-9«"(\[])|[\r\n]+/u', $text) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $part = trim((string) preg_replace('/\s+/u', ' ', $part));
            if ($part !== '') {
                $out[] = $part;
            }
        }

        return $out;
    }

    /**
     * @return list<array{path:string,text:string,page:?int}>
     */
    private function extractPdf(string $path): array
    {
        $size = filesize($path);
        if (is_int($size) && $size > self::MAX_PDF_BYTES) {
            throw new \RuntimeException('PDF больше 20 МБ — на тарифе с 256 МБ памяти такой файл не обработать');
        }
        $data = (string) file_get_contents($path);
        if (!str_starts_with($data, '%PDF')) {
            throw new \RuntimeException('файл не похож на PDF');
        }

        // 1. poppler gives the best layout if the host has it.
        $converted = $this->pdftotext($path);
        if ($converted !== null && $converted !== []) {
            return $converted;
        }
        // 2. Pure-PHP parser (composer dependency, always available).
        $parsed = $this->pdfParser($path);
        if ($parsed !== []) {
            return $parsed;
        }

        // No text layer at all: most likely a scan. OCR would be needed.
        $this->warnings[] = 'ocr_pdf';
        $this->warnings[] = 'ocr_unavailable';

        return [];
    }

    /**
     * @return list<array{path:string,text:string,page:?int}>|null
     */
    private function pdftotext(string $path): ?array
    {
        $binary = trim((string) (shell_exec('command -v pdftotext 2>/dev/null') ?? ''));
        if ($binary === '') {
            return null;
        }
        $tmpOut = tempnam(sys_get_temp_dir(), 'rapord-pdf-');
        if ($tmpOut === false) {
            return null;
        }
        $command = sprintf(
            '%s -layout -enc UTF-8 %s %s 2>/dev/null',
            escapeshellarg($binary),
            escapeshellarg($path),
            escapeshellarg($tmpOut),
        );
        shell_exec($command);
        $text = (string) file_get_contents($tmpOut);
        @unlink($tmpOut);
        if (trim($text) === '') {
            return null;
        }
        $blocks = [];
        foreach (preg_split('/\f/', $text) ?: [] as $number => $pageText) {
            $clean = $this->clean($pageText);
            if ($clean === '') {
                continue;
            }
            $blocks[] = ['path' => $this->pageTitle($clean), 'text' => $clean, 'page' => $number + 1];
        }

        return $blocks === [] ? null : $blocks;
    }

    /**
     * @return list<array{path:string,text:string,page:?int}>
     */
    private function pdfParser(string $path): array
    {
        if (!class_exists(\Smalot\PdfParser\Parser::class)) {
            $this->warnings[] = 'pdfparser_missing';
            return [];
        }
        try {
            $pdf = (new \Smalot\PdfParser\Parser())->parseFile($path);
            $blocks = [];
            foreach ($pdf->getPages() as $number => $page) {
                $clean = $this->clean($page->getText());
                if ($clean === '') {
                    continue;
                }
                $blocks[] = ['path' => $this->pageTitle($clean), 'text' => $clean, 'page' => $number + 1];
            }

            return $blocks;
        } catch (\Throwable $exception) {
            $this->warnings[] = 'pdfparser_error';
            error_log('[extract] pdfparser: ' . $exception->getMessage());

            return [];
        }
    }

    /**
     * @return list<array{path:string,text:string,page:?int}>
     */
    private function extractDocx(string $path): array
    {
        $xml = $this->docxXml($path);
        if ($xml === null) {
            $this->warnings[] = 'docx_unavailable';
            return [];
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        $blocks = [];
        $headings = [];
        foreach ($xpath->query('//w:body/w:p') as $paragraph) {
            $text = trim($this->nodeText($xpath, $paragraph));
            if ($text === '') {
                continue;
            }
            $styleNodes = $xpath->query('./w:pPr/w:pStyle/@w:val', $paragraph);
            $style = $styleNodes !== false && $styleNodes->length > 0 ? (string) $styleNodes->item(0)?->nodeValue : '';
            if (preg_match('/^(?:Heading|Заголовок)\s*(\d)/u', $style, $match) === 1) {
                $level = (int) $match[1];
                foreach (array_keys($headings) as $existing) {
                    if ($existing >= $level) {
                        unset($headings[$existing]);
                    }
                }
                $headings[$level] = $text;
                $path = implode(' > ', $headings);
                $blocks[] = ['path' => $path, 'text' => '', 'page' => null];
            } else {
                $blocks[] = ['path' => implode(' > ', $headings), 'text' => $text, 'page' => null];
            }
        }
        foreach ($xpath->query('//w:tbl') as $table) {
            $rows = [];
            foreach ($xpath->query('.//w:tr', $table) as $row) {
                $cells = [];
                foreach ($xpath->query('.//w:tc', $row) as $cell) {
                    $cells[] = trim(str_replace("\n", ' ', $this->nodeText($xpath, $cell)));
                }
                if (implode('', $cells) !== '') {
                    $rows[] = implode(' | ', $cells);
                }
            }
            if ($rows !== []) {
                $blocks[] = ['path' => implode(' > ', $headings), 'text' => implode("\n", $rows), 'page' => null];
            }
        }

        return $blocks;
    }

    private function docxXml(string $path): ?string
    {
        if (class_exists(\ZipArchive::class)) {
            $zip = new \ZipArchive();
            if ($zip->open($path) === true) {
                $xml = $zip->getFromName('word/document.xml');
                $zip->close();
                if (is_string($xml) && $xml !== '') {
                    return $xml;
                }
            }
        }

        return $this->readZipEntry((string) file_get_contents($path), 'word/document.xml');
    }

    /**
     * Minimal ZIP reader (stored + deflate) so DOCX works even without ext-zip.
     */
    private function readZipEntry(string $data, string $wanted): ?string
    {
        $length = strlen($data);
        // Locate the End Of Central Directory record.
        for ($i = $length - 22; $i >= max(0, $length - 65558); --$i) {
            if (substr($data, $i, 4) !== "\x50\x4b\x05\x06") {
                continue;
            }
            $count = unpack('v', substr($data, $i + 10, 2))[1] ?? 0;
            $offset = unpack('V', substr($data, $i + 16, 4))[1] ?? 0;
            $cursor = $offset;
            for ($n = 0; $n < $count; ++$n) {
                if (substr($data, $cursor, 4) !== "\x50\x4b\x01\x02") {
                    return null;
                }
                $method = unpack('v', substr($data, $cursor + 10, 2))[1] ?? 0;
                $compressed = unpack('V', substr($data, $cursor + 20, 4))[1] ?? 0;
                $nameLength = unpack('v', substr($data, $cursor + 28, 2))[1] ?? 0;
                $extraLength = unpack('v', substr($data, $cursor + 30, 2))[1] ?? 0;
                $commentLength = unpack('v', substr($data, $cursor + 32, 2))[1] ?? 0;
                $localOffset = unpack('V', substr($data, $cursor + 42, 4))[1] ?? 0;
                $name = substr($data, $cursor + 46, $nameLength);
                $cursor += 46 + $nameLength + $extraLength + $commentLength;
                if ($name !== $wanted) {
                    continue;
                }
                $localNameLength = unpack('v', substr($data, $localOffset + 26, 2))[1] ?? 0;
                $localExtraLength = unpack('v', substr($data, $localOffset + 28, 2))[1] ?? 0;
                $start = $localOffset + 30 + $localNameLength + $localExtraLength;
                $raw = substr($data, $start, $compressed);
                if ($method === 0) {
                    return $raw;
                }
                $inflated = @gzinflate($raw);

                return is_string($inflated) ? $inflated : null;
            }
        }

        return null;
    }

    private function nodeText(\DOMXPath $xpath, \DOMNode $node): string
    {
        $out = '';
        foreach ($xpath->query('.//w:t | .//w:tab | .//w:br', $node) as $child) {
            $out .= match ($child->localName) {
                't' => (string) $child->textContent,
                'tab' => "\t",
                'br' => "\n",
                default => '',
            };
        }

        return $out;
    }

    private function pageTitle(string $text): string
    {
        foreach (array_slice(explode("\n", $text), 0, 5) as $line) {
            $candidate = trim($line, " .-–—\t");
            $length = mb_strlen($candidate);
            if ($length >= 8 && $length <= 110 && !str_ends_with($candidate, '.') && !str_ends_with($candidate, ',')
                && !str_ends_with($candidate, ';') && !str_ends_with($candidate, ':')) {
                return $candidate;
            }
        }

        return '';
    }

    private function clean(string $text): string
    {
        $text = str_replace(["\u{00AD}", "\r\n", "\r"], ['', "\n", "\n"], $text);
        $text = (string) preg_replace('/[ \t]+\n/u', "\n", $text);
        $text = (string) preg_replace('/\n{3,}/u', "\n\n", $text);

        return trim($text);
    }

    /**
     * @param list<array{path:string,text:string,page:?int}> $blocks
     * @return list<array{path:string,text:string,page:?int}>
     */
    private function merge(array $blocks): array
    {
        $merged = [];
        foreach ($blocks as $block) {
            if ($block['text'] === '') {
                if ($merged === [] || $merged[array_key_last($merged)]['text'] !== '') {
                    $merged[] = $block;
                }
                continue;
            }
            $last = $merged === [] ? null : array_key_last($merged);
            if ($last !== null && $merged[$last]['text'] !== '' && $merged[$last]['path'] === $block['path']
                && $merged[$last]['page'] === $block['page']) {
                $merged[$last]['text'] .= "\n" . $block['text'];
            } else {
                $merged[] = $block;
            }
        }

        return $merged;
    }
}
