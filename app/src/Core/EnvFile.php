<?php

declare(strict_types=1);

namespace Rapord\Core;

/**
 * Minimal dotenv parser: KEY=value, optional surrounding quotes, # comments.
 *
 * parse_ini_file() is not used on purpose: unquoted URLs with `://` and values with
 * `#` or `;` are mangled by INI rules, and reserved words (yes/no/on/off) are cast.
 */
final class EnvFile
{
    /**
     * @return array<string, string>
     */
    public static function parse(string $contents): array
    {
        $values = [];
        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }
            $position = strpos($line, '=');
            if ($position === false) {
                continue;
            }
            $key = trim(substr($line, 0, $position));
            $value = trim(substr($line, $position + 1));
            if (!preg_match('/^[A-Z_][A-Z0-9_]*$/i', $key)) {
                continue;
            }
            if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
                $quote = $value[0];
                $end = strrpos($value, $quote);
                $value = $end !== false && $end > 0 ? substr($value, 1, $end - 1) : substr($value, 1);
                if ($quote === '"') {
                    $value = str_replace(['\\n', '\\"'], ["\n", '"'], $value);
                }
            } else {
                $hash = strpos($value, ' #');
                if ($hash !== false) {
                    $value = rtrim(substr($value, 0, $hash));
                }
            }
            $values[$key] = $value;
        }

        return $values;
    }

    /**
     * @return array<string, string>
     */
    public static function load(string $file): array
    {
        if (!is_file($file) || !is_readable($file)) {
            return [];
        }
        $contents = file_get_contents($file);

        return $contents === false ? [] : self::parse($contents);
    }
}
