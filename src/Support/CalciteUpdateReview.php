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
        $requested = $candidate['calcite_capabilities'] ?? [];
        $previous = $candidate['calcite_previous_capabilities'] ?? [];
        $added = array_values(array_diff($requested, $previous));
        if ($to === null || ($to !== CalciteSource::TRUSTED_NATIVE && ($installed === null || $from === $to) && $added === [])) {
            return null;
        }

        return [
            'project_id' => $candidate['project_id'],
            'title' => $candidate['name'] ?? $installed['project_title'] ?? $candidate['project_id'],
            'current' => $installed['version_number'] ?? null,
            'target' => $candidate['version_number'],
            'from' => $from,
            'to' => $to,
            'added' => $added,
            // Store version IDs are the SHA-256 of the exact bundle.
            'token' => hash('sha256', json_encode([
                $candidate['project_id'], $installed['version_id'] ?? null, $installed['filename'] ?? null,
                $installed['version_number'] ?? null, $from, $candidate['id'], $candidate['version_number'], $to, $added,
            ], JSON_THROW_ON_ERROR)),
        ];
    }

    /** @param list<array<string, mixed>> $plan */
    public static function forPlan(array $plan, array $installed): ?array
    {
        if ($plan === []) {
            return null;
        }
        $root = $plan[array_key_last($plan)];
        $review = self::forVersion($installed[$root['project_id']] ?? null, $root);
        if (count($plan) === 1) {
            return $review;
        }

        $steps = [];
        foreach ($plan as $candidate) {
            $id = $candidate['project_id'];
            $steps[] = [
                'id' => $id,
                'version' => $candidate['version_number'],
                'update' => isset($installed[$id]),
                'review' => self::forVersion($installed[$id] ?? null, $candidate),
            ];
        }

        return [
            'project_id' => $root['project_id'],
            'title' => $root['name'],
            'current' => $installed[$root['project_id']]['version_number'] ?? null,
            'target' => $root['version_number'],
            'steps' => $steps,
            'token' => hash('sha256', json_encode([array_column($plan, 'id'), $steps], JSON_THROW_ON_ERROR)),
        ];
    }
}
