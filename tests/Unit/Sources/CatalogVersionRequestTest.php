<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Sources;

use App\Models\Server;
use Exception;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Kazaminosuke\ModManager\Contracts\SourceFetchExecutorInterface;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Exceptions\VersionSelectionException;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Sources\CurseForgeSource;
use Kazaminosuke\ModManager\Sources\HangarSource;
use Kazaminosuke\ModManager\Sources\ModrinthSource;
use Kazaminosuke\ModManager\Support\CacheProfile;
use Kazaminosuke\ModManager\Support\CatalogCompatibilityOverride;
use Kazaminosuke\ModManager\Support\CatalogVersionSelection;
use Kazaminosuke\ModManager\Support\LatestVersionLookupRequest;
use Kazaminosuke\ModManager\Support\LatestVersionLookupResult;
use Kazaminosuke\ModManager\Support\PluginBackgroundRunner;
use Kazaminosuke\ModManager\Support\SourceCache;
use Kazaminosuke\ModManager\Support\SourceFetchSpec;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class CatalogVersionRequestTest extends TestCase
{
    private Container $previousContainer;

    private mixed $previousFacadeApplication;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $container = new Container();
        $factory = new Factory();
        $container->instance('config', new Config(['pelican-mod-manager' => [
            'curseforge_api_key' => 'catalog-fixture',
            'hangar_api_key' => null,
        ]]));
        $container->instance(Factory::class, $factory);
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        Http::swap($factory);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        CatalogCompatibilityOverride::clear();
        Facade::clearResolvedInstance(Factory::class);
        Container::setInstance($this->previousContainer);
        Facade::setFacadeApplication($this->previousFacadeApplication);
        Mockery::close();

        parent::tearDown();
    }

    #[DataProvider('malformedProjectBatches')]
    public function test_malformed_project_batches_do_not_confirm_missing_installed_projects(
        string $sourceClass,
        string $endpoint,
        string $body,
    ): void {
        Http::fake([$endpoint.'*' => Http::response($body, 200, ['Content-Type' => 'application/json'])]);
        $cache = new Repository(new ArrayStore());
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $source = new $sourceClass(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor));
        $executor->expects('fetch')->andReturnUsing(fn (SourceFetchSpec $spec, float $timeout) => $source->fetchSourceData($spec, $timeout));

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('projects response');
        $source->getProjectsByIdsForMetadataWarm(['42']);
    }

    #[DataProvider('validProjectBatches')]
    public function test_valid_empty_or_partial_project_lists_remain_authoritative(
        string $sourceClass,
        string $endpoint,
        array $empty,
        array $some,
    ): void {
        Http::fake([$endpoint.'*' => Http::sequence()->push($empty)->push($some)]);
        $cache = new Repository(new ArrayStore());
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $source = new $sourceClass(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor));
        $executor->expects('fetch')->twice()->andReturnUsing(fn (SourceFetchSpec $spec, float $timeout) => $source->fetchSourceData($spec, $timeout));

        self::assertSame([], $source->getProjectsByIdsForMetadataWarm(['41']));
        $projects = $source->getProjectsByIdsForMetadataWarm(['42', '43']);
        self::assertArrayNotHasKey('43', $projects);
        self::assertSame('Known project', $projects['42']['title']);
    }

    public static function validProjectBatches(): array
    {
        return [
            [ModrinthSource::class, 'https://api.modrinth.com/v2/projects', [], [['id' => '42', 'title' => 'Known project']]],
            [CurseForgeSource::class, 'https://api.curseforge.com/v1/mods', ['data' => []], ['data' => [['id' => 42, 'name' => 'Known project']]]],
        ];
    }

    public static function malformedProjectBatches(): array
    {
        $mr = [ModrinthSource::class, 'https://api.modrinth.com/v2/projects'];
        $cf = [CurseForgeSource::class, 'https://api.curseforge.com/v1/mods'];

        return [
            'Modrinth error object' => [...$mr, '{"error":"unavailable"}'],
            'Modrinth empty object, not empty array' => [...$mr, '{}'],
            'Modrinth row lacking an ID' => [...$mr, '[{"title":"missing id"}]'],
            'CurseForge missing data' => [...$cf, '{"message":"unavailable"}'],
            'CurseForge object, not array, in data' => [...$cf, '{"data":{}}'],
            'CurseForge row lacking an ID' => [...$cf, '{"data":[{"name":"missing id"}]}'],
        ];
    }

    #[DataProvider('catalogKeywordSources')]
    public function test_literal_zero_is_a_search_term_not_the_unfiltered_cache(string $sourceClass, string $field): void
    {
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.4', 'paper');
        $cache = new Repository(new ArrayStore());
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $executor->expects('fetch')->twice()->andReturnUsing(static function (SourceFetchSpec $spec) use ($field): array {
            $params = $spec->arguments['params'] ?? $spec->arguments['query'];

            return ['hits' => [], 'total_hits' => ($params[$field] ?? null) === '0' ? 1 : 20];
        });
        $source = new $sourceClass(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor));

        self::assertSame(20, $source->search($server, ProjectType::Plugin)['total_hits']);
        self::assertFalse($source->hasCachedSearch($server, ProjectType::Plugin, 1, '0', []));
        self::assertSame(1, $source->search($server, ProjectType::Plugin, search: '0')['total_hits']);
        self::assertTrue($source->hasCachedSearch($server, ProjectType::Plugin, 1, ' 0 ', []));
    }

    public static function catalogKeywordSources(): array
    {
        return [
            'Modrinth' => [ModrinthSource::class, 'query'],
            'CurseForge' => [CurseForgeSource::class, 'searchFilter'],
            'Hangar' => [HangarSource::class, 'query'],
        ];
    }

    #[DataProvider('providerVersions')]
    public function test_version_action_preserves_active_server_version_and_loader(
        string $sourceClass,
        ProjectType $type,
        string $loader,
        string $project,
        string $endpoint,
        array $response,
        array $expectedQuery,
    ): void {
        Http::fake([$endpoint.'*' => Http::response($response)]);

        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.4', $loader);

        $cache = new Repository(new ArrayStore());
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $source = new $sourceClass(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor));
        $executor->allows('fetch')->andReturnUsing(fn (SourceFetchSpec $spec, float $timeout): mixed => $source->fetchSourceData($spec, $timeout));

        self::assertSame([], $source->getVersionsAuthoritatively($project, $server, $type));
        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($endpoint, $expectedQuery, $sourceClass): bool {
            [$url, $query] = explode('?', $request->url(), 2);
            parse_str($query, $actualQuery);
            self::assertSame('GET', $request->method());
            self::assertSame($endpoint, $url);
            self::assertSame($expectedQuery, array_intersect_key($actualQuery, $expectedQuery));
            if ($sourceClass === CurseForgeSource::class) {
                self::assertTrue($request->hasHeader('x-api-key', 'catalog-fixture'));
            }

            return true;
        });
    }

    public function test_modrinth_version_dialog_does_not_fall_back_on_an_empty_json_object(): void
    {
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.4', 'paper');
        Http::fake(['api.modrinth.com/v2/project/demo/version*' => Http::sequence()
            ->push('{}', 200, ['Content-Type' => 'application/json'])
            ->push([['id' => 'old', 'loaders' => ['paper']]])]);
        $cache = new Repository(new ArrayStore());
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $source = new ModrinthSource(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor));
        $executor->allows('fetch')->andReturnUsing(fn (SourceFetchSpec $spec, float $timeout): mixed => $source->fetchSourceData($spec, $timeout));

        try {
            CatalogVersionSelection::forDialog($source, 'demo', $server, ProjectType::Plugin);
            self::fail('A malformed response must not be treated as an incompatibility.');
        } catch (VersionSelectionException $exception) {
            self::assertSame(VersionSelectionException::UNAVAILABLE, $exception->reason);
        }
        Http::assertSentCount(1);
    }

    public function test_purpur_recognizes_paper_plugins_for_catalog_history_and_cached_hash_updates(): void
    {
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '26.3', 'purpur');
        $cache = new Repository(new ArrayStore());
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $source = new ModrinthSource(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor));
        $executor->allows('fetch')->andReturnUsing(fn (SourceFetchSpec $spec, float $timeout): mixed => $source->fetchSourceData($spec, $timeout));

        $hash = str_repeat('a', 128);
        $installed = new LatestVersionLookupRequest('modrinth', 'P1OZGk5p', 'MBRBVfoZ', hashes: ['sha512' => $hash]);
        $proxyHash = str_repeat('b', 128);
        $proxy = new LatestVersionLookupRequest('modrinth', 'proxy', hashes: ['sha512' => $proxyHash]);
        $paper = ['id' => 'pUWEudRB', 'loaders' => ['folia', 'paper', 'velocity'], 'version_number' => '5.13.0'];
        $native = ['id' => 'native', 'loaders' => ['purpur']];
        $beta = ['id' => 'e0mLzqqD', 'project_id' => 'P1OZGk5p', 'loaders' => ['paper'], 'version_type' => 'beta'];
        Http::fake([
            'api.modrinth.com/v2/version_files/update' => static fn ($request) => Http::response(
                $request['loaders'] === ['purpur', 'paper', 'spigot', 'bukkit'] && $request['game_versions'] === ['26.3']
                    ? [$hash => $beta, $proxyHash => ['id' => 'proxy', 'project_id' => 'proxy', 'loaders' => ['velocity']]]
                    : '{ }'
            ),
            'api.modrinth.com/v2/project/P1OZGk5p/version*' => Http::response([
                $paper, $native, ['id' => 'folia', 'loaders' => ['folia']], ['id' => 'proxy', 'loaders' => ['velocity']],
            ]),
            'api.modrinth.com/v2/search*' => Http::response(['hits' => [], 'total_hits' => 0]),
        ]);

        $latest = $source->lookupLatestVersions([$installed, $proxy], $server, ProjectType::Plugin);
        self::assertSame($beta, $latest->version($installed->key()));
        self::assertSame([$proxy->key()], $latest->unresolvedKeys());
        self::assertSame($beta, $source->peekLatestVersions([$installed, $proxy], $server, ProjectType::Plugin)->version($installed->key()));
        self::assertSame([$paper, $native], $source->getVersionsAuthoritatively('P1OZGk5p', $server, ProjectType::Plugin));
        self::assertSame([$paper, $native], $source->getPluginVersionsAcrossMinecraftReleases('P1OZGk5p', $server));
        $source->search($server, ProjectType::Plugin);
        $source->search($server, ProjectType::Plugin, filters: ['loaders' => ['purpur']]);

        Http::assertSentCount(5);
        $sent = Http::recorded()->map(static fn ($pair) => $pair[0]->data());
        self::assertArrayNotHasKey('version_types', $sent[0]);
        self::assertSame('["purpur","paper","spigot","bukkit"]', $sent[1]['loaders']);
        self::assertSame('["26.3"]', $sent[1]['game_versions']);
        self::assertSame('["purpur","paper","spigot","bukkit"]', $sent[2]['loaders']);
        self::assertArrayNotHasKey('game_versions', $sent[2]);
        self::assertSame(['categories:purpur', 'categories:paper', 'categories:spigot', 'categories:bukkit'], json_decode($sent[3]['facets'], true)[0]);
        self::assertSame(['categories:purpur'], json_decode($sent[4]['facets'], true)[0]);
    }

    #[TestWith(['[]'])]
    #[TestWith(['{"error":"temporarily unavailable"}'])]
    public function test_modrinth_bulk_lookup_rejects_malformed_envelopes(string $body): void
    {
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.4', 'fabric');
        $cache = new Repository(new ArrayStore());
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $source = new ModrinthSource(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor));
        $executor->allows('fetch')->andReturnUsing($source->fetchSourceData(...));
        Http::fake(['api.modrinth.com/v2/version_files/update' => Http::response($body, 200, ['Content-Type' => 'application/json'])]);
        $installed = new LatestVersionLookupRequest('modrinth', 'Alpha123', hashes: ['sha512' => str_repeat('a', 128)]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid Modrinth bulk latest-version response.');
        $source->lookupLatestVersions([$installed], $server, ProjectType::Mod);
    }

    public function test_modrinth_bulk_lookup_preserves_valid_updates_and_uses_empty_object_for_no_matches(): void
    {
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.4', 'fabric');
        $cache = new Repository(new ArrayStore());
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $source = new ModrinthSource(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor));
        $executor->allows('fetch')->andReturnUsing($source->fetchSourceData(...));
        $alphaHash = str_repeat('a', 128);
        $betaHash = str_repeat('b', 128);
        $emptyHash = str_repeat('c', 128);
        $alpha = new LatestVersionLookupRequest('modrinth', 'Alpha123', hashes: ['sha512' => $alphaHash]);
        $beta = new LatestVersionLookupRequest('modrinth', 'Beta4567', hashes: ['sha512' => $betaHash]);
        $empty = new LatestVersionLookupRequest('modrinth', 'Empty123', hashes: ['sha512' => $emptyHash]);
        $candidate = ['id' => 'AlphaNew', 'project_id' => 'Alpha123', 'version_number' => '2.0'];
        Http::fake(['api.modrinth.com/v2/version_files/update' => Http::sequence()
            ->push([$alphaHash => $candidate, $betaHash => null])
            ->push('{}', 200, ['Content-Type' => 'application/json'])]);

        $partial = $source->lookupLatestVersions([$alpha, $beta], $server, ProjectType::Mod);
        self::assertSame($candidate, $partial->version($alpha->key()));
        self::assertArrayHasKey($beta->key(), $partial->failures());
        self::assertSame([], $partial->unresolvedKeys());

        $noUpdate = $source->lookupLatestVersions([$empty], $server, ProjectType::Mod);
        self::assertSame([$empty->key()], $noUpdate->unresolvedKeys());
        self::assertSame([], $noUpdate->failures());
        Http::assertSentCount(2);
    }

    public function test_modrinth_changed_installed_hash_does_not_recheck_unrelated_projects(): void
    {
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.4', 'fabric');
        $cache = new Repository(new ArrayStore());
        $runner = PluginBackgroundRunner::fake($cache);
        $operations = new InstalledOperationManager($cache, app('config'), runner: $runner);
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $source = new ModrinthSource(new SourceCache($cache, $operations, $executor));
        $executor->allows('fetch')->andReturnUsing(fn (SourceFetchSpec $spec, float $timeout): mixed => $source->fetchSourceData($spec, $timeout));
        $firstHash = str_repeat('a', 128);
        $unchangedHash = str_repeat('b', 128);
        $updatedHash = str_repeat('c', 128);
        $first = new LatestVersionLookupRequest('modrinth', 'alpha', 'a1', hashes: ['sha512' => $firstHash]);
        $unchanged = new LatestVersionLookupRequest('modrinth', 'beta', 'b1', hashes: ['sha512' => $unchangedHash]);
        $updated = new LatestVersionLookupRequest('modrinth', 'alpha', 'a2', hashes: ['sha512' => $updatedHash]);
        $candidateA = ['id' => 'a2', 'project_id' => 'alpha', 'version_number' => '2'];
        $candidateB = ['id' => 'b2', 'project_id' => 'beta', 'version_number' => '2'];
        Http::fake(['api.modrinth.com/v2/version_files/update' => Http::sequence()
            ->push([$firstHash => $candidateA, $unchangedHash => $candidateB])
            ->push([$updatedHash => $candidateA])]);

        self::assertSame($candidateB, $source->lookupLatestVersions([$first, $unchanged], $server, ProjectType::Mod)->version($unchanged->key()));

        // Next Livewire request: file A changed, but B's compatibility and hash did not.
        $newCache = new SourceCache($cache, $operations, $executor);
        $pageSource = new ModrinthSource($newCache);
        $afterUpdate = $pageSource->peekLatestVersions([$updated, $unchanged], $server, ProjectType::Mod);
        self::assertSame($candidateB, $afterUpdate->version($unchanged->key()));
        self::assertSame([$updated->key()], $afterUpdate->pendingKeys());
        self::assertCount(1, $runner->spawned);
        $payload = $runner->spawned[0]['payload'];
        self::assertSame([$updated->key() => $updatedHash], $payload['arguments']['hashes_by_key']);
        $spec = new SourceFetchSpec($payload['source_key'], $payload['operation'], $payload['arguments']);
        self::assertTrue($newCache->revalidate($spec, CacheProfile::InstalledLatest));
        self::assertSame($candidateA, $pageSource->peekLatestVersions([$updated, $unchanged], $server, ProjectType::Mod)->version($updated->key()));
        self::assertSame($candidateB, $pageSource->peekLatestVersions([$unchanged], $server, ProjectType::Mod)->version($unchanged->key()));
        Http::assertSentCount(2);

        CatalogCompatibilityOverride::set($server, '1.21.4', 'quilt');
        self::assertSame([$unchanged->key()], $pageSource->peekLatestVersions([$unchanged], $server, ProjectType::Mod)->pendingKeys());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_modrinth_latest_only_assigns_a_shared_file_update_to_its_own_project(bool $legacyCache): void
    {
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.4', 'fabric');
        $cache = new Repository(new ArrayStore());
        $runner = PluginBackgroundRunner::fake($cache);
        $operations = new InstalledOperationManager($cache, app('config'), runner: $runner);
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $sourceCache = new SourceCache($cache, $operations, $executor);
        $source = new ModrinthSource($sourceCache);
        $executor->allows('fetch')->andReturnUsing($source->fetchSourceData(...));
        $sharedFile = str_repeat('a', 128);
        $unmatchedFile = str_repeat('b', 128);
        $alpha = new LatestVersionLookupRequest('modrinth', 'Alpha123', 'AlphaOld', hashes: ['sha512' => $sharedFile]);
        $beta = new LatestVersionLookupRequest('modrinth', 'Beta4567', 'BetaOld', hashes: ['sha512' => $sharedFile]);
        $empty = new LatestVersionLookupRequest('modrinth', 'Empty123', 'EmptyOld', hashes: ['sha512' => $unmatchedFile]);
        $candidate = [
            'id' => 'BetaNew', 'project_id' => 'Beta4567', 'loaders' => ['fabric'], 'game_versions' => ['1.21.4'],
            'files' => [['primary' => true, 'filename' => 'beta.jar', 'url' => 'https://example.test/beta.jar']],
        ];
        Http::fake(['api.modrinth.com/v2/version_files/update' => Http::response([$sharedFile => $candidate])]);

        if ($legacyCache) {
            $compatibility = ['game_version' => '1.21.4', 'loader' => 'fabric'];
            $sourceCache->primeMany([
                [
                    'spec' => new SourceFetchSpec('modrinth', 'latest_hash', $compatibility + ['project' => $alpha->key(), 'hash' => $sharedFile]),
                    'data' => $candidate,
                ],
                [
                    'spec' => new SourceFetchSpec('modrinth', 'latest', $compatibility + ['hashes_by_key' => [
                        $alpha->key() => $sharedFile, $beta->key() => $sharedFile, $empty->key() => $unmatchedFile,
                    ]]),
                    'data' => new LatestVersionLookupResult([$alpha->key() => $candidate, $beta->key() => $candidate]),
                ],
            ], CacheProfile::InstalledLatest);
            self::assertNull($source->peekLatestVersions([$alpha], $server, ProjectType::Mod)->version($alpha->key()));
        }

        $lookup = $source->lookupLatestVersions([$alpha, $beta, $empty], $server, ProjectType::Mod);
        self::assertNull($lookup->version($alpha->key()));
        self::assertSame([$alpha->key()], array_keys($lookup->failures()));
        self::assertSame($candidate, $lookup->version($beta->key()));
        self::assertSame([$empty->key()], $lookup->unresolvedKeys());

        $preview = $source->peekLatestVersions([$empty, $beta, $alpha], $server, ProjectType::Mod);
        self::assertNull($preview->version($alpha->key()));
        self::assertSame([$alpha->key()], array_keys($preview->failures()));
        self::assertSame($candidate, $preview->version($beta->key()));
        self::assertSame([$empty->key()], $preview->unresolvedKeys());
        self::assertSame([], $preview->pendingKeys());
        Http::assertSentCount(1);
        Http::assertSent(static fn ($request): bool => $request['hashes'] === [$sharedFile, $unmatchedFile]);
    }

    public function test_curseforge_quilt_servers_also_list_fabric_files_without_other_loaders(): void
    {
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.4', 'quilt');
        $file = static fn (int $id, array $loaders): array => [
            'id' => $id, 'modId' => 42, 'displayName' => "file $id", 'fileName' => "demo-$id.jar",
            'gameVersions' => ['1.21.4', ...$loaders], 'downloadUrl' => "https://edge.forgecdn.net/files/$id/demo.jar",
            'fileDate' => "2026-12-0{$id}T00:00:00Z",
        ];
        Http::fake(['https://api.curseforge.com/v1/mods/42/files*' => Http::response(['data' => [
            $file(1, ['Quilt']), $file(2, ['Fabric']), $file(3, ['Forge']),
        ]])]);
        $cache = new Repository(new ArrayStore());
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $source = new CurseForgeSource(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor));
        $executor->allows('fetch')->andReturnUsing(fn (SourceFetchSpec $spec, float $timeout): mixed => $source->fetchSourceData($spec, $timeout));

        $versions = $source->getVersionsAuthoritatively('42', $server, ProjectType::Mod);

        self::assertSame(['2', '1'], array_column($versions, 'id'));
        Http::assertSent(static function ($request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return !isset($query['modLoaderType']) && !isset($query['_loaders']) && $query['gameVersion'] === '1.21.4';
        });
    }

    public static function providerVersions(): array
    {
        return [
            'Modrinth Fabric mod' => [ModrinthSource::class, ProjectType::Mod, 'fabric', 'demo',
                'https://api.modrinth.com/v2/project/demo/version', [],
                ['game_versions' => '["1.21.4"]', 'include_changelog' => 'false', 'loaders' => '["fabric"]']],
            'Modrinth Folia plugin' => [ModrinthSource::class, ProjectType::Plugin, 'folia', 'demo',
                'https://api.modrinth.com/v2/project/demo/version', [],
                ['game_versions' => '["1.21.4"]', 'loaders' => '["folia"]']],
            'Modrinth Paper plugin' => [ModrinthSource::class, ProjectType::Plugin, 'paper', 'demo',
                'https://api.modrinth.com/v2/project/demo/version', [],
                ['game_versions' => '["1.21.4"]', 'loaders' => '["paper","spigot","bukkit"]']],
            'CurseForge Fabric mod' => [CurseForgeSource::class, ProjectType::Mod, 'fabric', '42',
                'https://api.curseforge.com/v1/mods/42/files', ['data' => []],
                ['gameVersion' => '1.21.4', 'pageSize' => '50', 'modLoaderType' => '4']],
            'Hangar Paper plugin' => [HangarSource::class, ProjectType::Plugin, 'paper', 'Demo',
                'https://hangar.papermc.io/api/v1/projects/Demo/versions', ['result' => []],
                ['platform' => 'PAPER', 'platformVersion' => '1.21.4']],
        ];
    }
}
