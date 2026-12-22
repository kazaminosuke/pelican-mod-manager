<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Sources;

use App\Models\Server;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as LaravelCacheRepository;
use Illuminate\Config\Repository as LaravelConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Kazaminosuke\ModManager\Contracts\SourceFetchExecutorInterface;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Exceptions\PartialSourceFetchException;
use Kazaminosuke\ModManager\Exceptions\VersionSelectionException;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Sources\HangarSource;
use Kazaminosuke\ModManager\Support\CacheProfile;
use Kazaminosuke\ModManager\Support\CacheVersion;
use Kazaminosuke\ModManager\Support\CatalogCompatibilityOverride;
use Kazaminosuke\ModManager\Support\CatalogVersionSelection;
use Kazaminosuke\ModManager\Support\LatestVersionLookupRequest;
use Kazaminosuke\ModManager\Support\MinecraftVersionResolver;
use Kazaminosuke\ModManager\Support\PluginBackgroundRunner;
use Kazaminosuke\ModManager\Support\SourceCache;
use Kazaminosuke\ModManager\Support\SourceFetchSpec;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class HangarSourceSearchCacheTest extends TestCase
{
    private ?Container $previousContainer = null;

    private mixed $previousFacadeApplication = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $container = new Container();
        $container->instance('config', new LaravelConfigRepository([
            'queue' => ['default' => 'sync'],
            'pelican-mod-manager' => ['hangar_api_key' => null],
        ]));
        $container->instance('cache', new LaravelCacheRepository(new ArrayStore()));
        $container->instance(Factory::class, new Factory());
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
    }

    protected function tearDown(): void
    {
        CatalogCompatibilityOverride::clear();
        MinecraftVersionResolver::clear();
        Container::setInstance($this->previousContainer);
        Facade::setFacadeApplication($this->previousFacadeApplication);
        Mockery::close();
        parent::tearDown();
    }

    #[TestWith(['{"id":false,"message":"Temporary failure"}'])]
    #[TestWith(['{"id":"","name":"Broken"}'])]
    #[TestWith(['{"id":-9,"name":"Broken"}'])]
    public function test_hangar_project_pool_does_not_cache_invalid_response_ids(string $invalid): void
    {
        app()->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Http::preventStrayRequests();
        Http::fake([
            'https://hangar.papermc.io/api/v1/projects/Invalid' => Http::response($invalid, 200, ['Content-Type' => 'application/json']),
            'https://hangar.papermc.io/api/v1/projects/Demo' => Http::response(['id' => 42, 'name' => 'Demo']),
            'https://hangar.papermc.io/api/v1/projects/Owner/Demo' => Http::response(['id' => 42, 'name' => 'Demo']),
        ]);
        $shelf = new LaravelCacheRepository(new ArrayStore());
        $source = null;
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $executor->shouldReceive('fetch')->andReturnUsing(static function (SourceFetchSpec $spec, float $timeout) use (&$source) {
            return $source->fetchSourceData($spec, $timeout);
        });
        $executor->shouldReceive('emptyResult')->andReturn(null);
        $source = new HangarSource(new SourceCache($shelf, new InstalledOperationManager($shelf, app('config')), $executor));

        $projects = $source->getProjectsByIds(['Invalid', 'Demo', 'Owner/Demo']);
        self::assertSame('42', $projects['Demo']['project_id'] ?? null);
        self::assertSame('42', $projects['Owner/Demo']['project_id'] ?? null);
        self::assertArrayNotHasKey('Invalid', $projects);
        self::assertNull($source->peekProject('Invalid', false)['data']);
        // An invalid body is a failure, not a confirmed miss: it is retried
        // after the short cooldown rather than by every render.
        self::assertTrue($source->peekProject('Invalid', false)['retry_delayed']);
        self::assertNull($source->getProject('Invalid'));
        self::assertNull($source->peekProject('Invalid', false)['data']);
        Http::assertSentCount(3);
    }

    public function test_a_deleted_hangar_project_settles_instead_of_staying_pending(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://hangar.papermc.io/api/v1/projects/Gone' => Http::response(['message' => 'Not found'], 404),
            'https://hangar.papermc.io/api/v1/projects/Demo' => Http::response(['id' => 42, 'name' => 'Demo']),
        ]);
        $shelf = new LaravelCacheRepository(new ArrayStore());
        $source = null;
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $executor->shouldReceive('fetch')->andReturnUsing(static function (SourceFetchSpec $spec, float $timeout) use (&$source) {
            return $source->fetchSourceData($spec, $timeout);
        });
        $executor->shouldReceive('emptyResult')->andReturn(null);
        $source = new HangarSource(new SourceCache($shelf, new InstalledOperationManager($shelf, app('config')), $executor));

        self::assertSame(['Demo'], array_keys($source->getProjectsByIds(['Gone', 'Demo'])));
        self::assertSame(
            ['data' => null, 'pending' => false, 'retry_delayed' => false],
            $source->peekProject('Gone', false),
        );
        self::assertSame(['Demo'], array_keys($source->getProjectsByIds(['Gone', 'Demo'])));
        Http::assertSentCount(2);
    }

    public function test_numeric_hangar_ids_survive_the_update_batch_and_share_the_badge_cache(): void
    {
        Http::swap($factory = new Factory());
        $factory->preventStrayRequests();
        $factory->fake([
            'hangar.papermc.io/api/v1/projects/123/versions*' => $factory->response([
                'result' => [[
                    'id' => 202, 'name' => '2.0.0',
                    'downloads' => ['PAPER' => ['downloadUrl' => 'https://example.test/plugin.jar']],
                ]],
            ]),
        ]);
        $cache = new LaravelCacheRepository(new ArrayStore());
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $source = new HangarSource(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor));
        $executor->shouldReceive('fetch')->once()->andReturnUsing(
            fn (SourceFetchSpec $spec, float $budget) => $source->fetchSourceData($spec, $budget),
        );
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.4', 'paper');
        $requests = [new LatestVersionLookupRequest('hangar', '123', '101')];

        $lookup = $source->lookupLatestVersions($requests, $server, ProjectType::Plugin);
        self::assertSame('202', $lookup->version('hangar:123')['id'] ?? null);
        self::assertSame($lookup->versions(), $source->peekLatestVersions($requests, $server, ProjectType::Plugin)->versions());
        Http::assertSentCount(1);
    }

    public function test_hangar_installed_reuses_settled_rows_across_visible_subsets_with_the_same_compatibility(): void
    {
        app()->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Http::preventStrayRequests();
        Http::fake([
            'hangar.papermc.io/api/v1/projects/Working/versions*' => Http::response([
                'result' => [[
                    'id' => 12, 'name' => '2.0',
                    'downloads' => ['PAPER' => ['downloadUrl' => 'https://example.test/plugin.jar']],
                ]],
            ]),
            'hangar.papermc.io/api/v1/projects/Empty/versions*' => Http::response(['result' => []]),
            'hangar.papermc.io/api/v1/projects/Unavailable/versions*' => Http::response(null, 503),
            'hangar.papermc.io/api/v1/projects/New/versions*' => Http::response([
                'result' => [[
                    'id' => 22, 'name' => '2.0',
                    'downloads' => ['PAPER' => ['downloadUrl' => 'https://example.test/new.jar']],
                ]],
            ]),
        ]);
        $cache = new LaravelCacheRepository(new ArrayStore());
        $runner = PluginBackgroundRunner::fake($cache);
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $sourceCache = new SourceCache($cache, new InstalledOperationManager($cache, app('config'), runner: $runner), $executor);
        $source = new HangarSource($sourceCache);
        $executor->shouldReceive('fetch')->andReturnUsing($source->fetchSourceData(...));
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.4', 'paper');
        $working = new LatestVersionLookupRequest('hangar', 'Working', '11');
        $empty = new LatestVersionLookupRequest('hangar', 'Empty', '1');
        $unavailable = new LatestVersionLookupRequest('hangar', 'Unavailable', '1');
        $new = new LatestVersionLookupRequest('hangar', 'New', '1');

        $initial = $source->lookupLatestVersions([$working, $empty, $unavailable], $server, ProjectType::Plugin);
        self::assertSame('12', $initial->version($working->key())['id'] ?? null);
        self::assertSame([$empty->key()], $initial->unresolvedKeys());
        self::assertSame([$unavailable->key()], array_keys($initial->failures()));
        Http::assertSentCount(3);

        // A reflow/filter can hide rows and reveal a new one while the first
        // batch is still fresh. Resolve the new background job as the worker would.
        $laterSource = new HangarSource(new SourceCache($cache, new InstalledOperationManager($cache, app('config'), runner: $runner), $executor));
        $subset = $laterSource->peekLatestVersions([$working, $new], $server, ProjectType::Plugin);
        self::assertSame('12', $subset->version($working->key())['id'] ?? null);
        self::assertSame([$new->key()], $subset->pendingKeys());
        self::assertCount(2, $runner->spawned); // One retry for the failed action's batch, then the new page.
        $queued = $runner->spawned[1]['payload'];
        self::assertSame(['New'], $queued['arguments']['project_ids']);
        self::assertTrue($sourceCache->revalidate(new SourceFetchSpec('hangar', 'latest', $queued['arguments']), CacheProfile::InstalledLatest));

        $reopened = $laterSource->peekLatestVersions([$new, $working, $empty, $unavailable], $server, ProjectType::Plugin);
        self::assertSame('22', $reopened->version($new->key())['id'] ?? null);
        self::assertSame('12', $reopened->version($working->key())['id'] ?? null);
        self::assertSame([$empty->key()], $reopened->unresolvedKeys());
        self::assertSame([$unavailable->key()], array_keys($reopened->failures()));
        self::assertSame([], $reopened->pendingKeys());
        self::assertCount(2, $runner->spawned);
        Http::assertSentCount(4);

        CatalogCompatibilityOverride::set($server, '1.20.6', 'paper');
        $differentVersion = $laterSource->peekLatestVersions([$working], $server, ProjectType::Plugin);
        self::assertNull($differentVersion->version($working->key()));
        self::assertSame([$working->key()], $differentVersion->pendingKeys());
        self::assertSame('1.20.6', $runner->spawned[2]['payload']['arguments']['params']['platformVersion']);

        CatalogCompatibilityOverride::set($server, '1.21.4', 'waterfall');
        $differentPlatform = $laterSource->peekLatestVersions([$working], $server, ProjectType::Plugin);
        self::assertNull($differentPlatform->version($working->key()));
        self::assertSame([$working->key()], $differentPlatform->pendingKeys());
        self::assertSame('WATERFALL', $runner->spawned[3]['payload']['arguments']['params']['platform']);
    }

    public function test_installed_latest_keeps_good_hangar_updates_when_a_response_has_no_version_list(): void
    {
        app()->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Http::fake([
            'hangar.papermc.io/api/v1/projects/GenuineEmpty/versions*' => Http::response(['result' => []]),
            'hangar.papermc.io/api/v1/projects/Malformed/versions*' => Http::response(['message' => 'no version list']),
            'hangar.papermc.io/api/v1/projects/UnexpectedEmptyObject/versions*' => Http::response(['result' => (object) []]),
            'hangar.papermc.io/api/v1/projects/Working/versions*' => Http::response([
                'result' => [[
                    'id' => 12, 'name' => '2.0',
                    'downloads' => ['PAPER' => ['downloadUrl' => 'https://example.test/plugin.jar']],
                ]],
            ]),
        ]);
        $cache = new LaravelCacheRepository(new ArrayStore());
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $source = new HangarSource(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor));
        $executor->expects('fetch')->andReturnUsing(
            fn (SourceFetchSpec $spec, float $budget) => $source->fetchSourceData($spec, $budget),
        );
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.4', 'paper');
        $requests = array_map(
            static fn (string $id) => new LatestVersionLookupRequest('hangar', $id, '1'),
            ['GenuineEmpty', 'Malformed', 'UnexpectedEmptyObject', 'Working'],
        );

        $latest = $source->lookupLatestVersions($requests, $server, ProjectType::Plugin);

        self::assertSame('12', $latest->version('hangar:Working')['id']);
        self::assertSame(['hangar:GenuineEmpty'], $latest->unresolvedKeys());
        self::assertSame(['hangar:Malformed', 'hangar:UnexpectedEmptyObject'], array_keys($latest->failures()));
        Http::assertSentCount(4);
    }

    public function test_hangar_latest_preserves_the_completed_chunk_when_the_lookup_budget_expires(): void
    {
        app()->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        $cache = new LaravelCacheRepository(new ArrayStore());
        $source = new class(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), Mockery::mock(SourceFetchExecutorInterface::class))) extends HangarSource
        {
            public int $chunks = 0;

            protected function fetchLatestVersionChunk(array $projectIds, array $params, string $platform, float $timeoutSeconds): array
            {
                $this->chunks++;
                usleep(120_000);

                return [['50' => ['id' => '12']], []];
            }
        };

        try {
            $source->fetchSourceData(new SourceFetchSpec('hangar', 'latest', [
                'project_ids' => array_map('strval', range(50, 58)),
                'platform' => 'PAPER',
                'params' => ['platform' => 'PAPER', 'platformVersion' => '1.21.4'],
            ]), 0.1);
            self::fail('The unattempted projects cannot be reported as checked.');
        } catch (PartialSourceFetchException $exception) {
            $result = $exception->fallback();
            self::assertSame(['id' => '12'], $result['versions'][50]);
            self::assertSame(['51', '52', '53'], $result['unresolved']);
            self::assertSame(range(54, 58), array_keys($result['failures']));
        }
        self::assertSame(1, $source->chunks);
    }

    public function test_catalog_version_options_use_the_official_platform_metadata_endpoint(): void
    {
        Http::fake([
            'hangar.papermc.io/api/v1/platforms/PAPER/versions*' => Http::response([
                ['version' => '1.21', 'subVersions' => ['1.21.4', '1.21.1']],
                ['version' => '1.20', 'subVersions' => ['1.20.6']],
            ]),
        ]);

        $cache = new LaravelCacheRepository(new ArrayStore());
        $operations = new InstalledOperationManager($cache, app('config'));
        $source = new HangarSource(new SourceCache(
            $cache,
            $operations,
            Mockery::mock(SourceFetchExecutorInterface::class),
        ));

        self::assertSame([
            '1.21.4' => '1.21.4',
            '1.21.1' => '1.21.1',
            '1.21' => '1.21',
            '1.20.6' => '1.20.6',
            '1.20' => '1.20',
        ], $source->catalogVersionOptions('paper'));
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://hangar.papermc.io/api/v1/platforms/PAPER/versions');
    }

    #[TestWith(['search', '/projects', false])]
    #[TestWith(['versions', '/projects/Test/versions', false])]
    #[TestWith(['search', '/projects', true])]
    #[TestWith(['versions', '/projects/Test/versions', true])]
    public function test_list_endpoints_do_not_treat_object_as_empty_list(string $operation, string $path, bool $malformed): void
    {
        Http::swap($factory = new Factory());
        $factory->preventStrayRequests();
        $factory->fake([
            'https://hangar.papermc.io/api/v1'.$path.'?*' => $factory->response([
                'result' => $malformed ? (object) [] : [],
                'pagination' => ['count' => 0],
            ]),
        ]);
        $cache = new LaravelCacheRepository(new ArrayStore());
        $source = new HangarSource(new SourceCache($cache, new InstalledOperationManager($cache, app('config')),
            Mockery::mock(SourceFetchExecutorInterface::class)));
        $args = ['params' => ['limit' => 20], 'project_id' => 'Test', 'platform' => 'PAPER'];
        if ($malformed) {
            $this->expectExceptionMessage('Invalid Hangar');
        }
        $actual = $source->fetchSourceData(new SourceFetchSpec('hangar', $operation, $args), 5.0);
        self::assertSame($operation === 'search' ? ['hits' => [], 'total_hits' => 0] : [], $actual);
    }

    #[TestWith([[]])]
    #[TestWith([['count' => '42']])]
    #[TestWith([['count' => -1]])]
    public function test_search_does_not_cache_a_page_without_an_authoritative_total(array $pagination): void
    {
        app()->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Http::swap(new Factory());
        Http::fake([
            'hangar.papermc.io/api/v1/projects*' => Http::sequence()
                ->push(['result' => [['id' => 1, 'name' => 'Recovered Project']], 'pagination' => $pagination])
                ->push(['result' => [['id' => 1, 'name' => 'Recovered Project']], 'pagination' => ['count' => 42]]),
        ]);
        $cache = new LaravelCacheRepository(new ArrayStore());
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $source = new HangarSource(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor));
        $executor->shouldReceive('fetch')->andReturnUsing($source->fetchSourceData(...));
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.4', 'paper');

        self::assertFalse($source->warmSearch($server, ProjectType::Plugin, 2));
        self::assertFalse($source->hasFreshCachedSearch($server, ProjectType::Plugin, 2));
        self::assertTrue($source->warmSearch($server, ProjectType::Plugin, 2));
        self::assertSame(42, $source->search($server, ProjectType::Plugin, 2)['total_hits']);
        Http::assertSentCount(2);
        Facade::clearResolvedInstance(Factory::class);
    }

    public function test_search_passes_supported_platform_version_category_tag_and_sort_filters(): void
    {
        $server = Mockery::mock(Server::class);
        CatalogCompatibilityOverride::set($server, '1.21.4', 'paper');

        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $executor->shouldReceive('fetch')
            ->once()
            ->withArgs(function ($spec): bool {
                self::assertSame([
                    'platform' => 'VELOCITY',
                    'version' => '1.21.1',
                    'limit' => 20,
                    'offset' => 20,
                    'sort' => '-recent_downloads',
                    'category' => 'admin_tools',
                    'tag' => 'SUPPORTS_FOLIA',
                ], $spec->arguments['params']);

                return true;
            })
            ->andReturn(['hits' => [], 'total_hits' => 0]);

        $cache = new LaravelCacheRepository(new ArrayStore());
        $operations = new InstalledOperationManager($cache, app('config'));
        $source = new HangarSource(new SourceCache($cache, $operations, $executor));

        self::assertSame(
            ['hits' => [], 'total_hits' => 0],
            $source->search($server, ProjectType::Plugin, 2, filters: [
                'sort' => 'recent_downloads',
                'platform' => 'VELOCITY',
                'version' => '1.21.1',
                'category' => 'admin_tools',
                'tag' => 'SUPPORTS_FOLIA',
            ]),
        );
    }

    public function test_multiple_platform_versions_are_sent_as_repeated_or_parameters(): void
    {
        $server = Mockery::mock(Server::class);
        CatalogCompatibilityOverride::set($server, '26.3', 'paper');
        Http::fake([
            'hangar.papermc.io/api/v1/projects*' => Http::response([
                'result' => [['id' => 1, 'name' => '26.4 Plugin'], ['id' => 2, 'name' => '26.2 Plugin']],
                'pagination' => ['count' => 22],
            ]),
        ]);
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $cache = new LaravelCacheRepository(new ArrayStore());
        $source = new HangarSource(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor));
        $executor->shouldReceive('fetch')->once()->andReturnUsing(
            static fn (SourceFetchSpec $spec, float $budget) => $source->fetchSourceData($spec, $budget),
        );

        $filters = ['versions' => ['26.4', '26.2', '26.4'], 'platform' => 'PAPER'];
        $result = $source->search($server, ProjectType::Plugin, 2, 'test', $filters);
        self::assertSame(['26.4 Plugin', '26.2 Plugin'], array_column($result['hits'], 'title'));
        self::assertSame(22, $result['total_hits']);
        self::assertTrue($source->hasFreshCachedSearch($server, ProjectType::Plugin, 2, 'test', [
            ...$filters, 'versions' => ['26.2', '26.4'],
        ]));
        Http::assertSent(static fn ($request): bool => str_contains($request->url(), 'platform=PAPER&version=26.2&version=26.4')
            && str_contains($request->url(), 'offset=20')
            && str_contains($request->url(), 'query=test')
            && !str_contains($request->url(), '26.3'));
    }

    public function test_explicit_platform_change_does_not_reuse_an_incompatible_automatic_version(): void
    {
        $server = Mockery::mock(Server::class);
        CatalogCompatibilityOverride::set($server, '1.21.11', 'paper');

        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $executor->shouldReceive('fetch')
            ->once()
            ->withArgs(function ($spec): bool {
                self::assertSame([
                    'platform' => 'VELOCITY',
                    'limit' => 20,
                    'offset' => 0,
                    'sort' => '-downloads',
                    'tag' => 'LIBRARY',
                ], $spec->arguments['params']);

                return true;
            })
            ->andReturn(['hits' => [], 'total_hits' => 0]);

        $cache = new LaravelCacheRepository(new ArrayStore());
        $operations = new InstalledOperationManager($cache, app('config'));
        $source = new HangarSource(new SourceCache($cache, $operations, $executor));

        $source->search($server, ProjectType::Plugin, filters: [
            'platform' => 'VELOCITY',
            'tag' => 'LIBRARY',
        ]);
    }

    #[TestWith(['velocity', 'plugin_not_listed', 'no_releases'])]
    #[TestWith(['waterfall', 'plugin_not_listed', 'no_releases'])]
    #[TestWith(['paper', 'plugin_not_listed', 'no_releases'])]
    #[TestWith(['bungeecord', 'platform', 'platform'])]
    public function test_no_hangar_release_does_not_label_a_supported_platform_unsupported(string $loader, string $action, string $dialog): void
    {
        $record = ['source' => 'hangar'];
        self::assertSame($action, CatalogVersionSelection::emptyReason($record, ProjectType::Plugin, '3.4.0', $loader, false));
        self::assertSame($dialog, CatalogVersionSelection::emptyReason($record, ProjectType::Plugin, '3.4.0', $loader, true));
    }

    public function test_velocity_server_search_uses_its_proxy_version(): void
    {
        $variables = Mockery::mock(HasMany::class);
        $variables->shouldReceive('whereIn')->with('env_variable', ['VELOCITY_VERSION'])->andReturnSelf();
        $variables->shouldReceive('select')->with('egg_variables.env_variable')->andReturnSelf();
        $variables->shouldReceive('selectRaw')->with('COALESCE(server_variables.variable_value, egg_variables.default_value) AS effective_version')->andReturnSelf();
        $variables->shouldReceive('pluck')->with('effective_version', 'env_variable')->andReturn(collect(['VELOCITY_VERSION' => '3.4.0']));
        $server = Mockery::mock(Server::class);
        $server->shouldReceive('variables')->andReturn($variables);
        CatalogCompatibilityOverride::set($server, '26.1.2', 'velocity');

        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $executor->shouldReceive('fetch')
            ->once()
            ->withArgs(function ($spec): bool {
                self::assertSame('VELOCITY', $spec->arguments['params']['platform']);
                self::assertSame('3.4.0', $spec->arguments['params']['version']);
                self::assertArrayNotHasKey('platformVersion', $spec->arguments['params']);

                return true;
            })
            ->andReturn(['hits' => [], 'total_hits' => 0]);

        $cache = new LaravelCacheRepository(new ArrayStore());
        $source = new HangarSource(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor));

        $source->search($server, ProjectType::Plugin);
    }

    public function test_velocity_latest_alias_omits_the_version_filter(): void
    {
        $variables = Mockery::mock(HasMany::class);
        $variables->shouldReceive('whereIn')->with('env_variable', ['VELOCITY_VERSION'])->andReturnSelf();
        $variables->shouldReceive('select')->with('egg_variables.env_variable')->andReturnSelf();
        $variables->shouldReceive('selectRaw')->with('COALESCE(server_variables.variable_value, egg_variables.default_value) AS effective_version')->andReturnSelf();
        $variables->shouldReceive('pluck')->with('effective_version', 'env_variable')->andReturn(collect(['VELOCITY_VERSION' => 'latest']));
        $server = Mockery::mock(Server::class);
        $server->shouldReceive('variables')->andReturn($variables);
        CatalogCompatibilityOverride::set($server, '26.1.2', 'velocity');

        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $executor->shouldReceive('fetch')
            ->once()
            ->withArgs(function ($spec): bool {
                self::assertSame('VELOCITY', $spec->arguments['params']['platform']);
                self::assertArrayNotHasKey('version', $spec->arguments['params']);

                return true;
            })
            ->andReturn(['hits' => [], 'total_hits' => 0]);

        $cache = new LaravelCacheRepository(new ArrayStore());
        $source = new HangarSource(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor));

        $source->search($server, ProjectType::Plugin);
    }

    #[TestWith(['latest', [], null])]
    #[TestWith(['1.21', [], '1.21'])]
    #[TestWith(['latest', ['versions' => ['1.20', '1.21']], ['1.20', '1.21']])]
    public function test_waterfall_browse_only_applies_its_own_or_explicit_versions(string $configured, array $filters, string|array|null $expected): void
    {
        config([
            'pelican-mod-manager.egg_autodetect_enabled' => false,
            'pelican-mod-manager.latest_minecraft_version' => '26.4',
        ]);
        $variables = Mockery::mock(HasMany::class);
        $variables->shouldReceive('whereIn')->with('env_variable', ['MINECRAFT_VERSION', 'MC_VERSION'])->andReturnSelf();
        $variables->shouldReceive('select')->with('egg_variables.env_variable')->andReturnSelf();
        $variables->shouldReceive('selectRaw')->with('COALESCE(server_variables.variable_value, egg_variables.default_value) AS effective_version')->andReturnSelf();
        $variables->shouldReceive('pluck')->with('effective_version', 'env_variable')->andReturn(collect(['MINECRAFT_VERSION' => $configured]));
        $server = Mockery::mock(Server::class)->makePartial();
        CatalogCompatibilityOverride::set($server, null, 'waterfall');
        $server->shouldReceive('variables')->andReturn($variables);
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $observed = [];
        $executor->shouldReceive('fetch')->once()->andReturnUsing(function (SourceFetchSpec $spec) use (&$observed): array {
            $observed = $spec->arguments['params'];

            return ['hits' => [], 'total_hits' => 0];
        });

        $cache = new LaravelCacheRepository(new ArrayStore());
        $source = new HangarSource(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor));

        $source->search($server, ProjectType::Plugin, filters: $filters);

        self::assertSame('WATERFALL', $observed['platform']);
        if ($expected === null) {
            self::assertArrayNotHasKey('version', $observed);
            // The general compatibility resolver has a distinct cache entry.
            self::assertSame('26.4', MinecraftVersionResolver::resolve($server));
        } else {
            self::assertSame($expected, $observed['version']);
        }
    }

    #[TestWith([null, null, null])]
    #[TestWith(['latest', null, null])]
    #[TestWith(['1.20', null, '1.20'])]
    #[TestWith(['latest', '1.21', '1.21'])]
    public function test_waterfall_install_and_update_require_a_known_proxy_version(?string $configured, ?string $override, ?string $expected): void
    {
        config([
            'pelican-mod-manager.egg_autodetect_enabled' => false,
            'pelican-mod-manager.latest_minecraft_version' => '26.4',
        ]);
        $variables = Mockery::mock(HasMany::class);
        $variables->shouldReceive('whereIn')->with('env_variable', ['MINECRAFT_VERSION', 'MC_VERSION'])->andReturnSelf();
        $variables->shouldReceive('select')->with('egg_variables.env_variable')->andReturnSelf();
        $variables->shouldReceive('selectRaw')->with('COALESCE(server_variables.variable_value, egg_variables.default_value) AS effective_version')->andReturnSelf();
        $variables->shouldReceive('pluck')->with('effective_version', 'env_variable')->andReturn(collect(['MINECRAFT_VERSION' => $configured]));
        $server = Mockery::mock(Server::class)->makePartial();
        CatalogCompatibilityOverride::set($server, $override, 'waterfall');
        $server->shouldReceive('variables')->andReturn($variables);

        Http::swap($factory = new Factory());
        $factory->preventStrayRequests();
        $factory->fake([
            'hangar.papermc.io/api/v1/projects/Example/versions*' => static function (Request $request) use ($expected) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $platformVersion = $query['platformVersion'] ?? null;

                // The provider cannot find a Waterfall build for the global
                // vanilla version, but an unconstrained request would select
                // a build without proving compatibility.
                $matches = ($query['platform'] ?? null) === 'WATERFALL'
                    && ($platformVersion === null || $platformVersion === $expected);

                return Http::response(['result' => $matches ? [[
                    'id' => 2,
                    'name' => '2.0',
                    'downloads' => ['WATERFALL' => ['downloadUrl' => 'https://example.test/plugin.jar']],
                ]] : []]);
            },
        ]);
        $cache = new LaravelCacheRepository(new ArrayStore());
        $runner = PluginBackgroundRunner::fake($cache);
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $source = new HangarSource(new SourceCache($cache, new InstalledOperationManager($cache, app('config'), runner: $runner), $executor));
        $executor->shouldReceive('fetch')->andReturnUsing($source->fetchSourceData(...));
        $request = new LatestVersionLookupRequest('hangar', 'Example', '1');

        $error = null;
        try {
            $versions = CatalogVersionSelection::compatible($source, 'Example', $server, ProjectType::Plugin);
        } catch (VersionSelectionException $exception) {
            $error = $exception;
            $versions = [];
        }
        $latest = $source->lookupLatestVersions([$request], $server, ProjectType::Plugin);
        $peek = $source->peekLatestVersions([$request], $server, ProjectType::Plugin);

        self::assertSame([], $runner->spawned);
        if ($expected === null) {
            Http::assertNothingSent();
            self::assertSame(VersionSelectionException::UNAVAILABLE, $error?->reason);
            self::assertSame([], $versions);
            foreach ([$latest, $peek] as $result) {
                self::assertSame([], $result->versions());
                self::assertSame([], $result->unresolvedKeys());
                self::assertSame([], $result->pendingKeys());
                self::assertSame([$request->key()], array_keys($result->failures()));
            }
            self::assertSame('26.4', MinecraftVersionResolver::resolve($server));

            return;
        }

        self::assertNull($error);
        self::assertSame(['2'], array_column($versions, 'id'));
        self::assertSame('2', $latest->version($request->key())['id']);
        self::assertSame($latest->versions(), $peek->versions());
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$sent]) {
            parse_str((string) parse_url($sent->url(), PHP_URL_QUERY), $query);
            self::assertSame($expected, $query['platformVersion'] ?? null);
        }
    }

    public function test_hash_lookup_404_is_a_normal_miss_without_a_failure_marker(): void
    {
        $hash = str_repeat('a', 64);
        // The Http facade's resolved Factory outlives each test's container
        // swap, and fake() only appends stubs - swap in a fresh factory so an
        // earlier test's stub for the same URL pattern cannot win.
        Http::swap($factory = new Factory());
        $factory->fake([
            'hangar.papermc.io/api/v1/versions/hash/*' => $factory->response(
                ['message' => 'No project found for version hash'],
                404,
            ),
        ]);

        $cache = new LaravelCacheRepository(new ArrayStore());
        $operations = new InstalledOperationManager($cache, app('config'));
        $executor = new class implements SourceFetchExecutorInterface
        {
            public ?HangarSource $source = null;

            public function fetch(SourceFetchSpec $spec, float $timeoutSeconds): mixed
            {
                return $this->source->fetchSourceData($spec, $timeoutSeconds);
            }

            public function emptyResult(SourceFetchSpec $spec): mixed
            {
                return $this->source->emptySourceData($spec);
            }
        };
        $source = new HangarSource(new SourceCache($cache, $operations, $executor));
        $executor->source = $source;

        // A SpigotMC-only plugin has no Hangar project: the scan must treat
        // that 404 as an ordinary "no match" instead of a source outage.
        self::assertSame([], $source->findVersionsByHashAuthoritatively(['spigot-only.jar' => $hash]));

        $spec = new SourceFetchSpec('hangar', 'hash_match', [
            'generation' => CacheVersion::hangarHash(),
            'hash' => $hash,
        ]);
        self::assertNull($cache->get($spec->cacheKey().':failure:v1'));
        // The negative result is intentionally not persisted.
        self::assertNull($cache->get($spec->cacheKey()));
        Http::assertSentCount(1);
    }

    public function test_hash_lookup_5xx_remains_a_source_failure(): void
    {
        $hash = str_repeat('b', 64);
        Http::swap($factory = new Factory());
        $factory->fake([
            'hangar.papermc.io/api/v1/versions/hash/*' => $factory->response('upstream exploded', 500),
        ]);

        $cache = new LaravelCacheRepository(new ArrayStore());
        $operations = new InstalledOperationManager($cache, app('config'));
        $executor = new class implements SourceFetchExecutorInterface
        {
            public ?HangarSource $source = null;

            public function fetch(SourceFetchSpec $spec, float $timeoutSeconds): mixed
            {
                return $this->source->fetchSourceData($spec, $timeoutSeconds);
            }

            public function emptyResult(SourceFetchSpec $spec): mixed
            {
                return $this->source->emptySourceData($spec);
            }
        };
        $source = new HangarSource(new SourceCache($cache, $operations, $executor));
        $executor->source = $source;

        try {
            $source->findVersionsByHashAuthoritatively(['plugin.jar' => $hash]);
            self::fail('A transport-level failure must still propagate.');
        } catch (RequestException) {
            // Expected: real outages keep the existing failure semantics.
        }

        $spec = new SourceFetchSpec('hangar', 'hash_match', [
            'generation' => CacheVersion::hangarHash(),
            'hash' => $hash,
        ]);
        self::assertIsArray($cache->get($spec->cacheKey().':failure:v1'));
    }

    public function test_all_hangar_catalog_sort_presets_use_descending_prefix(): void
    {
        $server = Mockery::mock(Server::class);
        CatalogCompatibilityOverride::set($server, '1.21.4', 'paper');

        foreach (['stars', 'recent_downloads', 'downloads', 'updated', 'newest'] as $sort) {
            $executor = Mockery::mock(SourceFetchExecutorInterface::class);
            $executor->shouldReceive('fetch')
                ->once()
                ->withArgs(function ($spec) use ($sort): bool {
                    self::assertSame('-'.$sort, $spec->arguments['params']['sort']);

                    return true;
                })
                ->andReturn(['hits' => [], 'total_hits' => 0]);

            $cache = new LaravelCacheRepository(new ArrayStore());
            $operations = new InstalledOperationManager($cache, app('config'));
            $source = new HangarSource(new SourceCache($cache, $operations, $executor));

            $source->search($server, ProjectType::Plugin, 1, filters: ['sort' => $sort]);
        }
    }

    public function test_manual_plugin_selection_retries_only_for_paper_and_keeps_the_platform_constraint(): void
    {
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.4', 'purpur');
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $executor->shouldReceive('fetch')->twice()->andReturnUsing(static function (SourceFetchSpec $spec): array {
            $params = $spec->arguments['params'];
            self::assertSame('PAPER', $params['platform']);
            self::assertSame('PAPER', $spec->arguments['platform']);
            if (isset($params['platformVersion'])) {
                self::assertSame('1.21.4', $params['platformVersion']);

                return [];
            }

            return [['id' => 'old', 'version_number' => '1.0', 'files' => [['filename' => 'old.jar', 'url' => 'https://example.test/old.jar']]]];
        });
        $cache = new LaravelCacheRepository(new ArrayStore());
        $operations = new InstalledOperationManager($cache, app('config'));
        $source = new HangarSource(new SourceCache($cache, $operations, $executor));
        $selection = CatalogVersionSelection::forDialog($source, 'Example', $server, ProjectType::Plugin);
        self::assertTrue($selection->unverified);
        self::assertSame('old', $selection->versions[0]['id']);
        self::assertSame([], $source->getVersionsAuthoritatively('Example', $server, ProjectType::Plugin));

        CatalogCompatibilityOverride::set($server, '1.21.4', 'velocity');
        self::assertSame([], $source->getPluginVersionsAcrossMinecraftReleases('Example', $server));
    }

    public function test_versions_derive_jar_filename_from_direct_external_jar_url_and_mark_webpage_urls_external(): void
    {
        Http::swap($factory = new Factory());
        $factory->fake([
            'hangar.papermc.io/api/v1/projects/ProtocolLib/versions*' => $factory->response([
                'result' => [
                    [
                        'id' => 101,
                        'name' => '2.22.0',
                        'channel' => ['name' => 'Release'],
                        'stats' => ['totalDownloads' => 10],
                        'createdAt' => '2026-10-01T00:00:00Z',
                        'description' => 'Webpage release link',
                        'downloads' => [
                            'PAPER' => [
                                'fileInfo' => null,
                                'downloadUrl' => null,
                                'externalUrl' => 'https://github.com/EssentialsX/Essentials/releases/tag/2.22.0',
                            ],
                        ],
                    ],
                    [
                        'id' => 100,
                        'name' => '5.4.0',
                        'channel' => ['name' => 'Release'],
                        'stats' => ['totalDownloads' => 50],
                        'createdAt' => '2026-09-01T00:00:00Z',
                        'description' => 'Direct JAR link',
                        'downloads' => [
                            'PAPER' => [
                                'fileInfo' => null,
                                'downloadUrl' => null,
                                'externalUrl' => 'https://github.com/dmulloy2/ProtocolLib/releases/download/5.4.0/ProtocolLib.jar',
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        $cache = new LaravelCacheRepository(new ArrayStore());
        $operations = new InstalledOperationManager($cache, app('config'));
        $executor = new class implements SourceFetchExecutorInterface
        {
            public ?HangarSource $source = null;

            public function fetch(SourceFetchSpec $spec, float $timeoutSeconds): mixed
            {
                return $this->source->fetchSourceData($spec, $timeoutSeconds);
            }

            public function emptyResult(SourceFetchSpec $spec): mixed
            {
                return $this->source->emptySourceData($spec);
            }
        };
        $source = new HangarSource(new SourceCache($cache, $operations, $executor));
        $executor->source = $source;

        $server = Mockery::mock(Server::class);
        CatalogCompatibilityOverride::set($server, '1.21.4', 'paper');

        $versions = $source->getVersions('ProtocolLib', $server, ProjectType::Plugin);
        self::assertCount(2, $versions);
        self::assertSame([], $versions[0]['files']);
        self::assertSame('external', $versions[0]['download_unavailable']);
        self::assertSame('ProtocolLib.jar', $versions[1]['files'][0]['filename']);
        self::assertSame(
            'https://github.com/dmulloy2/ProtocolLib/releases/download/5.4.0/ProtocolLib.jar',
            $versions[1]['files'][0]['url'],
        );

        $latest = $source->fetchSourceData(new SourceFetchSpec('hangar', 'latest', [
            'project_ids' => ['ProtocolLib'],
            'platform' => 'PAPER',
            'params' => ['platform' => 'PAPER', 'limit' => 25],
        ]), 5.0);
        self::assertSame('100', $latest['versions']['ProtocolLib']['id']);
        self::assertSame('ProtocolLib.jar', $latest['versions']['ProtocolLib']['files'][0]['filename']);
    }
}
