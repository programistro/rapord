<?php

declare(strict_types=1);

namespace Rapord\Rag;

use Rapord\Core\Support;

/**
 * Validates and stores an uploaded PDF/DOCX in a directory that is never web-served.
 *
 * The extension is derived from the detected MIME type, not from the client filename,
 * so `evil.php.pdf` or a mislabelled DOCX cannot land in public code.
 */
final class Uploads
{
    public const MAX_BYTES_DEFAULT = 100 * 1024 * 1024;

    private const ALLOWED = [
        'application/pdf' => ['pdf', 'PDF'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx', 'DOCX'],
    ];

    private bool $inflight;

    public function __construct(
        private readonly string $storagePath,
        private readonly int $maxBytes = self::MAX_BYTES_DEFAULT,
        ?bool $inflight = null,
    ) {
        // move_uploaded_file() only works for real HTTP uploads; CLI and tests use rename().
        $this->inflight = $inflight ?? (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg');
    }

    /**
     * @param array{name?: string, tmp_name?: string, size?: int, error?: int, type?: string} $file
     * @return array{original_name:string, stored_name:string, mime_type:string, extension:string, size_bytes:int, sha256:string}
     */
    public function accept(array $file): array
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new UploadException($this->uploadErrorMessage($error));
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_file($tmp)) {
            throw new UploadException('Файл не загрузился, попробуйте ещё раз.');
        }
        $size = (int) filesize($tmp);
        if ($size <= 0) {
            throw new UploadException('Файл пустой.');
        }
        if ($size > $this->maxBytes) {
            throw new UploadException(sprintf('Файл больше %s.', Support::formatBytes($this->maxBytes)));
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
        [$extension, $label] = self::ALLOWED[$mime] ?? throw new UploadException('Поддерживаются только PDF и DOCX.');
        $head = (string) file_get_contents($tmp, false, null, 0, 4);
        if ($mime === 'application/pdf' && $head !== '%PDF') {
            throw new UploadException('Файл повреждён или не является PDF.');
        }
        if ($mime !== 'application/pdf' && !str_starts_with($head, 'PK')) {
            throw new UploadException('Файл повреждён или не является DOCX.');
        }

        $original = $this->sanitizeName((string) ($file['name'] ?? 'document'), $extension);
        $sha = hash_file('sha256', $tmp);
        $stored = date('Y/m') . '/' . Support::uuid4() . '.' . $extension;
        $target = $this->storagePath . '/' . $stored;
        $directory = dirname($target);
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        @chmod($directory, 0775);
        clearstatcache(true, $tmp);
        $tmpSize = @filesize($tmp);
        if (!@rename($tmp, $target)) {
            $moved = false;
        } else {
            // rename() may report success but leave a file the storage mount never sees
            // (stale overlay/bind state); only trust it if the bytes are really there.
            clearstatcache(true, $target);
            $moved = @filesize($target) === $tmpSize && $tmpSize > 0;
            if (!$moved) {
                error_log(sprintf('[upload] rename %s -> %s produced %s bytes instead of %d', $tmp, $target, var_export(@filesize($target), true), $tmpSize));
                @unlink($target);
            }
        }
        if (!$moved) {
            // rename() failed (temp dir on another mount, or a target the storage mount
            // never received). Copy the verified bytes, flush them and confirm the size.
            $in = @fopen($tmp, 'rb');
            $out = @fopen($target, 'wb');
            $copied = false;
            if ($in !== false && $out !== false) {
                $copied = stream_copy_to_stream($in, $out) === $size;
                fflush($out);
                $copied = $copied && filesize($target) === $size;
            }
            if ($in !== false) {
                fclose($in);
            }
            if ($out !== false) {
                fclose($out);
            }
            if (!$copied) {
                @unlink($target);
                throw new \RuntimeException(sprintf(
                    'cannot copy upload (in=%s out=%s size=%d tmp=%s target=%s)',
                    $in !== false ? 'ok' : 'open failed',
                    $out !== false ? 'ok' : 'open failed',
                    $size,
                    $tmp,
                    $target,
                ));
            }
            @unlink($tmp);
        }
        @chmod($target, 0664);

        return [
            'original_name' => $original,
            'stored_name' => $stored,
            'mime_type' => $mime,
            'extension' => $extension,
            'size_bytes' => $size,
            'sha256' => (string) $sha,
        ];
    }

    private function sanitizeName(string $name, string $extension): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^\p{L}\p{N} ._()\-\[\]]+/u', '_', $name) ?? 'document';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name, " ._-");
        $name = mb_substr($name === '' ? 'document' : $name, 0, 180, 'UTF-8');

        // Extension always comes from the detected MIME type; the client name keeps the rest.
        $name = preg_replace('/\.[a-z0-9]{1,6}$/i', '', $name) ?? $name;

        return $name . '.' . $extension;
    }

    private function uploadErrorMessage(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Файл слишком большой.',
            UPLOAD_ERR_PARTIAL => 'Загрузка прервалась, попробуйте ещё раз.',
            UPLOAD_ERR_NO_FILE => 'Файл не выбран.',
            default => 'Не удалось загрузить файл (код ' . $code . ').',
        };
    }

    public function absolutePath(string $storedName): string
    {
        return $this->storagePath . '/' . $storedName;
    }

    public function maxBytes(): int
    {
        return $this->maxBytes;
    }
}
