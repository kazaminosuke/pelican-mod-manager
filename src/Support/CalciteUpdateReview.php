<?php

namespace Kazaminosuke\ModManager\Support;

use Kazaminosuke\ModManager\Sources\CalciteSource;

final class CalciteUpdateReview
{
    /**
     * @return array{project_id: string, title: string, current: ?string, target: string, from: ?string, to: string, token: string}|null
     */
    public static function forVersion(?array $installed, array $candidate): ?array
    {
        $to = $candidate['calcite_variant'] ?? null;
        $from = $candidate['calcite_previous_variant'] ?? null;
        if ($to === null || ($to !== CalciteSource::TRUSTED_NATIVE && ($installed === null || $from === $to))) {
            return null;
        }

        return [
            'project_id' => $candidate['project_id'],
            'title' => $candidate['name'] ?? $installed['project_title'] ?? $candidate['project_id'],
            'current' => $installed['version_number'] ?? null,
            'target' => $candidate['version_number'],
            'from' => $from,
            'to' => $to,
            // Store version IDs are the SHA-256 of the exact bundle.
            'token' => hash('sha256', json_encode([
                $candidate['project_id'], $installed['version_id'] ?? null, $installed['filename'] ?? null,
                $installed['version_number'] ?? null, $from, $candidate['id'], $candidate['version_number'], $to,
            ], JSON_THROW_ON_ERROR)),
        ];
    }
}
