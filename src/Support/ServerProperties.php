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

    private const HORIZONTAL_WHITESPACE = " \t\f";

    /** @return array<string, string> */
    public static function resourcePackValues(string $content): array
    {
        $values = [];
        foreach (self::logicalLines(preg_split('/\r\n|\n|\r/', $content) ?: []) as [$line]) {
            if (preg_match(self::RESOURCE_PACK_LINE, $line, $matches) === 1) {
                // Java Properties re-escapes delimiters when Minecraft saves.
                $values[$matches[2]] = strtr(trim($matches[4] ?? ''), ['\\:' => ':', '\\=' => '=', '\\\\' => '\\']);
            }
        }

        return $values;
    }

    /** @return iterable<string> Continued property records with comments omitted. */
    public static function unfoldedLines(string $content): iterable
    {
        foreach (self::logicalLines(preg_split('/\r\n|\n|\r/', $content) ?: []) as [$line]) {
            yield $line;
        }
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

        $unterminated = false;
        foreach (self::logicalLines($lines) as $index => [$line, $lastIndex, $openAtEnd]) {
            if (preg_match(self::RESOURCE_PACK_LINE, $line, $matches) !== 1) {
                $unterminated = $openAtEnd;

                continue;
            }

            $key = $matches[2];
            $lines[$index] = $matches[1].$key.($matches[3] ?? '=').$values[$key];
            for ($continuation = $index + 1; $continuation <= $lastIndex; $continuation++) {
                unset($lines[$continuation]);
            }
            $seen[$key] = true;
        }

        if ($unterminated && count($seen) < count($values)) {
            // End the unrelated continuation before appending a new key.
            $lines[] = '';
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

    /**
     * Java Properties joins a line ending in an unescaped backslash to the
     * next line. Keep the physical line ranges so edits leave non-target
     * properties byte-for-byte unchanged.
     *
     * @param array<int, string> $lines
     * @return iterable<int, array{string, int, bool}>
     */
    private static function logicalLines(array $lines): iterable
    {
        $count = count($lines);
        for ($index = 0; $index < $count; $index++) {
            $start = $index;
            $line = $lines[$index];
            $first = ltrim($line, self::HORIZONTAL_WHITESPACE)[0] ?? null;
            if ($first === '#' || $first === '!') {
                continue;
            }

            $openAtEnd = false;
            while ((strlen($line) - strlen(rtrim($line, '\\'))) % 2 === 1) {
                $line = substr($line, 0, -1);
                if ($index + 1 === $count) {
                    $openAtEnd = true;

                    break;
                }

                $line .= ltrim($lines[++$index], self::HORIZONTAL_WHITESPACE);
            }

            yield $start => [$line, $index, $openAtEnd];
        }
    }
}
