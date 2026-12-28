<?php

namespace Kazaminosuke\ModManager\Support;

use RuntimeException;

/** Lossless, focused edits to Calcite's Java properties and capability TOML files. */
final class CalciteSettingsDocument
{
    /** @return list<string> */
    public static function list(string $properties, string $key): array
    {
        $value = self::propertyValue($properties, $key);

        return $value === null || trim($value) === '' ? [] : array_values(array_filter(
            preg_split('/[, ]+/', trim($value)) ?: [],
            static fn (string $item): bool => $item !== '',
        ));
    }

    public static function setListItem(string $properties, string $key, string $id, bool $enabled): string
    {
        self::assertId($id);
        $items = self::list($properties, $key);
        if (in_array($id, $items, true) === $enabled) {
            return $properties;
        }
        $items = array_values(array_filter($items, static fn (string $item): bool => $item !== $id));
        if ($enabled) {
            $items[] = $id;
        }

        return self::replaceProperty($properties, $key, implode(',', $items));
    }

    /** @return array{grant: list<string>, deny: list<string>} */
    public static function capabilities(string $toml, string $id): array
    {
        self::assertId($id);
        // Refuse alternate table declarations before adding a duplicate table.
        if (preg_match('/^\s*(?:["\']?plugins["\']?\s*=|\[\s*["\']?plugins["\']?\s*\]\s*$|["\']?plugins["\']?\s*\.)/m', $toml)) {
            throw new RuntimeException('Edit this Calcite capability table in the file manager.');
        }
        $section = self::pluginSection($toml, $id);
        $result = ['grant' => [], 'deny' => []];
        foreach ($result as $key => $_) {
            if (isset($section[$key])) {
                $result[$key] = self::parseStringArray($section[$key]);
            }
        }

        return $result;
    }

    public static function setCapability(string $toml, string $id, string $capability, string $key, bool $enabled): string
    {
        self::assertId($id);
        if (!in_array($key, ['grant', 'deny'], true) || preg_match('/\A[a-z][a-z0-9_]*\z/D', $capability) !== 1) {
            throw new RuntimeException('Invalid Calcite capability setting.');
        }

        $lines = preg_split('/\r\n|\n|\r/', $toml) ?: [];
        $eol = str_contains($toml, "\r\n") ? "\r\n" : "\n";
        $configured = self::capabilities($toml, $id);
        if (in_array($capability, $configured[$key], true) === $enabled) {
            return $toml;
        }
        $sectionHeader = '[plugins.'.self::quoteKey($id).']';
        $sectionStart = null;
        $sectionEnd = count($lines);
        $activeSection = false;
        foreach ($lines as $index => $line) {
            if (preg_match('/^\s*\[([^\]]+)\]\s*(?:#.*)?$/', $line, $match)) {
                if ($activeSection) {
                    $sectionEnd = $index;
                    break;
                }
                $activeSection = self::isPluginSection($match[1], $id);
                if ($activeSection) {
                    $sectionStart = $index;
                }
            }
        }

        if ($sectionStart === null) {
            if ($lines !== [] && end($lines) !== '') {
                $lines[] = '';
            }
            $lines[] = $sectionHeader;
            $lines[] = $key.' = []';
            $sectionStart = count($lines) - 2;
            $sectionEnd = count($lines);
        }

        $matching = [];
        for ($index = $sectionStart + 1; $index < $sectionEnd; $index++) {
            if (preg_match('/^\s*["\']?'.preg_quote($key, '/').'["\']?\s*=\s*(.*?)\s*(?:#.*)?$/', $lines[$index], $match)) {
                $matching[$index] = $match[1];
            }
        }
        if (count($matching) > 1) {
            throw new RuntimeException("Duplicate [$key] entries for Calcite plugin [$id].");
        }

        $values = $matching === [] ? [] : self::parseStringArray(reset($matching));
        $values = array_values(array_filter($values, static fn (string $value): bool => $value !== $capability));
        if ($enabled) {
            $values[] = $capability;
        }
        $replacement = $key.' = ['.implode(', ', array_map(static fn (string $value): string => '"'.$value.'"', $values)).']';
        if ($matching !== []) {
            $lineIndex = array_key_first($matching);
            $comment = preg_match('/(#.*)$/', $lines[$lineIndex], $commentMatch) ? ' '.$commentMatch[1] : '';
            $lines[$lineIndex] = $replacement.$comment;
        } else {
            array_splice($lines, $sectionEnd, 0, [$replacement]);
        }

        return implode($eol, $lines);
    }

    /** @return array<string, string> */
    private static function pluginSection(string $toml, string $id): array
    {
        $active = false;
        $section = [];
        foreach (preg_split('/\r\n|\n|\r/', $toml) ?: [] as $line) {
            if (preg_match('/^\s*\[([^\]]+)\]\s*(?:#.*)?$/', $line, $match)) {
                $active = self::isPluginSection($match[1], $id);
            } elseif ($active && preg_match('/^\s*["\']?(grant|deny)["\']?\s*=\s*(.*?)\s*(?:#.*)?$/', $line, $match)) {
                if (array_key_exists($match[1], $section)) {
                    throw new RuntimeException("Duplicate [{$match[1]}] entries for Calcite plugin [$id].");
                }
                $section[$match[1]] = $match[2];
            }
        }

        return $section;
    }

    /** @return list<string> */
    private static function parseStringArray(string $value): array
    {
        if (preg_match('/\A\[\s*(?:"[a-z][a-z0-9_]*"\s*(?:,\s*"[a-z][a-z0-9_]*"\s*)*)?\]\z/D', $value) !== 1) {
            throw new RuntimeException('Cannot safely edit an unrecognized Calcite capability array.');
        }
        preg_match_all('/"([a-z][a-z0-9_]*)"/', $value, $matches);

        return array_values(array_unique($matches[1]));
    }

    private static function propertyValue(string $properties, string $key): ?string
    {
        $values = [];
        if (preg_match('/(?<!\\\\)\\\\(?:\r\n|\n|\r)|^([^#!\r\n]*\\\\)/m', $properties)) {
            throw new RuntimeException('Edit escaped Calcite properties in the file manager.');
        }
        foreach (preg_split('/\r\n|\n|\r/', $properties) ?: [] as $line) {
            if (preg_match('/^\s*'.preg_quote($key, '/').'(?:\s*[=:]\s*|\s+)(.*?)\s*$/', $line, $match)) {
                $values[] = $match[1];
            }
        }
        if (count($values) > 1) {
            throw new RuntimeException("Duplicate Calcite property [$key]; resolve it manually first.");
        }

        return $values[0] ?? null;
    }

    private static function replaceProperty(string $properties, string $key, string $value): string
    {
        self::propertyValue($properties, $key);
        $lines = preg_split('/\r\n|\n|\r/', $properties) ?: [];
        $found = false;
        foreach ($lines as &$line) {
            if (preg_match('/^(\s*)'.preg_quote($key, '/').'(\s*[=:]\s*|[ \t]+).*$/', $line, $match)) {
                $line = $match[1].$key.$match[2].$value;
                $found = true;
            }
        }
        unset($line);
        if (!$found) {
            if ($lines !== [] && end($lines) !== '') {
                $lines[] = '';
            }
            $lines[] = $key.'='.$value;
        }

        return implode(str_contains($properties, "\r\n") ? "\r\n" : "\n", $lines);
    }

    private static function isPluginSection(string $header, string $id): bool
    {
        return preg_match('/\A\s*(?:plugins|"plugins"|\'plugins\')\s*\.\s*(?:'.preg_quote($id, '/').'|"'.preg_quote($id, '/').'"|\''.preg_quote($id, '/').'\')\s*\z/D', $header) === 1;
    }

    private static function quoteKey(string $id): string
    {
        self::assertId($id);

        return $id;
    }

    private static function assertId(string $id): void
    {
        if (preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $id) !== 1) {
            throw new RuntimeException('Invalid Calcite plugin ID.');
        }
    }
}
