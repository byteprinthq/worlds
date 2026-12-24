<?php

declare(strict_types=1);

namespace Worlds;

/** server.properties: changes single lines and leaves every other one as it is. */
final class Properties
{
    public static function get(string $text, string $key): ?string
    {
        $found = null;
        foreach (preg_split('/\r\n|\n|\r/', $text) as $line) {
            if (preg_match('/^\s*([^#!=:\s][^=:\s]*)\s*[=:]?\s*(.*)$/s', $line, $part) && self::plain($part[1]) === $key) {
                $found = self::plain($part[2]);
            }
        }

        return $found;
    }

    /** @param array<string, string|null> $values null takes a line away */
    public static function set(string $text, array $values): string
    {
        $end = str_contains($text, "\r\n") ? "\r\n" : "\n";
        $lines = $text === '' ? [] : preg_split('/\r\n|\n|\r/', $text);
        $left = $values;
        foreach ($lines as $n => $line) {
            if (! preg_match('/^\s*([^#!=:\s][^=:\s]*)\s*[=:]?/', $line, $part)) {
                continue;
            }
            $key = self::plain($part[1]);
            if (array_key_exists($key, $values)) {
                if (array_key_exists($key, $left) && $values[$key] !== null) {
                    $lines[$n] = $key.'='.self::safe($values[$key]);
                } else {
                    unset($lines[$n]);
                }
                unset($left[$key]);
            }
        }
        while ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }
        foreach ($left as $key => $value) {
            if ($value !== null) {
                $lines[] = $key.'='.self::safe($value);
            }
        }

        return implode($end, $lines).$end;
    }

    private static function plain(string $value): string
    {
        $value = preg_replace_callback('/(?:\\\\u[0-9a-fA-F]{4})+/', fn (array $all): string => (string) json_decode('"'.$all[0].'"'), $value);

        return preg_replace('/\\\\(.)/s', '$1', (string) $value);
    }

    private static function safe(string $value): string
    {
        $value = str_replace(['\\', "\n", "\r", "\t"], ['\\\\', '', '', ' '], $value);
        // Spaces in front would be lost.
        $value = preg_replace('/^ /', '\\ ', $value);

        return preg_replace_callback('/[^\x20-\x7e]+/u', fn (array $all): string => trim((string) json_encode($all[0]), '"'), (string) $value) ?? '';
    }
}
