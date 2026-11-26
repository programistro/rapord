<?php

declare(strict_types=1);

namespace Rapord\Core;

final class Support
{
    public static function uuid4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    public static function randomToken(int $bytes = 32): string
    {
        return bin2hex(random_bytes($bytes));
    }

    public static function formatBytes(int $bytes): string
    {
        $units = ['Б', 'КБ', 'МБ', 'ГБ'];
        $value = (float) $bytes;
        $unit = 0;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return number_format($value, $value >= 100 || $unit === 0 ? 0 : 1, ',', ' ') . ' ' . $units[$unit];
    }

    /**
     * Seconds until the next local midnight, used as TTL for daily counters.
     */
    public static function secondsUntilTomorrow(?\DateTimeInterface $now = null): int
    {
        $zone = new \DateTimeZone($_ENV['APP_TIMEZONE'] ?? 'UTC');
        $now = \DateTimeImmutable::createFromInterface($now ?? new \DateTimeImmutable('now', $zone))->setTimezone($zone);
        $tomorrow = $now->setTime(0, 0)->modify('+1 day');

        return max(60, $tomorrow->getTimestamp() - $now->getTimestamp());
    }

    public static function html(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Minimal markdown -> HTML for assistant answers: headings, lists, code, bold,
     * and inline [n] citations rendered as source chips.
     */
    public static function markdownToHtml(string $markdown): string
    {
        $text = self::html($markdown);
        $text = preg_replace('/\[(\d{1,2})\]/u', '<span class="cite">[$1]</span>', $text) ?? $text;
        $text = preg_replace('/`([^`\n]+)`/u', '<code>$1</code>', $text) ?? $text;
        $text = preg_replace('/\*\*([^*\n]+)\*\*/u', '<strong>$1</strong>', $text) ?? $text;

        $html = [];
        $inList = false;
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $trimmed = trim($line);
            if (preg_match('/^#{1,6}\s+(.*)$/u', $trimmed, $match)) {
                if ($inList) {
                    $html[] = '</ul>';
                    $inList = false;
                }
                $html[] = '<h4>' . $match[1] . '</h4>';
                continue;
            }
            if (preg_match('/^[-*]\s+(.*)$/u', $trimmed, $match)) {
                if (!$inList) {
                    $html[] = '<ul>';
                    $inList = true;
                }
                $html[] = '<li>' . $match[1] . '</li>';
                continue;
            }
            if ($inList) {
                $html[] = '</ul>';
                $inList = false;
            }
            if ($trimmed !== '') {
                $html[] = '<p>' . $line . '</p>';
            }
        }
        if ($inList) {
            $html[] = '</ul>';
        }

        return implode("\n", $html);
    }
}
