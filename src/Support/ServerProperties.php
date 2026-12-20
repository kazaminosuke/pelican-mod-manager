<?php

namespace Kazaminosuke\ModManager\Support;

/**
 * Small, format-preserving editor for the two resource-pack properties.
 * Server.properties is line-oriented rather than a strict parser format, so
 * comments, ordering, unrelated keys, and the file's newline style remain
 * untouched.
 */
final class ServerProperties
{
    // Java Properties keys are case-sensitive. Plain keys can be followed
    // by '=', ':', or horizontal whitespace (or have an empty value).
    private const RESOURCE_PACK_LINE = '/^([ \t\f]*)(resource-pack(?:-sha1)?)(?:([ \t\f]*[=:][ \t\f]*|[ \t\f]+)(.*))?$/D';

    /** @return array<string, string> */
    public static function resourcePackValues(string $content): array
    {
        $values = [];
        foreach (preg_split('/\r\n|\n|\r/', $content) ?: [] as $line) {
            if (preg_match(self::RESOURCE_PACK_LINE, $line, $matches) === 1) {
                // Java Properties re-escapes delimiters when Minecraft saves.
                $values[$matches[2]] = strtr(trim($matches[4] ?? ''), ['\\:' => ':', '\\=' => '=', '\\\\' => '\\']);
            }
        }

        return $values;
    }

    public static function withResourcePack(string $content, ?string $url, ?string $sha1): string
    {
        $newline = str_contains($content, "\r\n")
            ? "\r\n"
            : (str_contains($content, "\n") ? "\n" : (str_contains($content, "\r") ? "\r" : "\n"));
        $hasTrailingNewline = preg_match('/(?:\r\n|\n|\r)$/', $content) === 1;
        $lines = preg_split('/\r\n|\n|\r/', $content) ?: [];

        if ($hasTrailingNewline) {
            array_pop($lines);
        }

        if ($content === '') {
            $lines = [];
        }

        $values = [
            'resource-pack' => $url ?? '',
            'resource-pack-sha1' => $sha1 ?? '',
        ];
        $seen = [];

        foreach ($lines as $index => $line) {
            if (!is_string($line)
                || preg_match(self::RESOURCE_PACK_LINE, $line, $matches) !== 1) {
                continue;
            }

            $key = $matches[2];
            $lines[$index] = $matches[1].$key.($matches[3] ?? '=').$values[$key];
            $seen[$key] = true;
        }

        foreach ($values as $key => $value) {
            if (isset($seen[$key])) {
                continue;
            }

            $lines[] = $key.'='.$value;
        }

        $result = implode($newline, $lines);

        return $hasTrailingNewline ? $result.$newline : $result;
    }
}
