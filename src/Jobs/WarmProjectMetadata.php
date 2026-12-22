<?php

namespace Kazaminosuke\ModManager\Jobs;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Kazaminosuke\ModManager\Contracts\AuthoritativeBatchProjectSourceInterface;
use Kazaminosuke\ModManager\Contracts\ProjectMetadataPeekManyInterface;
use Kazaminosuke\ModManager\Enums\ProjectSourceKey;
use Kazaminosuke\ModManager\Support\ProjectSourceRegistry;
use Throwable;

/**
 * Fills many projects' cache entries for one source from a single upstream
 * call, instead of each project's own SourceCache miss starting its own
 * individual revalidation process (see ProjectSourceRegistry::peekInstalled(),
 * which collects a render pass's misses and starts this once per
 * source rather than once per project).
 *
 * getProjectsByIds() already fetches in bulk where the source actually has
 * a bulk endpoint (Modrinth, CurseForge) and uses a bounded HTTP pool where
 * it doesn't (Hangar, Spigot, GitHub Releases) - either way, this reduces N background
 * jobs down to one. Overlapping cold-start jobs also take a per-project
 * fetch lock so shared IDs are requested once.
 *
 * Deliberately NOT throttled by WarmRequestThrottle: unlike
 * WarmCatalogSearch/WarmCatalogCacheCommand's speculative, nobody-may-be-
 * watching warming, this only ever runs because a user is actively
 * viewing their Installed tab right now (see peekInstalled()) - exactly
 * the "user-triggered" traffic the design calls out as staying
 * unthrottled, and the same treatment Stage 4's original per-project
 * dispatch already gave this work before this batching existed.
 */
final class WarmProjectMetadata
{
    /**
     * Lock TTL for overlapping exact-set jobs that share some ids without
     * sharing a uniqueId(). Must cover one upstream batch.
     */
    public int $timeout = 90;

    /**
     * Short: this exact set of misses is only meaningful until the next
     * Installed-tab render collects a (likely different, as items resolve)
     * set. A stale duplicate-suppression window here would just delay a
     * legitimately new batch.
     */
    public int $uniqueFor = 120;

    /** @param array<int, string> $projectIds */
    public function __construct(
        public readonly string $sourceKey,
        public readonly array $projectIds,
    ) {}

    public function uniqueId(): string
    {
        $ids = $this->normalizedProjectIds();
        sort($ids);

        return "warm_project_metadata:{$this->sourceKey}:".hash('sha256', implode(',', $ids));
    }

    public function handle(ProjectSourceRegistry $registry, ?CacheRepository $cache = null): void
    {
        $projectIds = $this->normalizedProjectIds();

        if ($projectIds === []) {
            return;
        }

        $source = $registry->getByValue($this->sourceKey);

        if (!$source) {
            return;
        }

        // Configuration may have changed between the browser's miss and this
        // background job. An unavailable source is not evidence that its projects
        // were removed, so retain the previous positive-only no-op behavior.
        if (!$source->isConfigured()) {
            return;
        }

        // Overlapping exact-set jobs can share some ids without sharing a
        // uniqueId(). Re-peek after the process starts so a preceding
        // job's completed entries (and retry-delayed failures) are removed
        // before any upstream call.
        if ($source instanceof ProjectMetadataPeekManyInterface) {
            $projectIds = $this->stillPendingProjectIds($source, $projectIds);

            if ($projectIds === []) {
                return;
            }
        }

        [$projectIds, $locks] = $this->claimExclusiveProjectIds($projectIds, $cache);

        if ($projectIds === []) {
            return;
        }

        try {
            try {
                if ($locks !== [] && $source instanceof ProjectMetadataPeekManyInterface) {
                    $projectIds = $this->stillPendingProjectIds($source, $projectIds);

                    if ($projectIds === []) {
                        return;
                    }
                }

                if ($source instanceof AuthoritativeBatchProjectSourceInterface) {
                    // Only the sources with a real batch endpoint make a missing
                    // id conclusive. Their fresh-only method prevents stale batch
                    // cache data from becoming a newly fresh negative entry.
                    $map = $source->getProjectsByIdsForMetadataWarm($projectIds);
                    $source->primeProjects($this->includeConfirmedMissingProjects($projectIds, $map));

                    return;
                }

                $map = $source->getProjectsByIds($projectIds);
            } catch (Throwable $exception) {
                report($exception);

                // Modrinth and CurseForge warm several individual metadata keys
                // through one authoritative batch cache key. The batch-level
                // failure marker alone is invisible to the Installed render path,
                // which reads those individual keys; fan its short retry cooldown
                // out without treating the projects as definitively missing.
                if ($source instanceof AuthoritativeBatchProjectSourceInterface) {
                    $source->deferProjectMetadataRetries($projectIds);
                }

                return;
            }

            if ($map !== []) {
                // Keep the claim until the individual entries are visible.
                $source->primeProjects($map);
            }
        } finally {
            $this->releaseProjectLocks($locks);
        }
    }

    /** @return array<int, string> */
    private function normalizedProjectIds(): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $projectId): string => trim((string) $projectId), $this->projectIds),
            static fn (string $projectId): bool => $projectId !== '',
        )));
    }

    /**
     * @param array<int, string> $projectIds
     * @param array<string, mixed> $projects
     * @return array<string, array<string, mixed>|null>
     */
    private function includeConfirmedMissingProjects(array $projectIds, array $projects): array
    {
        $byId = [];
        $bySlug = [];
        foreach ($projects as $project) {
            if (!is_array($project)) {
                continue;
            }
            foreach (['project_id', 'id'] as $field) {
                $value = $project[$field] ?? null;
                if ((is_string($value) || is_int($value)) && (string) $value !== '') {
                    $byId[(string) $value] = $project;
                }
            }
            if (is_string($project['slug'] ?? null) && $project['slug'] !== '') {
                $bySlug[strtolower($project['slug'])] = $project;
            }
        }

        $primed = [];

        foreach ($projectIds as $projectId) {
            if (array_key_exists($projectId, $projects)) {
                $primed[$projectId] = $projects[$projectId];

                continue;
            }

            // CurseForge canonicalizes numeric ids for its batch endpoint;
            // retain the id used by the per-project cache spec on the left.
            $canonicalNumericId = $this->sourceKey === ProjectSourceKey::CurseForge->value && ctype_digit($projectId)
                ? (string) (int) $projectId : null;
            if ($canonicalNumericId !== null && array_key_exists($canonicalNumericId, $projects)) {
                $primed[$projectId] = $projects[$canonicalNumericId];

                continue;
            }

            // Slugs can match without case; Modrinth's base62 IDs cannot.
            $primed[$projectId] = $byId[$projectId] ?? $bySlug[strtolower($projectId)] ?? null;
        }

        return $primed;
    }

    /**
     * @param array<int, string> $projectIds
     * @return array<int, string>
     */
    private function stillPendingProjectIds(ProjectMetadataPeekManyInterface $source, array $projectIds): array
    {
        $peeked = $source->peekProjects($projectIds);

        return array_values(array_filter(
            $projectIds,
            static fn (string $projectId): bool => ($peeked[$projectId]['pending'] ?? false) === true,
        ));
    }

    /**
     * @param array<int, string> $projectIds
     * @return array{0: array<int, string>, 1: list<Lock>}
     */
    private function claimExclusiveProjectIds(array $projectIds, ?CacheRepository $cache): array
    {
        if ($cache === null || !method_exists($cache, 'getStore')) {
            return [$projectIds, []];
        }

        $store = $cache->getStore();

        if (!$store instanceof LockProvider) {
            return [$projectIds, []];
        }

        $owned = [];
        $locks = [];
        $ttl = max(15, $this->timeout);

        foreach ($projectIds as $projectId) {
            $lock = $cache->lock($this->projectFetchLockKey($projectId), $ttl);

            if ($lock->get()) {
                $owned[] = $projectId;
                $locks[] = $lock;
            }
        }

        return [$owned, $locks];
    }

    /** @param list<Lock> $locks */
    private function releaseProjectLocks(array $locks): void
    {
        foreach ($locks as $lock) {
            try {
                $lock->release();
            } catch (Throwable) {
            }
        }
    }

    private function projectFetchLockKey(string $projectId): string
    {
        return 'mmr_warm_project:'.$this->sourceKey.':'.hash('sha256', $projectId);
    }
}
