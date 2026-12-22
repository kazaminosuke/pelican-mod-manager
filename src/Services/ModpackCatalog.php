<?php

namespace Kazaminosuke\ModManager\Services;

use App\Models\Server;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Kazaminosuke\ModManager\Enums\MinecraftLoader;
use Kazaminosuke\ModManager\Enums\ModpackProvider;
use Kazaminosuke\ModManager\Enums\ProjectSourceKey;
use Kazaminosuke\ModManager\Exceptions\ModpackException;
use Kazaminosuke\ModManager\Exceptions\VersionSelectionException;
use Kazaminosuke\ModManager\Sources\AtlauncherModpackSource;
use Kazaminosuke\ModManager\Sources\CurseForgeSource;
use Kazaminosuke\ModManager\Sources\FtbModpackSource;
use Kazaminosuke\ModManager\Sources\ModrinthSource;
use Kazaminosuke\ModManager\Sources\TechnicModpackSource;
use Kazaminosuke\ModManager\Support\Modpacks\CurseForgeManifestReader;
use Kazaminosuke\ModManager\Support\Modpacks\ModpackArchive;
use Kazaminosuke\ModManager\Support\Modpacks\ModpackDescriptor;
use Throwable;

/**
 * Search and version lookup for modpacks. Mod and plugin catalogs are unchanged.
 */
final class ModpackCatalog
{
    public function __construct(
        private readonly ModrinthSource $modrinth,
        private readonly CurseForgeSource $curseForge,
        private readonly FtbModpackSource $ftb,
        private readonly TechnicModpackSource $technic,
        private readonly AtlauncherModpackSource $atlauncher,
    ) {}

    public const PAGE_SIZE = 20;

    public const CATALOG_PAGE_LIMIT = 500;

    // Actual release and install-plan resolution are separate; this only
    // smooths quick reopens without hiding newly published versions for long.
    private const VERSION_LIST_TTL_SECONDS = 60;

    /** @return array<string, string> */
    public function providers(): array
    {
        $options = [];
        foreach (ModpackProvider::cases() as $provider) {
            if ($provider !== ModpackProvider::CurseForge || $this->curseForge->isConfigured()) {
                $options[$provider->value] = $provider->getLabel();
            }
        }

        return $options;
    }

    /** @return array<string, string> */
    public function minecraftVersions(): array
    {
        return $this->modrinth->catalogVersionOptions();
    }

    /** @return array<string, string> */
    public function loaders(): array
    {
        $options = [];
        foreach ([MinecraftLoader::Forge, MinecraftLoader::NeoForge, MinecraftLoader::Fabric, MinecraftLoader::Quilt] as $loader) {
            $options[$loader->value] = $loader->getLabel();
        }

        return $options;
    }

    /**
     * @return array{hits: list<array<string, mixed>>, total_hits: int, error: bool}
     */
    public function searchPage(
        Server $server,
        ModpackProvider $provider,
        string $query,
        int $page,
        ?string $minecraft = null,
        ?string $loader = null,
    ): array {
        $query = mb_substr(trim($query), 0, 100);
        $page = min(self::CATALOG_PAGE_LIMIT, max(1, $page));
        $minecraft = is_string($minecraft) && preg_match('/^\d+(?:\.\d+){1,2}$/D', $minecraft) === 1 ? $minecraft : null;
        $loader = in_array($loader, ['forge', 'neoforge', 'fabric', 'quilt'], true) ? $loader : null;

        try {
            $result = match ($provider) {
                ModpackProvider::Modrinth => $this->modrinth->searchModpacks($server, $page, $query, false, $minecraft, $loader),
                ModpackProvider::CurseForge => $this->curseForge->searchModpacks($server, $page, $query, false, $minecraft, $loader),
                ModpackProvider::Ftb => $this->providerHits($this->ftb->search($query)),
                ModpackProvider::Technic => $this->providerHits($this->technic->search($query)),
                ModpackProvider::Atlauncher => $this->providerHits($this->atlauncher->search($query)),
            };
        } catch (Throwable $exception) {
            report($exception);

            return ['hits' => [], 'total_hits' => 0, 'error' => true];
        }

        $hits = [];
        $titleHints = [];
        foreach ($result['hits'] as $hit) {
            if (!is_array($hit) || blank($hit['project_id'] ?? null)) {
                continue;
            }

            $hit['key'] = $provider->value.':'.$hit['project_id'];
            $hit['provider'] = $provider->value;
            $hit['title'] = (string) ($hit['title'] ?? '');
            $hit['description'] = $this->shortDescription($hit['description'] ?? null);
            $hit['source'] = $provider->getLabel();
            $hit['url'] = self::externalProjectUrl(
                $provider,
                (string) $hit['project_id'],
                is_string($hit['slug'] ?? null) ? $hit['slug'] : null,
                $hit['title'],
            );
            $hit['minecraft_versions'] = $this->normalizeMinecraftVersions($hit['minecraft_versions'] ?? []);
            $hit['loaders'] = $this->normalizeLoaders($hit['loaders'] ?? []);
            $hit['downloads'] = isset($hit['downloads']) && is_numeric($hit['downloads']) ? (int) $hit['downloads'] : null;
            $hit['date_modified'] = is_string($hit['date_modified'] ?? null) && trim($hit['date_modified']) !== ''
                ? trim($hit['date_modified'])
                : null;
            $hit['author'] = is_string($hit['author'] ?? null) && trim($hit['author']) !== ''
                ? trim($hit['author'])
                : null;

            if ($provider === ModpackProvider::CurseForge && $hit['title'] !== '') {
                $titleHints['mod-manager:cf-title:'.$hit['project_id']] = $hit['title'];
            }
            $hits[] = $hit;
        }

        if ($titleHints !== [] && app()->bound('cache')) {
            try {
                Cache::putMany($titleHints, 600);
            } catch (Throwable) {
                // These display hints must not discard valid search results.
            }
        }

        return ['hits' => $hits, 'total_hits' => min((int) $result['total_hits'], self::CATALOG_PAGE_LIMIT * self::PAGE_SIZE), 'error' => ($result['error'] ?? false) === true];
    }

    public static function externalProjectUrl(
        ModpackProvider $provider,
        string $projectId,
        ?string $slug = null,
        ?string $title = null,
    ): ?string {
        $id = trim($projectId);
        $cleanSlug = is_string($slug) ? trim($slug) : '';

        return match ($provider) {
            ModpackProvider::Modrinth => self::modrinthProjectUrl($id, $cleanSlug),
            ModpackProvider::CurseForge => self::curseForgeProjectUrl($cleanSlug),
            ModpackProvider::Ftb => self::ftbProjectUrl($id, $title),
            ModpackProvider::Technic => preg_match('/^[a-z0-9][a-z0-9._-]{0,127}$/D', $id) === 1
                ? "https://www.technicpack.net/modpack/{$id}"
                : null,
            ModpackProvider::Atlauncher => preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id) === 1
                ? "https://atlauncher.com/pack/{$id}"
                : null,
        };
    }

    private static function modrinthProjectUrl(string $projectId, string $slug): ?string
    {
        if ($slug !== '' && preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $slug) === 1) {
            return "https://modrinth.com/modpack/{$slug}";
        }

        if (preg_match('/^[A-Za-z0-9]{1,64}$/D', $projectId) === 1) {
            return "https://modrinth.com/modpack/{$projectId}";
        }

        return null;
    }

    private static function curseForgeProjectUrl(string $slug): ?string
    {
        if ($slug === '' || preg_match('/^[A-Za-z0-9._-]{1,200}$/D', $slug) !== 1) {
            return null;
        }

        return "https://www.curseforge.com/minecraft/modpacks/{$slug}";
    }

    private static function ftbProjectUrl(string $projectId, ?string $title): ?string
    {
        if (preg_match('/^[1-9]\d*$/D', $projectId) !== 1) {
            return null;
        }

        $titleSlug = is_string($title) ? Str::slug($title) : '';

        return $titleSlug !== ''
            ? "https://www.feed-the-beast.com/modpacks/{$projectId}-{$titleSlug}"
            : "https://www.feed-the-beast.com/modpacks/{$projectId}";
    }

    public static function supportsCatalogFilters(ModpackProvider|string|null $provider): bool
    {
        $value = $provider instanceof ModpackProvider ? $provider->value : (is_string($provider) ? $provider : '');

        return in_array($value, [ModpackProvider::Modrinth->value, ModpackProvider::CurseForge->value], true);
    }

    /**
     * @param  list<ModpackDescriptor>  $packs
     * @return array{hits: list<array<string, mixed>>, total_hits: int}
     */
    private function providerHits(array $packs): array
    {
        return [
            'hits' => array_map(static fn (ModpackDescriptor $pack): array => [
                'project_id' => $pack->id,
                'title' => $pack->title,
                'icon_url' => $pack->iconUrl,
                'description' => (string) ($pack->description ?? ''),
                'minecraft_versions' => $pack->minecraftVersion !== null ? [$pack->minecraftVersion] : [],
                'loaders' => $pack->loader !== null ? [$pack->loader] : [],
                'downloads' => $pack->downloads,
                'date_modified' => $pack->dateModified,
                'author' => $pack->author,
            ], $packs),
            'total_hits' => count($packs),
        ];
    }

    private function shortDescription(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }

        $normalized = trim((string) preg_replace('/\s+/u', ' ', $value));
        if ($normalized === '') {
            return '';
        }

        if (mb_strlen($normalized) <= 120) {
            return $normalized;
        }

        return rtrim(mb_substr($normalized, 0, 119)).'…';
    }

    /** @return list<string> */
    private function normalizeMinecraftVersions(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $versions = [];
        foreach ($raw as $item) {
            if (!is_string($item)) {
                continue;
            }
            $trimmed = trim($item);
            if (preg_match('/^\d+\.\d+(?:\.\d+)?$/D', $trimmed) === 1) {
                $versions[$trimmed] = $trimmed;
            }
        }

        $list = array_values($versions);
        usort($list, static fn (string $a, string $b): int => version_compare($b, $a));

        return $list;
    }

    /** @return list<string> */
    private function normalizeLoaders(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $loaders = [];
        foreach ($raw as $item) {
            if (!is_string($item)) {
                continue;
            }
            $slug = strtolower(trim($item));
            if (in_array($slug, ['forge', 'neoforge', 'fabric', 'quilt'], true)) {
                $loaders[$slug] = $slug;
            }
        }

        return array_values($loaders);
    }

    /** @return array<string, string> */
    public function archiveProviders(): array
    {
        return array_intersect_key($this->providers(), array_fill_keys([ModpackProvider::Modrinth->value, ModpackProvider::CurseForge->value, ModpackProvider::Ftb->value], true));
    }

    /**
     * @return array{source: string, project_id: string, version_id: string, version_number: string, filename: string, url: string, minecraft?: ?string, loader?: ?string, server_pack?: bool}|null
     */
    public function latestFile(Server $server, string $source, string $projectId): ?array
    {
        $download = match ($source) {
            ProjectSourceKey::Modrinth->value => $this->modrinth->latestModpackDownload($server, $projectId),
            ProjectSourceKey::CurseForge->value => $this->curseForge->latestModpackDownload($server, $projectId),
            default => null,
        };

        if ($download === null) {
            return null;
        }

        return ['source' => $source, 'project_id' => $projectId] + $download;
    }

    /**
     * @return list<array{id: string, label: string, version_number: string, version_type: ?string, downloads: ?int, date_published: ?string, minecraft: ?string, loader: ?string, featured: bool}>
     */
    public function versionList(string $selection, bool $refresh = false): array
    {
        [$source, $projectId] = $this->splitSelection($selection);
        if ($source === null || ($source === ProjectSourceKey::CurseForge->value && !$this->curseForge->isConfigured())) {
            return [];
        }

        // Modrinth and CurseForge version selectors also render repeatedly
        // across Livewire requests. Cache only short-lived public list data;
        // the selected release and download are resolved again during planning.
        $cacheKey = in_array($source, [ProjectSourceKey::Modrinth->value, ProjectSourceKey::CurseForge->value], true)
            ? 'mod-manager:modpack-versions:v1:'.hash('sha256', $source.':'.$projectId)
            : null;
        if ($cacheKey !== null && !$refresh) {
            try {
                $cached = Cache::get($cacheKey);
                if (is_array($cached) && $cached !== []) {
                    return $cached;
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        try {
            $versions = match ($source) {
                ProjectSourceKey::Modrinth->value => $this->modrinth->listModpackVersions($projectId),
                ProjectSourceKey::CurseForge->value => $this->curseForge->listModpackVersions($projectId),
                ModpackProvider::Ftb->value => $this->ftb->versions($projectId, $refresh),
                ModpackProvider::Technic->value => $this->technic->versionOptions($projectId),
                ModpackProvider::Atlauncher->value => $this->atlauncher->versions($projectId),
                default => [],
            };
        } catch (Throwable $exception) {
            report($exception);

            throw new VersionSelectionException(VersionSelectionException::UNAVAILABLE, $exception);
        }

        $normalized = [];
        foreach ($versions as $index => $version) {
            if (!is_array($version)) {
                continue;
            }
            $id = trim((string) ($version['id'] ?? ''));
            if ($id === '') {
                continue;
            }

            $label = trim((string) ($version['label'] ?? $id));
            $versionNumber = trim((string) ($version['version_number'] ?? $label));
            $normalized[] = [
                'id' => $id,
                'label' => $label !== '' ? $label : $id,
                'version_number' => $versionNumber !== '' ? $versionNumber : $id,
                'version_type' => is_string($version['version_type'] ?? null) && trim($version['version_type']) !== ''
                    ? strtolower(trim($version['version_type']))
                    : null,
                'downloads' => isset($version['downloads']) && is_numeric($version['downloads']) ? (int) $version['downloads'] : null,
                'date_published' => is_string($version['date_published'] ?? null) && trim($version['date_published']) !== ''
                    ? trim($version['date_published'])
                    : null,
                'minecraft' => is_string($version['minecraft'] ?? null) && trim($version['minecraft']) !== ''
                    ? trim($version['minecraft'])
                    : null,
                'loader' => is_string($version['loader'] ?? null) && trim($version['loader']) !== ''
                    ? trim($version['loader'])
                    : null,
                'featured' => (bool) ($version['featured'] ?? ($index === 0)),
            ];
        }

        // A confirmed empty refresh invalidates the old preview, without
        // caching an empty list. Failed refreshes never reach this point.
        if ($cacheKey !== null) {
            try {
                if ($normalized !== []) {
                    Cache::put($cacheKey, $normalized, self::VERSION_LIST_TTL_SECONDS);
                } elseif ($refresh) {
                    Cache::forget($cacheKey);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $normalized;
    }

    public function describe(Server $server, string $source, string $projectId, ?string $versionId): ?ModpackDescriptor
    {
        try {
            return match ($source) {
                ProjectSourceKey::Modrinth->value => $this->describeModrinth($server, $projectId, $versionId),
                ProjectSourceKey::CurseForge->value => $this->describeCurseForge($server, $projectId, $versionId),
                ModpackProvider::Ftb->value => $this->ftb->describe($projectId, $versionId),
                ModpackProvider::Technic->value => $this->technic->describe($projectId, $versionId),
                ModpackProvider::Atlauncher->value => $this->atlauncher->describe($projectId, $versionId),
                default => null,
            };
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * @return array{source: string, project_id: string, version_id: string, version_number: string, filename: string, url: string, minecraft?: ?string, loader?: ?string, server_pack?: bool}|null
     */
    public function file(Server $server, string $source, string $projectId, ?string $versionId = null): ?array
    {
        if ($versionId !== null && $versionId !== '') {
            $download = match ($source) {
                ProjectSourceKey::Modrinth->value => $this->modrinth->modpackDownloadById($projectId, $versionId),
                ProjectSourceKey::CurseForge->value => $this->curseForge->modpackDownloadById($projectId, $versionId),
                ModpackProvider::Ftb->value => $this->ftbFile($projectId, $versionId),
                default => null,
            };

            return $download === null ? null : ['source' => $source, 'project_id' => $projectId] + $download;
        }

        return $this->latestFile($server, $source, $projectId);
    }

    /** @return array{version_id: string, version_number: string, filename: string, url: string}|null */
    private function ftbFile(string $packId, string $versionId): ?array
    {
        $url = FtbModpackSource::releaseUrl($packId, $versionId);

        return $url === null ? null : ['version_id' => $versionId, 'version_number' => $versionId,
            'filename' => 'ftb-'.$packId.'-'.$versionId.'.json', 'url' => $url];
    }

    private function describeModrinth(Server $server, string $projectId, ?string $versionId): ?ModpackDescriptor
    {
        $download = ($versionId !== null && $versionId !== '')
            ? $this->modrinth->modpackDownloadById($projectId, $versionId)
            : $this->modrinth->latestModpackDownload($server, $projectId);
        if ($download === null) {
            return null;
        }

        $resolvedVersion = (string) $download['version_id'];
        $project = $this->modrinth->getProject($projectId);
        $serverUnsupported = ($project['id'] ?? null) === $projectId && ($project['server_side'] ?? null) === 'unsupported';
        $archiveAllowed = !$serverUnsupported || !$server->exists;
        $metadata = $archiveAllowed ? $this->inspectModrinthArchive($download['url']) : null;
        $minecraft = $metadata['minecraft'] ?? $download['minecraft'] ?? null;

        return new ModpackDescriptor(
            provider: ModpackProvider::Modrinth->value,
            id: $projectId,
            title: (string) ($project['title'] ?? $projectId),
            versionId: $resolvedVersion,
            versionName: (string) ($download['version_number'] ?? $resolvedVersion),
            minecraftVersion: $minecraft,
            loader: $metadata['loader'] ?? $download['loader'] ?? null,
            loaderVersion: $metadata['loader_version'] ?? null,
            iconUrl: null,
            provisioningProfileId: null,
            variables: [],
            archiveAllowed: $archiveAllowed,
            unsupportedReason: $archiveAllowed ? null : 'Modrinth marks this modpack as unsupported on a dedicated server.',
            downloadUrl: (string) $download['url'],
            filename: (string) ($download['filename'] ?? ''),
            compatibilityWarning: $archiveAllowed && $serverUnsupported ? 'modrinth_server_unsupported' : null,
        );
    }

    /** @return array{minecraft: ?string, loader: ?string, loader_version: ?string}|null */
    private function inspectModrinthArchive(string $url): ?array
    {
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_HOST) !== 'cdn.modrinth.com') {
            return null;
        }

        $key = 'mod-manager:mrpack-runtime:v3:'.hash('sha256', $url);
        try {
            $cached = Cache::get($key);
        } catch (Throwable) {
            $cached = null;
        }
        // Each entry wraps its answer, so a pack without readable metadata is
        // remembered too instead of being downloaded on every wizard request.
        if (is_array($cached) && array_key_exists('metadata', $cached)) {
            return is_array($cached['metadata']) ? $cached['metadata'] : null;
        }

        [$metadata, $settled] = $this->readModrinthArchiveMetadata($url);
        if ($settled) {
            // A file that is too large or has no index stays that way. A
            // failed or partial response is asked again on the next request.
            try {
                Cache::put($key, ['metadata' => $metadata], 600);
            } catch (Throwable) {
                // The metadata is advisory; the installer validates the pack later.
            }
        }

        return $metadata;
    }

    /** @return array{0: array<string, mixed>|null, 1: bool} The metadata, and whether the answer is final for this URL */
    private function readModrinthArchiveMetadata(string $url): array
    {
        $temp = tempnam(sys_get_temp_dir(), 'mrpack-index');
        if ($temp === false) {
            return [null, false];
        }

        try {
            $response = Http::timeout(5)->connectTimeout(2)
                ->withOptions(['stream' => true, 'allow_redirects' => false])
                ->get($url)->toPsrResponse();
            $body = $response->getBody();
            $limit = 8 * 1024 * 1024;
            $remaining = $limit;
            try {
                if ($response->getStatusCode() !== 200) {
                    return [null, false];
                }
                while (!$body->eof() && $remaining > 0) {
                    $chunk = $body->read(min($remaining, 65536));
                    if ($chunk === '') {
                        break;
                    }
                    if (file_put_contents($temp, $chunk, FILE_APPEND) !== strlen($chunk)) {
                        return [null, false];
                    }
                    $remaining -= strlen($chunk);
                }
                // PHP streams may only report EOF after a read beyond the final byte.
                if (!$body->eof() && ($remaining > 0 || $body->read(1) !== '' || !$body->eof())) {
                    return [null, $remaining <= 0];
                }
            } finally {
                $body->close();
            }

            return [ModpackArchive::modrinthInstallMetadata($temp), true];
        } catch (Throwable) {
            // The archive installer can still validate the pack later.
            return [null, false];
        } finally {
            unlink($temp);
        }
    }

    private function describeCurseForge(Server $server, string $projectId, ?string $versionId): ?ModpackDescriptor
    {
        if (!$this->curseForge->isConfigured()) {
            return null;
        }

        $download = ($versionId !== null && $versionId !== '')
            ? $this->curseForge->modpackDownloadById($projectId, $versionId)
            : $this->curseForge->latestModpackDownload($server, $projectId);
        if ($download === null) {
            return null;
        }

        $resolvedVersion = (string) $download['version_id'];
        $metadata = [];
        if ($download['server_pack']) {
            $serverUrl = $download['url'];
            $metadata = Cache::remember('mod-manager:cf-server-runtime:v2:'.hash('sha256', $serverUrl), 600, static function () use ($serverUrl): ?array {
                $reader = new CurseForgeManifestReader();
                $variables = $reader->read($serverUrl, 'variables.txt', allowWrapper: true);
                if ($reader->wasUnavailable()) {
                    return null;
                }
                $runtime = $variables === null ? null : ModpackArchive::curseForgeServerPackMetadata($variables);
                if ($runtime !== null) {
                    return $runtime;
                }

                $manifest = $reader->read($serverUrl, 'manifest.json', allowWrapper: true);
                if ($reader->wasUnavailable()) {
                    return null;
                }
                try {
                    return $manifest === null ? [] : array_filter(ModpackArchive::curseForgeInstallMetadata($manifest) ?? []);
                } catch (ModpackException) {
                    return [];
                }
            }) ?? [];
        }

        $url = $download['manifest_url'] ?? null;
        if ($metadata === [] && is_string($url) && (!$download['server_pack'] || $url !== $download['url'])) {
            $metadata = Cache::remember('mod-manager:cf-manifest:v2:'.hash('sha256', $url), 600, static function () use ($url): ?array {
                try {
                    $reader = new CurseForgeManifestReader();
                    $json = $reader->read($url);
                    if ($reader->wasUnavailable()) {
                        return null;
                    }

                    return $json !== null ? (ModpackArchive::curseForgeInstallMetadata($json) ?? []) : [];
                } catch (Throwable) {
                    return [];
                }
            }) ?? [];
        }

        try {
            $cachedTitle = Cache::get('mod-manager:cf-title:'.$projectId);
        } catch (Throwable) {
            $cachedTitle = null;
        }
        $title = is_string($cachedTitle) && $cachedTitle !== '' ? $cachedTitle : null;
        if ($title === null) {
            try {
                $peeked = $this->curseForge->peekProject($projectId, dispatchOnMiss: false)['data'] ?? null;
                $title = is_string($peeked['title'] ?? null) && $peeked['title'] !== '' ? $peeked['title'] : null;
            } catch (Throwable) {
                $title = null;
            }
        }

        return new ModpackDescriptor(
            provider: ModpackProvider::CurseForge->value,
            id: $projectId,
            title: $title ?? $projectId,
            versionId: $resolvedVersion,
            versionName: (string) ($download['version_number'] ?? $resolvedVersion),
            minecraftVersion: $metadata['minecraft'] ?? $download['minecraft'] ?? null,
            loader: $metadata['loader'] ?? $download['loader'] ?? null,
            loaderVersion: $metadata['build'] ?? null,
            iconUrl: null,
            provisioningProfileId: null,
            variables: [],
            archiveAllowed: true,
            unsupportedReason: null,
            downloadUrl: $download['url'],
            filename: $download['filename'],
            hasServerPack: $download['has_server_pack'],
            usesServerPack: $download['server_pack'],
            artifactId: $download['artifact_id'],
        );
    }

    /** @return array{0: ?string, 1: string} */
    private function splitSelection(string $selection): array
    {
        $selected = explode(':', $selection, 2);
        if (count($selected) !== 2 || $selected[0] === '' || $selected[1] === '') {
            return [null, ''];
        }

        return [$selected[0], $selected[1]];
    }
}
