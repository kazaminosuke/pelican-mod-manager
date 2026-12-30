<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Sources;

use App\Models\Server;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as LaravelCacheRepository;
use Illuminate\Config\Repository as LaravelConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Kazaminosuke\ModManager\Contracts\SourceFetchExecutorInterface;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Exceptions\PartialSourceFetchException;
use Kazaminosuke\ModManager\Exceptions\SourceFetchNotFoundException;
use Kazaminosuke\ModManager\Exceptions\VersionSelectionException;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Sources\SpigotSource;
use Kazaminosuke\ModManager\Support\CacheProfile;
use Kazaminosuke\ModManager\Support\CatalogCompatibilityOverride;
use Kazaminosuke\ModManager\Support\CatalogVersionSelection;
use Kazaminosuke\ModManager\Support\LatestVersionLookupRequest;
use Kazaminosuke\ModManager\Support\PluginBackgroundRunner;
use Kazaminosuke\ModManager\Support\ProjectPrimaryFile;
use Kazaminosuke\ModManager\Support\SourceCache;
use Kazaminosuke\ModManager\Support\SourceFetchSpec;
use Kazaminosuke\ModManager\Support\SpigotFileIndex;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class SpigotSourceTest extends TestCase
{
    private static ?Capsule $capsule = null;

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
            'pelican-mod-manager' => ['debug_timing' => false],
        ]));
        $factory = new Factory();
        $container->instance(Factory::class, $factory);
        $container->instance('cache', new LaravelCacheRepository(new ArrayStore()));
        $container->instance(ExceptionHandler::class, Mockery::mock(ExceptionHandler::class)->shouldIgnoreMissing());
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        Http::swap($factory);
        // Every upstream call must be faked; a stray request would reach the live APIs.
        Http::preventStrayRequests();

        if (self::$capsule === null) {
            self::$capsule = new Capsule();
            self::$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
            self::$capsule->setAsGlobal();
            self::$capsule->bootEloquent();
        }

        Capsule::schema()->dropIfExists('mod_manager_spigot_file_index');
        Capsule::schema()->create('mod_manager_spigot_file_index', function ($table): void {
            $table->id();
            $table->string('sha256', 64)->unique();
            $table->string('resource_id', 32);
            $table->string('version_id', 32);
            $table->string('version_number', 128);
            $table->string('plugin_name', 191)->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        CatalogCompatibilityOverride::clear();
        Container::setInstance($this->previousContainer);
        Facade::setFacadeApplication($this->previousFacadeApplication);
        Mockery::close();
        parent::tearDown();
    }

    public function test_label_is_always_spigot_and_never_mentions_spiget(): void
    {
        $source = $this->source();

        self::assertSame('Spigot', $source->getLabel());
        self::assertSame('spigot', $source->getKey()->value);
        self::assertStringNotContainsStringIgnoringCase('spiget', $source->getLabel());
    }

    public function test_explicit_spigot_versions_are_or_filtered_from_name_search_results_and_share_the_cache(): void
    {
        Http::fake([
            'api.spiget.org/v2/search/resources/WorldGuard*' => Http::response([
                $this->spigetResource(11431, 'WorldGuard Latest', ['26.4']),
                $this->spigetResource(680, 'WorldGuard Previous', ['26.2']),
                $this->spigetResource(500, 'WorldGuard Legacy', ['26.3']),
            ], 200, ['X-Total' => '3']),
        ]);
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '26.3', 'paper');
        $source = $this->sourceWithExecutor();

        $first = $source->search($server, ProjectType::Plugin, search: 'WorldGuard', filters: ['versions' => ['26.4', '26.2']]);
        self::assertSame(['11431', '680'], array_column($first['hits'], 'project_id'));
        self::assertSame($first, $source->search($server, ProjectType::Plugin, search: 'WorldGuard', filters: ['versions' => ['26.2', '26.4', '26.4']]));
        self::assertSame(['11431'], array_column($source->search($server, ProjectType::Plugin, search: 'WorldGuard', filters: ['versions' => ['26.4']])['hits'], 'project_id'));
        Http::assertSentCount(2);
    }

    public function test_explicit_spigot_versions_without_search_use_the_provider_any_filter(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources/for/26.2,26.4?*' => Http::response([
                'match' => [
                    $this->spigetResource(11431, 'WorldGuard Latest', ['26.4']),
                    $this->spigetResource(680, 'WorldGuard Previous', ['26.2']),
                ],
            ], 200, ['X-Total' => '2']),
        ]);
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '26.3', 'paper');
        $source = $this->sourceWithExecutor();

        $result = $source->search($server, ProjectType::Plugin, filters: ['versions' => ['26.4', '26.2']]);
        self::assertSame(['11431', '680'], array_column($result['hits'], 'project_id'));
        Http::assertSentCount(1);
        Http::assertSent(static fn ($request): bool => $request['method'] === 'any');
    }

    public function test_catalog_search_uses_spiget_and_keeps_the_spigot_source_key(): void
    {
        Http::fake([
            'api.spiget.org/v2/search/resources/WorldGuard*' => Http::response([
                $this->spigetResource(11431, 'WorldGuard', ['1.20', '1.21']),
                $this->spigetResource(500, 'WorldGuard Legacy', ['1.8']),
            ], 200, ['X-Total' => '2', 'X-Page-Count' => '1']),
        ]);

        $result = $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'search', [
            'page' => 1,
            'query' => 'WorldGuard',
            'sort' => 'downloads',
            'version' => '1.21.4',
        ]), 1.5);

        self::assertCount(1, $result['hits']);
        self::assertSame('11431', $result['hits'][0]['project_id']);
        self::assertSame('Spigot', $this->source()->getLabel());
        self::assertSame('spigot', $result['hits'][0]['source']);
        self::assertSame(2, $result['total_hits']);
        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), 'api.spiget.org/v2/search/resources/WorldGuard')
                && str_contains($request->url(), 'field=name');
        });
        // Full search rows already carry statistics: one request per page.
        Http::assertSentCount(1);
    }

    public function test_version_filtered_catalog_reads_the_spiget_match_envelope(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources/for/*' => Http::response([
                'check' => ['1.21.4', '1.21'],
                'method' => 'any',
                // /resources/for returns only these three fields per row.
                'match' => [
                    ['testedVersions' => ['1.21'], 'name' => 'LuckPerms', 'id' => 28140],
                    ['testedVersions' => ['1.21'], 'name' => 'Vault', 'id' => 34315],
                ],
            ], 200, ['X-Page-Count' => '5887', 'X-Total' => '17659']),
            'api.spiget.org/v2/resources/28140?*' => Http::response($this->spigetResource(28140, 'LuckPerms', ['1.21'])),
            'api.spiget.org/v2/resources/34315?*' => Http::response(['error' => 'resource not found'], 404),
        ]);

        $result = $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'search', [
            'page' => 1,
            'query' => '',
            'sort' => 'downloads',
            'version' => '1.21.4',
        ]), 1.5);

        self::assertSame(17659, $result['total_hits']);
        self::assertSame(['28140', '34315'], array_column($result['hits'], 'project_id'));
        $luckPerms = $result['hits'][0];
        self::assertSame('LuckPerms', $luckPerms['title']);
        self::assertSame('A permissions plugin', $luckPerms['description']);
        self::assertSame(8_932_095, $luckPerms['downloads']);
        self::assertSame('2026-08-06T19:38:34+00:00', $luckPerms['date_modified']);
        self::assertSame('https://www.spigotmc.org/data/resource_icons/28/28140.jpg?1490821714', $luckPerms['icon_url']);
        self::assertSame('spigot', $luckPerms['source']);
        self::assertArrayNotHasKey('spigot_download_block', $luckPerms);
        self::assertArrayNotHasKey('spigot_download_block', $result['hits'][1]);
        // A row whose details are unavailable stays listed but never invents zero.
        self::assertSame('Vault', $result['hits'][1]['title']);
        self::assertNull($result['hits'][1]['downloads']);
        self::assertNull($result['hits'][1]['date_modified']);
        Http::assertSent(function ($request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_contains($request->url(), 'api.spiget.org/v2/resources/for/1.21.4,1.21?')
                && ($query['method'] ?? null) === 'any'
                && ($query['sort'] ?? null) === '-downloads'
                && ($query['size'] ?? null) === '20';
        });
        Http::assertSent(function ($request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_contains($request->url(), '/resources/28140?')
                && str_contains($query['fields'] ?? '', 'icon.url')
                && str_contains($query['fields'] ?? '', 'premium');
        });
        // The official API rate-limits page-sized bursts; the catalog never uses it.
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'api.spigotmc.org'));
    }

    public function test_cached_compact_rows_pick_up_official_metadata_resolved_after_search(): void
    {
        $source = $this->sourceWithExecutor();
        $server = Mockery::mock(Server::class);
        Http::fake([
            'api.spiget.org/v2/resources/for/*' => Http::response([
                'match' => [['name' => 'Vault', 'id' => 34315]],
            ]),
            'api.spiget.org/v2/resources/34315?*' => Http::response([], 404),
        ]);
        $filters = ['versions' => ['1.21']];
        $first = $source->search($server, ProjectType::Plugin, filters: $filters);
        self::assertNull($first['hits'][0]['downloads']);

        $source->primeProjects([
            '34315' => [
                'project_id' => '34315',
                'description' => 'Economy API',
                'icon_url' => 'https://www.spigotmc.org/data/resource_icons/vault.jpg',
                'downloads' => 14,
            ],
        ]);

        $cached = $source->search($server, ProjectType::Plugin, filters: $filters);
        self::assertSame('Economy API', $cached['hits'][0]['description']);
        self::assertSame('https://www.spigotmc.org/data/resource_icons/vault.jpg', $cached['hits'][0]['icon_url']);
        self::assertSame(14, $cached['hits'][0]['downloads']);
        Http::assertSentCount(2);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_stale_spiget_details_are_rechecked_without_hiding_unconfirmed_rows(bool $wasExternal): void
    {
        $cache = new LaravelCacheRepository(new ArrayStore());
        $source = $this->sourceWithExecutor($cache);
        $server = Mockery::mock(Server::class);

        $hosted = $this->spigetResource(42, 'Changing Plugin', ['1.21']);
        $external = [
            ...$hosted,
            'external' => true,
            'file' => ['type' => 'external', 'externalUrl' => 'https://example.test/releases'],
        ];
        Http::fake([
            'api.spiget.org/v2/resources/for/*' => Http::response([
                'match' => [
                    ['id' => 42, 'name' => 'Changing Plugin', 'testedVersions' => ['1.21']],
                    ['id' => 43, 'name' => 'Stable Plugin', 'testedVersions' => ['1.21']],
                ],
            ], 200, ['X-Total' => '2']),
            'api.spiget.org/v2/resources/42?*' => Http::sequence()
                ->push($wasExternal ? $external : $hosted)
                ->push(null, 503)
                ->push($wasExternal ? $hosted : $external),
            'api.spiget.org/v2/resources/43?*' => Http::sequence()
                ->push($this->spigetResource(43, 'Stable Plugin', ['1.21'])),
        ]);

        $filters = ['versions' => ['1.21']];
        $first = $source->search($server, ProjectType::Plugin, filters: $filters);
        self::assertSame($wasExternal ? ['43'] : ['42', '43'], array_column($first['hits'], 'project_id'));
        Http::assertSentCount(3);

        // A different sort misses the catalog cache, but still shares
        // detail entries. Age only ID 42 so ID 43 must never be refetched.
        $detail = new SourceFetchSpec('spigot', 'spiget_detail', ['project_id' => '42', 'schema' => 6]);
        $stored = $cache->get($detail->cacheKey());
        self::assertIsArray($stored);
        $stored['fresh_until'] = time() - 1;
        $cache->put($detail->cacheKey(), $stored, 3600);

        $otherSort = $filters + ['sort' => 'newest'];
        $retryable = $source->search($server, ProjectType::Plugin, filters: $otherSort);
        self::assertSame(['42', '43'], array_column($retryable['hits'], 'project_id'));
        self::assertSame($wasExternal ? null : $hosted['downloads'], $retryable['hits'][0]['downloads']);
        self::assertFalse($source->hasFreshCachedSearch($server, ProjectType::Plugin, 1, filters: $otherSort));
        Http::assertSentCount(5);

        self::assertTrue($source->warmSearch($server, ProjectType::Plugin, 1, filters: $otherSort));
        $refreshed = $source->search($server, ProjectType::Plugin, filters: $otherSort);
        self::assertSame($wasExternal ? ['42', '43'] : ['43'], array_column($refreshed['hits'], 'project_id'));
        self::assertSame(2, $refreshed['total_hits']);
        self::assertTrue($source->hasFreshCachedSearch($server, ProjectType::Plugin, 1, filters: $otherSort));
        Http::assertSentCount(7);
    }

    public function test_version_without_any_tested_resource_is_an_empty_catalog(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources/for/*' => Http::response([
                'check' => ['1.99'],
                'method' => 'any',
                'match' => [],
            ], 404, ['X-Total' => '0']),
        ]);

        $result = $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'search', [
            'page' => 1,
            'query' => '',
            'sort' => 'updated',
            'version' => '1.99',
        ]), 1.5);

        self::assertSame(['hits' => [], 'total_hits' => 0], $result);
    }

    public function test_unfiltered_catalog_rows_are_normalized_from_spiget(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources?*' => Http::response([
                $this->spigetResource(28140, 'LuckPerms', ['1.21']),
            ], 200, ['X-Total' => '1', 'X-Page-Count' => '1']),
        ]);

        $result = $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'search', [
            'page' => 1,
            'query' => '',
            'sort' => 'newest',
            'version' => null,
        ]), 1.5);

        $hit = $result['hits'][0];
        self::assertSame('LuckPerms', $hit['title']);
        self::assertSame(8_932_095, $hit['downloads']);
        // Spiget reports Unix seconds.
        self::assertSame('2026-08-06T19:38:34+00:00', $hit['date_modified']);
        self::assertSame('https://www.spigotmc.org/data/resource_icons/28/28140.jpg?1490821714', $hit['icon_url']);
        // Spiget exposes only the author id.
        self::assertNull($hit['author']);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'sort=-releaseDate'));
        Http::assertSentCount(1);
    }

    public function test_official_api_is_used_for_canonical_project_metadata(): void
    {
        Http::fake([
            'api.spigotmc.org/simple/0.2/index.php*' => Http::response($this->officialResource(11431, 'WorldGuard')),
        ]);

        $project = $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'project', [
            'project_id' => '11431',
        ]), 1.5);

        self::assertSame('11431', $project['project_id']);
        self::assertSame('WorldGuard', $project['title']);
        self::assertSame('Protect worlds', $project['description']);
        self::assertSame('sk89q', $project['author']);
        self::assertSame('https://www.spigotmc.org/data/resource_icons/11/11431.jpg', $project['icon_url']);
        // Simple API 0.2 nests downloads under stats and reports seconds.
        self::assertSame(5_906_503, $project['downloads']);
        self::assertSame('2026-05-31T15:53:28+00:00', $project['date_modified']);
        Http::assertSent(function ($request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_contains($request->url(), 'api.spigotmc.org/simple/0.2/index.php')
                && ($query['action'] ?? null) === 'getResource'
                && ($query['id'] ?? null) === '11431';
        });
    }

    public function test_official_metadata_without_stats_reports_unknown_rather_than_zero(): void
    {
        $resource = $this->officialResource(42, 'Example');
        unset($resource['stats'], $resource['last_update'], $resource['author']);
        Http::fake([
            'api.spigotmc.org/simple/0.2/index.php*' => Http::response($resource),
        ]);

        $project = $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'project', [
            'project_id' => '42',
        ]), 1.5);

        self::assertNull($project['downloads']);
        self::assertNull($project['author']);
        self::assertSame('2015-07-06T20:12:48+00:00', $project['date_modified']);
    }

    public function test_official_not_found_response_is_a_definitive_miss(): void
    {
        Http::fake([
            'api.spigotmc.org/simple/0.2/index.php*' => Http::response([
                'code' => 404,
                'message' => 'Nothing was found for that request.',
            ], 404),
        ]);

        $this->expectException(SourceFetchNotFoundException::class);

        $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'project', [
            'project_id' => '999999999',
        ]), 1.5);
    }

    public function test_project_metadata_uses_public_spiget_details_when_spigot_returns_403(): void
    {
        Http::fake([
            'api.spigotmc.org/simple/0.2/index.php*' => Http::response(null, 403),
            'api.spiget.org/v2/resources/28140?*' => Http::response($this->spigetResource(28140, 'LuckPerms', ['1.20'])),
        ]);

        $project = $this->sourceWithExecutor()->getProject('28140');

        self::assertSame('LuckPerms', $project['title']);
        self::assertSame('A permissions plugin', $project['description']);
        self::assertSame(8_932_095, $project['downloads']);
        self::assertSame('https://www.spigotmc.org/data/resource_icons/28/28140.jpg?1490821714', $project['icon_url']);
        Http::assertSentCount(2);
    }

    public function test_batch_project_metadata_only_uses_spiget_for_forbidden_projects(): void
    {
        Http::fake([
            'api.spigotmc.org/simple/0.2/index.php*id=28140' => Http::response(null, 403),
            'api.spigotmc.org/simple/0.2/index.php*id=11431' => Http::response($this->officialResource(11431, 'WorldGuard')),
            'api.spigotmc.org/simple/0.2/index.php*id=12345' => Http::response(null, 404),
            'api.spiget.org/v2/resources/28140?*' => Http::response($this->spigetResource(28140, 'LuckPerms', ['1.20'])),
        ]);
        $source = $this->sourceWithExecutor();

        $projects = $source->getProjectsByIds(['28140', '11431', '12345']);

        self::assertSame('A permissions plugin', $projects['28140']['description']);
        self::assertSame('sk89q', $projects['11431']['author']);
        self::assertArrayNotHasKey('12345', $projects);
        self::assertSame($projects['28140'], $source->peekProject('28140')['data']);
        Http::assertSentCount(4);
    }

    public function test_unverified_spiget_metadata_does_not_mask_the_official_403(): void
    {
        Http::fake([
            'api.spigotmc.org/simple/0.2/index.php*' => Http::response(null, 403),
            'api.spiget.org/v2/resources/28140?*' => Http::response($this->spigetResource(12345, 'Other plugin', ['1.20'])),
        ]);

        try {
            $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'project', [
                'project_id' => '28140',
            ]), 1.5);
            self::fail('An unrelated resource must not replace the failed lookup.');
        } catch (RequestException $exception) {
            self::assertSame(403, $exception->response->status());
        }
        Http::assertSentCount(2);
    }

    public function test_official_outage_is_not_mistaken_for_a_missing_project(): void
    {
        Http::fake([
            'api.spigotmc.org/simple/0.2/index.php*' => Http::response(null, 503),
        ]);

        try {
            $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'project', [
                'project_id' => '11431',
            ]), 1.5);
            self::fail('An upstream outage must surface as a failure.');
        } catch (SourceFetchNotFoundException) {
            self::fail('An upstream outage must not be cached as a missing project.');
        } catch (RequestException $exception) {
            self::assertSame(503, $exception->response->status());
        }
    }

    public function test_versions_modal_keeps_download_candidates_enabled_and_rejects_premium_or_external_on_click(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources/99/versions/latest*' => Http::response([
                'id' => 7,
                'name' => '1.0.0',
                'releaseDate' => 1_700_000_000,
                'downloads' => 1,
            ]),
            'api.spiget.org/v2/resources/98/versions/latest*' => Http::response([
                'id' => 8,
                'name' => '2.0.0',
                'releaseDate' => 1_700_000_000,
                'downloads' => 1,
            ]),
            'api.spiget.org/v2/resources/99/versions*' => Http::response([
                ['id' => 7, 'name' => '1.0.0', 'releaseDate' => 1_700_000_000, 'downloads' => 1],
            ]),
            'api.spiget.org/v2/resources/98/versions*' => Http::response([
                ['id' => 8, 'name' => '2.0.0', 'releaseDate' => 1_700_000_000, 'downloads' => 1],
            ]),
            'api.spiget.org/v2/resources/99?*' => Http::response([
                'id' => 99,
                'name' => 'PremiumPlugin',
                'premium' => true,
                'price' => 8.99,
                'external' => false,
                'file' => ['type' => '.jar'],
                'version' => ['id' => 7],
            ]),
            'api.spiget.org/v2/resources/98?*' => Http::response([
                'id' => 98,
                'name' => 'ExternalPlugin',
                'premium' => false,
                'external' => true,
                'file' => ['type' => 'external', 'externalUrl' => 'https://github.com/example/releases'],
                'version' => ['id' => 8],
            ]),
        ]);
        $server = Mockery::mock(Server::class);
        $source = $this->source();

        foreach (['99', '98'] as $projectId) {
            $versions = $source->fetchSourceData(new SourceFetchSpec('spigot', 'versions', [
                'project_id' => $projectId,
                'resolve_downloads' => true,
            ]), 2.0);

            self::assertNotNull(ProjectPrimaryFile::fromVersion($versions[0]));
            self::assertArrayNotHasKey('download_unavailable', $versions[0]);

            $resolved = $source->resolveInstallableVersion($projectId, $versions[0], $server, ProjectType::Plugin);
            self::assertSame([], $resolved['files']);
            self::assertSame($projectId === '99' ? 'premium' : 'external', $resolved['download_unavailable']);
        }

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/download'));
    }

    /**
     * Regression: install and update used Spiget's CDN redirect as the file
     * URL. The file URL is the official Spigot download for the version id
     * already present in the Spiget metadata, and the CDN is not a fallback.
     */
    public function test_installable_versions_use_the_official_spigot_download_url(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources/50/download' => Http::response('', 302, [
                'X-Spiget-File-Source' => 'cdn',
                'Location' => 'https://cdn.spiget.org/file/spiget-resources/50.jar',
            ]),
            'cdn.spiget.org/*' => Http::response('jar', 200),
            'api.spiget.org/v2/resources/50/versions*' => Http::response([
                ['id' => 3, 'name' => '1.2.0', 'releaseDate' => 1_700_000_000, 'downloads' => 4, 'resource' => 50],
                ['id' => 2, 'name' => '1.1.0', 'releaseDate' => 1_600_000_000, 'downloads' => 9, 'resource' => 50],
            ]),
            'api.spiget.org/v2/resources/50?*' => Http::response($this->freeSpigetResource(50, 3)),
        ]);

        $versions = $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'versions', [
            'project_id' => '50',
            'resolve_downloads' => true,
        ]), 2.0);

        self::assertSame('https://www.spigotmc.org/resources/50/download?version=3', $versions[0]['files'][0]['url']);
        self::assertSame('FreePlugin-1.2.0.jar', $versions[0]['files'][0]['filename']);
        self::assertSame('https://www.spigotmc.org/resources/50/download?version=2', $versions[1]['files'][0]['url']);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/download')
            || str_contains($request->url(), 'cdn.spiget.org'));
    }

    /**
     * Regression: array_merge() renumbered the numeric resource ids of
     * per-resource failures, so a failed lookup was attributed to "0" and
     * reported as an unresolved project instead of a failure.
     */
    public function test_latest_version_failures_keep_their_resource_id(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'api.spiget.org/v2/resources/28140/versions/latest*' => Http::response('', 500),
            'api.spiget.org/v2/resources/28140?*' => Http::response('', 500),
        ]);
        $request = new LatestVersionLookupRequest('spigot', '28140', '1');

        $result = $source->lookupLatestVersions([$request], Mockery::mock(Server::class), ProjectType::Plugin);

        self::assertArrayHasKey($request->key(), $result->failures());
        self::assertSame([], $result->versions());
    }

    public function test_version_history_reads_the_same_latest_hundred_in_one_page(): void
    {
        $catalog = array_map(static fn (int $id): array => [
            'id' => $id, 'name' => 'Release '.$id, 'releaseDate' => 1_700_000_000 + $id,
        ], range(146, 1));
        Http::fake([
            'api.spiget.org/v2/resources/50/versions?*' => static function ($request) use ($catalog) {
                $size = (int) $request['size'];
                $page = (int) $request['page'];

                return Http::response(array_slice($catalog, ($page - 1) * $size, $size), 200, [
                    'X-Page-Size' => (string) $size,
                    'X-Total' => (string) count($catalog),
                ]);
            },
            'api.spiget.org/v2/resources/50?*' => Http::response($this->spigetResource(50, 'FreePlugin', ['26.3'])),
        ]);
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '26.4', 'paper');
        $source = $this->sourceWithExecutor();

        $history = $source->versionHistory('50', ProjectType::Plugin, $server);

        self::assertSame(array_map('strval', range(146, 47)), array_column($history['versions'], 'id'));
        self::assertSame('26.4', $history['unlistedMinecraft']);
        self::assertSame('https://www.spigotmc.org/resources/50/download?version=47', $history['versions'][99]['files'][0]['url']);
        self::assertSame($history, $source->versionHistory('50', ProjectType::Plugin, $server));
        Http::assertSentCount(2);
        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), '/download'));
    }

    public function test_version_history_distinguishes_an_empty_list_from_a_provider_outage_without_retrying(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources/50/versions?*' => Http::response([]),
            'api.spiget.org/v2/resources/51/versions?*' => Http::response(null, 503),
            'api.spiget.org/v2/resources/50?*' => Http::response($this->freeSpigetResource(50, 3)),
            'api.spiget.org/v2/resources/51?*' => Http::response($this->freeSpigetResource(51, 3)),
        ]);
        $source = $this->sourceWithExecutor();
        $server = new Server();

        self::assertSame([], CatalogVersionSelection::forDialog($source, '50', $server, ProjectType::Plugin)->versions);
        try {
            CatalogVersionSelection::forDialog($source, '51', $server, ProjectType::Plugin);
            self::fail('A provider outage must not look like a valid empty list.');
        } catch (VersionSelectionException $exception) {
            self::assertSame(VersionSelectionException::UNAVAILABLE, $exception->reason);
        }

        Http::assertSentCount(4);
    }

    public function test_each_version_uses_its_own_official_download_url(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources/50/versions*' => Http::response([
                ['id' => 3, 'name' => '1.2.0', 'releaseDate' => 1_700_000_000, 'downloads' => 4, 'resource' => 50],
                ['id' => 2, 'name' => '1.1.0', 'releaseDate' => 1_600_000_000, 'downloads' => 9, 'resource' => 50],
            ]),
            'api.spiget.org/v2/resources/50?*' => Http::response($this->freeSpigetResource(50, 3)),
        ]);

        $versions = $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'versions', [
            'project_id' => '50',
            'resolve_downloads' => true,
        ]), 2.0);

        self::assertSame('https://www.spigotmc.org/resources/50/download?version=3', $versions[0]['files'][0]['url']);
        self::assertSame('FreePlugin-1.2.0.jar', $versions[0]['files'][0]['filename']);
        self::assertSame('2023-11-14T22:13:20+00:00', $versions[0]['date_published']);
        self::assertSame('https://www.spigotmc.org/resources/50/download?version=2', $versions[1]['files'][0]['url']);
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/download'));
    }

    public function test_single_resource_requests_carry_an_hourly_cache_token(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources/50/versions*' => Http::response([
                ['id' => 3, 'name' => '1.2.0', 'releaseDate' => 1_700_000_000, 'downloads' => 4],
            ]),
            'api.spiget.org/v2/resources/50?*' => Http::response($this->freeSpigetResource(50, 3)),
        ]);
        $bucket = intdiv(time(), 3600) * 3600;

        $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'versions', [
            'project_id' => '50',
            'resolve_downloads' => false,
        ]), 2.0);

        // Cloudflare otherwise serves weeks-old single-resource payloads.
        $tokens = [];
        Http::assertSent(function ($request) use (&$tokens): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $tokens[] = (int) ($query['_'] ?? 0);

            return true;
        });
        self::assertCount(2, $tokens);
        foreach ($tokens as $token) {
            self::assertContains($token, [$bucket, $bucket + 3600]);
        }
        Http::assertSent(function ($request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_contains($request->url(), '/resources/50/versions?')
                && ($query['size'] ?? null) === '100'
                && ($query['page'] ?? null) === '1'
                && ($query['sort'] ?? null) === '-releaseDate';
        });
    }

    public function test_versions_for_identification_skip_download_resolution(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources/50/versions*' => Http::response([
                ['id' => 3, 'name' => '1.2.0', 'releaseDate' => 1_700_000_000, 'downloads' => 4],
            ]),
            'api.spiget.org/v2/resources/50?*' => Http::response($this->freeSpigetResource(50, 3)),
        ]);

        $versions = $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'versions', [
            'project_id' => '50',
            'resolve_downloads' => false,
        ]), 2.0);

        self::assertSame('1.2.0', $versions[0]['version_number']);
        self::assertSame([], $versions[0]['files']);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/download'));
    }

    public function test_installed_peek_reuses_spigot_results_when_a_visible_page_subset_changes(): void
    {
        $cache = new LaravelCacheRepository(new ArrayStore());
        $runner = PluginBackgroundRunner::fake($cache);
        $source = $this->sourceWithExecutor($cache, $runner);
        Http::fake([
            'api.spiget.org/v2/resources/50?*' => Http::response($this->freeSpigetResource(50, 7)),
            'api.spiget.org/v2/resources/50/versions/latest?*' => Http::response(['id' => 7, 'name' => '1.7']),
            'api.spiget.org/v2/resources/51?*' => Http::response($this->freeSpigetResource(51, 8)),
            'api.spiget.org/v2/resources/51/versions/latest?*' => Http::response(['id' => 8, 'name' => '1.8']),
            'api.spiget.org/v2/resources/52*' => Http::response(null, 404),
        ]);
        $server = new Server();
        $first = new LatestVersionLookupRequest('spigot', '50', '6');
        $next = new LatestVersionLookupRequest('spigot', '51', '7');
        $absent = new LatestVersionLookupRequest('spigot', '52', '2');
        $new = new LatestVersionLookupRequest('spigot', '53', '1');

        $original = $source->lookupLatestVersions([$first, $next, $absent], $server, ProjectType::Plugin);
        self::assertSame('8', $original->version($next->key())['id']);
        self::assertSame([$absent->key()], $original->unresolvedKeys());
        Http::assertSentCount(6);

        $laterSource = $this->sourceWithExecutor($cache, $runner);
        $subset = $laterSource->peekLatestVersions([$next, $absent, $new], $server, ProjectType::Plugin);
        self::assertSame('8', $subset->version($next->key())['id'] ?? null);
        self::assertSame([$absent->key()], $subset->unresolvedKeys());
        self::assertSame([$new->key()], $subset->pendingKeys());
        self::assertCount(1, $runner->spawned);
        self::assertSame(['53'], $runner->spawned[0]['payload']['arguments']['project_ids']);
        Http::assertSentCount(6);
    }

    public function test_spigot_latest_network_and_invalid_responses_are_not_confirmed_as_absent(): void
    {
        $cache = new LaravelCacheRepository(new ArrayStore());
        $runner = PluginBackgroundRunner::fake($cache);
        $source = $this->sourceWithExecutor($cache, $runner);
        Http::fake([
            'api.spiget.org/v2/resources/50?*' => Http::response($this->freeSpigetResource(50, 7)),
            'api.spiget.org/v2/resources/50/versions/latest?*' => Http::response(null, 503),
            'api.spiget.org/v2/resources/51?*' => Http::response($this->freeSpigetResource(51, 8)),
            'api.spiget.org/v2/resources/51/versions/latest?*' => Http::response(['message' => 'bad envelope']),
            'api.spiget.org/v2/resources/52*' => Http::response(null, 404),
        ]);
        $server = new Server();
        $failed = new LatestVersionLookupRequest('spigot', '50', '6');
        $malformed = new LatestVersionLookupRequest('spigot', '51', '7');
        $absent = new LatestVersionLookupRequest('spigot', '52', '2');

        $result = $source->lookupLatestVersions([$failed, $malformed, $absent], $server, ProjectType::Plugin);
        self::assertSame([$failed->key(), $malformed->key()], array_keys($result->failures()));
        self::assertSame([$absent->key()], $result->unresolvedKeys());
        $scheduled = count($runner->spawned);

        $laterSource = $this->sourceWithExecutor($cache, $runner);
        $subset = $laterSource->peekLatestVersions([$failed, $absent], $server, ProjectType::Plugin);
        self::assertSame([$failed->key()], array_keys($subset->failures()));
        self::assertSame([$absent->key()], $subset->unresolvedKeys());
        self::assertSame([], $subset->pendingKeys());
        self::assertCount($scheduled, $runner->spawned);
    }

    public function test_spigot_latest_timeout_marks_every_unattempted_chunk_as_unavailable(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources/50?*' => function () {
                usleep(120_000);

                return Http::response($this->freeSpigetResource(50, 10));
            },
            'api.spiget.org/v2/resources/5*/versions/latest?*' => Http::response(['id' => 10, 'name' => '1.0']),
            'api.spiget.org/v2/resources/5*?*' => Http::response(null, 404),
        ]);

        try {
            $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'latest', [
                'project_ids' => array_map('strval', range(50, 58)),
            ]), 0.1);
            self::fail('An exhausted request budget must not confirm unqueried rows as absent.');
        } catch (PartialSourceFetchException $exception) {
            $partial = $exception->fallback();
            self::assertSame('10', $partial['versions'][50]['id']);
            self::assertSame(['51', '52', '53'], $partial['unresolved']);
            self::assertSame(range(54, 58), array_keys($partial['failures']));
        }
        Http::assertSentCount(8);
    }

    public function test_latest_version_lookup_names_the_current_version_and_attaches_its_official_file(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources/28140/versions/latest*' => Http::response([
                'downloads' => 4305,
                'name' => '5.5.71',
                'rating' => ['count' => 0, 'average' => 0],
                'releaseDate' => 1_786_045_114,
                'resource' => 28140,
                'uuid' => '023bffe3-2919-e143-0039-d7d95035b999',
                'id' => 648014,
            ]),
            'api.spiget.org/v2/resources/28140?*' => Http::response($this->spigetResource(28140, 'LuckPerms', ['1.21'])),
            'api.spiget.org/v2/resources/9089/versions/latest*' => Http::response([
                'name' => '2.22.0',
                'releaseDate' => 1_780_242_808,
                'resource' => 9089,
                'id' => 639442,
            ]),
            'api.spiget.org/v2/resources/9089?*' => Http::response([
                'external' => true,
                'file' => ['type' => 'external', 'externalUrl' => 'https://github.com/EssentialsX/Essentials/releases/tag/2.22.0'],
                'name' => 'EssentialsX',
                'version' => ['id' => 639442],
                'premium' => false,
                'id' => 9089,
            ]),
            'api.spiget.org/v2/resources/404/versions/latest*' => Http::response(['error' => 'resource not found'], 404),
            'api.spiget.org/v2/resources/404?*' => Http::response(['error' => 'resource not found'], 404),
        ]);

        $result = $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'latest', [
            'project_ids' => ['28140', '404', '9089'],
        ]), 2.0);

        $luckPerms = $result['versions']['28140'];
        self::assertSame('648014', $luckPerms['id']);
        self::assertSame('5.5.71', $luckPerms['version_number']);
        self::assertSame('2026-08-06T19:38:34+00:00', $luckPerms['date_published']);
        self::assertSame('https://cdn.spiget.org/file/spiget-resources/28140.jar', $luckPerms['files'][0]['url']);
        self::assertSame('spiget_cdn', $luckPerms['files'][0]['download_channel']);
        self::assertSame('LuckPerms-5.5.71.jar', $luckPerms['files'][0]['filename']);
        // An external file cannot be installed, so it is not offered as an update.
        self::assertArrayNotHasKey('9089', $result['versions']);
        self::assertSame(['404', '9089'], $result['unresolved']);
        self::assertArrayNotHasKey('failures', $result);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/resources/9089/download'));
    }

    public function test_latest_version_uses_its_own_id_when_the_resource_record_lags(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources/50/versions/latest*' => Http::response([
                'name' => '1.3.0',
                'releaseDate' => 1_700_000_000,
                'id' => 4,
            ]),
            'api.spiget.org/v2/resources/50?*' => Http::response($this->freeSpigetResource(50, 3)),
        ]);

        $result = $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'latest', [
            'project_ids' => ['50'],
        ]), 2.0);

        self::assertSame('4', $result['versions']['50']['id']);
        self::assertSame(
            'https://cdn.spiget.org/file/spiget-resources/50.jar',
            $result['versions']['50']['files'][0]['url'],
        );
        self::assertSame([], $result['unresolved']);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/download'));
    }

    public function test_latest_version_lookup_distributes_results_through_the_cache(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'api.spiget.org/v2/resources/50/versions/latest*' => Http::response([
                'name' => '1.2.0',
                'releaseDate' => 1_700_000_000,
                'id' => 3,
            ]),
            'api.spiget.org/v2/resources/50?*' => Http::response($this->freeSpigetResource(50, 3)),
        ]);
        $server = Mockery::mock(Server::class);
        $request = new LatestVersionLookupRequest('spigot', '50', '2');

        $first = $source->lookupLatestVersions([$request], $server, ProjectType::Plugin);
        $second = $source->peekLatestVersions([$request], $server, ProjectType::Plugin);

        $latest = $first->versions()[$request->key()];
        self::assertSame('3', $latest['id']);
        self::assertSame('https://cdn.spiget.org/file/spiget-resources/50.jar', $latest['files'][0]['url']);
        self::assertSame($first->versions(), $second->versions());
        self::assertSame([], $second->pendingKeys());
        Http::assertSentCount(2);
    }

    public function test_dialog_compares_cached_project_tests_to_each_server_without_reclassifying_releases(): void
    {
        $source = $this->sourceWithExecutor();
        $server = new Server();
        Http::fake([
            'api.spiget.org/v2/resources/68965/versions*' => Http::response([
                ['id' => 643931, 'name' => '3.7.2'],
                ['id' => 643930, 'name' => '3.7.1'],
            ]),
            'api.spiget.org/v2/resources/68965?*' => Http::response($this->spigetResource(68965, 'LPC', ['1.21', '26.2'])),
        ]);

        CatalogCompatibilityOverride::set($server, '26.3', 'purpur');
        $selection = CatalogVersionSelection::forDialog($source, '68965', $server, ProjectType::Plugin);
        self::assertSame('26.3', $selection->unlistedSpigotMinecraft);
        self::assertFalse($selection->unverified);
        self::assertCount(2, $selection->versions);
        self::assertArrayNotHasKey('game_versions', $selection->versions[0]);
        self::assertNotNull(ProjectPrimaryFile::fromVersion($selection->versions[0]));

        CatalogCompatibilityOverride::set($server, '1.21.4', 'paper');
        $other = CatalogVersionSelection::forDialog($source, '68965', $server, ProjectType::Plugin);
        self::assertNull($other->unlistedSpigotMinecraft);
        self::assertSame($selection->versions, $other->versions);
        Http::assertSentCount(2);
    }

    public function test_dialog_does_not_invent_a_tested_version_when_the_resource_metadata_fails(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources/50/versions*' => Http::response([['id' => 3, 'name' => '1.0']]),
            'api.spiget.org/v2/resources/50?*' => Http::response([], 503),
        ]);
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '26.3', 'purpur');

        $selection = CatalogVersionSelection::forDialog($this->sourceWithExecutor(), '50', $server, ProjectType::Plugin);
        self::assertNull($selection->unlistedSpigotMinecraft);
        self::assertCount(1, $selection->versions);
        Http::assertSentCount(2);
    }

    public function test_a_failed_resource_lookup_does_not_cache_the_dialog_versions(): void
    {
        $cache = new LaravelCacheRepository(new ArrayStore());
        Http::fake([
            'api.spiget.org/v2/resources/50/versions*' => Http::response([['id' => 3, 'name' => '1.0']]),
            'api.spiget.org/v2/resources/50?*' => Http::sequence()
                ->push([], 503)
                ->push($this->spigetResource(50, 'Plugin', ['1.21'])),
        ]);
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '26.3', 'purpur');

        $first = CatalogVersionSelection::forDialog($this->sourceWithExecutor($cache), '50', $server, ProjectType::Plugin);
        self::assertNull($first->unlistedSpigotMinecraft);
        self::assertCount(1, $first->versions);

        // Once the short failure backoff ends, the next dialog asks again and
        // gets the tested versions instead of the incomplete history.
        $store = $cache->getStore();
        $storage = (new \ReflectionProperty($store, 'storage'))->getValue($store);
        foreach (array_keys($storage) as $key) {
            if (str_ends_with((string) $key, ':failure:v1')) {
                $cache->forget((string) $key);
            }
        }

        $second = CatalogVersionSelection::forDialog($this->sourceWithExecutor($cache), '50', $server, ProjectType::Plugin);
        self::assertSame('26.3', $second->unlistedSpigotMinecraft);
        self::assertCount(1, $second->versions);
        Http::assertSentCount(4);
    }

    public function test_install_takes_the_cdn_primary_file_from_cached_versions(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'api.spiget.org/v2/resources/50/versions*' => Http::response([
                ['id' => 3, 'name' => '1.2.0', 'releaseDate' => 1_700_000_000, 'downloads' => 4],
                ['id' => 2, 'name' => '1.1.0', 'releaseDate' => 1_600_000_000, 'downloads' => 9],
            ]),
            'api.spiget.org/v2/resources/50?*' => Http::response($this->freeSpigetResource(50, 3)),
        ]);
        $server = Mockery::mock(Server::class);

        $versions = $source->getVersions('50', $server, ProjectType::Plugin);
        $cached = $source->getVersions('https://www.spigotmc.org/resources/freeplugin.50/', $server, ProjectType::Plugin);

        self::assertSame(
            'https://www.spigotmc.org/resources/50/download?version=3',
            ProjectPrimaryFile::fromVersion($versions[0])['url'] ?? null,
        );
        self::assertSame(
            'https://www.spigotmc.org/resources/50/download?version=2',
            ProjectPrimaryFile::fromVersion($versions[1])['url'] ?? null,
        );
        self::assertSame([], $source->getVersions('50', $server, ProjectType::Mod));
        Http::assertSentCount(2);
        self::assertCount(2, $cached);
    }

    /**
     * The current hosted file comes from the SpiGet CDN. Metadata resolution
     * still does not request that object or Spiget's /download redirect.
     */
    public function test_authoritative_install_resolves_the_current_cdn_file_without_version_history(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'api.spiget.org/v2/resources/28140/download' => Http::response('', 302, [
                'X-Spiget-File-Source' => 'cdn',
                'Location' => 'https://cdn.spiget.org/file/spiget-resources/28140.jar',
            ]),
            'cdn.spiget.org/*' => Http::response("PK\x03\x04", 206),
            'api.spiget.org/v2/resources/28140/versions/latest*' => Http::response([
                'name' => '5.5.71',
                'releaseDate' => 1_786_045_114,
                'id' => 648014,
                'downloads' => 4305,
            ]),
            'api.spiget.org/v2/resources/28140?*' => Http::response($this->spigetResource(28140, 'LuckPerms', ['1.21'])),
        ]);
        $server = Mockery::mock(Server::class);

        $versions = $source->getVersionsAuthoritatively('28140', $server, ProjectType::Plugin);

        self::assertSame('648014', $versions[0]['id']);
        self::assertSame('5.5.71', $versions[0]['version_number']);
        self::assertSame(
            'https://cdn.spiget.org/file/spiget-resources/28140.jar',
            ProjectPrimaryFile::fromVersion($versions[0])['url'] ?? null,
        );
        self::assertSame('LuckPerms-5.5.71.jar', ProjectPrimaryFile::fromVersion($versions[0])['filename'] ?? null);
        Http::assertNotSent(fn ($request): bool => preg_match('~/versions(?:\?|$)~', $request->url()) === 1
            || str_contains($request->url(), '/download'));
        Http::assertSent(fn ($request): bool => $request->url() === 'https://cdn.spiget.org/file/spiget-resources/28140.jar'
            && $request->hasHeader('Range', 'bytes=0-3'));
    }

    public function test_authoritative_install_does_not_reuse_a_cached_cdn_url(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'api.spiget.org/v2/resources/28140/versions*' => Http::response([
                ['id' => 648014, 'name' => '5.5.71', 'releaseDate' => 1_786_045_114, 'downloads' => 1],
            ]),
            'api.spiget.org/v2/resources/28140?*' => Http::response($this->spigetResource(28140, 'LuckPerms', ['1.21'])),
        ]);
        $server = Mockery::mock(Server::class);
        $cached = $source->getVersions('28140', $server, ProjectType::Plugin);
        self::assertSame(
            'https://www.spigotmc.org/resources/28140/download?version=648014',
            ProjectPrimaryFile::fromVersion($cached[0])['url'] ?? null,
        );

        // Http::fake() appends stubs, so the history response would keep
        // matching /versions/latest. Swap the client before the install read.
        $factory = new Factory();
        $factory->preventStrayRequests();
        Http::swap($factory);
        Http::fake([
            'api.spiget.org/v2/resources/28140/download' => Http::response('', 302, [
                'X-Spiget-File-Source' => 'cdn',
                'Location' => 'https://cdn.spiget.org/file/spiget-resources/28140.jar',
            ]),
            'cdn.spiget.org/*' => Http::response("PK\x03\x04", 206),
            'api.spiget.org/v2/resources/28140/versions/latest*' => Http::response([
                'name' => '5.5.71',
                'releaseDate' => 1_786_045_114,
                'id' => 648014,
            ]),
            'api.spiget.org/v2/resources/28140?*' => Http::response($this->spigetResource(28140, 'LuckPerms', ['1.21'])),
        ]);

        $versions = $source->getVersionsAuthoritatively('28140', $server, ProjectType::Plugin);

        self::assertSame(
            'https://cdn.spiget.org/file/spiget-resources/28140.jar',
            ProjectPrimaryFile::fromVersion($versions[0])['url'] ?? null,
        );
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/download'));
    }

    public function test_authoritative_install_leaves_premium_and_external_resources_without_a_file(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'api.spiget.org/v2/resources/99/versions/latest*' => Http::response([
                'name' => '1.0.0',
                'releaseDate' => 1_700_000_000,
                'id' => 7,
            ]),
            'api.spiget.org/v2/resources/99?*' => Http::response([
                'id' => 99,
                'name' => 'PremiumPlugin',
                'premium' => true,
                'external' => false,
                'file' => ['type' => '.jar'],
                'version' => ['id' => 7],
            ]),
            'api.spiget.org/v2/resources/98/versions/latest*' => Http::response([
                'name' => '2.0.0',
                'releaseDate' => 1_700_000_000,
                'id' => 8,
            ]),
            'api.spiget.org/v2/resources/98?*' => Http::response([
                'id' => 98,
                'name' => 'ExternalPlugin',
                'premium' => false,
                'external' => true,
                'file' => ['type' => 'external', 'externalUrl' => 'https://example.com/plugin.jar'],
                'version' => ['id' => 8],
            ]),
        ]);
        $server = Mockery::mock(Server::class);

        $premium = $source->getVersionsAuthoritatively('99', $server, ProjectType::Plugin);
        $external = $source->getVersionsAuthoritatively('98', $server, ProjectType::Plugin);

        self::assertSame('7', $premium[0]['id']);
        self::assertNull(ProjectPrimaryFile::fromVersion($premium[0]));
        self::assertSame('premium', $premium[0]['download_unavailable']);
        self::assertSame('8', $external[0]['id']);
        self::assertNull(ProjectPrimaryFile::fromVersion($external[0]));
        self::assertSame('external', $external[0]['download_unavailable']);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/download'));
    }

    /**
     * Production installs of SkinsRestorer (2124) failed with
     * "No downloadable file found". Spiget and the official Simple API both
     * mark it external, and its download redirects to a GitHub releases page.
     * The version is kept, without a file URL, and the reason is recorded.
     */
    public function test_authoritative_install_of_skinsrestorer_does_not_invent_a_download_url(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'api.spiget.org/v2/resources/2124/download' => Http::response('', 302, [
                'X-Spiget-File-Source' => 'external',
                'Location' => 'https://github.com/SkinsRestorer/SkinsRestorer/releases/latest',
            ]),
            'cdn.spiget.org/*' => Http::response('jar', 200),
            'api.spiget.org/v2/resources/2124/versions/latest*' => Http::response([
                'downloads' => 1,
                'name' => 'latest',
                'releaseDate' => 1_700_000_000,
                'resource' => 2124,
                'uuid' => '003acc70-806f-4f80-0039-991c3e012e47',
                'id' => 606394,
            ]),
            'api.spiget.org/v2/resources/2124?*' => Http::response([
                'id' => 2124,
                'name' => 'SkinsRestorer',
                'premium' => false,
                'external' => true,
                'file' => [
                    'type' => 'external',
                    'size' => 0,
                    'sizeUnit' => '',
                    'url' => 'resources/skinsrestorer.2124/download?version=606394',
                    'externalUrl' => 'https://github.com/SkinsRestorer/SkinsRestorer/releases/latest',
                ],
                'version' => ['id' => 606394],
            ]),
        ]);
        $server = Mockery::mock(Server::class);

        $versions = $source->getVersionsAuthoritatively('2124', $server, ProjectType::Plugin);

        self::assertSame('606394', $versions[0]['id']);
        self::assertSame('2124', $versions[0]['project_id']);
        self::assertSame('latest', $versions[0]['version_number']);
        self::assertSame([], $versions[0]['files']);
        self::assertSame('external', $versions[0]['download_unavailable']);
        self::assertNull(ProjectPrimaryFile::fromVersion($versions[0]));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/download')
            || str_contains($request->url(), 'cdn.spiget.org')
            || str_contains($request->url(), 'spigotmc.org/resources/'));
    }

    public function test_hosted_jar_with_a_relative_file_url_is_not_treated_as_missing_or_external(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources/2/versions/latest*' => Http::response([
                'name' => '1.0',
                'releaseDate' => 1_515_903_349,
                'id' => 203285,
            ]),
            'api.spiget.org/v2/resources/2?*' => Http::response([
                'id' => 2,
                'name' => 'HubKick',
                'premium' => false,
                'price' => 0,
                'external' => false,
                'existenceStatus' => 1,
                'file' => [
                    'type' => '.jar',
                    'size' => 37.7,
                    'sizeUnit' => 'KB',
                    'url' => 'resources/hubkick.2/download?version=203285',
                ],
            ]),
        ]);

        $result = $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'latest', [
            'project_ids' => ['2'],
        ]), 2.0);

        self::assertSame('203285', $result['versions']['2']['id']);
        self::assertSame(
            'https://cdn.spiget.org/file/spiget-resources/2.jar',
            $result['versions']['2']['files'][0]['url'],
        );
        self::assertSame('spiget_cdn', $result['versions']['2']['files'][0]['download_channel']);
        self::assertArrayNotHasKey('download_unavailable', $result['versions']['2']);
        self::assertSame([], $result['unresolved']);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'cdn.spiget.org')
            || str_contains($request->url(), '/download'));
    }

    public function test_positive_top_level_price_is_premium_even_when_the_flag_is_false(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources/77/versions/latest*' => Http::response([
                'name' => '1.0.0',
                'releaseDate' => 1_700_000_000,
                'id' => 9,
            ]),
            'api.spiget.org/v2/resources/77?*' => Http::response([
                'id' => 77,
                'name' => 'Paid',
                'premium' => false,
                'price' => 9.99,
                'external' => false,
                'file' => [
                    'type' => '.jar',
                    'url' => 'resources/paid.77/download?version=9',
                ],
            ]),
        ]);

        $result = $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'latest', [
            'project_ids' => ['77'],
        ]), 2.0);

        self::assertArrayNotHasKey('77', $result['versions']);
        self::assertSame(['77'], $result['unresolved']);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/download'));
    }

    public function test_a_non_numeric_version_id_does_not_become_an_official_download_url(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'api.spiget.org/v2/resources/50/versions/latest*' => Http::response([
                'name' => '1.2.0',
                'releaseDate' => 1_700_000_000,
                'id' => 0,
            ]),
            'api.spiget.org/v2/resources/50?*' => Http::response($this->freeSpigetResource(50, 0)),
        ]);
        $server = Mockery::mock(Server::class);

        $versions = $source->getVersionsAuthoritatively('50', $server, ProjectType::Plugin);

        self::assertSame('0', $versions[0]['id']);
        self::assertSame([], $versions[0]['files']);
        self::assertSame('invalid', $versions[0]['download_unavailable']);
        self::assertNull(ProjectPrimaryFile::fromVersion($versions[0]));
    }

    public function test_catalog_excludes_confirmed_premium_and_external_resources_and_keeps_free_and_incomplete_rows(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources?*' => Http::response([
                $this->spigetResource(28140, 'LuckPerms', ['1.21']) + [
                    'sourceCodeLink' => 'https://github.com/LuckPerms/LuckPerms',
                ],
                [
                    'id' => 2124,
                    'name' => 'SkinsRestorer',
                    'tag' => 'Restore skins',
                    'premium' => false,
                    'external' => true,
                    'downloads' => 10,
                    'updateDate' => 1_700_000_000,
                    'file' => [
                        'type' => 'external',
                        'externalUrl' => 'https://github.com/SkinsRestorer/SkinsRestorer/releases/latest',
                    ],
                ],
                [
                    'id' => 99,
                    'name' => 'PremiumPlugin',
                    'tag' => 'Paid boolean flag',
                    'premium' => true,
                    'external' => false,
                    'downloads' => 1,
                    'file' => ['type' => '.jar'],
                ],
                [
                    'id' => 100,
                    'name' => 'PositivePricePlugin',
                    'tag' => 'Paid top-level price',
                    'premium' => false,
                    'price' => 9.99,
                    'external' => false,
                    'downloads' => 5,
                    'file' => ['type' => '.jar'],
                ],
                [
                    'id' => 101,
                    'name' => 'NestedPricePlugin',
                    'tag' => 'Paid nested price',
                    'premium' => ['price' => '12.50', 'currency' => 'USD'],
                    'external' => false,
                    'downloads' => 8,
                    'file' => ['type' => '.jar'],
                ],
                [
                    'id' => 777,
                    'name' => 'ZeroPriceFreePlugin',
                    'tag' => 'Explicit zero price must not be mistaken for premium',
                    'premium' => ['price' => '0.00', 'currency' => 'USD'],
                    'price' => 0,
                    'external' => false,
                    'downloads' => 50,
                    'file' => ['type' => '.jar'],
                ],
                [
                    'id' => 888,
                    'name' => 'IncompleteMetadataPlugin',
                    'tag' => 'Incomplete file and premium metadata with GitHub source link',
                    'downloads' => 42,
                    'sourceCodeLink' => 'https://github.com/example/incomplete-plugin',
                    'file' => ['type' => ''],
                ],
            ], 200, ['X-Total' => '7']),
        ]);

        $result = $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'search', [
            'page' => 1,
            'query' => '',
            'sort' => 'downloads',
            'version' => null,
        ]), 2.0);

        self::assertSame(['28140', '777', '888'], array_column($result['hits'], 'project_id'));
        foreach ($result['hits'] as $hit) {
            self::assertArrayNotHasKey('spigot_download_block', $hit);
        }
    }

    public function test_version_filtered_catalog_excludes_confirmed_premium_external_and_non_jar_details(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'api.spiget.org/v2/resources/for/*' => Http::response([
                'check' => ['1.21.4', '1.21'],
                'method' => 'any',
                'match' => [
                    ['testedVersions' => ['1.21'], 'name' => 'LuckPerms', 'id' => 28140],
                    ['testedVersions' => ['1.21'], 'name' => 'PremiumFlagged', 'id' => 99],
                    ['testedVersions' => ['1.21'], 'name' => 'PremiumPriced', 'id' => 100],
                    ['testedVersions' => ['1.21'], 'name' => 'SkinsRestorer', 'id' => 2124],
                    ['testedVersions' => ['1.21'], 'name' => 'CombatLogX', 'id' => 31689],
                    ['testedVersions' => ['1.21'], 'name' => 'Vault', 'id' => 34315],
                ],
            ], 200, ['X-Total' => '6']),
            'api.spiget.org/v2/resources/28140?*' => Http::response($this->spigetResource(28140, 'LuckPerms', ['1.21'])),
            'api.spiget.org/v2/resources/99?*' => Http::response([
                'id' => 99,
                'name' => 'PremiumFlagged',
                'premium' => true,
                'external' => false,
                'file' => ['type' => '.jar'],
            ]),
            'api.spiget.org/v2/resources/100?*' => Http::response([
                'id' => 100,
                'name' => 'PremiumPriced',
                'premium' => false,
                'price' => 7.50,
                'external' => false,
                'file' => ['type' => '.jar'],
            ]),
            'api.spiget.org/v2/resources/2124?*' => Http::response([
                'id' => 2124,
                'name' => 'SkinsRestorer',
                'external' => true,
                'file' => ['type' => 'external', 'externalUrl' => 'https://github.com/SkinsRestorer/SkinsRestorer/releases/latest'],
            ]),
            'api.spiget.org/v2/resources/31689?*' => Http::response([
                'id' => 31689,
                'name' => 'CombatLogX',
                'external' => false,
                'file' => ['type' => '.zip', 'url' => 'resources/combatlogx.31689/download?version=1'],
            ]),
            'api.spiget.org/v2/resources/34315?*' => Http::response(['error' => 'resource not found'], 404),
        ]);

        $result = $source->fetchSourceData(new SourceFetchSpec('spigot', 'search', [
            'page' => 1,
            'query' => '',
            'sort' => 'downloads',
            'version' => '1.21.4',
            'schema' => 6,
        ]), 1.5);

        self::assertSame(['28140', '34315'], array_column($result['hits'], 'project_id'));
    }

    public function test_official_project_metadata_for_installed_items_remains_available_for_premium_resources(): void
    {
        $resource = $this->officialResource(99, 'InstalledPremiumPlugin');
        $resource['premium'] = ['price' => '15.00', 'currency' => 'USD'];
        Http::fake([
            'api.spigotmc.org/simple/0.2/index.php*' => Http::response($resource),
        ]);

        $project = $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'project', [
            'project_id' => '99',
        ]), 1.5);

        self::assertSame('99', $project['project_id']);
        self::assertSame('InstalledPremiumPlugin', $project['title']);
    }

    public function test_version_filtered_catalog_signals_partial_fetch_on_transient_detail_failure_and_caches_resolved_details(): void
    {
        $source = $this->sourceWithExecutor();
        $source->primeProjects([
            '28140' => [
                'project_id' => '28140',
                'slug' => '28140',
                'title' => 'LuckPerms',
                'description' => 'Permissions',
                'icon_url' => null,
                'author' => 'Luck',
                'downloads' => 8_932_095,
                'date_modified' => '2026-08-06T19:38:34+00:00',
                'project_type' => 'plugin',
                'source' => 'spigot',
            ],
        ]);
        Http::fake([
            'api.spiget.org/v2/resources/for/*' => Http::response([
                'check' => ['1.21.4', '1.21'],
                'method' => 'any',
                'match' => [
                    ['testedVersions' => ['1.21'], 'name' => 'LuckPerms', 'id' => 28140],
                    ['testedVersions' => ['1.21'], 'name' => 'Vault', 'id' => 34315],
                ],
            ], 200, ['X-Total' => '2']),
            'api.spiget.org/v2/resources/28140?*' => Http::response($this->spigetResource(28140, 'LuckPerms', ['1.21'])),
            'api.spiget.org/v2/resources/34315?*' => Http::response('rate limited', 429),
        ]);

        try {
            $source->fetchSourceData(new SourceFetchSpec('spigot', 'search', [
                'page' => 1,
                'query' => '',
                'sort' => 'downloads',
                'version' => '1.21.4',
                'schema' => 6,
            ]), 1.5);
            self::fail('Transient detail failure must throw PartialSourceFetchException so incomplete rows are not cached as fresh.');
        } catch (PartialSourceFetchException $exception) {
            $fallback = $exception->fallback();
            self::assertSame(2, $fallback['total_hits']);
            self::assertSame('Luck', $fallback['hits'][0]['author']);
            self::assertSame(8_932_095, $fallback['hits'][0]['downloads']);
            self::assertSame('Vault', $fallback['hits'][1]['title']);
        }
    }

    public function test_non_jar_hosted_files_are_excluded_and_confirmed_hosted_jars_remain_in_catalog(): void
    {
        Http::fake([
            'api.spiget.org/v2/resources?*' => Http::response([
                [
                    'id' => 31689,
                    'name' => 'CombatLogX',
                    'tag' => 'Bundle zip',
                    'premium' => false,
                    'external' => false,
                    'downloads' => 100,
                    'file' => ['type' => '.zip', 'url' => 'resources/combatlogx.31689/download?version=1'],
                ],
                [
                    'id' => 118219,
                    'name' => 'ExampleSkript',
                    'tag' => 'Skript file',
                    'premium' => false,
                    'external' => false,
                    'downloads' => 50,
                    'file' => ['type' => '.sk', 'url' => 'resources/skript.118219/download?version=1'],
                ],
                [
                    'id' => 777,
                    'name' => 'HostedJarWithStaleExternalFlag',
                    'tag' => 'Hosted JAR',
                    'premium' => false,
                    'external' => true,
                    'downloads' => 200,
                    'file' => ['type' => '.jar', 'url' => 'resources/hosted.777/download?version=2'],
                ],
            ], 200, ['X-Total' => '3']),
        ]);

        $result = $this->source()->fetchSourceData(new SourceFetchSpec('spigot', 'search', [
            'page' => 1,
            'query' => '',
            'sort' => 'downloads',
            'version' => null,
        ]), 2.0);

        self::assertSame(['777'], array_column($result['hits'], 'project_id'));
        self::assertArrayNotHasKey('spigot_download_block', $result['hits'][0]);
    }

    public function test_authoritative_install_ignores_a_spiget_download_redirect(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'api.spiget.org/v2/resources/50/download' => Http::response('', 302, [
                'X-Spiget-File-Source' => 'external',
                'Location' => 'https://github.com/example/releases/download/plugin.jar',
            ]),
            'cdn.spiget.org/*' => Http::response("PK\x03\x04", 206),
            'api.spiget.org/v2/resources/50/versions/latest*' => Http::response([
                'name' => '1.2.0',
                'releaseDate' => 1_700_000_000,
                'id' => 3,
            ]),
            'api.spiget.org/v2/resources/50?*' => Http::response($this->freeSpigetResource(50, 3)),
        ]);
        $server = Mockery::mock(Server::class);

        $versions = $source->getVersionsAuthoritatively('50', $server, ProjectType::Plugin);

        self::assertSame('3', $versions[0]['id']);
        self::assertSame(
            'https://cdn.spiget.org/file/spiget-resources/50.jar',
            ProjectPrimaryFile::fromVersion($versions[0])['url'] ?? null,
        );
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/download'));
    }

    public function test_authoritative_install_does_not_depend_on_the_spiget_download_endpoint(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'api.spiget.org/v2/resources/28140/download' => Http::response('', 503),
            'cdn.spiget.org/*' => Http::response("PK\x03\x04", 206),
            'api.spiget.org/v2/resources/28140/versions/latest*' => Http::response([
                'name' => '5.5.71',
                'releaseDate' => 1_786_045_114,
                'id' => 648014,
            ]),
            'api.spiget.org/v2/resources/28140?*' => Http::response($this->spigetResource(28140, 'LuckPerms', ['1.21'])),
        ]);
        $server = Mockery::mock(Server::class);

        $versions = $source->getVersionsAuthoritatively('28140', $server, ProjectType::Plugin);

        self::assertSame(
            'https://cdn.spiget.org/file/spiget-resources/28140.jar',
            ProjectPrimaryFile::fromVersion($versions[0])['url'] ?? null,
        );
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/download'));
    }

    public function test_authoritative_install_succeeds_when_file_metadata_is_incomplete_but_cdn_has_jar(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'cdn.spiget.org/file/spiget-resources/50.jar' => Http::response("PK\x03\x04", 206),
            'api.spiget.org/v2/resources/50/versions/latest*' => Http::response([
                'name' => '1.2.0',
                'releaseDate' => 1_700_000_000,
                'id' => 3,
            ]),
            'api.spiget.org/v2/resources/50?*' => Http::response([
                'id' => 50,
                'name' => 'IncompleteMetadataPlugin',
                'file' => ['type' => ''],
            ]),
        ]);
        $server = Mockery::mock(Server::class);

        $versions = $source->getVersionsAuthoritatively('50', $server, ProjectType::Plugin);

        self::assertSame('3', $versions[0]['id']);
        self::assertSame(
            'https://cdn.spiget.org/file/spiget-resources/50.jar',
            ProjectPrimaryFile::fromVersion($versions[0])['url'] ?? null,
        );
        self::assertArrayNotHasKey('download_unavailable', $versions[0]);
    }

    public function test_authoritative_install_requests_spiget_update_when_cdn_returns_404(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'cdn.spiget.org/file/spiget-resources/50.jar' => Http::response('', 404),
            'api.spiget.org/v2/resources/50/requestUpdate' => Http::response(['status' => 'queued'], 200),
            'api.spiget.org/v2/resources/50/versions/latest*' => Http::response([
                'name' => '1.2.0',
                'releaseDate' => 1_700_000_000,
                'id' => 3,
            ]),
            'api.spiget.org/v2/resources/50?*' => Http::response($this->freeSpigetResource(50, 3)),
        ]);
        $server = Mockery::mock(Server::class);

        $versions = $source->getVersionsAuthoritatively('50', $server, ProjectType::Plugin);

        self::assertSame('3', $versions[0]['id']);
        self::assertSame([], $versions[0]['files']);
        self::assertSame('update_requested', $versions[0]['download_unavailable']);
        self::assertSame('https://www.spigotmc.org/resources/50/download?version=3', $versions[0]['manual_download_url'] ?? null);
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.spiget.org/v2/resources/50/requestUpdate'
            && $request['versions'] === false
            && $request['updates'] === false
            && $request['reviews'] === false
            && $request['delete'] === false);
    }

    public function test_authoritative_install_treats_duplicate_update_request_as_queued(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'cdn.spiget.org/file/spiget-resources/50.jar' => Http::response('', 404),
            'api.spiget.org/v2/resources/50/requestUpdate' => Http::response(['error' => 'Duplicate Update Request'], 400),
            'api.spiget.org/v2/resources/50/versions/latest*' => Http::response([
                'name' => '1.2.0',
                'releaseDate' => 1_700_000_000,
                'id' => 3,
            ]),
            'api.spiget.org/v2/resources/50?*' => Http::response($this->freeSpigetResource(50, 3)),
        ]);
        $server = Mockery::mock(Server::class);

        $versions = $source->getVersionsAuthoritatively('50', $server, ProjectType::Plugin);

        self::assertSame([], $versions[0]['files']);
        self::assertSame('update_requested', $versions[0]['download_unavailable']);
        self::assertSame('https://www.spigotmc.org/resources/50/download?version=3', $versions[0]['manual_download_url'] ?? null);
    }

    public function test_authoritative_install_succeeds_when_request_update_populates_cdn(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'cdn.spiget.org/file/spiget-resources/50.jar' => Http::sequence()
                ->push('', 404)
                ->push("PK\x03\x04", 206),
            'api.spiget.org/v2/resources/50/requestUpdate' => Http::response(['status' => 'updated'], 200),
            'api.spiget.org/v2/resources/50/versions/latest*' => Http::response([
                'name' => '1.2.0',
                'releaseDate' => 1_700_000_000,
                'id' => 3,
            ]),
            'api.spiget.org/v2/resources/50?*' => Http::response($this->freeSpigetResource(50, 3)),
        ]);
        $server = Mockery::mock(Server::class);

        $versions = $source->getVersionsAuthoritatively('50', $server, ProjectType::Plugin);

        self::assertSame(
            'https://cdn.spiget.org/file/spiget-resources/50.jar',
            ProjectPrimaryFile::fromVersion($versions[0])['url'] ?? null,
        );
        self::assertArrayNotHasKey('download_unavailable', $versions[0]);
    }

    public function test_authoritative_install_rejects_html_error_page_and_reports_specific_reasons(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'cdn.spiget.org/file/spiget-resources/50.jar' => Http::response('<!DOCTYPE html><html>Error</html>', 200),
            'api.spiget.org/v2/resources/50/versions/latest*' => Http::response([
                'name' => '1.2.0',
                'releaseDate' => 1_700_000_000,
                'id' => 3,
            ]),
            'api.spiget.org/v2/resources/50?*' => Http::response($this->freeSpigetResource(50, 3)),
            'api.spiget.org/v2/resources/31689/versions/latest*' => Http::response([
                'name' => '1.0.0',
                'releaseDate' => 1_700_000_000,
                'id' => 1,
            ]),
            'api.spiget.org/v2/resources/31689?*' => Http::response([
                'id' => 31689,
                'name' => 'CombatLogX',
                'premium' => false,
                'external' => false,
                'file' => ['type' => '.zip'],
            ]),
            'api.spiget.org/v2/resources/429/versions/latest*' => Http::response('rate limited', 429),
            'api.spiget.org/v2/resources/429?*' => Http::response('rate limited', 429),
        ]);
        $server = Mockery::mock(Server::class);

        $htmlRejected = $source->getVersionsAuthoritatively('50', $server, ProjectType::Plugin);
        self::assertSame([], $htmlRejected[0]['files']);
        self::assertSame('fetch_failed', $htmlRejected[0]['download_unavailable']);
        self::assertSame('https://www.spigotmc.org/resources/50/download?version=3', $htmlRejected[0]['manual_download_url'] ?? null);

        $nonJar = $source->getVersionsAuthoritatively('31689', $server, ProjectType::Plugin);
        self::assertSame([], $nonJar[0]['files']);
        self::assertSame('unsupported_file', $nonJar[0]['download_unavailable']);
        self::assertArrayNotHasKey('manual_download_url', $nonJar[0]);

        $rateLimited = $source->getVersionsAuthoritatively('429', $server, ProjectType::Plugin);
        self::assertSame([], $rateLimited[0]['files']);
        self::assertSame('rate_limited', $rateLimited[0]['download_unavailable']);
        self::assertArrayNotHasKey('manual_download_url', $rateLimited[0]);
    }

    public function test_resolve_installable_version_for_older_version_never_substitutes_latest_cdn_jar(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'cdn.spiget.org/file/spiget-resources/50.jar' => Http::response("PK\x03\x04", 206),
            'www.spigotmc.org/resources/50/download?version=2' => Http::response('<!DOCTYPE html>Cloudflare', 403),
            'api.spiget.org/v2/resources/50/versions/2/download?*' => Http::response('', 302, [
                'Location' => 'https://cdn.spiget.org/file/spiget-resources/50.jar',
            ]),
            'www.spigotmc.org/resources/50/download?version=4' => Http::response('', 404),
            'api.spiget.org/v2/resources/50/versions/4/download?*' => Http::response("PK\x03\x04", 206),
            'www.spigotmc.org/resources/50/download?version=1' => Http::response("PK\x03\x04", 206),
            'api.spiget.org/v2/resources/50/versions/latest*' => Http::response([
                'name' => '1.2.0',
                'releaseDate' => 1_700_000_000,
                'id' => 3,
            ]),
            'api.spiget.org/v2/resources/50?*' => Http::response($this->freeSpigetResource(50, 3)),
        ]);
        $server = Mockery::mock(Server::class);

        $olderBlocked = $source->resolveInstallableVersion('50', [
            'id' => '2',
            'version_number' => '1.1.0',
        ], $server, ProjectType::Plugin);
        self::assertSame([], $olderBlocked['files']);
        self::assertSame('version_unavailable', $olderBlocked['download_unavailable']);
        self::assertSame('https://www.spigotmc.org/resources/50/download?version=2', $olderBlocked['manual_download_url']);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'cdn.spiget.org'));

        $olderFromSpiget = $source->resolveInstallableVersion('50', [
            'id' => '4',
            'version_number' => '1.1.1',
        ], $server, ProjectType::Plugin);
        self::assertStringStartsWith(
            'https://api.spiget.org/v2/resources/50/versions/4/download?',
            ProjectPrimaryFile::fromVersion($olderFromSpiget)['url'] ?? '',
        );

        $olderDirect = $source->resolveInstallableVersion('50', [
            'id' => '1',
            'version_number' => '1.0.0',
        ], $server, ProjectType::Plugin);
        self::assertSame(
            'https://www.spigotmc.org/resources/50/download?version=1',
            ProjectPrimaryFile::fromVersion($olderDirect)['url'] ?? null,
        );

        $latestSelected = $source->resolveInstallableVersion('50', [
            'id' => '3',
            'version_number' => '1.2.0',
        ], $server, ProjectType::Plugin);
        self::assertSame(
            'https://cdn.spiget.org/file/spiget-resources/50.jar',
            ProjectPrimaryFile::fromVersion($latestSelected)['url'] ?? null,
        );
    }

    public function test_wrong_official_spigot_project_is_not_cached_by_the_pool(): void
    {
        $source = $this->sourceWithExecutor();
        Http::preventStrayRequests();
        Http::fake(['*spigotmc.org/*' => static function ($request) {
            $id = str_contains($request->url(), 'id=042') ? '42' : '45';

            return Http::response(['id' => $id, 'title' => 'Pack']);
        }]);

        $projects = $source->getProjectsByIds(['042', '43']);
        self::assertSame('42', $projects['042']['project_id'] ?? null);
        self::assertArrayNotHasKey('43', $projects);
        self::assertNull($source->peekProject('43', false)['data']);
        Http::assertSentCount(2);
    }

    #[TestWith([200, ['id' => '43', 'title' => 'Unrelated'], false])]
    #[TestWith([200, ['error' => 'Temporarily unavailable'], false])]
    #[TestWith([404, ['error' => 'Not found'], true])]
    public function test_spigot_project_refresh_does_not_replace_cached_metadata_on_missing_or_invalid_response(int $status, array $payload, bool $completed): void
    {
        $repo = new LaravelCacheRepository(new ArrayStore());
        $source = null;
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $executor->shouldReceive('fetch')->andReturnUsing(static function ($spec, $timeout) use (&$source) {
            return $source->fetchSourceData($spec, $timeout);
        });
        $executor->shouldReceive('emptyResult')->andReturn(null);
        $cache = new SourceCache($repo, new InstalledOperationManager($repo, app('config')), $executor);
        $source = new SpigotSource($cache);
        $first = true;
        Http::preventStrayRequests();
        Http::fake(['*spigotmc.org/*' => static function () use (&$first, $status, $payload) {
            return $first ? Http::response(['id' => '42', 'title' => 'Original']) : Http::response($payload, $status);
        }]);
        self::assertSame('Original', $source->getProject('42')['title'] ?? null);
        $method = new \ReflectionMethod($source, 'projectSpec');
        $spec = $method->invoke($source, '42');
        $entry = $repo->get($spec->cacheKey());
        $entry['fresh_until'] = time() - 1;
        $repo->put($spec->cacheKey(), $entry, 300);
        $first = false;
        self::assertSame($completed, $cache->revalidate($spec, CacheProfile::ProjectMetadata));
        self::assertSame('Original', $source->peekProject('42', false)['data']['title'] ?? null);
        Http::assertSentCount(2);
    }

    public function test_cache_entries_written_before_the_schema_change_are_ignored(): void
    {
        $cache = new LaravelCacheRepository(new ArrayStore());
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $executor->shouldNotReceive('fetch');
        $sourceCache = new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor);
        $sourceCache->primeMany([[
            'spec' => new SourceFetchSpec('spigot', 'project', ['project_id' => '42']),
            'data' => ['project_id' => '42', 'downloads' => 0, 'date_modified' => null],
        ]], CacheProfile::ProjectMetadata);

        $peeked = (new SpigotSource($sourceCache))->peekProject('42', dispatchOnMiss: false);

        self::assertSame(['data' => null, 'pending' => true, 'retry_delayed' => false], $peeked);
    }

    public function test_identification_requires_a_unique_name_and_version_match(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'api.spiget.org/v2/search/resources/WorldGuard*' => Http::response([
                $this->spigetResource(11431, 'WorldGuard', ['1.21']),
            ], 200, ['X-Total' => '1']),
            'api.spiget.org/v2/resources/11431/versions*' => Http::response([
                ['id' => 88, 'name' => '7.0.9', 'releaseDate' => 1, 'downloads' => 1],
            ]),
            'api.spiget.org/v2/resources/11431?*' => Http::response([
                'id' => 11431,
                'name' => 'WorldGuard',
                'premium' => false,
                'external' => false,
            ]),
        ]);

        $version = $source->identifyFromArchiveMetadata([
            'name' => 'WorldGuard',
            'version' => '7.0.9',
            'authors' => ['sk89q'],
        ], ['sha256' => str_repeat('ab', 32)]);

        self::assertSame('11431', $version['project_id']);
        self::assertSame('88', $version['id']);
        self::assertSame('7.0.9', $version['version_number']);
        self::assertSame([
            'resource_id' => '11431',
            'version_id' => '88',
            'version_number' => '7.0.9',
            'plugin_name' => 'WorldGuard',
        ], (new SpigotFileIndex())->findBySha256(str_repeat('ab', 32)));
    }

    public function test_ambiguous_name_matches_are_not_confirmed(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'api.spiget.org/v2/search/resources/Chat*' => Http::response([
                $this->spigetResource(1, 'Chat', ['1.21']),
                $this->spigetResource(2, 'Chat', ['1.21']),
            ], 200, ['X-Total' => '2']),
        ]);

        self::assertNull($source->identifyFromArchiveMetadata([
            'name' => 'Chat',
            'version' => '1.0.0',
        ], []));
        self::assertNull($source->identifyFromArchiveMetadata([
            'name' => 'Chat',
            'version' => '1.0.0',
            'authors' => ['Someone else'],
        ], []));
    }

    public function test_website_resource_id_is_preferred_over_name_search(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake([
            'api.spiget.org/v2/resources/42/versions*' => Http::response([
                ['id' => 5, 'name' => '3.1', 'releaseDate' => 1, 'downloads' => 0],
            ]),
            'api.spiget.org/v2/resources/42?*' => Http::response([
                'id' => 42,
                'name' => 'Example',
                'premium' => false,
            ]),
        ]);

        $version = $source->identifyFromArchiveMetadata([
            'name' => 'Example',
            'version' => '3.1',
            'website' => 'https://www.spigotmc.org/resources/example.42/',
        ], []);

        self::assertSame('42', $version['project_id']);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/search/resources/'));
    }

    public function test_saved_project_and_version_metadata_is_preferred_over_search(): void
    {
        $source = $this->sourceWithExecutor();
        Http::fake();

        $version = $source->identifyFromArchiveMetadata([
            'name' => 'RenamedLocally',
            'version' => '9.9.9',
            'known_project_id' => '42',
            'known_version_id' => '5',
            'known_version_number' => '3.1',
        ], ['sha256' => str_repeat('ef', 32)]);

        self::assertSame('42', $version['project_id']);
        self::assertSame('5', $version['id']);
        self::assertSame('3.1', $version['version_number']);
        self::assertSame([
            'resource_id' => '42',
            'version_id' => '5',
            'version_number' => '3.1',
            'plugin_name' => 'RenamedLocally',
        ], (new SpigotFileIndex())->findBySha256(str_repeat('ef', 32)));
        Http::assertNothingSent();
    }

    public function test_local_hash_index_is_the_only_hash_lookup(): void
    {
        $hash = str_repeat('cd', 32);
        (new SpigotFileIndex())->remember($hash, '9', '4', '1.4.0', 'Indexed');

        $matched = $this->source()->findVersionsByHashAuthoritatively(['plugin.jar' => $hash]);

        self::assertSame('9', $matched[$hash]['project_id']);
        self::assertSame('4', $matched[$hash]['id']);
        Http::assertNothingSent();
    }

    public function test_search_is_skipped_for_non_plugin_types(): void
    {
        $server = Mockery::mock(Server::class);

        self::assertSame(
            ['hits' => [], 'total_hits' => 0],
            $this->source()->search($server, ProjectType::Mod),
        );
        Http::assertNothingSent();
    }

    /** @return array<string, mixed> */
    private function freeSpigetResource(int $id, int $currentVersionId): array
    {
        return [
            'id' => $id,
            'name' => 'FreePlugin',
            'premium' => false,
            'external' => false,
            'file' => ['type' => '.jar', 'size' => 12, 'sizeUnit' => 'KB'],
            'version' => ['id' => $currentVersionId],
        ];
    }

    /**
     * Shape of a full resource row from Spiget's /resources and
     * /search/resources endpoints.
     *
     * @param  array<int, string>  $testedVersions
     * @return array<string, mixed>
     */
    private function spigetResource(int $id, string $name, array $testedVersions): array
    {
        return [
            'external' => false,
            'file' => ['type' => '.jar', 'size' => 1.4, 'sizeUnit' => 'MB', 'url' => "resources/plugin.{$id}/download?version=648014"],
            'likes' => 10,
            'testedVersions' => $testedVersions,
            'name' => $name,
            'tag' => 'A permissions plugin',
            'version' => ['id' => 648014, 'uuid' => '023bffe3-2919-e143-0039-d7d95035b999'],
            'author' => ['id' => 100356],
            'category' => ['id' => 21],
            'rating' => ['count' => 972, 'average' => 4.7],
            'icon' => ['url' => 'data/resource_icons/28/28140.jpg?1490821714', 'data' => ''],
            'releaseDate' => 1_471_719_960,
            'updateDate' => 1_786_045_114,
            'downloads' => 8_932_095,
            'premium' => false,
            'existenceStatus' => 1,
            'id' => $id,
        ];
    }

    /**
     * Shape of `action=getResource` from the official Simple API 0.2.
     *
     * @return array<string, mixed>
     */
    private function officialResource(int $id, string $title): array
    {
        return [
            'id' => $id,
            'title' => $title,
            'tag' => 'Protect worlds',
            'current_version' => '7.0.9',
            'native_minecraft_version' => '',
            'supported_minecraft_versions' => ['1.20', '1.21'],
            'icon_link' => "https://www.spigotmc.org/data/resource_icons/11/{$id}.jpg",
            'author' => ['id' => 1, 'username' => 'sk89q'],
            'premium' => ['price' => '0.00', 'currency' => ''],
            'stats' => [
                'downloads' => 5_906_503,
                'updates' => 32,
                'reviews' => ['unique' => 1, 'total' => 1],
                'rating' => '4.5',
            ],
            'external_download_url' => '',
            'first_release' => 1_436_213_568,
            'last_update' => 1_780_242_808,
        ];
    }

    private function source(): SpigotSource
    {
        $cache = new LaravelCacheRepository(new ArrayStore());
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $executor->shouldNotReceive('fetch');

        return new SpigotSource(new SourceCache(
            $cache,
            new InstalledOperationManager($cache, app('config')),
            $executor,
        ));
    }

    private function sourceWithExecutor(?LaravelCacheRepository $cache = null, ?PluginBackgroundRunner $runner = null): SpigotSource
    {
        $cache ??= new LaravelCacheRepository(new ArrayStore());
        $executor = new class implements SourceFetchExecutorInterface
        {
            public ?SpigotSource $source = null;

            public function fetch(SourceFetchSpec $spec, float $timeoutSeconds): mixed
            {
                return $this->source->fetchSourceData($spec, $timeoutSeconds);
            }

            public function emptyResult(SourceFetchSpec $spec): mixed
            {
                return $this->source->emptySourceData($spec);
            }
        };
        $source = new SpigotSource(new SourceCache(
            $cache,
            new InstalledOperationManager($cache, app('config'), runner: $runner),
            $executor,
        ));
        $executor->source = $source;

        return $source;
    }
}
