<?php

namespace Kazaminosuke\ModManager\Support;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use stdClass;

final class CalciteStore
{
    public const ORIGIN = 'https://plugins.calcitemc.com';

    // Calcite's official_directory() pin for the offline signing key.
    private const ROOT_ID = 'official-root-1';

    private const ROOT_KEY = '3a63d70abc381a6b50eb41e53743c8b7bdf93908fd35909b8b30535661fc8ba3';

    public function fetch(float $timeout): array
    {
        $responses = Http::pool(fn ($pool) => [
            $pool->as('keys')->withoutRedirecting()->timeout($timeout)->get(self::ORIGIN.'/keys.json'),
            $pool->as('index')->withoutRedirecting()->timeout($timeout)->get(self::ORIGIN.'/index.json'),
        ]);
        $keys = json_decode($responses['keys']->throw()->body(), flags: JSON_THROW_ON_ERROR);
        $index = json_decode($responses['index']->throw()->body(), flags: JSON_THROW_ON_ERROR);
        self::assertCurrent($keys);
        self::assertCurrent($index);
        self::verify($keys, 'keys', self::ROOT_ID, self::ROOT_KEY);

        $onlineKeys = [];
        foreach ($keys->keys ?? [] as $key) {
            if (($key->not_after ?? 0) > time() && is_string($key->key_id ?? null)) {
                $onlineKeys[$key->key_id] = $key->public ?? '';
            }
        }

        $signer = $index->signature->key_id ?? '';
        self::verify($index, 'index', $signer, $onlineKeys[$signer] ?? '');
        if (!is_int($keys->index_floor ?? null) || $index->sequence < $keys->index_floor
            || !is_array($index->releases ?? null) || !is_array($index->withdrawn ?? null)) {
            throw new RuntimeException('Invalid Calcite Store index.');
        }

        $withdrawn = array_fill_keys(array_column($index->withdrawn, 'sha256'), true);
        $entries = [];
        foreach ($index->releases as $release) {
            $entry = $release->entry ?? null;
            $id = $entry->approval->id ?? '';
            $sha = $entry->approval->sha256 ?? '';
            if (!is_string($id) || !preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $id)
                || !is_string($sha) || !preg_match('/^[a-f0-9]{64}$/D', $sha)
                || isset($withdrawn[$sha])
                || ($entry->approval->decision ?? null) !== 'manually_approved'
                || ($entry->free ?? null) !== true || ($entry->schema_version ?? null) !== 1
                || !is_int($entry->approval->size ?? null) || $entry->approval->size <= 0
                || !is_string($entry->approval->version ?? null) || !is_int($release->order ?? null)) {
                continue;
            }

            $entrySigner = $entry->signature->key_id ?? '';
            self::verify($entry, 'entry', $entrySigner, $onlineKeys[$entrySigner] ?? '');
            $entries[$id][$sha] = (array) $entry + ['order' => $release->order];
        }
        foreach ($entries as &$versions) {
            uasort($versions, static fn (array $a, array $b): int => $b['order'] <=> $a['order']);
        }
        unset($versions);

        return ['expires' => min($keys->expires, $index->expires), 'entries' => $entries];
    }

    private static function assertCurrent(mixed $document): void
    {
        if (!$document instanceof stdClass || ($document->schema_version ?? null) !== 1
            || !is_int($document->sequence ?? null) || $document->sequence < 1
            || !is_int($document->issued ?? null) || $document->issued > time()
            || !is_int($document->expires ?? null) || $document->expires <= time()) {
            throw new RuntimeException('Calcite Store metadata is invalid or expired.');
        }
    }

    private static function verify(stdClass $document, string $type, string $signer, string $key): void
    {
        $signature = $document->signature ?? null;
        if (!$signature instanceof stdClass || ($signature->algorithm ?? null) !== 'Ed25519'
            || ($signature->directory ?? null) !== 'official' || ($signature->type ?? null) !== $type
            || ($signature->key_id ?? null) !== $signer || !preg_match('/^[a-f0-9]{64}$/D', $key)
            || !is_string($signature->hex ?? null) || !preg_match('/^[a-f0-9]{128}$/D', $signature->hex)) {
            throw new RuntimeException('Untrusted Calcite Store signature.');
        }

        $body = clone $document;
        $body->signature = clone $signature;
        unset($body->signature->hex);
        if (!sodium_crypto_sign_verify_detached(hex2bin($signature->hex), self::canonical($body), hex2bin($key))) {
            throw new RuntimeException('Invalid Calcite Store signature.');
        }
    }

    // RFC 8785 with the integer-only number domain used by Calcite's signed documents.
    private static function canonical(mixed $value): string
    {
        if ($value instanceof stdClass) {
            $members = (array) $value;
            uksort($members, static fn ($a, $b): int => strcmp(
                mb_convert_encoding((string) $a, 'UTF-16BE', 'UTF-8'),
                mb_convert_encoding((string) $b, 'UTF-16BE', 'UTF-8'),
            ));
            $parts = [];
            foreach ($members as $key => $member) {
                $parts[] = self::canonical((string) $key).':'.self::canonical($member);
            }

            return '{'.implode(',', $parts).'}';
        }
        if (is_array($value)) {
            return '['.implode(',', array_map(self::canonical(...), $value)).']';
        }
        if (is_float($value) || (is_int($value) && abs($value) > 9007199254740991)) {
            throw new RuntimeException('Invalid number in signed Calcite Store metadata.');
        }

        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
    }
}
