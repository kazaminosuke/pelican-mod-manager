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
    // Scan the key and separator before decoding: escaped whitespace and
    // delimiters belong to the key, and the original spelling is kept on writes.
    private const PROPERTY_LINE = '/^([ \t\f]*)((?:\\\\.|[^ \t\f=:\\\\])+)(?:([ \t\f]*[=:][ \t\f]*|[ \t\f]+)(.*))?$/D';

    private const HORIZONTAL_WHITESPACE = " \t\f";

    /** @return array<string, string> */
    public static function resourcePackValues(string $content): array
    {
        $values = [];
        foreach (self::logicalLines(preg_split('/\r\n|\n|\r/', $content) ?: []) as [$line]) {
            if (preg_match(self::PROPERTY_LINE, $line, $matches) === 1 && ($key = self::resourcePackKey($matches[2])) !== null) {
                try {
                    // The separator already consumes leading whitespace. Java
                    // Properties preserves trailing spaces and tabs in the value.
                    $values[$key] = self::decodeValue($matches[4] ?? '');
                } catch (\InvalidArgumentException|\JsonException) {
                    // A malformed override cannot preserve an earlier value.
                    unset($values[$key]);
                }
            }
        }

        return $values;
    }

    private static function resourcePackKey(string $key): ?string
    {
        if (str_contains($key, '\\')) {
            try {
                $key = self::decodeValue($key);
            } catch (\InvalidArgumentException|\JsonException) {
                return null;
            }
        }

        return $key === 'resource-pack' || $key === 'resource-pack-sha1' ? $key : null;
    }

    /** @return iterable<string> Continued property records with comments omitted. */
    public static function unfoldedLines(string $content): iterable
    {
        foreach (self::logicalLines(preg_split('/\r\n|\n|\r/', $content) ?: []) as [$line]) {
            yield $line;
        }
    }

    /** Decode a single Java Properties value without altering the underlying file. */
    public static function decodeValue(string $value): string
    {
        // Match a UTF-16 surrogate pair together; decode other escapes one at a time.
        return preg_replace_callback(
            '~\\\\(u[dD][89a-bA-B][0-9a-fA-F]{2}\\\\u[dD][c-fC-F][0-9a-fA-F]{2}|u[0-9a-fA-F]{4}|.)~s',
            static fn (array $match): string => match ($match[1][0]) {
                'u' => strlen($match[1]) < 5
                    ? throw new \InvalidArgumentException('Malformed Java Unicode escape.')
                    : json_decode('"'.$match[0].'"', true, flags: JSON_THROW_ON_ERROR),
                't' => "\t",
                'n' => "\n",
                'r' => "\r",
                'f' => "\f",
                default => $match[1],
            },
            $value,
        ) ?? throw new \InvalidArgumentException('Malformed Java properties value.');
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
            if (preg_match(self::PROPERTY_LINE, $line, $matches) !== 1 || ($key = self::resourcePackKey($matches[2])) === null) {
                $unterminated = $openAtEnd;

                continue;
            }

            $lines[$index] = $matches[1].$matches[2].($matches[3] ?? '=').$values[$key];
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
