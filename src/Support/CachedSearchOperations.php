<?php

namespace Kazaminosuke\ModManager\Support;

/**
 * Applies the shared search-cache lifecycle after a source has built its
 * provider-specific fetch specification.
 *
 * A null specification is a conclusive, immediately available empty result
 * (for example, an unsupported type or a source without catalog search).
 * Keeping that rule here ensures search(), the cache probes, and warming do
 * not drift apart across source implementations.
 */
final class CachedSearchOperations
{
    public function __construct(
        private readonly SourceCache $cache,
    ) {}

    /** @return array{hits: array<int, mixed>, total_hits: int}|array<string, mixed> */
    public function search(?SourceFetchSpec $spec, ?float $inlineBudget = null): array
    {
        if ($spec === null) {
            return $this->emptyResult();
        }

        $result = $this->cache->swr($spec, CacheProfile::Search, $inlineBudget);
        $result = is_array($result) ? $result : $this->emptyResult();

        if (($result['hits'] ?? []) === [] && (int) ($result['total_hits'] ?? 0) === 0
            && $this->cache->hasSearchRefreshFailure($spec)) {
            $result['error'] = true;
        }

        return $result;
    }

    /**
     * A provider outage without usable search rows is different from a successful
     * search with no results. Preserve stale/partial rows and the normal
     * render budget; consult the failure marker only for an empty result.
     *
     * @return array{hits: array<int, mixed>, total_hits: int, error: bool}
     */
    public function searchWithStatus(?SourceFetchSpec $spec): array
    {
        $result = $this->search($spec);
        $hits = is_array($result['hits'] ?? null) ? $result['hits'] : [];
        $total = max(0, (int) ($result['total_hits'] ?? 0));

        return [
            'hits' => $hits,
            'total_hits' => $total,
            'error' => ($result['error'] ?? false) === true,
        ];
    }

    public function hasCached(?SourceFetchSpec $spec): bool
    {
        return $spec === null || $this->cache->peek($spec)['hit'];
    }

    public function hasFreshCached(?SourceFetchSpec $spec): bool
    {
        return $spec === null || $this->cache->peek($spec)['fresh'];
    }

    public function warm(?SourceFetchSpec $spec): bool
    {
        if ($spec === null) {
            return false;
        }

        $peeked = $this->cache->peek($spec);
        if ($peeked['hit'] && $peeked['fresh']) {
            return false;
        }

        return $this->cache->revalidate($spec, CacheProfile::Search);
    }

    /** @return array{hits: array<int, mixed>, total_hits: int} */
    private function emptyResult(): array
    {
        return ['hits' => [], 'total_hits' => 0];
    }
}
