<?php

namespace Kazaminosuke\ModManager\Sources;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Illuminate\Support\Str;
use Kazaminosuke\ModManager\Contracts\BatchLatestVersionSourceInterface;
use Kazaminosuke\ModManager\Contracts\ProjectMetadataPeekManyInterface;
use Kazaminosuke\ModManager\Contracts\ProjectSourceInterface;
use Kazaminosuke\ModManager\Contracts\SourceFetchHandlerInterface;
use Kazaminosuke\ModManager\Enums\ProjectSourceKey;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Services\InstalledProjectService;
use Kazaminosuke\ModManager\Support\CacheProfile;
use Kazaminosuke\ModManager\Support\CalciteDependencyResolver;
use Kazaminosuke\ModManager\Support\CalciteRuntime;
use Kazaminosuke\ModManager\Support\CalciteStore;
use Kazaminosuke\ModManager\Support\InstalledMetadataDocument;
use Kazaminosuke\ModManager\Support\LatestVersionLookupResult;
use Kazaminosuke\ModManager\Support\SourceCache;
use Kazaminosuke\ModManager\Support\SourceFetchSpec;
use Kazaminosuke\ModManager\Support\WingsRemoteFilesystem;
use RuntimeException;
use Throwable;
use WeakMap;

final class CalciteSource implements BatchLatestVersionSourceInterface, ProjectMetadataPeekManyInterface, ProjectSourceInterface, SourceFetchHandlerInterface
{
    public const TRUSTED_NATIVE = 'Trusted Native';

    private readonly SourceFetchSpec $index;

    /** @var WeakMap<Server, CalciteRuntime> */
    private readonly WeakMap $runtimes;

    public function __construct(private readonly SourceCache $cache, private readonly CalciteStore $store)
    {
        $this->index = new SourceFetchSpec($this->getKey()->value, 'index');
        $this->runtimes = new WeakMap();
    }

    public function getKey(): ProjectSourceKey
    {
        return ProjectSourceKey::Calcite;
    }

    public function getLabel(): string
    {
        return $this->getKey()->getLabel();
    }

    public function isConfigured(): bool
    {
        return extension_loaded('sodium');
    }

    public function supportsProjectType(ProjectType $type): bool
    {
        return $type === ProjectType::Plugin;
    }

    public function supportsSearch(): bool
    {
        return true;
    }

    public function supportsHashLookup(): bool
    {
        return true;
    }

    public function getHashAlgorithm(): string
    {
        return 'sha256';
    }

    public function fetchSourceData(SourceFetchSpec $spec, float $timeoutSeconds): array
    {
        return $this->store->fetch($timeoutSeconds);
    }

    public function emptySourceData(SourceFetchSpec $spec): array
    {
        return [];
    }

    public function search(Server $server, ProjectType $type, int $page, ?string $search = null, array $filters = []): array
    {
        try {
            $runtime = $this->runtime($server);
            $entries = $this->currentEntries($this->cache->swr($this->index, CacheProfile::Search));
        } catch (Throwable $error) {
            report($error);

            return ['hits' => [], 'total_hits' => 0, 'error' => true];
        }

        $query = mb_strtolower(trim((string) $search));
        $categories = (array) ($filters['categories'] ?? []);
        $hits = [];
        foreach ($entries as $id => $versions) {
            foreach ($versions as $entry) {
                $variant = $runtime->variant($entry);
                if ($variant === null) {
                    continue;
                }

                $project = $this->project($id, $entry);
                $text = implode(' ', [$id, $project['title'], $project['description'], ...($entry['tags'] ?? [])]);
                if (($query === '' || str_contains(mb_strtolower($text), $query))
                    && ($categories === [] || in_array($entry['category'] ?? '', $categories, true))) {
                    $hits[] = $project + ['calcite_variant' => $variant];
                }
                break;
            }
        }
        if (($filters['sort'] ?? null) === 'updated') {
            usort($hits, static fn (array $a, array $b): int => $b['release_order'] <=> $a['release_order']);
        }

        return ['hits' => array_slice($hits, (max(1, $page) - 1) * 20, 20), 'total_hits' => count($hits)];
    }

    public function catalogCategoryOptions(): array
    {
        $index = $this->cache->peek($this->index)['data'];
        if (($index['expires'] ?? 0) <= time()) {
            return [];
        }

        $options = [];
        foreach ($index['entries'] as $versions) {
            foreach ($versions as $entry) {
                $category = $entry['category'] ?? 'other';
                $options[$category] = Str::headline($category);
            }
        }
        asort($options);

        return $options;
    }

    public function hasCachedSearch(Server $server, ProjectType $type, int $page, ?string $search = null, array $filters = []): bool
    {
        return ($this->cache->peek($this->index)['data']['expires'] ?? 0) > time();
    }

    public function hasFreshCachedSearch(Server $server, ProjectType $type, int $page, ?string $search = null, array $filters = []): bool
    {
        $state = $this->cache->peek($this->index);

        return $state['fresh'] && ($state['data']['expires'] ?? 0) > time();
    }

    public function warmSearch(Server $server, ProjectType $type, int $page, ?string $search = null, array $filters = []): bool
    {
        return $this->cache->revalidate($this->index, CacheProfile::Search);
    }

    public function getProject(string $projectId): ?array
    {
        return $this->getProjectsByIds([$projectId])[$projectId] ?? null;
    }

    public function getProjectsByIds(array $projectIds): array
    {
        return $this->projects($projectIds, $this->entries());
    }

    public function peekProject(string $projectId, bool $dispatchOnMiss = true): array
    {
        return $this->peekProjects([$projectId], $dispatchOnMiss)[$projectId];
    }

    public function peekProjects(array $projectIds, bool $dispatchOnMiss = false): array
    {
        $state = $dispatchOnMiss
            ? $this->cache->swrDeferred($this->index, CacheProfile::Search)
            : $this->cache->peek($this->index);
        $valid = ($state['data']['expires'] ?? 0) > time();
        $projects = $valid ? $this->projects($projectIds, $state['data']['entries']) : [];
        $retryDelayed = !$valid && ($state['retry_delayed'] ?? false);
        $result = [];
        foreach ($projectIds as $id) {
            $result[$id] = [
                'data' => $projects[$id] ?? null,
                'pending' => !$valid && !$retryDelayed && ($state['pending'] ?? !$dispatchOnMiss),
                'retry_delayed' => $retryDelayed,
            ];
        }

        return $result;
    }

    public function primeProjects(array $dataByProjectId): void
    {
        // Project metadata is derived directly from the shared verified index.
    }

    public function resolveProjectByIdentifier(string $identifier): ?array
    {
        return $this->getProject($identifier);
    }

    public function getVersions(string $projectId, Server $server, ProjectType $type, ?string $installedVersionId = null): array
    {
        $entries = $this->entries()[$projectId] ?? [];
        $runtime = $this->runtime($server);

        return $this->versions($entries, $runtime, $installedVersionId);
    }

    public function installedVariant(string $projectId, string $versionId, Server $server): ?string
    {
        $entry = $this->entries()[$projectId][$versionId] ?? null;

        return $entry === null ? null : $this->runtime($server)->executionVariant($entry);
    }

    public function hasWasmBuild(string $projectId, string $versionId): bool
    {
        $entry = $this->entries()[$projectId][$versionId] ?? null;

        return ($entry['targets']->{'plugin.wasm'} ?? null) === 'WASM Sandboxed';
    }

    public function assertInstalledBundle(Server $server, DaemonFileRepository $files, array $installed): void
    {
        $id = $installed['project_id'];
        $sha = $installed['version_id'];
        $filename = $installed['filename'];
        $entry = $this->entries()[$id][$sha] ?? null;
        if ($entry === null || basename($filename) !== $filename
            || !app(WingsRemoteFilesystem::class)->matchesDigest($files, $server, 'plugins/'.$filename, 'sha256', $sha, $entry['approval']->size)) {
            throw new RuntimeException('The installed Calcite bundle does not match the signed Store index.');
        }
    }

    /** @return list<string> */
    public function installedCapabilities(string $projectId, string $versionId): array
    {
        $entry = $this->entries()[$projectId][$versionId] ?? null;

        if ($entry === null) {
            throw new RuntimeException('The installed Calcite bundle is absent from the signed Store index.');
        }

        return array_values(array_filter($entry['capabilities'] ?? [], 'is_string'));
    }

    /** @return array<string, array<string, mixed>> */
    public static function installedById(InstalledMetadataDocument $document): array
    {
        return array_column(array_filter($document->installedMods(), static fn (array $entry): bool => $entry['source'] === ProjectSourceKey::Calcite->value), null, 'project_id');
    }

    /** @param array<string, array<string, mixed>> $installedById
     * @param array<string, mixed> $root
     * @return list<array<string, mixed>>
     */
    public function dependencyPlan(Server $server, array $installedById, array $root): array
    {
        $runtime = $this->runtime($server);
        $entries = $this->entries();
        $versionsById = [];
        $current = [];
        foreach ($installedById as $id => $installed) {
            $entry = $entries[$id][$installed['version_id']] ?? null;
            if ($entry === null && $id !== $root['project_id']) {
                throw new RuntimeException("Cannot verify dependencies of installed Calcite plugin [$id].");
            }
            if ($entry !== null) {
                $current[$id] = $this->version($entry) + ['calcite_dependencies' => $this->entryDependencies($entry)];
            }
        }
        foreach ($entries as $id => $releases) {
            $versionsById[$id] = $this->versions($releases, $runtime, $installedById[$id]['version_id'] ?? null);
        }
        foreach ($versionsById[$root['project_id']] ?? [] as $candidate) {
            if ($candidate['id'] === $root['id']) {
                return app(CalciteDependencyResolver::class)->plan($versionsById, $current, $candidate);
            }
        }

        throw new RuntimeException('The selected Calcite bundle is no longer available for this build.');
    }

    /**
     * Reject changes when an unverified archive or loose plugin could impose
     * additional requirements. Scan signed bundles before managing them.
     */
    public function assertKnownInventory(Server $server, DaemonFileRepository $files, array $installed): void
    {
        $wings = app(WingsRemoteFilesystem::class);
        $byFilename = array_column($installed, null, 'filename');
        foreach ($wings->listDirectory($files, $server, 'plugins') as $item) {
            $name = (string) ($item['name'] ?? '');
            if (preg_match('/\.(?:calcite|wasm|so|dylib|dll)\z/i', $name)) {
                $entry = $byFilename[$name] ?? null;
                if ($entry === null || ($item['symlink'] ?? false) || ($item['file'] ?? false) !== true
                    || InstalledProjectService::listingConflictsWithRecordedSignature(
                        $item, $entry['file_signature'] ?? null,
                    )) {
                    throw new RuntimeException("Cannot verify Calcite plugin [$name]. Rescan installed bundles and check manual plugins.");
                }
                unset($byFilename[$name]);
            } elseif (($item['directory'] ?? false) && $name !== '' && $name[0] !== '.'
                && $wings->findListedFile($files, $server, 'plugins/'.$name, 'plugin.toml') !== null) {
                throw new RuntimeException("Cannot verify dependencies for manual Calcite plugin [$name].");
            }
        }
        if ($byFilename !== []) {
            throw new RuntimeException('An indexed Calcite bundle is missing. Rescan installed files.');
        }
    }

    /** @param array<string, array<string, mixed>> $installedById */
    public function assertRemovalAllowed(array $installedById, string $projectId): void
    {
        $entries = $this->entries();
        foreach ($installedById as $id => $installed) {
            if ($id === $projectId) {
                continue;
            }
            $entry = $entries[$id][$installed['version_id']] ?? null;
            if ($entry === null) {
                throw new RuntimeException("Cannot safely check dependencies of installed Calcite plugin [$id].");
            }
            if (array_key_exists($projectId, $this->entryDependencies($entry))) {
                throw new RuntimeException("Calcite plugin [$id] requires [$projectId]; remove the dependent plugin first.");
            }
        }
    }

    /** @return array<string, string> */
    private function entryDependencies(array $entry): array
    {
        // Official Store rows repeat the hard manifest dependencies.
        return (array) ($entry['compatibility'][0]->server->dependencies ?? []);
    }

    public function lookupLatestVersions(array $requests, Server $server, ProjectType $type): LatestVersionLookupResult
    {
        return $this->latest($requests, $this->entries(), $this->runtime($server));
    }

    public function peekLatestVersions(array $requests, Server $server, ProjectType $type): LatestVersionLookupResult
    {
        $state = $this->cache->peek($this->index);
        if ($state['fresh'] && ($state['data']['expires'] ?? 0) > time()) {
            return $this->latest($requests, $state['data']['entries'], $this->runtime($server));
        }
        if ($this->cache->revalidateAsync($this->index, CacheProfile::Search)) {
            return new LatestVersionLookupResult(pendingKeys: array_map(static fn ($request) => $request->key(), $requests));
        }

        return LatestVersionLookupResult::failed($requests, 'Calcite Store index is temporarily unavailable.');
    }

    public function findVersionsByHash(array $hashesByFilename): array
    {
        if ($hashesByFilename === []) {
            return [];
        }

        $requested = array_fill_keys($hashesByFilename, true);
        $matches = [];
        foreach ($this->entries() as $versions) {
            foreach (array_intersect_key($versions, $requested) as $sha => $entry) {
                $matches[$sha] = $this->version($entry);
            }
        }

        return $matches;
    }

    private function runtime(Server $server): CalciteRuntime
    {
        return $this->runtimes[$server] ??= CalciteRuntime::resolve($server);
    }

    private function entries(): array
    {
        return $this->currentEntries($this->cache->swrRequiredFresh($this->index, CacheProfile::Search));
    }

    private function currentEntries(array $index): array
    {
        if (($index['expires'] ?? 0) <= time()) {
            throw new RuntimeException('Calcite Store index is unavailable or expired.');
        }

        return $index['entries'];
    }

    private function projects(array $ids, array $entries): array
    {
        $projects = [];
        foreach ($ids as $id) {
            if (($versions = $entries[$id] ?? []) !== []) {
                $projects[$id] = $this->project($id, reset($versions));
            }
        }

        return $projects;
    }

    private function project(string $id, array $entry): array
    {
        return [
            'project_id' => $id,
            'slug' => $id,
            'title' => $entry['name'],
            'description' => $entry['summary'],
            'project_type' => 'plugin',
            'source' => $this->getKey()->value,
            'icon_url' => null,
            'downloads' => null,
            'release_order' => $entry['order'],
        ];
    }

    private function versions(array $entries, CalciteRuntime $runtime, ?string $installedVersionId = null): array
    {
        $installed = $entries[$installedVersionId ?? ''] ?? null;
        $previous = $installed === null ? null : $runtime->executionVariant($installed);
        $previousCapabilities = $installed === null ? null : array_values(array_filter($installed['capabilities'] ?? [], 'is_string'));
        $versions = [];
        foreach ($entries as $entry) {
            $variant = $runtime->variant($entry);
            if ($variant !== null) {
                $versions[] = $this->version($entry) + [
                    'calcite_variant' => $variant,
                    'calcite_previous_variant' => $previous,
                    'calcite_previous_capabilities' => $previousCapabilities,
                    'calcite_dependencies' => $runtime->dependencies($entry),
                ];
            }
        }

        return $versions;
    }

    private function latest(array $requests, array $entries, CalciteRuntime $runtime): LatestVersionLookupResult
    {
        $versions = [];
        $unresolved = [];
        foreach ($requests as $request) {
            $candidates = $this->versions($entries[$request->projectId] ?? [], $runtime, $request->installedVersionId);
            $installed = $entries[$request->projectId][$request->installedVersionId] ?? null;
            if ($installed !== null
                && ($entries[$request->projectId][$candidates[0]['id'] ?? '']['order'] ?? 0) <= $installed['order']) {
                $versions[$request->key()] = $this->version($installed);
            } elseif ($candidates === []) {
                $unresolved[] = $request->key();
            } else {
                $versions[$request->key()] = $candidates[0];
            }
        }

        return new LatestVersionLookupResult($versions, $unresolved);
    }

    private function version(array $entry): array
    {
        $approval = $entry['approval'];

        return [
            'id' => $approval->sha256,
            'project_id' => $approval->id,
            'name' => $entry['name'],
            'version_number' => $approval->version,
            'version_type' => str_contains($approval->version, '-') ? 'beta' : 'release',
            'changelog' => $entry['notes'] ?? null,
            'calcite_capabilities' => array_values(array_filter($entry['capabilities'] ?? [], 'is_string')),
            'game_versions' => array_values(array_unique(array_column($entry['compatibility'], 'mc_version'))),
            'loaders' => ['calcite'],
            'files' => [[
                'primary' => true,
                'filename' => $approval->id.'.calcite',
                'url' => CalciteStore::ORIGIN.'/blobs/'.$approval->sha256.'.calcite',
                'size' => $approval->size,
                'hashes' => ['sha256' => $approval->sha256],
            ]],
        ];
    }
}
