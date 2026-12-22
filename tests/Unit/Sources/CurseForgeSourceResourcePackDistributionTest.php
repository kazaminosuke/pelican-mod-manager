<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Sources;

use App\Models\Server;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as LaravelCacheRepository;
use Illuminate\Config\Repository as LaravelConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Kazaminosuke\ModManager\Contracts\SourceFetchExecutorInterface;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Exceptions\PartialSourceFetchException;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Sources\CurseForgeSource;
use Kazaminosuke\ModManager\Support\CatalogCompatibilityOverride;
use Kazaminosuke\ModManager\Support\LatestVersionLookupRequest;
use Kazaminosuke\ModManager\Support\PluginBackgroundRunner;
use Kazaminosuke\ModManager\Support\SourceCache;
use Kazaminosuke\ModManager\Support\SourceFetchSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CurseForgeSourceResourcePackDistributionTest extends TestCase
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
            'pelican-mod-manager' => [
                'curseforge_api_key' => 'test-key',
                'debug_timing' => false,
            ],
        ]));
        $factory = new Factory();
        $container->instance(Factory::class, $factory);
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        Http::swap($factory);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);
        Facade::setFacadeApplication($this->previousFacadeApplication);

        parent::tearDown();
    }

    public function test_latest_update_falls_back_to_downloadable_compatible_history_when_the_index_is_incomplete(): void
    {
        Http::preventStrayRequests();
        $downloadable = [
            'id' => 2, 'modId' => 42, 'gameVersions' => ['1.21.1', 'Fabric'],
            'fileDate' => '2026-08-12T00:00:00Z', 'fileName' => 'good.jar',
            'downloadUrl' => 'https://example.test/good.jar',
        ];
        $unavailable = ['id' => 3, 'isAvailable' => false] + $downloadable;
        $blocked = ['id' => 4, 'downloadUrl' => null, 'fileDate' => '2026-09-10T00:00:00Z'] + $downloadable;
        $wrongVersion = ['id' => 5, 'gameVersions' => ['1.21.2', 'Fabric'], 'fileDate' => '2026-10-10T00:00:00Z'] + $downloadable;
        Http::fake([
            'https://api.curseforge.com/v1/mods' => Http::response(['data' => [[
                'id' => 42,
                'latestFiles' => [$wrongVersion, $unavailable],
                'latestFilesIndexes' => [
                    ['fileId' => 5, 'gameVersion' => '1.21.2', 'modLoader' => 4],
                    ['fileId' => 3, 'gameVersion' => '1.21.1', 'modLoader' => 4],
                ],
            ]]]),
            'https://api.curseforge.com/v1/mods/42/files*' => Http::response(['data' => [$blocked, $downloadable]]),
        ]);

        $result = $this->source()->fetchSourceData(new SourceFetchSpec('curseforge', 'latest', [
            'params' => ['gameVersion' => '1.21.1', 'modLoaderType' => 4],
            'requests' => [['source' => 'curseforge', 'project_id' => '42']],
            'project_type' => 'mod',
        ]), 10.0);

        self::assertSame('2', $result->version('curseforge:42')['id'] ?? null);
        Http::assertSentCount(2);
        Http::assertSent(static fn ($request): bool => $request->method() === 'GET'
            && $request['gameVersion'] === '1.21.1' && (int) $request['modLoaderType'] === 4);
    }

    public function test_installed_badges_reuse_settled_curseforge_results_when_the_page_membership_changes(): void
    {
        app()->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Http::preventStrayRequests();
        $file = static fn (int $project, int $id): array => [
            'id' => $id, 'modId' => $project, 'fileName' => "mod-$id.jar",
            'downloadUrl' => "https://edge.forgecdn.net/mod-$id.jar", 'gameVersions' => ['1.21.1', 'Fabric'],
        ];
        $knownReads = 0;
        Http::fake([
            'https://api.curseforge.com/v1/mods' => static function ($request) use ($file) {
                return Http::response(['data' => in_array(45, $request['modIds'], true) ? [[
                    'id' => 45, 'latestFiles' => [$file(45, 450)],
                    'latestFilesIndexes' => [['fileId' => 450, 'gameVersion' => '1.21.1', 'modLoader' => 4]],
                ]] : []]);
            },
            'https://api.curseforge.com/v1/mods/42/files*' => static function () use (&$knownReads, $file) {
                return Http::response(['data' => [$file(42, $knownReads++ === 0 ? 420 : 421)]]);
            },
            'https://api.curseforge.com/v1/mods/43/files*' => Http::response(['data' => []]),
            'https://api.curseforge.com/v1/mods/44/files*' => Http::response(null, 503),
        ]);
        $cache = new LaravelCacheRepository(new ArrayStore());
        $runner = PluginBackgroundRunner::fake($cache);
        $source = $this->source($cache, $runner);
        $laterSource = $this->source($cache, $runner);
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.1', 'fabric');
        $known = new LatestVersionLookupRequest('curseforge', '42', '419');
        $absent = new LatestVersionLookupRequest('curseforge', '43', '1');
        $unavailable = new LatestVersionLookupRequest('curseforge', '44', '1');
        $new = new LatestVersionLookupRequest('curseforge', '45', '449');

        try {
            $initial = $source->lookupLatestVersions([$known, $absent, $unavailable], $server, ProjectType::Mod);
            self::assertSame('420', $initial->version($known->key())['id'] ?? null);
            self::assertSame([$absent->key()], $initial->unresolvedKeys());
            self::assertSame([$unavailable->key()], array_keys($initial->failures()));
            Http::assertSentCount(4);
            $scheduled = count($runner->spawned);

            $subset = $laterSource->peekLatestVersions([$known, $new], $server, ProjectType::Mod);
            self::assertSame('420', $subset->version($known->key())['id'] ?? null);
            self::assertSame([$new->key()], $subset->pendingKeys());
            self::assertCount($scheduled + 1, $runner->spawned);
            self::assertSame([['source' => 'curseforge', 'project_id' => '45']], $runner->spawned[$scheduled]['payload']['arguments']['requests']);

            // The newly queued batch has the same spec as this targeted
            // lookup. Only its indexed project needs an upstream request.
            self::assertSame('450', $source->lookupLatestVersions([$new], $server, ProjectType::Mod)->version($new->key())['id']);
            $reopened = $laterSource->peekLatestVersions([$new, $known, $absent, $unavailable], $server, ProjectType::Mod);
            self::assertSame('450', $reopened->version($new->key())['id'] ?? null);
            self::assertSame('420', $reopened->version($known->key())['id'] ?? null);
            self::assertSame([$absent->key()], $reopened->unresolvedKeys());
            self::assertSame([$unavailable->key()], array_keys($reopened->failures()));
            self::assertSame([], $reopened->pendingKeys());
            self::assertCount($scheduled + 1, $runner->spawned);
            Http::assertSentCount(5);

            // Rendering is the only consumer of the row cache. A new
            // authoritative batch can replace a previously rendered answer.
            self::assertSame('421', $source->lookupLatestVersions([$known, $new], $server, ProjectType::Mod)->version($known->key())['id']);
            Http::assertSentCount(7);

            CatalogCompatibilityOverride::set($server, '1.20.6', 'fabric');
            $otherVersion = $laterSource->peekLatestVersions([$known], $server, ProjectType::Mod);
            self::assertNull($otherVersion->version($known->key()));
            self::assertSame([$known->key()], $otherVersion->pendingKeys());

            CatalogCompatibilityOverride::set($server, '1.21.1', 'neoforge');
            $otherLoader = $laterSource->peekLatestVersions([$known], $server, ProjectType::Mod);
            self::assertNull($otherLoader->version($known->key()));
            self::assertSame([$known->key()], $otherLoader->pendingKeys());
        } finally {
            CatalogCompatibilityOverride::clear();
        }
    }

    #[DataProvider('continuedHistoryResponses')]
    public function test_installed_lookup_continues_only_unsettled_curseforge_histories(string $secondPage): void
    {
        app()->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Http::preventStrayRequests();
        $available = static fn (int $id, int $project): array => [
            'id' => $id, 'modId' => $project, 'fileName' => "update-$id.jar",
            'gameVersions' => ['1.21.1', 'Fabric'], 'fileDate' => '2026-11-01T00:00:00Z',
            'downloadUrl' => "https://edge.forgecdn.net/update-$id.jar",
        ];
        $blocked = static fn (int $id): array => [
            'downloadUrl' => null, 'fileDate' => '2026-12-01T00:00:00Z',
        ] + $available($id, 42);
        $page = static fn (array $files, int $index, int $total): array => [
            'data' => $files,
            'pagination' => ['index' => $index, 'pageSize' => 50, 'resultCount' => count($files), 'totalCount' => $total],
        ];
        Http::fake([
            'https://api.curseforge.com/v1/mods' => Http::response(['data' => []]),
            'https://api.curseforge.com/v1/mods/42/files*' => function ($request) use ($secondPage, $available, $blocked, $page) {
                if ((int) ($request['index'] ?? 0) === 0) {
                    return Http::response($page(array_map($blocked, range(100, 51)), 0, 51));
                }

                self::assertSame(50, (int) $request['index']);
                self::assertSame('1.21.1', $request['gameVersion']);
                self::assertSame(4, (int) $request['modLoaderType']);
                self::assertSame(50, (int) $request['pageSize']);

                return match ($secondPage) {
                    'downloadable' => Http::response($page([$available(50, 42)], 50, 51)),
                    'exhausted' => Http::response($page([], 50, 50)),
                    'wrong index' => Http::response($page([$blocked(50)], 0, 51)),
                    'has third page' => Http::response($page([$blocked(50)], 50, 52)),
                    default => Http::response(null, 503),
                };
            },
            'https://api.curseforge.com/v1/mods/43/files*' => Http::response($page([$available(212, 43)], 0, 70)),
            'https://api.curseforge.com/v1/mods/44/files*' => Http::response($page([], 0, 0)),
        ]);
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.1', 'fabric');
        try {
            $requests = array_map(static fn (string $id) => new LatestVersionLookupRequest('curseforge', $id, '1'), ['42', '43', '44']);
            $result = $this->source()->lookupLatestVersions($requests, $server, ProjectType::Mod);
        } finally {
            CatalogCompatibilityOverride::clear();
        }

        self::assertSame('212', $result->version('curseforge:43')['id'] ?? null);
        self::assertSame(['curseforge:44'], $result->unresolvedKeys());
        if ($secondPage === 'downloadable') {
            self::assertSame('50', $result->version('curseforge:42')['id'] ?? null);
            self::assertArrayNotHasKey('manual_update', $result->version('curseforge:42'));
            self::assertSame([], $result->failures());
        } elseif ($secondPage === 'exhausted') {
            self::assertSame('100', $result->version('curseforge:42')['id'] ?? null);
            self::assertTrue($result->version('curseforge:42')['manual_update'] ?? false);
            self::assertSame([], $result->failures());
        } else {
            self::assertNull($result->version('curseforge:42'));
            self::assertSame(['curseforge:42'], array_keys($result->failures()));
        }
        Http::assertSentCount(5); // Bulk + three initial histories + only 42's continuation.
    }

    public static function continuedHistoryResponses(): array
    {
        return [
            ['downloadable'], ['exhausted'], ['unavailable'], ['wrong index'], ['has third page'],
        ];
    }

    public function test_curseforge_bulk_file_rate_limit_does_not_hide_already_known_updates(): void
    {
        app()->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Http::preventStrayRequests();
        Http::fake([
            'https://api.curseforge.com/v1/mods' => Http::response(['data' => [
                [
                    'id' => 42,
                    'latestFiles' => [[
                        'id' => 3, 'modId' => 42, 'fileName' => 'known.jar',
                        'downloadUrl' => 'https://edge.forgecdn.net/known.jar',
                    ]],
                    'latestFilesIndexes' => [['fileId' => 3, 'gameVersion' => '1.21.1', 'modLoader' => 4]],
                ],
                [
                    'id' => 43,
                    'latestFiles' => [],
                    'latestFilesIndexes' => [['fileId' => 4, 'gameVersion' => '1.21.1', 'modLoader' => 4]],
                ],
            ]]),
            'https://api.curseforge.com/v1/mods/files' => Http::response(null, 429),
        ]);
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.1', 'fabric');
        try {
            $requests = [
                new LatestVersionLookupRequest('curseforge', '42', '2'),
                new LatestVersionLookupRequest('curseforge', '43', '1'),
            ];
            $result = $this->source()->lookupLatestVersions($requests, $server, ProjectType::Mod);
        } finally {
            CatalogCompatibilityOverride::clear();
        }

        self::assertSame('3', $result->version('curseforge:42')['id'] ?? null);
        self::assertSame(['curseforge:43'], array_keys($result->failures()));
        self::assertSame([], $result->unresolvedKeys());
        Http::assertSentCount(2);
    }

    #[DataProvider('failedFileHistories')]
    public function test_one_failed_history_does_not_hide_other_projects_updates(string $failure): void
    {
        app()->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Http::preventStrayRequests();
        Http::fake([
            'https://api.curseforge.com/v1/mods' => Http::response(['data' => []]),
            'https://api.curseforge.com/v1/mods/10/files*' => match ($failure) {
                'connection' => Http::failedConnection('timed out'),
                'empty object' => Http::response(['data' => (object) []]),
                default => Http::response(['message' => 'no file list']),
            },
            'https://api.curseforge.com/v1/mods/20/files*' => Http::response(['data' => [[
                'id' => 22, 'modId' => 20, 'fileName' => 'good.jar', 'fileDate' => '2026-05-01T00:00:00Z',
                'downloadUrl' => 'https://edge.forgecdn.net/good.jar',
            ]]]),
            'https://api.curseforge.com/v1/mods/30/files*' => Http::response(['data' => []]),
        ]);

        try {
            $this->source()->fetchSourceData(new SourceFetchSpec('curseforge', 'latest', [
                'params' => ['gameVersion' => '1.21.1', 'modLoaderType' => 4],
                'requests' => array_map(static fn ($id) => ['source' => 'curseforge', 'project_id' => $id], ['10', '20', '30']),
                'project_type' => 'mod',
            ]), 10.0);
            self::fail('An incomplete file-history batch cannot be authoritative.');
        } catch (PartialSourceFetchException $exception) {
            $result = $exception->fallback();
            self::assertSame(['curseforge:10'], array_keys($result->failures()));
            self::assertSame('22', $result->version('curseforge:20')['id']);
            self::assertSame(['curseforge:30'], $result->unresolvedKeys());
        }
    }

    public static function failedFileHistories(): array
    {
        return [['connection'], ['missing data'], ['empty object']];
    }

    #[DataProvider('invalidCatalogPages')]
    public function test_multi_version_catalog_does_not_cache_invalid_page_as_zero_results(array $invalid): void
    {
        app()->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Http::preventStrayRequests();
        $pageTwoRequests = 0;
        Http::fake(['api.curseforge.com/v1/mods/search*' => function ($request) use ($invalid, &$pageTwoRequests) {
            self::assertSame('["1.20.6","1.21.1"]', $request['gameVersions']);
            self::assertSame(20, (int) $request['pageSize']);
            if ($request['searchFilter'] === 'missing') {
                self::assertSame(0, (int) $request['index']);

                return Http::response($this->searchPayload([]));
            }

            self::assertSame(20, (int) $request['index']);
            if (++$pageTwoRequests === 1) {
                return Http::response($invalid);
            }

            return Http::response([
                'data' => [
                    $this->mod(21, 'second-version-only') + ['latestFilesIndexes' => [['gameVersion' => '1.21.1']]],
                    $this->mod(22, 'first-version-only') + ['latestFilesIndexes' => [['gameVersion' => '1.20.6']]],
                ],
                'pagination' => ['index' => 20, 'pageSize' => 20, 'resultCount' => 2, 'totalCount' => 22],
            ]);
        }]);

        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.4', 'fabric');
        $filters = ['versions' => ['1.21.1', '1.20.6']];
        $reordered = ['versions' => ['1.20.6', '1.21.1']];
        $type = ProjectType::ResourcePack;
        $source = $this->source();
        try {
            $failed = $source->search($server, $type, 2, 'pack', $filters);
            self::assertSame(['hits' => [], 'total_hits' => 0, 'error' => true], $failed);
            self::assertFalse($source->hasCachedSearch($server, $type, 2, 'pack', $reordered));
            self::assertTrue($source->warmSearch($server, $type, 2, 'pack', $reordered));
            $recovered = $source->search($server, $type, 2, 'pack', $filters);
            self::assertSame(['second-version-only', 'first-version-only'], array_column($recovered['hits'], 'slug'));
            self::assertSame(22, $recovered['total_hits']);
            self::assertArrayNotHasKey('error', $recovered);

            self::assertSame(['hits' => [], 'total_hits' => 0], $source->search($server, $type, 1, 'missing', $filters));
            self::assertTrue($source->hasFreshCachedSearch($server, $type, 1, 'missing', $reordered));
            Http::assertSentCount(3);
        } finally {
            CatalogCompatibilityOverride::clear();
        }
    }

    public static function invalidCatalogPages(): array
    {
        return [
            'missing data' => [['message' => 'temporary upstream service error']],
            'empty object' => [['data' => (object) [], 'pagination' => ['totalCount' => 22]]],
            'missing total' => [['data' => [['id' => 21, 'slug' => 'page-row']], 'pagination' => ['index' => 20]]],
        ];
    }

    public function test_resource_pack_catalog_drops_only_explicitly_undistributable_projects(): void
    {
        Http::fake([
            'api.curseforge.com/v1/mods/search*' => Http::response($this->searchPayload([
                $this->mod(1, 'allowed', true),
                $this->mod(2, 'blocked', false),
                $this->mod(3, 'unknown-null', null),
                $this->mod(4, 'unknown-absent'),
                $this->mod(5, 'datapack-category', true, 5193),
            ]), 200),
        ]);

        $result = $this->source()->fetchSourceData($this->searchSpec(ProjectType::ResourcePack), 1.5);

        self::assertSame(['allowed', 'unknown-null', 'unknown-absent'], array_column($result['hits'], 'slug'));
        self::assertSame(5, $result['total_hits']);
        Http::assertSentCount(1);
    }

    #[DataProvider('nonResourcePackTypes')]
    public function test_other_catalogs_keep_explicitly_undistributable_projects(ProjectType $type): void
    {
        Http::fake([
            'api.curseforge.com/v1/mods/search*' => Http::response($this->searchPayload([
                $this->mod(10, 'blocked-mod', false),
                $this->mod(11, 'allowed-mod', true),
            ]), 200),
        ]);

        $result = $this->source()->fetchSourceData($this->searchSpec($type), 1.5);

        self::assertSame(['blocked-mod', 'allowed-mod'], array_column($result['hits'], 'slug'));
        Http::assertSentCount(1);
    }

    /** @return array<string, array{0: ProjectType}> */
    public static function nonResourcePackTypes(): array
    {
        return [
            'mod' => [ProjectType::Mod],
            'plugin' => [ProjectType::Plugin],
            'datapack' => [ProjectType::Datapack],
        ];
    }

    public function test_install_file_identifies_a_restricted_mod_using_the_exact_release(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.curseforge.com/v1/mods/264231/files/2693547' => Http::response(['data' => [
                'id' => 2693547,
                'modId' => 264231,
                'fileName' => 'iceandfire.jar',
                'fileLength' => 54,
                'downloadUrl' => null,
                'hashes' => [['algo' => 1, 'value' => str_repeat('a', 40)]],
            ]]),
            'api.curseforge.com/v1/mods' => Http::response(['data' => [[
                'id' => 264231,
                'allowModDistribution' => false,
                'name' => 'Ice and Fire: Dragons',
                'links' => ['websiteUrl' => 'https://www.curseforge.com/minecraft/mc-mods/ice-and-fire-dragons'],
            ]]]),
            'api.curseforge.com/v1/mods/264231/files/2693548' => Http::response(['data' => [
                'id' => 2693547, 'modId' => 264231,
            ]]),
        ]);

        $source = $this->source();
        $manual = $source->getInstallFile(264231, 2693547);
        self::assertTrue($manual->canUpload());
        self::assertSame(['sha1' => str_repeat('a', 40)], $manual->hashes);
        self::assertSame(54, $manual->size);
        self::assertNull($manual->url);
        self::assertSame('https://www.curseforge.com/minecraft/mc-mods/ice-and-fire-dragons/files/2693547', $manual->page);
        self::assertSame('metadata_mismatch', $source->getInstallFile(264231, 2693548)->reason);
        Http::assertSentCount(3);
    }

    #[DataProvider('dependencyApiErrors')]
    public function test_install_file_api_errors_are_distinct_from_distribution_policy(int $status, string $reason): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.curseforge.com/v1/mods/264231/files/2693547' => $status === 0
            ? Http::failedConnection('timed out') : Http::response([], $status)]);

        $file = $this->source()->getInstallFile(264231, 2693547);

        self::assertSame($reason, $file->reason);
        self::assertFalse($file->canUpload());
    }

    public static function dependencyApiErrors(): array
    {
        return [[401, 'api_authentication'], [403, 'api_forbidden'], [404, 'api_not_found'],
            [429, 'api_rate_limited'], [500, 'api_error'], [0, 'api_timeout']];
    }

    public function test_exact_dependency_metadata_preserves_downloadable_and_restricted_file_ids(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.curseforge.com/v1/mods/files' => Http::response(['data' => [
                ['id' => 2693547, 'modId' => 264231, 'fileName' => 'iceandfire.jar', 'fileLength' => 54,
                    'downloadUrl' => null, 'hashes' => [['algo' => 1, 'value' => str_repeat('A', 40)]]],
                ['id' => 3043174, 'modId' => 238222, 'fileName' => 'jei.jar', 'downloadUrl' => 'https://edge.forgecdn.net/jei.jar'],
                ['id' => 12345, 'modId' => 345678, 'fileName' => 'missing-url.jar'],
            ]]),
            'https://api.curseforge.com/v1/mods' => Http::response(['data' => [
                ['id' => 264231, 'name' => 'Ice and Fire: Dragons', 'allowModDistribution' => false,
                    'links' => ['websiteUrl' => 'https://www.curseforge.com/minecraft/mc-mods/ice-and-fire-dragons']],
            ]]),
            'https://api.curseforge.com/v1/mods/345678/files/12345/download-url' => Http::response(['data' => 'https://edge.forgecdn.net/missing-url.jar']),
        ]);

        $files = $this->source()->dependencyFiles([
            ['project_id' => 264231, 'file_id' => 2693547],
            ['project_id' => 238222, 'file_id' => 3043174],
            ['project_id' => 9999, 'file_id' => 2693547],
            ['project_id' => 345678, 'file_id' => 12345],
        ]);

        $manual = $files['264231/2693547'];
        self::assertTrue($manual->canUpload());
        self::assertSame('Ice and Fire: Dragons', $manual->name);
        self::assertSame(['sha1' => str_repeat('a', 40)], $manual->hashes);
        self::assertSame(54, $manual->size);
        self::assertNull($manual->url);
        self::assertSame('https://www.curseforge.com/minecraft/mc-mods/ice-and-fire-dragons/files/2693547', $manual->page);
        self::assertSame('https://edge.forgecdn.net/jei.jar', $files['238222/3043174']->url);
        self::assertSame('metadata_mismatch', $files['9999/2693547']->reason);
        self::assertSame('https://edge.forgecdn.net/missing-url.jar', $files['345678/12345']->url);
        Http::assertSentCount(3);
    }

    #[DataProvider('dependencyApiErrors')]
    public function test_dependency_api_errors_are_distinct_from_distribution_policy(int $status, string $reason): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.curseforge.com/v1/mods/264231/files/2693547' => $status === 0
            ? Http::failedConnection('timed out') : Http::response([], $status)]);

        $file = $this->source()->dependencyFiles([['project_id' => 264231, 'file_id' => 2693547]])['264231/2693547'];

        self::assertSame($reason, $file->reason);
        self::assertFalse($file->canUpload());
    }

    #[DataProvider('downloadUrlErrors')]
    public function test_only_a_verified_jar_can_be_supplied_when_the_download_url_is_denied(int $status, bool $hasHash, string $reason, bool $manual): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.curseforge.com/v1/mods/10/files/20' => Http::response(['data' => [
                'id' => 20, 'modId' => 10, 'fileName' => 'exact.jar', 'downloadUrl' => null,
                'hashes' => [['algo' => 1, 'value' => $hasHash ? str_repeat('a', 40) : 'invalid']],
            ]]),
            'api.curseforge.com/v1/mods' => Http::response(['data' => [[
                'id' => 10, 'allowModDistribution' => true,
                'links' => ['websiteUrl' => 'https://www.curseforge.com/minecraft/mc-mods/exact'],
            ]]]),
            'api.curseforge.com/v1/mods/10/files/20/download-url' => Http::response(['data' => ''], $status),
        ]);

        $file = $this->source()->getInstallFile(10, 20);
        self::assertNull($file->url);
        self::assertSame('https://www.curseforge.com/minecraft/mc-mods/exact/files/20', $file->page);
        self::assertSame($reason, $file->pendingReason());
        self::assertSame($manual, $file->canUpload());
        self::assertSame($manual ? '.mod-manager-curseforge/10-20.jar' : null, $file->details(true)['staging_path']);
        Http::assertSentCount(3);
    }

    public static function downloadUrlErrors(): array
    {
        return [
            [403, true, 'download_forbidden', true],
            [200, true, 'download_unavailable', true],
            [403, false, 'unverifiable', false],
            [404, true, 'api_not_found', false],
            [410, true, 'api_not_found', false],
            [429, true, 'api_rate_limited', false],
            [500, true, 'api_error', false],
        ];
    }

    public function test_a_file_metadata_denial_does_not_block_other_dependencies_or_allow_unverified_uploads(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.curseforge.com/v1/mods/files' => Http::response(['data' => []]),
            'api.curseforge.com/v1/mods/10/files/20' => Http::response([], 403),
            'api.curseforge.com/v1/mods/11/files/21' => Http::response(['data' => [
                'id' => 21, 'modId' => 11, 'fileName' => 'other.jar', 'downloadUrl' => 'https://edge.forgecdn.net/other.jar',
            ]]),
        ]);
        $files = $this->source()->dependencyFiles([['project_id' => 10, 'file_id' => 20], ['project_id' => 11, 'file_id' => 21]]);

        self::assertSame('api_forbidden', $files['10/20']->pendingReason());
        self::assertFalse($files['10/20']->canUpload());
        self::assertSame('https://edge.forgecdn.net/other.jar', $files['11/21']->url);
        Http::assertSentCount(3);
    }

    public function test_a_non_jar_modpack_file_reads_its_project_class(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.curseforge.com/v1/mods/files' => Http::response(['data' => [
                ['id' => 20, 'modId' => 10, 'fileName' => 'mod.jar', 'downloadUrl' => 'https://edge.forgecdn.net/mod.jar'],
                ['id' => 21, 'modId' => 11, 'fileName' => 'Pack.zip', 'downloadUrl' => 'https://edge.forgecdn.net/Pack.zip'],
            ]]),
            'api.curseforge.com/v1/mods' => Http::response(['data' => [['id' => 11, 'classId' => 12, 'name' => 'Pack']]]),
        ]);

        $files = $this->source()->dependencyFiles([['project_id' => 10, 'file_id' => 20], ['project_id' => 11, 'file_id' => 21]]);

        self::assertFalse($files['10/20']->isClientOnlyContent());
        self::assertTrue($files['11/21']->isClientOnlyContent());
        // Only the non-JAR file's project is looked up.
        Http::assertSent(static fn ($request): bool => str_ends_with($request->url(), '/v1/mods') && $request['modIds'] === [11]);
        Http::assertSentCount(2);
    }

    public function test_an_unavailable_file_is_not_retried_and_rate_limiting_stops_further_url_requests(): void
    {
        Http::preventStrayRequests();
        $metadata = ['modId' => 10, 'fileName' => 'mod.jar', 'hashes' => [['algo' => 1, 'value' => str_repeat('a', 40)]]];
        Http::fake([
            'api.curseforge.com/v1/mods/files' => Http::response(['data' => [
                ['id' => 20, 'isAvailable' => false, 'downloadUrl' => 'https://edge.forgecdn.net/old.jar'] + $metadata,
                ['id' => 21] + $metadata,
                ['id' => 22] + $metadata,
            ]]),
            'api.curseforge.com/v1/mods' => Http::response(['data' => []]),
            'api.curseforge.com/v1/mods/10/files/*/download-url' => Http::response([], 429),
        ]);
        $files = $this->source()->dependencyFiles([
            ['project_id' => 10, 'file_id' => 20], ['project_id' => 10, 'file_id' => 21], ['project_id' => 10, 'file_id' => 22],
        ]);

        self::assertSame('file_unavailable', $files['10/20']->reason);
        self::assertNull($files['10/20']->url);
        self::assertFalse($files['10/20']->canUpload());
        self::assertSame('api_rate_limited', $files['10/21']->reason);
        self::assertSame('api_rate_limited', $files['10/22']->reason);
        Http::assertSentCount(3);
    }

    public function test_a_rate_limited_project_lookup_is_not_mislabelled_as_a_distribution_block(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.curseforge.com/v1/mods/10/files/20' => Http::response(['data' => [
                'id' => 20, 'modId' => 10, 'fileName' => 'mod.jar', 'downloadUrl' => null,
                'hashes' => [['algo' => 1, 'value' => str_repeat('a', 40)]],
            ]]),
            'api.curseforge.com/v1/mods' => Http::response([], 429),
        ]);

        $file = $this->source()->getInstallFile(10, 20);
        self::assertSame('api_rate_limited', $file->pendingReason());
        self::assertFalse($file->canUpload());
        Http::assertSentCount(2);
    }

    #[DataProvider('invalidProjectResponses')]
    public function test_invalid_single_project_response_does_not_become_cached_metadata(array $payload): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.curseforge.com/v1/mods/123' => Http::response($payload)]);
        $cache = new LaravelCacheRepository(new ArrayStore());
        $source = $this->source($cache);

        self::assertNull($source->getProject('123'));
        self::assertSame(
            ['data' => null, 'pending' => false, 'retry_delayed' => true],
            $source->peekProject('123', dispatchOnMiss: false),
        );
        $spec = new SourceFetchSpec('curseforge', 'project', ['project_id' => '123']);
        self::assertNull($cache->get($spec->cacheKey()));
        Http::assertSentCount(1);
    }

    public static function invalidProjectResponses(): iterable
    {
        yield 'error envelope' => [['error' => 'temporarily unavailable']];
        yield 'missing ID' => [['data' => ['name' => 'Incomplete']]];
        yield 'wrong project' => [['data' => ['id' => 456, 'name' => 'Other project']]];
    }

    public function test_single_project_lookup_accepts_equivalent_numeric_id(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.curseforge.com/v1/mods/00123' => Http::response([
            'data' => ['id' => 123, 'name' => 'Requested project'],
        ])]);
        $source = $this->source();

        self::assertSame('123', $source->getProject('00123')['project_id'] ?? null);
        self::assertSame('Requested project', $source->peekProject('00123', dispatchOnMiss: false)['data']['title'] ?? null);
        Http::assertSentCount(1);
    }

    /** @return array<string, array{0: mixed}> */
    public static function malformedFingerprintBodies(): array
    {
        return [
            'null data' => [['data' => null]],
            'missing matches' => [['data' => ['exactFingerprints' => []]]],
            'object matches' => [['data' => ['exactMatches' => ['file' => ['id' => 1]]]]],
        ];
    }

    #[DataProvider('malformedFingerprintBodies')]
    public function test_a_malformed_fingerprint_response_is_a_failure_not_an_empty_match(mixed $body): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.curseforge.com/v1/fingerprints' => Http::response($body)]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid CurseForge fingerprint response.');

        $this->source()->fetchSourceData(new SourceFetchSpec('curseforge', 'hashes', ['fingerprints' => [123]]), 10.0);
    }

    public function test_an_empty_fingerprint_match_list_is_a_valid_answer(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.curseforge.com/v1/fingerprints' => Http::response(['data' => ['exactMatches' => []]])]);

        self::assertSame([], $this->source()->fetchSourceData(
            new SourceFetchSpec('curseforge', 'hashes', ['fingerprints' => [123]]),
            10.0,
        ));
    }

    public function test_a_malformed_bulk_file_response_is_a_failure_not_missing_files(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.curseforge.com/v1/mods/files' => Http::response(['data' => ['id' => 1]])]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid CurseForge bulk files response.');

        (new \ReflectionMethod(CurseForgeSource::class, 'getBulkFiles'))->invoke($this->source(), ['1'], 10.0);
    }

    private function source(?LaravelCacheRepository $cache = null, ?PluginBackgroundRunner $runner = null): CurseForgeSource
    {
        $cache ??= new LaravelCacheRepository(new ArrayStore());
        $operations = new InstalledOperationManager($cache, app('config'), runner: $runner);
        $executor = new class implements SourceFetchExecutorInterface
        {
            public CurseForgeSource $source;

            public function fetch(SourceFetchSpec $spec, float $timeoutSeconds): mixed
            {
                return $this->source->fetchSourceData($spec, $timeoutSeconds);
            }

            public function emptyResult(SourceFetchSpec $spec): mixed
            {
                return $this->source->emptySourceData($spec);
            }
        };

        return $executor->source = new CurseForgeSource(new SourceCache($cache, $operations, $executor));
    }

    private function searchSpec(ProjectType $type): SourceFetchSpec
    {
        return new SourceFetchSpec(
            sourceKey: 'curseforge',
            operation: 'search',
            arguments: [
                'params' => [
                    'gameId' => 432,
                    'classId' => 12,
                    'index' => 0,
                    'pageSize' => 20,
                ],
                'project_type' => $type->value,
            ],
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $mods
     * @return array<string, mixed>
     */
    private function searchPayload(array $mods): array
    {
        return [
            'data' => $mods,
            'pagination' => [
                'index' => 0,
                'pageSize' => 20,
                'resultCount' => count($mods),
                'totalCount' => count($mods),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function mod(int $id, string $slug, mixed $allowModDistribution = 'absent', ?int $categoryId = null): array
    {
        $mod = [
            'id' => $id,
            'slug' => $slug,
            'name' => $slug,
            'summary' => $slug,
            'downloadCount' => 1,
            'authors' => [['name' => 'author']],
            'categories' => $categoryId === null ? [] : [['id' => $categoryId]],
        ];

        if ($allowModDistribution !== 'absent') {
            $mod['allowModDistribution'] = $allowModDistribution;
        }

        return $mod;
    }
}
