<?php

declare(strict_types=1);

namespace Rapord\Rag;

/**
 * Pure-PHP replacement for the Python /extract service. Used on alwaysdata Free,
 * where no long-running Python service can be started.
 */
final class LocalExtractionClient implements ExtractorClient
{
    public function __construct(
        private readonly ?LocalExtractor $extractor = null,
        private readonly int $chunkTokens = 400,
        private readonly int $chunkOverlapTokens = 80,
    ) {
    }

    public function extract(string $absolutePath, string $filename, string $mimeType): array
    {
        $extractor = $this->extractor ?? new LocalExtractor();
        $result = $extractor->extract($absolutePath, $filename, $mimeType);

        return [
            'chunks' => $extractor->chunk($result['blocks'], $this->chunkTokens, $this->chunkOverlapTokens),
            'ocr_used' => $result['ocr_used'],
            'warnings' => $result['warnings'],
        ];
    }

    public function health(): array
    {
        $pdf = class_exists(\Smalot\PdfParser\Parser::class)
            ? 'smalot/pdfparser'
            : (trim((string) (shell_exec('command -v pdftotext 2>/dev/null') ?? '')) !== '' ? 'pdftotext' : 'ОТСУТСТВУЕТ');
        $docx = class_exists(\ZipArchive::class) ? 'ZipArchive' : 'встроенный ZIP-ридер';

        return [
            'status' => $pdf === 'ОТСУТСТВУЕТ' ? 'error' : 'ok',
            'model_loaded' => false,
            'dim' => null,
            'detail' => "PHP: PDF={$pdf}, DOCX={$docx}; OCR сканов недоступен",
        ];
    }
}
