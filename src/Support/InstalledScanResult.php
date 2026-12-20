<?php

namespace Kazaminosuke\ModManager\Support;

final class InstalledScanResult
{
    /**
     * A cached result younger than this skips routine scans. An older one is
     * still displayed, while a background scan compares the Wings directory
     * listing with recorded signatures. A changed listing can trigger an
     * earlier incremental scan without dropping the last known good result.
     */
    public const FRESH_SECONDS = 600;

    /** @param array<int, string> $unknownFiles */
    public function __construct(
        public readonly bool $successful,
        public readonly array $unknownFiles = [],
        public readonly int $diskFileCount = 0,
        public readonly bool $cacheHit = false,
        public readonly ?string $failure = null,
        public readonly ?int $checkedAt = null,
        public readonly ?string $directoryFingerprint = null,
    ) {}

    /** @param array<int, string> $unknownFiles */
    public static function success(array $unknownFiles, int $diskFileCount, ?int $checkedAt = null, ?string $directoryFingerprint = null): self
    {
        return new self(true, array_values($unknownFiles), $diskFileCount, checkedAt: $checkedAt ?? time(), directoryFingerprint: $directoryFingerprint);
    }

    /** @param array<int, string> $unknownFiles */
    public static function failed(string $failure, array $unknownFiles = [], int $diskFileCount = 0, ?string $directoryFingerprint = null): self
    {
        return new self(false, array_values($unknownFiles), $diskFileCount, failure: $failure, directoryFingerprint: $directoryFingerprint);
    }

    public function asCacheHit(): self
    {
        return new self(
            successful: $this->successful,
            unknownFiles: $this->unknownFiles,
            diskFileCount: $this->diskFileCount,
            cacheHit: true,
            failure: $this->failure,
            checkedAt: $this->checkedAt,
            directoryFingerprint: $this->directoryFingerprint,
        );
    }

    /**
     * A copy that describes the same files but must be revalidated soon,
     * e.g. after a scan could only partly identify them.
     */
    public function asStale(): self
    {
        return new self(
            successful: true,
            unknownFiles: $this->unknownFiles,
            diskFileCount: $this->diskFileCount,
            cacheHit: $this->cacheHit,
            checkedAt: null,
            directoryFingerprint: $this->directoryFingerprint,
        );
    }

    public function isFresh(?int $now = null): bool
    {
        return $this->checkedAt !== null
            && ($now ?? time()) - $this->checkedAt < self::FRESH_SECONDS;
    }

    /**
     * Apply one managed file change (install, update, or removal) without a
     * rescan. The count follows the directory: a filename that was not on
     * disk adds a file, a removed one drops it, and replacing a file in place
     * changes nothing. Keep freshness, and discard the old directory digest
     * unless the mutation proved a new one.
     */
    public function withFileChange(?string $addedFilename, ?string $removedFilename, bool $addedExisted, ?string $verifiedFingerprint = null): self
    {
        $unknownFiles = $this->unknownFiles;
        $diskFileCount = $this->diskFileCount;

        foreach ([$addedFilename, $removedFilename] as $filename) {
            if ($filename !== null) {
                $unknownFiles = array_values(array_filter(
                    $unknownFiles,
                    static fn (string $unknown): bool => strtolower($unknown) !== strtolower($filename),
                ));
            }
        }

        if ($addedFilename !== null && !$addedExisted) {
            $diskFileCount++;
        }

        if ($removedFilename !== null
            && ($addedFilename === null || strtolower($addedFilename) !== strtolower($removedFilename))) {
            $diskFileCount = max(0, $diskFileCount - 1);
        }

        return new self(
            successful: $this->successful,
            unknownFiles: $unknownFiles,
            diskFileCount: $diskFileCount,
            cacheHit: $this->cacheHit,
            failure: $this->failure,
            checkedAt: $this->checkedAt,
            directoryFingerprint: $verifiedFingerprint,
        );
    }

    /** @return array<string, mixed> */
    public function toCachePayload(): array
    {
        return [
            'schema_version' => 2,
            'successful' => $this->successful,
            'unknown_files' => $this->unknownFiles,
            'disk_file_count' => $this->diskFileCount,
            'checked_at' => $this->checkedAt,
            'directory_fingerprint' => $this->directoryFingerprint,
        ];
    }

    public static function fromCache(mixed $payload): ?self
    {
        if (!is_array($payload)
            || ($payload['schema_version'] ?? null) !== 2
            || ($payload['successful'] ?? null) !== true
            || !isset($payload['unknown_files'], $payload['disk_file_count'])
            || !is_array($payload['unknown_files'])
            || !is_int($payload['disk_file_count'])) {
            return null;
        }

        $unknownFiles = [];
        foreach ($payload['unknown_files'] as $filename) {
            if (is_string($filename) && $filename !== '') {
                $unknownFiles[] = $filename;
            }
        }

        // Results written before checked_at existed are valid but stale.
        $checkedAt = $payload['checked_at'] ?? null;

        return (new self(
            successful: true,
            unknownFiles: $unknownFiles,
            diskFileCount: $payload['disk_file_count'],
            checkedAt: is_int($checkedAt) ? $checkedAt : null,
            directoryFingerprint: is_string($payload['directory_fingerprint'] ?? null) ? $payload['directory_fingerprint'] : null,
        ))->asCacheHit();
    }
}
