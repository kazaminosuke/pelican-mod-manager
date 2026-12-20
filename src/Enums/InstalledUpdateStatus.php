<?php

namespace Kazaminosuke\ModManager\Enums;

use DateTimeImmutable;
use Exception;
use Kazaminosuke\ModManager\Support\ProjectPrimaryFile;

enum InstalledUpdateStatus: string
{
    case Checking = 'checking';
    case Failed = 'failed';
    case Unresolved = 'unresolved';
    case Current = 'current';
    case Older = 'older';
    case Available = 'available';
    case Manual = 'manual';

    public function canUpdate(): bool
    {
        return $this === self::Available || $this === self::Manual;
    }

    /**
     * Shared by the row badge, the confirmation action and bulk updates.
     * Project version IDs are opaque, not ordered version numbers.
     *
     * @param array<string, mixed> $installed
     * @param array<string, mixed>|null $candidate
     */
    public static function compare(array $installed, ?array $candidate): self
    {
        if ($candidate === null) {
            return self::Unresolved;
        }

        $id = $candidate['id'] ?? null;
        if (!is_string($id) || trim($id) === ''
            || (isset($candidate['project_id']) && $candidate['project_id'] !== ($installed['project_id'] ?? null))) {
            return self::Failed;
        }

        if ($id === ($installed['version_id'] ?? null)) {
            return self::Current;
        }

        $version = $candidate['version_number'] ?? null;
        if (!is_string($version) || trim($version) === '') {
            return self::Failed;
        }

        $primaryFile = ProjectPrimaryFile::fromVersion($candidate);
        // Providers can publish the exact same JAR under separate loader IDs.
        // Compare the bytes' identity, not the display version: a republished
        // release with the same version label can still contain a real update.
        if (self::sameArchive($installed['hashes'] ?? null, $primaryFile['hashes'] ?? null)) {
            return self::Current;
        }

        // A manually selected release may be newer than the newest one
        // matching the current loader/game filters. Never use installed_at
        // here: it is the time the file was imported, not its release date.
        $installedAt = self::published($installed);
        $candidateAt = self::published($candidate);
        if ($installedAt !== null && $candidateAt !== null && $installedAt != $candidateAt) {
            if ($candidateAt < $installedAt) {
                return self::Older;
            }
        } elseif (preg_match('/^v?(\d+\.\d+(?:\.\d+)?)$/iD', $version, $next)
            && preg_match('/^v?(\d+\.\d+(?:\.\d+)?)$/iD', (string) ($installed['version_number'] ?? ''), $current)
            && version_compare($next[1], $current[1], '<')) {
            // Missing or identical publication dates cannot establish order.
            // Compare only simple release numbers, not free-form tags or IDs.
            return self::Older;
        }

        if ($primaryFile !== null) {
            return self::Available;
        }

        return ($installed['source'] ?? null) === ProjectSourceKey::CurseForge->value
            && ($candidate['manual_update'] ?? false) === true
            ? self::Manual
            : self::Unresolved;
    }

    private static function sameArchive(mixed $installed, mixed $candidate): bool
    {
        if (!is_array($installed) || !is_array($candidate)) {
            return false;
        }

        foreach (['sha512' => 128, 'sha256' => 64] as $algorithm => $length) {
            $left = $installed[$algorithm] ?? null;
            $right = $candidate[$algorithm] ?? null;
            if (is_string($left) && is_string($right)
                && strlen($left) === $length && strlen($right) === $length
                && ctype_xdigit($left) && ctype_xdigit($right)) {
                return strcasecmp($left, $right) === 0;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $version */
    private static function published(array $version): ?DateTimeImmutable
    {
        $date = $version['date_published'] ?? null;
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}T/', $date)) {
            return null;
        }

        try {
            return new DateTimeImmutable($date);
        } catch (Exception) {
            return null;
        }
    }
}
