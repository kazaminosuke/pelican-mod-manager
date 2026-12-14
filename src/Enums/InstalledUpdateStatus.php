<?php

namespace Kazaminosuke\ModManager\Enums;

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

        // A manually selected release may be newer than the newest one
        // matching the current loader/game filters. Never use installed_at
        // here: it is the time the file was imported, not its release date.
        $installedAt = self::published($installed);
        $candidateAt = self::published($candidate);
        if ($installedAt !== null && $candidateAt !== null) {
            if ($candidateAt < $installedAt) {
                return self::Older;
            }
        } elseif (preg_match('/^v?(\d+\.\d+(?:\.\d+)?)$/iD', $version, $next)
            && preg_match('/^v?(\d+\.\d+(?:\.\d+)?)$/iD', (string) ($installed['version_number'] ?? ''), $current)
            && version_compare($next[1], $current[1], '<')) {
            // Legacy metadata lacks publication dates. Only compare simple
            // numeric release names, never free-form tags, IDs or filenames.
            return self::Older;
        }

        if (ProjectPrimaryFile::fromVersion($candidate) !== null) {
            return self::Available;
        }

        return ($installed['source'] ?? null) === ProjectSourceKey::CurseForge->value
            && ($candidate['manual_update'] ?? false) === true
            ? self::Manual
            : self::Unresolved;
    }

    /** @param array<string, mixed> $version */
    private static function published(array $version): ?int
    {
        $date = $version['date_published'] ?? null;
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}T/', $date)) {
            return null;
        }

        $timestamp = strtotime($date);

        return $timestamp === false ? null : $timestamp;
    }
}
