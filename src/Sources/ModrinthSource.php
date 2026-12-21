<?php

namespace Kazaminosuke\ModManager\Sources;

use App\Models\Server;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Kazaminosuke\ModManager\Contracts\AuthoritativeBatchProjectSourceInterface;
use Kazaminosuke\ModManager\Contracts\BatchLatestVersionSourceInterface;
use Kazaminosuke\ModManager\Contracts\PluginVersionHistoryInterface;
use Kazaminosuke\ModManager\Contracts\ProjectMetadataPeekManyInterface;
use Kazaminosuke\ModManager\Contracts\ProjectSourceInterface;
use Kazaminosuke\ModManager\Contracts\SourceFetchAuthoritativeInterface;
use Kazaminosuke\ModManager\Contracts\SourceFetchHandlerInterface;
use Kazaminosuke\ModManager\Enums\MinecraftLoader;
use Kazaminosuke\ModManager\Enums\ProjectSourceKey;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Exceptions\PartialSourceFetchException;
use Kazaminosuke\ModManager\Support\CachedProjectMetadata;
use Kazaminosuke\ModManager\Support\CachedSearchOperations;
use Kazaminosuke\ModManager\Support\CacheProfile;
use Kazaminosuke\ModManager\Support\CatalogFields;
use Kazaminosuke\ModManager\Support\LatestVersionLookupRequest;
use Kazaminosuke\ModManager\Support\LatestVersionLookupResult;
use Kazaminosuke\ModManager\Support\MinecraftVersionResolver;
use Kazaminosuke\ModManager\Support\Modpacks\ModpackFileSelector;
use Kazaminosuke\ModManager\Support\Modpacks\ModpackLoader;
use Kazaminosuke\ModManager\Support\SourceCache;
use Kazaminosuke\ModManager\Support\SourceFetchSpec;
use Kazaminosuke\ModManager\Support\UpstreamHttp;
use Throwable;

class ModrinthSource implements AuthoritativeBatchProjectSourceInterface, BatchLatestVersionSourceInterface, PluginVersionHistoryInterface, ProjectMetadataPeekManyInterface, ProjectSourceInterface, SourceFetchAuthoritativeInterface, SourceFetchHandlerInterface
{
    protected const BASE_URL = 'https://api.modrinth.com/v2';

    private const OPERATION_HASH_MATCH = 'hash_match';

    private const OPERATION_LATEST = 'latest';

    private const CACHE_LATEST_HASH = 'latest_hash';

    private const OPERATION_PROJECT = 'project';

    private const OPERATION_PROJECTS = 'projects';

    private const OPERATION_SEARCH = 'search';

    private const OPERATION_TEAM = 'team';

    private const OPERATION_USER = 'user';

    private const OPERATION_VERSIONS = 'versions';

    private readonly CachedProjectMetadata $cachedProjectMetadata;

    private readonly CachedSearchOperations $cachedSearch;

    public function __construct(
        private readonly SourceCache $sourceCache,
    ) {
        $this->cachedProjectMetadata = new CachedProjectMetadata($sourceCache);
        $this->cachedSearch = new CachedSearchOperations($sourceCache);
    }

    public function getKey(): ProjectSourceKey
    {
        return ProjectSourceKey::Modrinth;
    }

    public function getLabel(): string
    {
        return 'Modrinth';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function supportsProjectType(ProjectType $type): bool
    {
        return true;
    }

    public function supportsSearch(): bool
    {
        return true;
    }

    public function supportsHashLookup(): bool
    {
        return true;
    }

    public function getHashAlgorithm(): ?string
    {
        return 'sha512';
    }

    public function fetchSourceData(SourceFetchSpec $spec, float $timeoutSeconds): mixed
    {
        if ($spec->sourceKey !== $this->getKey()->value) {
            throw new Exception("Invalid source key [{$spec->sourceKey}] for Modrinth.");
        }

        return match ($spec->operation) {
            self::OPERATION_HASH_MATCH => $this->requestVersionsByHash($spec, $timeoutSeconds),
            self::OPERATION_LATEST => $this->requestLatestVersions($spec, $timeoutSeconds),
            self::OPERATION_PROJECT => $this->requestProject($spec, $timeoutSeconds),
            self::OPERATION_PROJECTS => $this->requestProjects($spec, $timeoutSeconds),
            self::OPERATION_SEARCH => $this->requestSearch($spec, $timeoutSeconds),
            self::OPERATION_TEAM => $this->requestTeamPrimaryUsername($spec, $timeoutSeconds),
            self::OPERATION_USER => $this->requestUsername($spec, $timeoutSeconds),
            self::OPERATION_VERSIONS => $this->requestVersions($spec, $timeoutSeconds),
            default => throw new Exception("Unsupported Modrinth cache operation [{$spec->operation}]."),
        };
    }

    public function emptySourceData(SourceFetchSpec $spec): mixed
    {
        return match ($spec->operation) {
            self::OPERATION_LATEST => $this->emptyLatestVersionResult($spec),
            self::OPERATION_PROJECT, self::OPERATION_TEAM, self::OPERATION_USER => null,
            self::OPERATION_SEARCH => ['hits' => [], 'total_hits' => 0],
            self::OPERATION_HASH_MATCH, self::OPERATION_PROJECTS, self::OPERATION_VERSIONS => [],
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{hits: array<int, array<string, mixed>>, total_hits: int, error?: bool}
     */
    public function search(Server $server, ProjectType $type, int $page = 1, ?string $search = null, array $filters = []): array
    {
        return $this->cachedSearch->search($this->buildSearchSpec($server, $type, $page, $search, $filters));
    }

    /**
     * Modpack catalog. A missing loader still returns packs for the server's
     * Minecraft version; it does not use the mod/plugin facet.
     *
     * @return array{hits: array<int, array<string, mixed>>, total_hits: int, error: bool}
     */
    public function searchModpacks(
        Server $server,
        int $page = 1,
        ?string $search = null,
        bool $constrainToServer = true,
        ?string $minecraft = null,
        ?string $loader = null,
    ): array {
        return $this->cachedSearch->searchWithStatus(
            $this->buildModpackSearchSpec($server, $page, $search, $constrainToServer, $minecraft, $loader),
        );
    }

    /**
     * Newest .mrpack whose loader matches the server when the loader is known.
     *
     * @return array{version_id: string, version_number: string, filename: string, url: string}|null
     */
    public function latestModpackDownload(Server $server, string $projectId): ?array
    {
        $projectId = trim($projectId);
        if ($projectId === '' || !preg_match('/^[A-Za-z0-9]+$/', $projectId)) {
            return null;
        }

        $query = ['include_changelog' => 'false'];
        $version = MinecraftVersionResolver::resolve($server);
        if ($version !== null) {
            $query['game_versions'] = json_encode([$version], JSON_THROW_ON_ERROR);
        }
        $loader = MinecraftLoader::fromServer($server)?->value;
        if (in_array($loader, ['fabric', 'forge', 'neoforge', 'quilt'], true)) {
            $query['loaders'] = json_encode([$loader], JSON_THROW_ON_ERROR);
        }

        $versions = $this->http(20.0)
            ->throw()
            ->get(self::BASE_URL."/project/{$projectId}/version", $query)
            ->json();

        return is_array($versions) ? ModpackFileSelector::modrinthMrpack($versions) : null;
    }

    /**
     * Recent modpack versions without filtering them to the current server.
     * Server creation does not have a loader yet, and an explicit version
     * must stay the version the operator chose.
     *
     * @return list<array{id: string, label: string, version_number: string, version_type: ?string, downloads: ?int, date_published: ?string, featured: bool, minecraft: ?string, loader: ?string}>
     */
    public function listModpackVersions(string $projectId): array
    {
        $projectId = trim($projectId);
        if ($projectId === '' || preg_match('/^[A-Za-z0-9]+$/', $projectId) !== 1) {
            return [];
        }

        $response = $this->http(15.0)
            ->throw()
            ->get(self::BASE_URL."/project/{$projectId}/version", ['include_changelog' => 'false']);
        $versions = $response->json();

        if (!is_array($versions) || !array_is_list($versions)
            || ($versions === [] && !is_array($response->object()))) {
            throw new Exception('Invalid Modrinth modpack version list.');
        }

        $choices = [];
        foreach ($versions as $version) {
            if (!is_array($version)) {
                continue;
            }

            $id = is_string($version['id'] ?? null) ? trim($version['id']) : '';
            $number = is_string($version['version_number'] ?? null) ? trim($version['version_number']) : '';
            if (preg_match('/^[A-Za-z0-9]+$/D', $id) !== 1 || $number === '') {
                continue;
            }

            $gameVersions = is_array($version['game_versions'] ?? null) ? $version['game_versions'] : [];
            $loaders = is_array($version['loaders'] ?? null) ? $version['loaders'] : [];
            $minecraft = count($gameVersions) === 1 && is_string($gameVersions[0] ?? null) ? trim($gameVersions[0]) : null;
            $loader = count($loaders) === 1 && is_string($loaders[0] ?? null) ? ModpackLoader::normalize($loaders[0]) : null;
            $label = $number;
            if ($minecraft !== null && $minecraft !== '') {
                $label .= ' · '.$minecraft;
            }
            if ($loader !== null) {
                $label .= ' · '.$loader;
            }

            $choices[] = [
                'id' => $id,
                'label' => $label,
                'version_number' => $number,
                'version_type' => is_string($version['version_type'] ?? null) ? $version['version_type'] : null,
                'downloads' => isset($version['downloads']) && is_numeric($version['downloads']) ? (int) $version['downloads'] : null,
                'date_published' => is_string($version['date_published'] ?? null) ? $version['date_published'] : null,
                'featured' => (bool) ($version['featured'] ?? false),
                'minecraft' => $minecraft !== '' ? $minecraft : null,
                'loader' => $loader,
            ];

            if (count($choices) === 25) {
                break;
            }
        }

        if ($versions !== [] && $choices === []) {
            throw new Exception('Modrinth modpack version list contained no valid releases.');
        }

        return $choices;
    }

    /**
     * @return array{version_id: string, version_number: string, filename: string, url: string, minecraft: ?string, loader: ?string}|null
     */
    public function modpackDownloadById(string $projectId, string $versionId): ?array
    {
        $projectId = trim($projectId);
        $versionId = trim($versionId);
        if ($projectId === '' || $versionId === ''
            || preg_match('/^[A-Za-z0-9]+$/', $projectId) !== 1
            || preg_match('/^[A-Za-z0-9]+$/', $versionId) !== 1) {
            return null;
        }

        $version = $this->http(15.0)
            ->throw()
            ->get(self::BASE_URL.'/version/'.$versionId)
            ->json();

        if (!is_array($version) || ($version['id'] ?? null) !== $versionId
            || ($version['project_id'] ?? null) !== $projectId) {
            return null;
        }

        $download = ModpackFileSelector::modrinthMrpack([$version]);
        if ($download === null) {
            return null;
        }

        $gameVersions = is_array($version['game_versions'] ?? null) ? $version['game_versions'] : [];
        $loaders = is_array($version['loaders'] ?? null) ? $version['loaders'] : [];

        return $download + [
            'minecraft' => count($gameVersions) === 1 ? (trim((string) $gameVersions[0]) ?: null) : null,
            'loader' => count($loaders) === 1 ? ModpackLoader::normalize($loaders[0]) : null,
        ];
    }

    /** @return array<string, string> */
    public function catalogVersionOptions(): array
    {
        $versions = $this->catalogMetadata('game-versions', '/tag/game_version');

        $options = [];
        foreach ($versions as $version) {
            if (!is_array($version) || ($version['version_type'] ?? null) !== 'release') {
                continue;
            }

            $value = trim((string) ($version['version'] ?? ''));
            if ($value !== '') {
                $options[$value] = $value;
            }
        }

        return $options;
    }

    /** @return array<string, string> */
    public function catalogLoaderOptions(ProjectType $type, bool $platforms = false): array
    {
        if (!in_array($type, [ProjectType::Mod, ProjectType::Plugin], true)) {
            return [];
        }

        $loaders = $this->catalogMetadata('loaders', '/tag/loader');

        $pluginPlatforms = ['bungeecord', 'geyser', 'velocity', 'waterfall'];
        $pluginLoaders = ['bukkit', 'folia', 'paper', 'purpur', 'spigot', 'sponge'];
        $options = [];
        foreach ($loaders as $loader) {
            if (!is_array($loader)) {
                continue;
            }

            $slug = trim((string) ($loader['name'] ?? ''));
            $supportedTypes = array_map('strval', (array) ($loader['supported_project_types'] ?? []));
            if ($slug === '' || !in_array('mod', $supportedTypes, true)) {
                continue;
            }

            if ($type === ProjectType::Plugin) {
                $allowed = $platforms ? $pluginPlatforms : $pluginLoaders;
                if (!in_array($slug, $allowed, true)) {
                    continue;
                }
            } elseif (in_array($slug, [...$pluginPlatforms, ...$pluginLoaders, 'datapack'], true)) {
                continue;
            }

            $options[$slug] = $this->metadataLabel($slug);
        }

        return $options;
    }

    /** @return array<string, array<string, string>> */
    public function catalogCategoryGroups(ProjectType $type): array
    {
        $metadataProjectType = in_array($type, [ProjectType::Plugin, ProjectType::Datapack], true)
            ? ProjectType::Mod->value
            : $type->value;
        $categories = $this->catalogMetadata('categories', '/tag/category');

        $groups = [];
        foreach ($categories as $category) {
            if (!is_array($category) || ($category['project_type'] ?? null) !== $metadataProjectType) {
                continue;
            }

            $slug = trim((string) ($category['name'] ?? ''));
            $header = trim((string) ($category['header'] ?? 'categories'));
            if ($slug !== '') {
                $groups[$header][$slug] = $this->metadataLabel($slug);
            }
        }

        return $groups;
    }

    /** @return array<string, string> */
    public function catalogLicenseOptions(): array
    {
        $licenses = $this->catalogMetadata('licenses', '/tag/license');

        $options = [];
        foreach ($licenses as $license) {
            if (!is_array($license)) {
                continue;
            }

            $short = trim((string) ($license['short'] ?? ''));
            $name = trim((string) ($license['name'] ?? ''));
            if ($short !== '') {
                $options[$short] = $name !== '' && $name !== $short ? "$short — $name" : $short;
            }
        }

        asort($options, SORT_NATURAL | SORT_FLAG_CASE);

        return $options;
    }

    public function hasCachedSearch(Server $server, ProjectType $type, int $page, ?string $search = null, array $filters = []): bool
    {
        return $this->cachedSearch->hasCached($this->buildSearchSpec($server, $type, $page, $search, $filters));
    }

    public function hasFreshCachedSearch(Server $server, ProjectType $type, int $page, ?string $search = null, array $filters = []): bool
    {
        return $this->cachedSearch->hasFreshCached($this->buildSearchSpec($server, $type, $page, $search, $filters));
    }

    public function warmSearch(Server $server, ProjectType $type, int $page = 1, ?string $search = null, array $filters = []): bool
    {
        return $this->cachedSearch->warm($this->buildSearchSpec($server, $type, $page, $search, $filters));
    }

    /** @param array<string, mixed> $filters */
    private function buildSearchSpec(Server $server, ProjectType $type, int $page, ?string $search, array $filters): ?SourceFetchSpec
    {
        $minecraftLoader = $type->getLoaderSlug($server);
        $rawVersions = array_key_exists('versions', $filters) ? $filters['versions'] : ($filters['version'] ?? []);
        $disableVersionFilter = CatalogFields::disablesVersionFilter($rawVersions);
        $requestedVersions = $disableVersionFilter ? [] : $this->versionFilterValues($rawVersions);
        $minecraftVersion = MinecraftVersionResolver::resolve($server);
        $selectedLoaders = $this->slugFilterValues($filters['loaders'] ?? []);
        $selectedPlatforms = $this->slugFilterValues($filters['platforms'] ?? []);

        $versionFacetValues = $disableVersionFilter
            ? []
            : ($requestedVersions !== []
                ? $requestedVersions
                : ($minecraftVersion !== null ? [$minecraftVersion] : []));

        if ($type === ProjectType::ResourcePack) {
            $facetGroups = [
                array_map(static fn (string $version): string => "versions:$version", $versionFacetValues),
                ["project_type:{$type->value}"],
            ];
        } else {
            $compatibility = match ($type) {
                ProjectType::Datapack => ['datapack'],
                default => $selectedLoaders !== [] || $selectedPlatforms !== []
                    ? array_values(array_unique([...$selectedLoaders, ...$selectedPlatforms]))
                    : $this->compatibleLoaders($type, $minecraftLoader),
            };
            if ($compatibility === []) {
                return null;
            }

            $facetGroups = [
                array_map(static fn (string $loader): string => "categories:$loader", $compatibility),
                array_map(static fn (string $version): string => "versions:$version", $versionFacetValues),
            ];

            // Provider platform categories are the project discriminator for
            // plugins/datapacks. The v2 search index's project_type:mod
            // excludes most compatible results, even when their v2 response
            // represents the project as a mod.
            if ($type === ProjectType::Mod) {
                $facetGroups[] = ['project_type:mod'];
            }
        }

        // An unresolved server version is still a valid catalog query. Do not
        // send an empty facet group, which Modrinth interprets differently
        // from omitting the version compatibility constraint altogether.
        $facetGroups = array_values(array_filter(
            $facetGroups,
            static fn (array $group): bool => $group !== [],
        ));

        foreach (['categories', 'features', 'resolutions'] as $filterKey) {
            $values = $this->slugFilterValues($filters[$filterKey] ?? []);
            if ($values !== []) {
                $facetGroups[] = array_map(static fn (string $value): string => "categories:$value", $values);
            }
        }
        if ($type === ProjectType::Mod && !empty($filters['environment'])) {
            $facetGroups[] = $filters['environment'] === 'server'
                ? [
                    'environment:client_and_server',
                    'environment:client_only_server_optional',
                    'environment:server_only',
                    'environment:server_only_client_optional',
                    'environment:dedicated_server_only',
                    'environment:client_or_server',
                    'environment:client_or_server_prefers_both',
                    'environment:unknown',
                ]
                : [
                    'environment:client_and_server',
                    'environment:client_only',
                    'environment:client_only_server_optional',
                    'environment:singleplayer_only',
                    'environment:server_only_client_optional',
                    'environment:client_or_server',
                    'environment:client_or_server_prefers_both',
                    'environment:unknown',
                ];
        }

        $license = trim((string) ($filters['license'] ?? ''));
        if ($license === '__open_source__') {
            $facetGroups[] = ['open_source:true'];
        } elseif ($license !== '' && preg_match('/^[A-Za-z0-9.+\-]{1,64}$/', $license) === 1) {
            $facetGroups[] = ['license:'.$license];
        }

        $disclosures = ['ai_content', 'advertisements', 'epilepsy_triggers', 'system_interactions', 'telemetry', 'derivative_work', 'paid_features', 'archived'];
        foreach ($this->allowedFilterValues($filters['exclude_disclosures'] ?? [], $disclosures) as $disclosure) {
            $facetGroups[] = ['disclosure_types!='.$disclosure];
        }

        foreach (['downloads', 'follows'] as $numericFacet) {
            $minimum = filter_var($filters['min_'.$numericFacet] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($minimum !== false && $minimum !== null) {
                $facetGroups[] = ["$numericFacet>=$minimum"];
            }
        }
        foreach (['created_timestamp' => 'created_after', 'modified_timestamp' => 'updated_after'] as $facet => $filterKey) {
            $date = trim((string) ($filters[$filterKey] ?? ''));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1) {
                continue;
            }
            $start = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
            if ($start !== false && $start->format('Y-m-d') === $date) {
                // Modrinth compares these facets as Unix seconds, not ISO dates.
                $facetGroups[] = [$facet.'>='.$start->getTimestamp()];
            }
        }

        $data = [
            'offset' => ($page - 1) * 20,
            'limit' => 20,
            'facets' => json_encode($facetGroups),
            'index' => in_array(($filters['sort'] ?? null), ['relevance', 'downloads', 'follows', 'newest', 'updated'], true)
                ? $filters['sort']
                : 'downloads',
        ];

        $search = trim((string) $search);
        if ($search !== '') {
            $data['query'] = $search;
        }

        return $this->spec(self::OPERATION_SEARCH, ['query' => $data]);
    }

    private function buildModpackSearchSpec(Server $server, int $page, ?string $search, bool $constrainToServer, ?string $minecraft, ?string $loader): SourceFetchSpec
    {
        $page = max(1, $page);
        $facetGroups = [['project_type:modpack']];
        $minecraft ??= $constrainToServer ? MinecraftVersionResolver::resolve($server) : null;
        if ($minecraft !== null) {
            $facetGroups[] = ["versions:{$minecraft}"];
        }
        $loader ??= $constrainToServer ? MinecraftLoader::fromServer($server)?->value : null;
        if (in_array($loader, ['fabric', 'forge', 'neoforge', 'quilt'], true)) {
            $facetGroups[] = ["categories:{$loader}"];
        }

        $data = [
            'offset' => ($page - 1) * 20,
            'limit' => 20,
            'facets' => json_encode($facetGroups, JSON_THROW_ON_ERROR),
            'index' => 'downloads',
        ];
        $search = trim((string) $search);
        if ($search !== '') {
            $data['query'] = $search;
        }

        return $this->spec(self::OPERATION_SEARCH, ['query' => $data, 'catalog' => 'modpack']);
    }

    /** @return array<int, string> */
    private function stringFilterValues(mixed $value): array
    {
        $values = is_array($value) ? $value : [$value];

        $values = array_values(array_unique(array_filter(array_map(
            static fn (mixed $item): string => is_scalar($item) ? trim((string) $item) : '',
            $values,
        ))));

        // These selections are sets: clicking the same checkboxes in a
        // different order must build the same search specification.
        sort($values, SORT_STRING);

        return $values;
    }

    /** @return array<int, string> */
    private function versionFilterValues(mixed $value): array
    {
        return array_values(array_filter(
            $this->stringFilterValues($value),
            static fn (string $version): bool => preg_match('/^[0-9A-Za-z._+\-]{1,32}$/', $version) === 1,
        ));
    }

    /** @param array<int, string> $allowed
     *  @return array<int, string>
     */
    private function allowedFilterValues(mixed $value, array $allowed): array
    {
        return array_values(array_intersect($this->stringFilterValues($value), $allowed));
    }

    /** @return array<int, string> */
    private function slugFilterValues(mixed $value): array
    {
        return array_values(array_filter(
            $this->stringFilterValues($value),
            static fn (string $item): bool => preg_match('/^[a-z0-9][a-z0-9+._-]{0,63}$/', $item) === 1,
        ));
    }

    /** @return array<int, mixed> */
    private function catalogMetadata(string $key, string $path): array
    {
        $key = 'pelican-mod-manager:modrinth-catalog-'.$key;
        $retryKey = $key.':retry-delayed';

        try {
            $cached = Cache::get($key);
            if (is_array($cached)) {
                return $cached;
            }
            if (Cache::has($retryKey)) {
                return [];
            }

            try {
                $response = $this->http(10.0)->get(self::BASE_URL.$path)->throw();
                $payload = $response->json();
                if (!is_array($payload) || !str_starts_with(ltrim($response->body()), '[')) {
                    throw new \UnexpectedValueException('Expected a catalog metadata list.');
                }
            } catch (Throwable) {
                // One unavailable endpoint must not stall each filter
                // field (including another request rendering the same form).
                Cache::put($retryKey, true, 10);

                return [];
            }

            Cache::put($key, $payload, now()->addDay());

            return $payload;
        } catch (Throwable) {
            return [];
        }
    }

    private function metadataLabel(string $slug): string
    {
        return match ($slug) {
            'bta-babric' => 'BTA Babric',
            'bungeecord' => 'BungeeCord',
            'java-agent' => 'Java Agent',
            'legacy-fabric' => 'Legacy Fabric',
            'liteloader' => 'LiteLoader',
            'modloader' => 'ModLoader',
            'neoforge' => 'NeoForge',
            'nilloader' => 'NilLoader',
            'optifine' => 'OptiFine',
            default => str($slug)->replace('-', ' ')->title()->toString(),
        };
    }

    /**
     * @param array<string, mixed> $project
     * @return array<string, mixed>
     */
    protected function normalizeSearchProject(array $project): array
    {
        return [
            'project_id' => (string) ($project['project_id'] ?? $project['id'] ?? ''),
            'slug' => $project['slug'] ?? '',
            'title' => $project['title'] ?? '',
            'description' => CatalogFields::description($project['description'] ?? ''),
            'icon_url' => $project['icon_url'] ?? null,
            'author' => $project['author'] ?? null,
            'downloads' => (int) ($project['downloads'] ?? 0),
            'date_modified' => $project['date_modified'] ?? $project['updated'] ?? null,
            'project_type' => $project['project_type'] ?? '',
            'minecraft_versions' => $this->extractSearchMinecraftVersions($project),
            'loaders' => $this->extractSearchLoaders($project),
        ];
    }

    /**
     * @param array<string, mixed> $project
     * @return list<string>
     */
    private function extractSearchMinecraftVersions(array $project): array
    {
        $raw = is_array($project['minecraft_versions'] ?? null)
            ? $project['minecraft_versions']
            : (is_array($project['versions'] ?? null) ? $project['versions'] : []);

        $versions = [];
        foreach ($raw as $version) {
            if (!is_string($version)) {
                continue;
            }
            $trimmed = trim($version);
            if (preg_match('/^\d+\.\d+(?:\.\d+)?$/D', $trimmed) === 1) {
                $versions[$trimmed] = $trimmed;
            }
        }

        $list = array_values($versions);
        usort($list, static fn (string $a, string $b): int => version_compare($b, $a));

        return $list;
    }

    /**
     * @param array<string, mixed> $project
     * @return list<string>
     */
    private function extractSearchLoaders(array $project): array
    {
        if (is_array($project['loaders'] ?? null)) {
            $raw = $project['loaders'];
        } else {
            $raw = array_merge(
                is_array($project['display_categories'] ?? null) ? $project['display_categories'] : [],
                is_array($project['categories'] ?? null) ? $project['categories'] : [],
            );
        }

        $allowed = ['fabric', 'forge', 'neoforge', 'quilt'];
        $loaders = [];
        foreach ($raw as $entry) {
            if (!is_string($entry)) {
                continue;
            }
            $slug = strtolower(trim($entry));
            if (in_array($slug, $allowed, true)) {
                $loaders[$slug] = $slug;
            }
        }

        return array_values($loaders);
    }

    /** @return array<int, mixed> */
    public function getVersions(string $projectId, Server $server, ProjectType $type): array
    {
        $spec = $this->versionsSpec($projectId, $server, $type);
        $versions = $spec !== null ? $this->sourceCache->swr($spec, CacheProfile::InstalledLatest) : [];

        return is_array($versions) ? $versions : [];
    }

    /** @return array<int, mixed> */
    public function getVersionsAuthoritatively(string $projectId, Server $server, ProjectType $type): array
    {
        $spec = $this->versionsSpec($projectId, $server, $type);
        $versions = $spec !== null ? $this->sourceCache->swrForAction($spec, CacheProfile::InstalledLatest) : [];

        return is_array($versions) ? $versions : [];
    }

    public function getPluginVersionsAcrossMinecraftReleases(string $projectId, Server $server): array
    {
        $spec = $this->versionsSpec($projectId, $server, ProjectType::Plugin, manualPluginSelection: true);
        $versions = $spec !== null ? $this->sourceCache->swrForAction($spec, CacheProfile::InstalledLatest) : [];

        return is_array($versions) ? $versions : [];
    }

    /** @return list<string> */
    private function compatibleLoaders(ProjectType $type, ?string $loader): array
    {
        if ($loader === null) {
            return [];
        }

        // Many Paper plugins run on Purpur but do not list it separately.
        // This is one-way and does not make Folia or proxy builds compatible.
        return $type === ProjectType::Plugin && $loader === MinecraftLoader::Purpur->value
            ? [$loader, MinecraftLoader::Paper->value]
            : [$loader];
    }

    /** @return array{loader?: string, loaders?: list<string>} */
    private function loaderArguments(ProjectType $type, ?string $loader): array
    {
        $loaders = $this->compatibleLoaders($type, $loader);

        // Keep existing single-loader cache keys and queued jobs intact.
        // Do not reuse a cached Purpur-only miss for the expanded query.
        return match (count($loaders)) {
            0 => [],
            1 => ['loader' => $loaders[0]],
            default => ['loaders' => $loaders],
        };
    }

    /** @return array<int, string> */
    private function requestLoaders(SourceFetchSpec $spec): array
    {
        if (isset($spec->arguments['loaders'])) {
            return $this->stringListArgument($spec, 'loaders');
        }

        return isset($spec->arguments['loader']) ? [$this->stringArgument($spec, 'loader')] : [];
    }

    /** @param array<int, string> $loaders */
    private function matchesLoader(mixed $version, array $loaders): bool
    {
        if (!is_array($version) || !is_array($version['loaders'] ?? null)) {
            return false;
        }

        foreach ($loaders as $loader) {
            if (in_array($loader, $version['loaders'], true)) {
                return true;
            }
        }

        return false;
    }

    private function versionsSpec(string $projectId, Server $server, ProjectType $type, bool $manualPluginSelection = false): ?SourceFetchSpec
    {
        $minecraftLoader = $type->getLoaderSlug($server);

        if (!$minecraftLoader && $type !== ProjectType::ResourcePack) {
            return null;
        }

        $minecraftVersion = MinecraftVersionResolver::resolve($server);
        if ($minecraftVersion === null || $minecraftVersion === '') {
            return null;
        }

        $arguments = ['project_id' => $projectId];
        if ($manualPluginSelection) {
            $arguments['manual_plugin_selection'] = true;
        } else {
            $arguments['game_version'] = $minecraftVersion;
        }

        return $this->spec(self::OPERATION_VERSIONS, $arguments + $this->loaderArguments($type, $minecraftLoader));
    }

    /**
     * @param array<int, LatestVersionLookupRequest> $requests
     */
    public function lookupLatestVersions(
        array $requests,
        Server $server,
        ProjectType $type,
    ): LatestVersionLookupResult {
        $debugTiming = (bool) config('pelican-mod-manager.debug_timing', false);
        $startedAt = $debugTiming ? microtime(true) : 0.0;
        $validRequests = array_values(array_filter(
            $requests,
            fn ($request) => $request instanceof LatestVersionLookupRequest,
        ));

        if ($validRequests === []) {
            return LatestVersionLookupResult::empty();
        }

        $minecraftLoader = $type->getLoaderSlug($server);
        if (!$minecraftLoader && $type !== ProjectType::ResourcePack) {
            return LatestVersionLookupResult::failed($validRequests, 'No compatible Modrinth loader is configured.');
        }

        $minecraftVersion = MinecraftVersionResolver::resolve($server);
        [$hashesByKey, $unresolvedRequests] = $this->prepareLatestHashRequests($validRequests);

        if ($hashesByKey === []) {
            $result = new LatestVersionLookupResult(unresolvedKeys: $unresolvedRequests);
        } else {
            $spec = $this->spec(self::OPERATION_LATEST, ['hashes_by_key' => $hashesByKey]
                + $this->latestUpdateScope($minecraftVersion, $type, $minecraftLoader));
            $cachedResult = $this->sourceCache->latestForAction($spec);
            $result = $cachedResult instanceof LatestVersionLookupResult
                ? $cachedResult
                : $this->emptyLatestVersionResult($spec);

            if ($unresolvedRequests !== []) {
                $result = $result->merge(new LatestVersionLookupResult(unresolvedKeys: $unresolvedRequests));
            }
        }

        if ($debugTiming) {
            logger()->info('Mod manager timing', [
                'stage' => 'modrinth_latest_lookup_batch',
                'request_id' => request()->attributes->get('mmr_timing_request_id'),
                'started_after_ms' => $this->getModManagerTimingElapsedMs($startedAt),
                'finished_after_ms' => $this->getModManagerTimingElapsedMs(),
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'requested_project_count' => count($validRequests),
                'resolved_project_count' => count($result->versions()),
                'unresolved_project_count' => count($result->unresolvedKeys()),
                'failed_project_count' => count($result->failures()),
            ]);
        }

        return $result;
    }

    /**
     * @param array<int, LatestVersionLookupRequest> $requests
     */
    public function peekLatestVersions(
        array $requests,
        Server $server,
        ProjectType $type,
    ): LatestVersionLookupResult {
        $validRequests = array_values(array_filter(
            $requests,
            fn ($request) => $request instanceof LatestVersionLookupRequest,
        ));

        if ($validRequests === []) {
            return LatestVersionLookupResult::empty();
        }

        $minecraftLoader = $type->getLoaderSlug($server);
        if (!$minecraftLoader && $type !== ProjectType::ResourcePack) {
            return LatestVersionLookupResult::failed($validRequests, 'No compatible Modrinth loader is configured.');
        }

        $minecraftVersion = MinecraftVersionResolver::resolve($server);
        [$hashesByKey, $unresolvedRequests] = $this->prepareLatestHashRequests($validRequests);

        if ($hashesByKey === []) {
            return new LatestVersionLookupResult(unresolvedKeys: $unresolvedRequests);
        }

        $compatibility = $this->latestUpdateScope($minecraftVersion, $type, $minecraftLoader);
        $entries = [];
        foreach ($hashesByKey as $key => $hash) {
            $entries[$key] = $this->latestHashCacheEntry($compatibility, $key, $hash);
        }

        // The batch is just the transport unit. A change to one installed
        // hash must not make the other projects on the page cold again.
        $versions = [];
        $failures = [];
        foreach ($this->sourceCache->peekMany($entries) as $key => $entry) {
            if ($entry['retry_delayed']) {
                unset($hashesByKey[$key]);
                $failures[$key] = 'Latest-version check unavailable.';

                continue;
            }
            if (!$entry['fresh']) {
                continue;
            }
            unset($hashesByKey[$key]);
            if (is_array($entry['data'])) {
                $versions[$key] = $entry['data'];
            } else {
                $unresolvedRequests[] = $key;
            }
        }
        $known = new LatestVersionLookupResult(versionsByKey: $versions, unresolvedKeys: $unresolvedRequests, failuresByKey: $failures);
        if ($hashesByKey === []) {
            return $known;
        }

        $spec = $this->spec(self::OPERATION_LATEST, ['hashes_by_key' => $hashesByKey] + $compatibility);
        $peeked = $this->sourceCache->peekLatest($spec);
        if ($peeked['failed']) {
            return $known->merge(new LatestVersionLookupResult(failuresByKey: array_fill_keys(
                array_keys($hashesByKey), 'Latest-version check unavailable.',
            )));
        }

        $result = $peeked['pending']
            ? new LatestVersionLookupResult(pendingKeys: array_keys($hashesByKey))
            : ($peeked['data'] instanceof LatestVersionLookupResult ? $peeked['data'] : $this->emptyLatestVersionResult($spec));

        return $known->merge($result);
    }

    /** @return array<string, mixed> */
    private function latestUpdateScope(?string $gameVersion, ProjectType $type, ?string $loader): array
    {
        return [
            'game_version' => $gameVersion,
            // Ignore pre-fix batch and row entries that were not bound to
            // the installed project.
            'project_scoped' => true,
            ...$this->loaderArguments($type, $loader),
        ];
    }

    /** @param array<string, mixed> $compatibility */
    private function latestHashCacheEntry(array $compatibility, string $key, string $hash): SourceFetchSpec
    {
        // Read/write only: the worker still refreshes a batch cache operation.
        return $this->spec(self::CACHE_LATEST_HASH, $compatibility + ['project' => $key, 'hash' => $hash]);
    }

    /**
     * @param array<int, LatestVersionLookupRequest> $validRequests
     * @return array{0: array<string, string>, 1: array<int, string>} [hashesByKey, unresolvedRequestKeys]
     */
    private function prepareLatestHashRequests(array $validRequests): array
    {
        $hashesByKey = [];
        $unresolvedRequests = [];

        foreach ($validRequests as $request) {
            $sha512 = $request->hash('sha512');

            if ($sha512 === null) {
                $unresolvedRequests[] = $request->key();

                continue;
            }

            $hashesByKey[$request->key()] = $sha512;
        }

        ksort($hashesByKey);

        return [$hashesByKey, $unresolvedRequests];
    }

    /**
     * @param array<string, string> $hashesByFilename [filename => sha512hash]
     * @return array<string, mixed> [sha512hash => versionData]
     */
    public function findVersionsByHash(array $hashesByFilename): array
    {
        return $this->findVersionsByHashUsingCache($hashesByFilename, authoritative: false);
    }

    public function findVersionsByHashAuthoritatively(array $hashesByFilename): array
    {
        return $this->findVersionsByHashUsingCache($hashesByFilename, authoritative: true);
    }

    /**
     * @param array<string, string> $hashesByFilename
     * @return array<string, mixed>
     */
    private function findVersionsByHashUsingCache(array $hashesByFilename, bool $authoritative): array
    {
        if (empty($hashesByFilename)) {
            return [];
        }

        $hashes = array_values(array_unique($hashesByFilename));
        sort($hashes);
        $spec = $this->spec(self::OPERATION_HASH_MATCH, ['hashes' => $hashes]);
        $result = $authoritative
            ? $this->sourceCache->swrRequired($spec, CacheProfile::HashMatch)
            : $this->sourceCache->swr($spec, CacheProfile::HashMatch);

        return is_array($result) ? $result : [];
    }

    /**
     * @param array<int, string> $projectIds
     * @return array<string, mixed> [projectId => projectData]
     *
     * @throws Exception
     */
    public function getProjectsByIds(array $projectIds): array
    {
        return $this->getProjectsByIdsUsingCache($projectIds, authoritative: false);
    }

    public function getProjectsByIdsAuthoritatively(array $projectIds): array
    {
        return $this->getProjectsByIdsUsingCache($projectIds, authoritative: true);
    }

    public function getProjectsByIdsForMetadataWarm(array $projectIds): array
    {
        return $this->getProjectsByIdsUsingCache($projectIds, authoritative: true, freshRequired: true);
    }

    public function deferProjectMetadataRetries(array $projectIds): void
    {
        $this->cachedProjectMetadata->markRetryDelayedMany($projectIds, $this->projectSpec(...));
    }

    /**
     * @param array<int, string> $projectIds
     * @return array<string, mixed>
     */
    private function getProjectsByIdsUsingCache(array $projectIds, bool $authoritative, bool $freshRequired = false): array
    {
        $projectIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): string => trim((string) $id), $projectIds),
            static fn (string $id): bool => $id !== '',
        )));

        if ($projectIds === []) {
            return [];
        }

        $projects = [];
        $pendingIds = $projectIds;

        if (!$freshRequired) {
            $peeked = $this->cachedProjectMetadata->peekMany($projectIds, $this->projectSpec(...));
            $pendingIds = [];

            foreach ($projectIds as $projectId) {
                $probe = $peeked[$projectId] ?? null;
                if (is_array($probe['data'] ?? null)) {
                    $projects[$projectId] = $probe['data'];

                    continue;
                }

                $pendingIds[] = $projectId;
            }
        }

        if ($pendingIds === []) {
            return $projects;
        }

        sort($pendingIds);
        $fetchedToPrime = [];

        foreach (array_chunk($pendingIds, 100) as $chunk) {
            $spec = $this->spec(self::OPERATION_PROJECTS, ['project_ids' => $chunk]);
            $batch = $this->cachedProjectMetadata->getBatch($spec, $authoritative, $freshRequired);

            foreach ($batch as $id => $project) {
                if (is_array($project)) {
                    $key = (string) $id;
                    $projects[$key] = $project;
                    $fetchedToPrime[$key] = $project;
                }
            }
        }

        if ($fetchedToPrime !== []) {
            $this->primeProjects($fetchedToPrime);
        }

        return $projects;
    }

    /** @return array<string, mixed>|null */
    public function getProject(string $projectId): ?array
    {
        return $this->cachedProjectMetadata->get($this->projectSpec($projectId));
    }

    /** @return array{data: array<string, mixed>|null, pending: bool, retry_delayed: bool} */
    public function peekProject(string $projectId, bool $dispatchOnMiss = true): array
    {
        return $this->cachedProjectMetadata->peek($this->projectSpec($projectId), $dispatchOnMiss);
    }

    /** @return array<string, array{data: array<string, mixed>|null, pending: bool, retry_delayed: bool}> */
    public function peekProjects(array $projectIds): array
    {
        return $this->cachedProjectMetadata->peekMany($projectIds, $this->projectSpec(...));
    }

    public function primeProjects(array $dataByProjectId): void
    {
        $this->cachedProjectMetadata->primeMany($dataByProjectId, $this->projectSpec(...));
    }

    /** @return array<string, mixed>|null */
    public function resolveProjectByIdentifier(string $identifier): ?array
    {
        return $this->getProject($identifier);
    }

    /**
     * @param array<string, mixed>|null $project
     * @param array<string, mixed> $versionData
     */
    public function resolveAuthor(?array $project, array $versionData): ?string
    {
        if (is_string($project['author'] ?? null) && $project['author'] !== '') {
            return $project['author'];
        }

        if (is_string($project['team'] ?? null) && $project['team'] !== '') {
            $teamUsername = $this->fetchTeamPrimaryUsername($project['team']);
            if ($teamUsername !== null) {
                return $teamUsername;
            }
        }

        if (is_string($versionData['author_id'] ?? null) && $versionData['author_id'] !== '') {
            return $this->fetchUsernameByUserId($versionData['author_id']);
        }

        return null;
    }

    protected function fetchTeamPrimaryUsername(string $teamId): ?string
    {
        $username = $this->sourceCache->swr(
            $this->spec(self::OPERATION_TEAM, ['team_id' => $teamId]),
            CacheProfile::Identity,
        );

        return is_string($username) && $username !== '' ? $username : null;
    }

    /**
     * Batch-prime Modrinth usernames for multiple author IDs via GET /v2/users
     * so cold scans avoid N sequential /v2/user/{id} round trips.
     *
     * @param  array<int, string>  $userIds
     */
    public function primeAuthorsByUserIds(array $userIds): void
    {
        $userIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): string => trim((string) $id), $userIds),
            static fn (string $id): bool => $id !== '',
        )));

        if (count($userIds) < 2) {
            return;
        }

        $specsByUserId = [];
        foreach ($userIds as $userId) {
            $specsByUserId[$userId] = $this->spec(self::OPERATION_USER, ['user_id' => $userId]);
        }

        $peeked = $this->sourceCache->peekMany($specsByUserId);
        $missingIds = [];
        foreach ($specsByUserId as $userId => $_spec) {
            $probe = $peeked[$userId] ?? null;
            if (!is_array($probe) || (!$probe['hit'] && !$probe['retry_delayed'])) {
                $missingIds[] = $userId;
            }
        }

        if (count($missingIds) < 2) {
            return;
        }

        $timeoutSeconds = CacheProfile::Identity->backgroundTimeoutSeconds();
        $toPrime = [];

        foreach (array_chunk($missingIds, 50) as $chunk) {
            try {
                $users = $this->http($timeoutSeconds)
                    ->throw()
                    ->get(self::BASE_URL.'/users', [
                        'ids' => json_encode($chunk, JSON_THROW_ON_ERROR),
                    ])
                    ->json();
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            if (!is_array($users)) {
                continue;
            }

            foreach ($users as $user) {
                if (!is_array($user)) {
                    continue;
                }

                $id = is_string($user['id'] ?? null) ? $user['id'] : '';
                $username = is_string($user['username'] ?? null) ? $user['username'] : '';

                if ($id !== '' && $username !== '' && isset($specsByUserId[$id])) {
                    $toPrime[] = [
                        'spec' => $specsByUserId[$id],
                        'data' => $username,
                    ];
                }
            }
        }

        if ($toPrime !== []) {
            $this->sourceCache->primeMany($toPrime, CacheProfile::Identity);
        }
    }

    protected function fetchUsernameByUserId(string $userId): ?string
    {
        $username = $this->sourceCache->swr(
            $this->spec(self::OPERATION_USER, ['user_id' => $userId]),
            CacheProfile::Identity,
        );

        return is_string($username) && $username !== '' ? $username : null;
    }

    /**
     * @return array{hits: array<int, array<string, mixed>>, total_hits: int}
     *
     * @throws Exception
     */
    private function requestSearch(SourceFetchSpec $spec, float $timeoutSeconds): array
    {
        $query = $spec->arguments['query'] ?? null;
        if (!is_array($query)) {
            throw new Exception('Invalid Modrinth search arguments.');
        }

        $debugTiming = (bool) config('pelican-mod-manager.debug_timing', false);
        $startedAt = microtime(true);
        $responseBytes = null;

        try {
            $response = $this->http($timeoutSeconds)
                ->throw()
                ->get(self::BASE_URL.'/search', $query);
            if ($debugTiming) {
                $responseBytes = strlen($response->body());
            }

            $hits = $response->json('hits');
            $total = $response->json('total_hits');
            if (!is_array($hits) || !array_is_list($hits)
                || ($hits === [] && !is_array($response->object()->hits ?? null))
                || !is_int($total) || $total < 0) {
                throw new Exception('Invalid Modrinth search response.');
            }

            $normalizedHits = [];
            foreach ($hits as $project) {
                if (is_array($project)) {
                    $normalizedHits[] = $this->normalizeSearchProject($project);
                }
            }

            return [
                'hits' => $normalizedHits,
                'total_hits' => $total,
            ];
        } finally {
            if ($debugTiming) {
                logger()->debug('Catalog search API timing', [
                    'source' => 'modrinth',
                    'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                    'response_bytes' => $responseBytes,
                ]);
            }
        }
    }

    /**
     * @return array<int, mixed>
     *
     * @throws Exception
     */
    private function requestVersions(SourceFetchSpec $spec, float $timeoutSeconds): array
    {
        $projectId = $this->stringArgument($spec, 'project_id');
        $manualPluginSelection = ($spec->arguments['manual_plugin_selection'] ?? false) === true;
        $loaders = $this->requestLoaders($spec);
        if ($manualPluginSelection && $loaders === []) {
            throw new Exception('Missing Modrinth plugin loader.');
        }
        $query = [];
        if (!$manualPluginSelection) {
            $query['game_versions'] = json_encode([$this->stringArgument($spec, 'game_version')], JSON_THROW_ON_ERROR);
        }
        $query['include_changelog'] = 'false';
        if ($loaders !== []) {
            $query['loaders'] = json_encode($loaders, JSON_THROW_ON_ERROR);
        }
        $response = $this->http($timeoutSeconds)
            ->throw()
            ->get(self::BASE_URL."/project/$projectId/version", $query);
        $versions = $response->json();

        // Associative decoding collapses {} to []; only a real JSON array
        // can confirm there are no compatible versions.
        if (!str_starts_with(ltrim($response->body()), '[') || !is_array($versions) || !array_is_list($versions)) {
            throw new Exception('Invalid Modrinth versions response.');
        }

        if ($manualPluginSelection || count($loaders) > 1) {
            $versions = array_values(array_filter($versions, fn (mixed $version): bool => $this->matchesLoader($version, $loaders)));
        }

        if (isset($versions[0]['date_published'])) {
            usort($versions, function ($a, $b) {
                return strcmp($b['date_published'] ?? '', $a['date_published'] ?? '');
            });
        }

        return $versions;
    }

    /**
     * @return array<string, array<string, mixed>>
     *
     * @throws Exception
     */
    private function requestProjects(SourceFetchSpec $spec, float $timeoutSeconds): array
    {
        $projectIds = $this->stringListArgument($spec, 'project_ids');
        $response = $this->http($timeoutSeconds)
            ->throw()
            ->get(self::BASE_URL.'/projects', [
                'ids' => json_encode($projectIds, JSON_THROW_ON_ERROR),
            ]);
        // Preserve the JSON array/object distinction; an error object is not
        // an authoritative empty list for the Installed metadata warmer.
        $projects = json_decode($response->body());

        if (!is_array($projects)) {
            throw new Exception('Invalid Modrinth projects response.');
        }

        $map = [];
        foreach ($projects as $project) {
            if (!is_object($project) || !is_string($project->id ?? null) || $project->id === '') {
                throw new Exception('Invalid Modrinth projects response: missing project ID.');
            }
            $project = (array) $project;

            $map[$project['id']] = [
                'project_id' => $project['id'],
                'slug' => $project['slug'] ?? '',
                'title' => $project['title'] ?? '',
                'description' => $project['description'] ?? '',
                'icon_url' => $project['icon_url'] ?? null,
                'author' => null,
                'downloads' => (int) ($project['downloads'] ?? 0),
                'date_modified' => $project['updated'] ?? null,
                'project_type' => $project['project_type'] ?? '',
            ];
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    private function requestProject(SourceFetchSpec $spec, float $timeoutSeconds): array
    {
        $projectId = $this->stringArgument($spec, 'project_id');
        $project = $this->http($timeoutSeconds)
            ->throw()
            ->get(self::BASE_URL."/project/$projectId")
            ->json();

        if (!is_array($project) || !is_string($project['id'] ?? null) || trim($project['id']) === '') {
            throw new Exception('Invalid Modrinth project response: missing project ID.');
        }

        // The lookup can be by slug, but the response must identify the project.
        $project['project_id'] = $project['id'];
        if (!array_key_exists('date_modified', $project)) {
            $project['date_modified'] = $project['updated'] ?? null;
        }
        $project['downloads'] = (int) ($project['downloads'] ?? 0);

        return $project;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    private function requestVersionsByHash(SourceFetchSpec $spec, float $timeoutSeconds): array
    {
        $hashes = $this->stringListArgument($spec, 'hashes');
        $result = $this->http($timeoutSeconds)
            ->throw()
            ->post(self::BASE_URL.'/version_files', [
                'hashes' => $hashes,
                'algorithm' => 'sha512',
            ])
            ->json();

        if (!is_array($result)) {
            throw new Exception('Invalid Modrinth hash lookup response.');
        }

        return $result;
    }

    /**
     * @throws Exception
     */
    private function requestLatestVersions(SourceFetchSpec $spec, float $timeoutSeconds): LatestVersionLookupResult
    {
        $hashesByKey = $this->stringMapArgument($spec, 'hashes_by_key');
        $minecraftVersion = $this->stringArgument($spec, 'game_version');
        $loaders = $this->requestLoaders($spec);
        $requestsByHash = [];

        foreach ($hashesByKey as $key => $hash) {
            $requestsByHash[$hash][] = $key;
        }

        $debugTiming = (bool) config('pelican-mod-manager.debug_timing', false);
        $startedAt = microtime(true);
        $returnedHashCount = 0;
        $request = [
            'hashes' => array_keys($requestsByHash),
            'algorithm' => 'sha512',
            'game_versions' => [$minecraftVersion],
        ];
        if ($loaders !== []) {
            $request['loaders'] = $loaders;
        }

        try {
            $response = $this->http($timeoutSeconds)
                ->throw()
                ->post(self::BASE_URL.'/version_files/update', $request);
            $payload = $response->json();

            // The API returns a hash-keyed object, including {} for no matches.
            // Associative decoding alone mistakes [] and error objects for
            // authoritative absence and caches them as "no update".
            if (!is_array($payload) || !str_starts_with(ltrim($response->body()), '{')
                || array_diff_key($payload, $requestsByHash) !== []) {
                throw new Exception('Invalid Modrinth bulk latest-version response.');
            }

            $returnedHashCount = count($payload);
            $versionsByKey = [];
            $unresolvedKeys = [];
            $failuresByKey = [];

            foreach ($requestsByHash as $hash => $keys) {
                if (!array_key_exists($hash, $payload)) {
                    array_push($unresolvedKeys, ...$keys);

                    continue;
                }

                $version = $payload[$hash];
                if (!is_array($version) || !is_string($version['id'] ?? null) || trim($version['id']) === '') {
                    foreach ($keys as $key) {
                        $failuresByKey[$key] = 'Modrinth returned invalid update data for the installed project.';
                    }

                    continue;
                }

                // Identical published files can belong to different
                // projects. The v2 batch supplies only one version per
                // hash, so it cannot answer for every installed project.
                $projectId = $version['project_id'] ?? null;
                $ownerKey = is_string($projectId) && $projectId !== ''
                    ? $this->getKey()->value.':'.$projectId
                    : null;
                $compatible = count($loaders) <= 1 || $this->matchesLoader($version, $loaders);

                foreach ($keys as $key) {
                    if ($key !== $ownerKey) {
                        $failuresByKey[$key] = 'Modrinth did not confirm an update for the installed project.';
                    } elseif ($compatible) {
                        $versionsByKey[$key] = $version;
                    } else {
                        $unresolvedKeys[] = $key;
                    }
                }
            }

            // Write successful batch answers separately for future renders,
            // including authoritative absence, but never ambiguous ownership.
            $compatibility = array_diff_key($spec->arguments, ['hashes_by_key' => true]);
            $entries = [];
            $failedEntries = [];
            foreach ($hashesByKey as $key => $hash) {
                $entry = $this->latestHashCacheEntry($compatibility, $key, $hash);
                if (isset($failuresByKey[$key])) {
                    $failedEntries[] = $entry;
                } else {
                    $entries[] = ['spec' => $entry, 'data' => $versionsByKey[$key] ?? null];
                }
            }
            $this->sourceCache->primeMany($entries, CacheProfile::InstalledLatest);
            $this->sourceCache->markRetryDelayedMany($failedEntries, CacheProfile::InstalledLatest);

            $result = new LatestVersionLookupResult(
                versionsByKey: $versionsByKey,
                unresolvedKeys: $unresolvedKeys,
                failuresByKey: $failuresByKey,
            );
            if ($failuresByKey !== []) {
                throw new PartialSourceFetchException('Modrinth did not return a usable latest version for every file.', $result);
            }

            return $result;
        } finally {
            if ($debugTiming) {
                logger()->info('Mod manager timing', [
                    'stage' => 'modrinth_versions_bulk_request',
                    'request_id' => request()->attributes->get('mmr_timing_request_id'),
                    'endpoint' => '/version_files/update',
                    'started_after_ms' => $this->getModManagerTimingElapsedMs($startedAt),
                    'finished_after_ms' => $this->getModManagerTimingElapsedMs(),
                    'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                    'requested_hash_count' => count($requestsByHash),
                    'returned_hash_count' => $returnedHashCount,
                ]);
            }
        }
    }

    /**
     * @throws Exception
     */
    private function requestTeamPrimaryUsername(SourceFetchSpec $spec, float $timeoutSeconds): ?string
    {
        $teamId = $this->stringArgument($spec, 'team_id');
        $members = $this->http($timeoutSeconds)
            ->throw()
            ->get(self::BASE_URL."/team/{$teamId}/members")
            ->json();

        if (!is_array($members)) {
            throw new Exception('Invalid Modrinth team response.');
        }

        foreach ($members as $member) {
            $username = is_array($member) ? ($member['user']['username'] ?? null) : null;
            if (is_string($username) && $username !== '') {
                return $username;
            }
        }

        return null;
    }

    /**
     * @throws Exception
     */
    private function requestUsername(SourceFetchSpec $spec, float $timeoutSeconds): ?string
    {
        $userId = $this->stringArgument($spec, 'user_id');
        $user = $this->http($timeoutSeconds)
            ->throw()
            ->get(self::BASE_URL."/user/{$userId}")
            ->json();

        if (!is_array($user)) {
            throw new Exception('Invalid Modrinth user response.');
        }

        $username = $user['username'] ?? null;

        return is_string($username) && $username !== '' ? $username : null;
    }

    private function emptyLatestVersionResult(SourceFetchSpec $spec): LatestVersionLookupResult
    {
        $hashesByKey = $spec->arguments['hashes_by_key'] ?? [];
        $failures = [];

        if (is_array($hashesByKey)) {
            foreach (array_keys($hashesByKey) as $key) {
                if (is_string($key) && $key !== '') {
                    $failures[$key] = 'Modrinth latest-version lookup is unavailable.';
                }
            }
        }

        return new LatestVersionLookupResult(failuresByKey: $failures);
    }

    /** @param array<int|string, mixed> $arguments */
    private function spec(string $operation, array $arguments = []): SourceFetchSpec
    {
        return new SourceFetchSpec($this->getKey()->value, $operation, $arguments);
    }

    private function projectSpec(string $projectId): SourceFetchSpec
    {
        return $this->spec(self::OPERATION_PROJECT, ['project_id' => $projectId]);
    }

    /**
     * @throws Exception
     */
    private function stringArgument(SourceFetchSpec $spec, string $key): string
    {
        $value = $spec->arguments[$key] ?? null;

        if (!is_string($value) || $value === '') {
            throw new Exception("Invalid Modrinth [{$spec->operation}] argument [$key].");
        }

        return $value;
    }

    /**
     * @return array<int, string>
     *
     * @throws Exception
     */
    private function stringListArgument(SourceFetchSpec $spec, string $key): array
    {
        $value = $spec->arguments[$key] ?? null;

        if (!is_array($value) || !array_is_list($value)) {
            throw new Exception("Invalid Modrinth [{$spec->operation}] argument [$key].");
        }

        foreach ($value as $item) {
            if (!is_string($item) || $item === '') {
                throw new Exception("Invalid Modrinth [{$spec->operation}] argument [$key].");
            }
        }

        return $value;
    }

    /**
     * @return array<string, string>
     *
     * @throws Exception
     */
    private function stringMapArgument(SourceFetchSpec $spec, string $key): array
    {
        $value = $spec->arguments[$key] ?? null;

        if (!is_array($value)) {
            throw new Exception("Invalid Modrinth [{$spec->operation}] argument [$key].");
        }

        foreach ($value as $mapKey => $item) {
            if (!is_string($mapKey) || $mapKey === '' || !is_string($item) || $item === '') {
                throw new Exception("Invalid Modrinth [{$spec->operation}] argument [$key].");
            }
        }

        return $value;
    }

    private function http(float $timeoutSeconds): PendingRequest
    {
        $token = trim((string) config('pelican-mod-manager.modrinth_token', ''));
        $headers = $token !== '' ? ['Authorization' => $token] : [];

        return UpstreamHttp::json($headers)
            ->timeout($timeoutSeconds)
            ->connectTimeout(min(3.0, $timeoutSeconds));
    }

    protected function getModManagerTimingElapsedMs(?float $timestamp = null): ?int
    {
        if (!(bool) config('pelican-mod-manager.debug_timing', false)) {
            return null;
        }

        $startedAt = request()->attributes->get('mmr_timing_started_at');

        if (!is_float($startedAt)) {
            return null;
        }

        return (int) round((($timestamp ?? microtime(true)) - $startedAt) * 1000);
    }
}
