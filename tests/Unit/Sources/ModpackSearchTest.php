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
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Kazaminosuke\ModManager\Contracts\SourceFetchExecutorInterface;
use Kazaminosuke\ModManager\Enums\ModpackProvider;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Exceptions\DownloadUnavailableException;
use Kazaminosuke\ModManager\Exceptions\ModpackException;
use Kazaminosuke\ModManager\Exceptions\VersionSelectionException;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Services\ModpackCatalog;
use Kazaminosuke\ModManager\Sources\AtlauncherModpackSource;
use Kazaminosuke\ModManager\Sources\CurseForgeSource;
use Kazaminosuke\ModManager\Sources\FtbModpackSource;
use Kazaminosuke\ModManager\Sources\ModrinthSource;
use Kazaminosuke\ModManager\Sources\TechnicModpackSource;
use Kazaminosuke\ModManager\Support\CatalogCompatibilityOverride;
use Kazaminosuke\ModManager\Support\MinecraftVersionResolver;
use Kazaminosuke\ModManager\Support\Modpacks\CurseForgeManifestReader;
use Kazaminosuke\ModManager\Support\Modpacks\ModpackArchive;
use Kazaminosuke\ModManager\Support\SourceCache;
use Kazaminosuke\ModManager\Support\SourceFetchSpec;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ModpackSearchTest extends TestCase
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
                'egg_autodetect_enabled' => false,
                'curseforge_api_key' => 'test-key',
                'debug_timing' => false,
            ],
            'queue' => ['default' => 'sync'],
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
        Facade::clearResolvedInstance('cache');
        CatalogCompatibilityOverride::clear();
        MinecraftVersionResolver::clear();
        Mockery::close();

        parent::tearDown();
    }

    public function test_modrinth_modpack_search_uses_the_modpack_facet_and_not_the_mod_facet(): void
    {
        $executor = new CapturingExecutor();
        $source = new ModrinthSource($this->cache($executor));
        $server = $this->server();
        CatalogCompatibilityOverride::set($server, null, 'fabric');

        $source->searchModpacks($server, 1, 'atm');

        $facets = json_decode($executor->spec->arguments['query']['facets'], true, 512, JSON_THROW_ON_ERROR);
        self::assertContains(['project_type:modpack'], $facets);
        self::assertContains(['versions:1.21.1'], $facets);
        self::assertContains(['categories:fabric'], $facets);
        self::assertSame('atm', $executor->spec->arguments['query']['query']);
        self::assertSame('modpack', $executor->spec->arguments['catalog']);
    }

    #[DataProvider('incompleteModrinthSearchResponses')]
    public function test_modrinth_search_does_not_treat_incomplete_success_as_empty(array $payload): void
    {
        Http::fake(['api.modrinth.com/v2/search*' => Http::response($payload)]);
        $source = new ModrinthSource($this->cache(new CapturingExecutor()));
        $spec = new SourceFetchSpec('modrinth', 'search', ['query' => ['offset' => 20]]);

        $this->expectExceptionMessage('Invalid Modrinth search response.');
        $source->fetchSourceData($spec, 5.0);
    }

    public static function incompleteModrinthSearchResponses(): array
    {
        return [
            'missing hits' => [['total_hits' => 0]],
            'object instead of hits list' => [['hits' => (object) [], 'total_hits' => 0]],
            'missing count' => [['hits' => [['project_id' => 'Example']]]],
        ];
    }

    public function test_modrinth_search_accepts_an_authoritative_empty_result(): void
    {
        Http::fake(['api.modrinth.com/v2/search*' => Http::response(['hits' => [], 'total_hits' => 0])]);
        $source = new ModrinthSource($this->cache(new CapturingExecutor()));
        $spec = new SourceFetchSpec('modrinth', 'search', ['query' => ['offset' => 20]]);

        self::assertSame(['hits' => [], 'total_hits' => 0], $source->fetchSourceData($spec, 5.0));
    }

    public function test_modrinth_rejects_a_different_release_in_the_selected_version_response(): void
    {
        Http::fake([
            'api.modrinth.com/v2/version/requested' => Http::response([
                'id' => 'different',
                'project_id' => 'project',
                'version_number' => '2',
                'files' => [['filename' => 'pack.mrpack', 'url' => 'https://cdn.modrinth.com/pack.mrpack']],
            ]),
        ]);

        $source = new ModrinthSource($this->cache(new CapturingExecutor()));
        self::assertNull($source->modpackDownloadById('project', 'requested'));
    }

    #[TestWith([503])]
    #[TestWith([206])]
    public function test_modrinth_runtime_preview_uses_only_complete_successful_archive_responses(int $status): void
    {
        Cache::swap(new LaravelCacheRepository(new ArrayStore()));
        $temp = tempnam(sys_get_temp_dir(), 'mr-preview');
        try {
            $archive = function (string $loader) use ($temp): string {
                $zip = new \ZipArchive();
                self::assertTrue($zip->open($temp, \ZipArchive::OVERWRITE));
                $zip->addFromString('modrinth.index.json', json_encode([
                    'formatVersion' => 1, 'game' => 'minecraft', 'files' => [],
                    'dependencies' => ['minecraft' => '1.21.1', 'fabric-loader' => $loader],
                ], JSON_THROW_ON_ERROR));
                $zip->close();

                return file_get_contents($temp);
            };
            $url = 'https://cdn.modrinth.com/runtime.mrpack';
            Http::fake([
                'api.modrinth.com/v2/version/selected' => Http::response([
                    'id' => 'selected', 'project_id' => 'project', 'version_number' => '2',
                    'game_versions' => ['1.21.1'], 'loaders' => ['fabric'],
                    'files' => [['filename' => 'runtime.mrpack', 'url' => $url]],
                ]),
                'api.modrinth.com/v2/project/project' => Http::response(['id' => 'project', 'title' => 'Example']),
                $url => Http::sequence()->push($archive('0.14.12'), $status)->push($archive('0.16.0')),
            ]);
            $catalog = new ModpackCatalog(
                new ModrinthSource($this->cache(new CapturingExecutor())),
                new CurseForgeSource($this->cache(new CapturingExecutor())),
                new FtbModpackSource(), new TechnicModpackSource(), new AtlauncherModpackSource(),
            );
            $describe = fn () => $catalog->describe(new Server(), 'modrinth', 'project', 'selected');

            $initial = $describe();
            self::assertNotNull($initial);
            self::assertSame('1.21.1', $initial->minecraftVersion);
            self::assertNull($initial->loaderVersion);
            self::assertSame('0.16.0', $describe()?->loaderVersion);
            self::assertSame('0.16.0', $describe()?->loaderVersion);
            self::assertCount(2, Http::recorded(fn ($request) => $request->url() === $url));
        } finally {
            unlink($temp);
            Facade::clearResolvedInstance('cache');
        }
    }

    #[TestWith([65536, '0.16.0'])]
    #[TestWith([8388608, '0.16.0'])]
    #[TestWith([8388609, null])]
    public function test_modrinth_runtime_preview_checks_eof_without_increasing_the_size_cap(int $targetBytes, ?string $expected): void
    {
        Cache::swap(new LaravelCacheRepository(new ArrayStore()));
        $temp = tempnam(sys_get_temp_dir(), 'mr-preview-size');
        try {
            $createArchive = static function (int $padding) use ($temp): void {
                $zip = new \ZipArchive();
                self::assertTrue($zip->open($temp, \ZipArchive::OVERWRITE));
                $zip->addFromString('modrinth.index.json', json_encode([
                    'formatVersion' => 1, 'game' => 'minecraft', 'files' => [],
                    'dependencies' => ['minecraft' => '1.21.1', 'fabric-loader' => '0.16.0'],
                ], JSON_THROW_ON_ERROR));
                $zip->addFromString('overrides/data.txt', str_repeat('a', $padding));
                self::assertTrue($zip->setCompressionName('overrides/data.txt', \ZipArchive::CM_STORE));
                self::assertTrue($zip->close());
                clearstatcache(true, $temp);
            };
            $createArchive(1);
            $createArchive($targetBytes - filesize($temp) + 1);
            self::assertSame($targetBytes, filesize($temp));

            $body = fopen($temp, 'rb');
            self::assertIsResource($body);
            $url = 'https://cdn.modrinth.com/runtime-size.mrpack';
            Http::fake([
                'api.modrinth.com/v2/version/selected' => Http::response([
                    'id' => 'selected', 'project_id' => 'project', 'version_number' => '2',
                    'game_versions' => ['1.21.1'], 'loaders' => ['fabric'],
                    'files' => [['filename' => 'runtime-size.mrpack', 'url' => $url]],
                ]),
                'api.modrinth.com/v2/project/project' => Http::response(['id' => 'project', 'title' => 'Example']),
                $url => Http::response($body),
            ]);
            $catalog = new ModpackCatalog(
                new ModrinthSource($this->cache(new CapturingExecutor())),
                new CurseForgeSource($this->cache(new CapturingExecutor())),
                new FtbModpackSource(), new TechnicModpackSource(), new AtlauncherModpackSource(),
            );
            $description = $catalog->describe(new Server(), 'modrinth', 'project', 'selected');
            self::assertNotNull($description);
            self::assertSame($expected, $description->loaderVersion);
            self::assertFalse(is_resource($body), 'The response must close on either result.');
            // Either answer is final for this file: the next wizard request
            // does not download up to 8 MiB again.
            self::assertSame($expected, $catalog->describe(new Server(), 'modrinth', 'project', 'selected')?->loaderVersion);
            self::assertCount(1, Http::recorded(fn ($request) => $request->url() === $url));
        } finally {
            if (isset($body) && is_resource($body)) {
                fclose($body);
            }
            unlink($temp);
            Facade::clearResolvedInstance('cache');
        }
    }

    public function test_curseforge_build_is_read_from_a_bounded_range_of_the_client_zip(): void
    {
        $metadata = '{"manifestType":"minecraftModpack","minecraft":{"version":"1.21.1","modLoaders":[{"id":"neoforge-21.1.266","primary":true}]}}';
        $temp = tempnam(sys_get_temp_dir(), 'cf-test');
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($temp, \ZipArchive::OVERWRITE));
        $zip->addFromString('manifest.json', $metadata);
        $zip->addFromString('variables.txt', 'MODLOADER_VERSION=0.18.4');
        $zip->addFromString('overrides/large.bin', str_repeat('x', 2 * 1024 * 1024));
        $zip->setCompressionName('overrides/large.bin', \ZipArchive::CM_STORE);
        $zip->close();
        $bytes = file_get_contents($temp);
        unlink($temp);
        $size = strlen($bytes);
        $url = 'https://mediafilez.forgecdn.net/pack.zip';
        Http::fake([$url => function ($request) use ($bytes, $size) {
            $range = $request->header('Range')[0];
            if ($range === 'bytes=-1048576') {
                $start = $size - 1048576;
                $end = $size - 1;
            } else {
                [$start, $end] = array_map('intval', explode('-', substr($range, 6)));
            }

            return Http::response(substr($bytes, $start, $end - $start + 1), 206, [
                'Content-Range' => "bytes {$start}-{$end}/{$size}",
            ]);
        }]);

        $result = (new CurseForgeManifestReader())->read($url);
        self::assertSame($metadata, $result);
        self::assertSame(['minecraft' => '1.21.1', 'loader' => 'neoforge', 'build' => '21.1.266'], ModpackArchive::curseForgeInstallMetadata($result));
        Http::assertSentCount(2);
        self::assertSame('MODLOADER_VERSION=0.18.4', (new CurseForgeManifestReader())->read($url, 'variables.txt'));
    }

    #[DataProvider('curseForgeMetadataArchives')]
    public function test_curseforge_description_recovers_after_a_temporary_metadata_failure(bool $serverPack): void
    {
        $previousCache = app()->bound('cache') ? Cache::getFacadeRoot() : null;
        Cache::swap(new LaravelCacheRepository(new ArrayStore()));
        $temp = tempnam(sys_get_temp_dir(), 'cf-metadata');
        try {
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($temp, \ZipArchive::OVERWRITE));
            if ($serverPack) {
                $zip->addFromString('variables.txt', "MINECRAFT_VERSION=1.21.1\nMODLOADER=NeoForge\nMODLOADER_VERSION=21.1.266\n");
            } else {
                $zip->addFromString('manifest.json', '{"manifestType":"minecraftModpack","minecraft":{"version":"1.21.1","modLoaders":[{"id":"neoforge-21.1.266","primary":true}]}}');
            }
            $zip->close();
            $bytes = file_get_contents($temp);
            $size = strlen($bytes);
            $url = 'https://edge.forgecdn.net/runtime.zip';
            $available = false;
            $requests = 0;
            Http::fake([
                'api.curseforge.com/v1/mods/10/files/9' => Http::response(['data' => [
                    'id' => 9, 'fileName' => 'runtime.zip', 'downloadUrl' => $url, 'isServerPack' => $serverPack,
                ]]),
                'api.curseforge.com/v1/mods/10/files*' => Http::response(['data' => []]),
                $url => function ($request) use (&$available, &$requests, $bytes, $size) {
                    $requests++;
                    if (!$available) {
                        return Http::response('', 503);
                    }
                    $range = $request->header('Range')[0];
                    [$start, $end] = $range === 'bytes=-1048576'
                        ? [0, $size - 1] : array_map('intval', explode('-', substr($range, 6)));

                    return Http::response(substr($bytes, $start, $end - $start + 1), 206, [
                        'Content-Range' => "bytes {$start}-{$end}/{$size}",
                    ]);
                },
            ]);
            $catalog = new ModpackCatalog(
                new ModrinthSource($this->cache(new CapturingExecutor())),
                new CurseForgeSource($this->cache(new CapturingExecutor())),
                new FtbModpackSource(), new TechnicModpackSource(), new AtlauncherModpackSource(),
            );

            $before = $catalog->describe(new Server(), 'curseforge', '10', '9');
            self::assertNotNull($before);
            self::assertNull($before->loaderVersion);
            self::assertSame(1, $requests, 'Do not immediately retry the same rate-limited or unavailable archive.');
            $available = true;
            $after = $catalog->describe(new Server(), 'curseforge', '10', '9');
            self::assertSame('21.1.266', $after?->loaderVersion);
            $recoveredRequests = $requests;
            self::assertSame('21.1.266', $catalog->describe(new Server(), 'curseforge', '10', '9')?->loaderVersion);
            self::assertSame($recoveredRequests, $requests, 'Recovered metadata should be cached.');
        } finally {
            unlink($temp);
            if ($previousCache !== null) {
                Cache::swap($previousCache);
            } else {
                Facade::clearResolvedInstance('cache');
            }
        }
    }

    public static function curseForgeMetadataArchives(): array
    {
        return ['server archive' => [true], 'client archive' => [false]];
    }

    public function test_curseforge_manifest_probe_does_not_follow_redirects_or_accept_full_responses(): void
    {
        Http::fake([
            'mediafilez.forgecdn.net/redirect.zip' => Http::response('', 302, ['Location' => 'https://example.com/pack.zip']),
            'mediafilez.forgecdn.net/full.zip' => Http::response('zip', 200),
        ]);
        $reader = new CurseForgeManifestReader();
        self::assertNull($reader->read('https://example.com/pack.zip'));
        self::assertNull($reader->read('https://mediafilez.forgecdn.net/redirect.zip'));
        self::assertNull($reader->read('https://mediafilez.forgecdn.net/full.zip'));
        Http::assertSentCount(2);
    }

    #[TestWith(['{"error":"temporarily_unavailable","description":"Please retry"}', null])]
    #[TestWith(['{"project_id":"suggested","title":"Missing canonical ID"}', null])]
    #[TestWith(['{"id":17}', null])]
    #[TestWith(['{"id":"   "}', null])]
    #[TestWith(['{"id":"AABBCCDD","slug":"pack-slug","title":"Pack"}', 'AABBCCDD'])]
    public function test_modrinth_project_lookup_only_caches_a_valid_canonical_id(string $response, ?string $canonicalId): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.modrinth.com/v2/project/pack-slug' => Http::response($response, 200, ['Content-Type' => 'application/json']),
        ]);
        $source = null;
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $executor->shouldReceive('fetch')->once()->andReturnUsing(static function (SourceFetchSpec $spec, float $timeout) use (&$source) {
            return $source->fetchSourceData($spec, $timeout);
        });
        $executor->shouldReceive('emptyResult')->andReturn(null);
        $source = new ModrinthSource($this->cache($executor));

        $project = $source->getProject('pack-slug');
        $cached = $source->peekProject('pack-slug', dispatchOnMiss: false);
        if ($canonicalId === null) {
            self::assertNull($project);
            self::assertNull($cached['data']);
            self::assertTrue($cached['retry_delayed']);
        } else {
            self::assertSame($canonicalId, $project['project_id'] ?? null);
            self::assertSame($project, $cached['data']);
            self::assertFalse($cached['retry_delayed']);
        }
        Http::assertSentCount(1);
    }

    #[TestWith(['{"status":"success","packs":{}}', true])]
    #[TestWith(['{"status":"success","packs":[]}', false])]
    public function test_ftb_catalog_requires_a_json_array_even_when_no_packs_are_present(string $body, bool $error): void
    {
        app()->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Http::preventStrayRequests();
        Http::fake([
            'api.feed-the-beast.com/v1/modpacks/public/modpack/search/*' => Http::response($body, 200, ['Content-Type' => 'application/json']),
        ]);
        $cache = $this->cache(new CapturingExecutor());
        $catalog = new ModpackCatalog(
            new ModrinthSource($cache), new CurseForgeSource($cache),
            new FtbModpackSource(), new TechnicModpackSource(), new AtlauncherModpackSource(),
        );

        $result = $catalog->searchPage(new Server(), ModpackProvider::Ftb, 'demo', 1);

        self::assertSame($error, $result['error']);
        self::assertSame([], $result['hits']);
        Http::assertSentCount(1);
    }

    #[TestWith([503, [], true, false, 2])]
    #[TestWith([502, [], false, true, 2])]
    #[TestWith([429, ['Retry-After' => '30'], false, true, 1])]
    #[TestWith([503, ['Retry-After' => '30'], false, true, 1])]
    #[TestWith([404, [], false, true, 1])]
    public function test_ftb_retries_a_temporary_search_failure_only_once(
        int $status,
        array $headers,
        bool $recovers,
        bool $error,
        int $requests,
    ): void {
        app()->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Http::preventStrayRequests();
        $url = 'https://api.feed-the-beast.com/v1/modpacks/public/modpack/search/8?term=demo';
        Http::fake([
            $url => Http::sequence()
                ->push([], $status, $headers)
                ->push($recovers ? ['packs' => []] : [], $recovers ? 200 : 503),
        ]);
        $cache = $this->cache(new CapturingExecutor());
        $catalog = new ModpackCatalog(
            new ModrinthSource($cache), new CurseForgeSource($cache),
            new FtbModpackSource(), new TechnicModpackSource(), new AtlauncherModpackSource(),
        );

        $result = $catalog->searchPage(new Server(), ModpackProvider::Ftb, 'demo', 1);

        self::assertSame($error, $result['error']);
        self::assertSame([], $result['hits']);
        Http::assertSentCount($requests);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_ftb_catalog_keeps_successful_results_during_summary_cache_outage(bool $rejectRead): void
    {
        $store = new class($rejectRead) extends ArrayStore
        {
            public function __construct(private readonly bool $rejectRead)
            {
                parent::__construct();
            }

            public function many(array $keys)
            {
                if ($this->rejectRead) {
                    throw new \RuntimeException('Summary cache read unavailable');
                }

                return parent::many($keys);
            }

            public function put($key, $value, $seconds)
            {
                if (!$this->rejectRead && $key === 'mod-manager:ftb-summary:v2:6') {
                    throw new \RuntimeException('Summary cache write unavailable');
                }

                return parent::put($key, $value, $seconds);
            }
        };
        Cache::swap(new LaravelCacheRepository($store));
        app()->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Http::preventStrayRequests();
        $prefix = 'https://api.feed-the-beast.com/v1/modpacks/public/modpack/';
        $pack = fn (int $id) => ['status' => 'success', 'id' => $id, 'name' => "Pack $id", 'versions' => [
            ['id' => 1, 'name' => '1.0', 'released' => 1, 'private' => false, 'targets' => []],
        ]];
        Http::fake([
            $prefix.'search/*' => Http::response(['status' => 'success', 'packs' => [6, 5]]),
            $prefix.'5' => Http::response($pack(5)),
            $prefix.'6' => Http::response($pack(6)),
        ]);
        $cache = $this->cache(new CapturingExecutor());
        $catalog = new ModpackCatalog(
            new ModrinthSource($cache), new CurseForgeSource($cache),
            new FtbModpackSource(), new TechnicModpackSource(), new AtlauncherModpackSource(),
        );

        $results = $catalog->searchPage(new Server(), ModpackProvider::Ftb, 'demo', 1);

        self::assertFalse($results['error']);
        self::assertSame(['6', '5'], array_column($results['hits'], 'project_id'));
        Http::assertSentCount(3);
        self::assertSame($pack(5), Cache::get('mod-manager:ftb-summary:v2:5'));
    }

    public function test_ftb_catalog_search_batches_summary_reads_and_preserves_result_order(): void
    {
        $repository = new class(new ArrayStore()) extends LaravelCacheRepository
        {
            public array $reads = [];

            public function get($key, $default = null): mixed
            {
                $this->reads[] = 'get';

                return parent::get($key, $default);
            }

            public function many(array $keys)
            {
                $this->reads[] = $keys;

                return parent::many($keys);
            }
        };
        Cache::swap($repository);
        Http::preventStrayRequests();
        $prefix = 'https://api.feed-the-beast.com/v1/modpacks/public/modpack/';
        $pack = fn (int $id) => ['status' => 'success', 'id' => $id, 'name' => "Pack $id", 'versions' => [
            ['id' => 1, 'name' => '1.0', 'released' => 1, 'private' => false, 'targets' => []],
        ]];
        Http::fake([
            $prefix.'search/*' => Http::response(['status' => 'success', 'packs' => [6, 5, 6]]),
            $prefix.'5' => Http::response($pack(5)),
            $prefix.'6' => Http::response($pack(6)),
        ]);
        $repository->put('mod-manager:ftb-summary:v2:5', $pack(5), 60);
        $cache = $this->cache(new CapturingExecutor());
        $catalog = new ModpackCatalog(
            new ModrinthSource($cache), new CurseForgeSource($cache),
            new FtbModpackSource(), new TechnicModpackSource(), new AtlauncherModpackSource(),
        );

        for ($pass = 0; $pass < 2; $pass++) {
            $results = $catalog->searchPage(new Server(), ModpackProvider::Ftb, 'demo', 1);
            self::assertFalse($results['error']);
            self::assertSame(['6', '5'], array_column($results['hits'], 'project_id'));
        }

        $keys = ['mod-manager:ftb-summary:v2:6', 'mod-manager:ftb-summary:v2:5'];
        self::assertSame([$keys, $keys], $repository->reads);
        Http::assertSentCount(3); // Two searches; only the uncached pack needed its detail request.
    }

    public function test_curseforge_modpack_search_uses_the_modpack_class(): void
    {
        $executor = new CapturingExecutor();
        $source = new CurseForgeSource($this->cache($executor));
        $server = $this->server();
        CatalogCompatibilityOverride::set($server, null, 'fabric');

        $source->searchModpacks($server, 1, 'atm');

        self::assertSame(CurseForgeSource::CLASS_ID_MODPACK, $executor->spec->arguments['params']['classId']);
        self::assertSame(432, $executor->spec->arguments['params']['gameId']);
        self::assertSame('atm', $executor->spec->arguments['params']['searchFilter']);
        self::assertSame('1.21.1', $executor->spec->arguments['params']['gameVersion']);
        self::assertSame(4, $executor->spec->arguments['params']['modLoaderType']);
    }

    public function test_catalog_search_batches_curseforge_title_hints_without_reordering_hits(): void
    {
        $hits = [
            ['project_id' => '10', 'title' => 'Old title'],
            ['project_id' => '20', 'title' => 'Another pack'],
            ['project_id' => '10', 'title' => 'Current title'],
            ['project_id' => '30'],
        ];
        $cache = $this->cache(new CapturingExecutor(['hits' => $hits, 'total_hits' => 4]));
        $catalog = new ModpackCatalog(
            new ModrinthSource($cache),
            new CurseForgeSource($cache),
            new FtbModpackSource(), new TechnicModpackSource(), new AtlauncherModpackSource(),
        );
        Cache::swap(new LaravelCacheRepository(new ArrayStore()));
        Cache::shouldReceive('putMany')->once()->with([
            'mod-manager:cf-title:10' => 'Current title',
            'mod-manager:cf-title:20' => 'Another pack',
        ], 600)->andReturn(false);
        Cache::shouldReceive('put')->never();

        $result = $catalog->searchPage(new Server(), ModpackProvider::CurseForge, '', 1);

        self::assertFalse($result['error']);
        self::assertSame(4, $result['total_hits']);
        self::assertSame(['Old title', 'Another pack', 'Current title', ''], array_column($result['hits'], 'title'));
    }

    public function test_catalog_search_survives_an_advisory_curseforge_title_cache_write_failure(): void
    {
        $executor = new CapturingExecutor(['hits' => [['project_id' => '10', 'title' => 'Pack']], 'total_hits' => 1]);
        $cache = $this->cache($executor);
        $catalog = new ModpackCatalog(
            new ModrinthSource($cache),
            new CurseForgeSource($cache),
            new FtbModpackSource(), new TechnicModpackSource(), new AtlauncherModpackSource(),
        );
        Cache::swap(new LaravelCacheRepository(new ArrayStore()));
        Cache::shouldReceive('putMany')->once()->with(['mod-manager:cf-title:10' => 'Pack'], 600)
            ->andThrow(new \RuntimeException('Temporary advisory cache outage'));

        $result = $catalog->searchPage(new Server(), ModpackProvider::CurseForge, '', 1);
        self::assertFalse($result['error']);
        self::assertSame(1, $result['total_hits']);
        self::assertSame('Pack', $result['hits'][0]['title']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_catalog_describe_falls_back_when_the_advisory_curseforge_title_cache_read_fails(bool $hasPeekedTitle): void
    {
        app()->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        $source = $this->createMock(CurseForgeSource::class);
        $source->method('isConfigured')->willReturn(true);
        $source->expects(self::once())->method('modpackDownloadById')->with('10', '9')->willReturn([
            'version_id' => '9', 'server_pack' => false, 'url' => 'https://edge.forgecdn.net/release.zip',
            'filename' => 'release.zip', 'has_server_pack' => false, 'artifact_id' => '9',
            'minecraft' => '1.21.1', 'loader' => 'neoforge',
        ]);
        $source->expects(self::once())->method('peekProject')->with('10', false)
            ->willReturn(['data' => $hasPeekedTitle ? ['title' => 'Pack'] : null]);
        Cache::swap(new LaravelCacheRepository(new ArrayStore()));
        Cache::shouldReceive('get')->once()->with('mod-manager:cf-title:10')
            ->andThrow(new \RuntimeException('Temporary advisory cache outage'));
        $catalog = new ModpackCatalog(
            new ModrinthSource($this->cache(new CapturingExecutor())),
            $source,
            new FtbModpackSource(), new TechnicModpackSource(), new AtlauncherModpackSource(),
        );

        $descriptor = $catalog->describe(new Server(), 'curseforge', '10', '9');
        self::assertNotNull($descriptor);
        self::assertSame($hasPeekedTitle ? 'Pack' : '10', $descriptor->title);
        self::assertSame('9', $descriptor->versionId);
        self::assertSame('release.zip', $descriptor->filename);
        self::assertSame('1.21.1', $descriptor->minecraftVersion);
    }

    public function test_wizard_catalog_passes_filters_and_page_to_the_selected_provider(): void
    {
        $executor = new CapturingExecutor(['hits' => [['project_id' => '10', 'title' => 'Pack']], 'total_hits' => 40]);
        $cache = $this->cache($executor);
        $catalog = new ModpackCatalog(
            new ModrinthSource($cache),
            new CurseForgeSource($cache),
            new FtbModpackSource(),
            new TechnicModpackSource(),
            new AtlauncherModpackSource(),
        );

        $result = $catalog->searchPage(new Server(), ModpackProvider::CurseForge, '', 2, '1.21.1', 'neoforge');
        self::assertSame('curseforge:10', $result['hits'][0]['key']);
        self::assertSame('CurseForge', $result['hits'][0]['source']);
        self::assertSame(40, $result['total_hits']);
        self::assertSame('1.21.1', $executor->spec->arguments['params']['gameVersion']);
        self::assertSame(6, $executor->spec->arguments['params']['modLoaderType']);
        self::assertSame(20, $executor->spec->arguments['params']['index']);

        $catalog->searchPage(new Server(), ModpackProvider::Modrinth, 'sky', 2, '1.20.1', 'fabric');
        $query = $executor->spec->arguments['query'];
        self::assertSame('sky', $query['query']);
        self::assertSame(20, $query['offset']);
        self::assertSame(
            [['project_type:modpack'], ['versions:1.20.1'], ['categories:fabric']],
            json_decode($query['facets'], true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function test_curseforge_latest_pack_rejects_a_malformed_file_list(): void
    {
        Http::fake([
            'api.curseforge.com/v1/mods/10/files*' => Http::response('{"data":{}}', 200, ['Content-Type' => 'application/json']),
        ]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid CurseForge file list response.');

        $server = $this->server();
        CatalogCompatibilityOverride::set($server, null, 'fabric');

        (new CurseForgeSource($this->cache(new CapturingExecutor())))
            ->latestModpackDownload($server, '10');
    }

    public function test_curseforge_latest_pack_accepts_an_empty_file_list(): void
    {
        Http::fake([
            'api.curseforge.com/v1/mods/10/files*' => Http::response(['data' => []]),
        ]);

        $server = $this->server();
        CatalogCompatibilityOverride::set($server, null, 'fabric');

        self::assertNull((new CurseForgeSource($this->cache(new CapturingExecutor())))
            ->latestModpackDownload($server, '10'));
    }

    public function test_curseforge_server_pack_is_downloaded_instead_of_the_client_zip(): void
    {
        Http::fake([
            'api.curseforge.com/v1/mods/10/files/9' => Http::response(['data' => [
                'id' => 9,
                'fileName' => 'server.zip',
                'displayName' => 'Server',
                'downloadUrl' => 'https://edge.forgecdn.net/server.zip',
                'isServerPack' => true,
            ]]),
            'api.curseforge.com/v1/mods/10/files*' => Http::response(['data' => [[
                'id' => 5,
                'fileName' => 'client.zip',
                'displayName' => 'Client',
                'fileDate' => '2026-02-01T00:00:00Z',
                'downloadUrl' => 'https://edge.forgecdn.net/client.zip',
                'serverPackFileId' => 9,
            ]]]),
        ]);

        $server = $this->server();
        CatalogCompatibilityOverride::set($server, null, 'fabric');

        $download = (new CurseForgeSource($this->cache(new CapturingExecutor())))
            ->latestModpackDownload($server, '10');

        self::assertSame('https://edge.forgecdn.net/server.zip', $download['url']);
        self::assertSame('server.zip', $download['filename']);
        self::assertSame('5', $download['version_id']);
        self::assertSame('9', $download['artifact_id']);
        self::assertTrue($download['server_pack']);
    }

    #[DataProvider('curseForgeLinkedServerPackListings')]
    public function test_curseforge_latest_reuses_a_complete_linked_server_file_from_the_fresh_list(?array $listedFields, int $requestCount): void
    {
        $release = [
            'id' => 5,
            'modId' => 10,
            'fileName' => 'client.zip',
            'displayName' => 'Client Release',
            'gameVersions' => ['Fabric', '1.21.1'],
            'downloadUrl' => 'https://edge.forgecdn.net/client.zip',
            'serverPackFileId' => 9,
        ];
        $linked = [
            'id' => 9,
            'modId' => 10,
            'parentProjectFileId' => 5,
            'isServerPack' => true,
            'isAvailable' => true,
            'fileName' => 'server.zip',
            'downloadUrl' => 'https://edge.forgecdn.net/server.zip',
        ];
        // A valid secondary match must not gain precedence over the explicit serverPackFileId.
        $other = array_replace($linked, ['id' => 8, 'downloadUrl' => 'https://edge.forgecdn.net/other.zip']);
        $files = [$release, $other];
        if ($listedFields !== null) {
            $files[] = array_replace($linked, $listedFields);
        }

        Http::preventStrayRequests();
        Http::fake([
            'api.curseforge.com/v1/mods/10/files?*' => Http::response(['data' => $files]),
            'api.curseforge.com/v1/mods/10/files/9' => Http::response(['data' => $linked]),
        ]);

        $server = $this->server();
        CatalogCompatibilityOverride::set($server, '1.21.1', 'fabric');
        $catalog = new ModpackCatalog(
            new ModrinthSource($this->cache(new CapturingExecutor())),
            new CurseForgeSource($this->cache(new CapturingExecutor())),
            new FtbModpackSource(), new TechnicModpackSource(), new AtlauncherModpackSource(),
        );

        $download = $catalog->latestFile($server, 'curseforge', '10');

        self::assertSame('5', $download['version_id']);
        self::assertSame('9', $download['artifact_id']);
        self::assertSame('https://edge.forgecdn.net/server.zip', $download['url']);
        self::assertSame('https://edge.forgecdn.net/client.zip', $download['manifest_url']);
        self::assertSame('1.21.1', $download['minecraft']);
        self::assertSame('fabric', $download['loader']);
        self::assertTrue($download['server_pack']);
        Http::assertSentCount($requestCount);
    }

    public static function curseForgeLinkedServerPackListings(): array
    {
        return [
            'complete listed file' => [[], 1],
            'file absent from filtered list' => [null, 2],
            'listed URL missing' => [['downloadUrl' => null], 2],
            'listed file is not available' => [['isAvailable' => false], 2],
            'project disagrees' => [['modId' => 11], 2],
            'parent release disagrees' => [['parentProjectFileId' => 6], 2],
        ];
    }

    public function test_selected_curseforge_release_matches_only_its_own_additional_server_zip(): void
    {
        $release = [
            'id' => 9620701,
            'modId' => 925200,
            'fileName' => 'ATM10-8.6.zip',
            'gameVersions' => ['NeoForge', '1.21.1'],
            'downloadUrl' => 'https://edge.forgecdn.net/client.zip',
        ];
        $additional = [
            'id' => 9620727,
            'modId' => 925200,
            'fileName' => 'ServerFiles-8.6.zip',
            'parentProjectFileId' => 9620701,
            'isServerPack' => true,
            'downloadUrl' => 'https://edge.forgecdn.net/server.zip',
        ];
        Http::fake([
            'api.curseforge.com/v1/mods/925200/files/9620701' => Http::response(['data' => $release]),
            'api.curseforge.com/v1/mods/925200/files?*' => Http::response(['data' => [
                array_replace($additional, ['id' => 9620728, 'parentProjectFileId' => 8]),
                array_replace($additional, ['id' => 9620729, 'isServerPack' => false]),
                $additional,
                $release,
            ]]),
        ]);
        $source = new CurseForgeSource($this->cache(new CapturingExecutor()));
        $download = $source->modpackDownloadById('925200', '9620701');

        self::assertSame('9620701', $download['version_id']);
        self::assertSame('9620727', $download['artifact_id']);
        self::assertSame('https://edge.forgecdn.net/server.zip', $download['url']);
        self::assertSame('1.21.1', $download['minecraft']);
        self::assertSame('neoforge', $download['loader']);
        self::assertSame(['9620701'], array_column($source->listModpackVersions('925200'), 'id'));
    }

    public function test_unavailable_server_zip_preserves_its_parent_release_and_distribution_rules(): void
    {
        $client = [
            'id' => 5,
            'fileName' => 'client.zip',
            'downloadUrl' => 'https://edge.forgecdn.net/client.zip',
            'serverPackFileId' => 9,
        ];
        Http::fake([
            'api.curseforge.com/v1/mods/10/files/5' => Http::response(['data' => $client]),
            'api.curseforge.com/v1/mods/10/files/9' => Http::response([], 404),
            'api.curseforge.com/v1/mods/10/files/6' => Http::response(['data' => array_replace($client, [
                'id' => 6,
                'downloadUrl' => 'https://127.0.0.1/client.zip',
            ])]),
            'api.curseforge.com/v1/mods/10/files?*' => Http::response(['data' => []]),
        ]);
        $source = new CurseForgeSource($this->cache(new CapturingExecutor()));
        $download = $source->modpackDownloadById('10', '5');

        self::assertSame('5', $download['version_id']);
        self::assertSame('5', $download['artifact_id']);
        self::assertSame('https://edge.forgecdn.net/client.zip', $download['url']);
        self::assertTrue($download['has_server_pack']);
        self::assertFalse($download['server_pack']);
        self::assertNull($source->modpackDownloadById('10', '6'));
    }

    #[DataProvider('curseForgeAlternateFiles')]
    public function test_curseforge_alternate_file_is_used_only_for_a_matching_server_pack(array $alternate, bool $serverPack): void
    {
        $clientUrl = 'https://edge.forgecdn.net/client.zip';
        $serverUrl = 'https://edge.forgecdn.net/server.zip';
        $release = [
            'id' => 5, 'modId' => 10, 'fileName' => 'client.zip', 'downloadUrl' => $clientUrl, 'alternateFileId' => 9,
        ];
        Http::fake([
            'api.curseforge.com/v1/mods/10/files/5' => Http::response(['data' => $release]),
            'api.curseforge.com/v1/mods/10/files/9' => Http::response(['data' => [
                ...$alternate, 'id' => 9, 'fileName' => 'server.zip', 'downloadUrl' => $serverUrl,
            ]]),
            'api.curseforge.com/v1/mods/10/files?*' => Http::response(['data' => [$release]]),
        ]);
        $source = new CurseForgeSource($this->cache(new CapturingExecutor()));
        $server = $this->server();
        CatalogCompatibilityOverride::set($server, '1.21.1', 'fabric');

        foreach ([$source->modpackDownloadById('10', '5'), $source->latestModpackDownload($server, '10')] as $download) {
            self::assertSame('5', $download['version_id']);
            self::assertSame($serverPack ? '9' : '5', $download['artifact_id']);
            self::assertSame($serverPack ? $serverUrl : $clientUrl, $download['url']);
            self::assertSame($serverPack, $download['server_pack']);
            self::assertSame($serverPack, $download['has_server_pack']);
            self::assertSame($clientUrl, $download['manifest_url']);
        }
    }

    public static function curseForgeAlternateFiles(): array
    {
        return [
            'explicit server pack' => [['modId' => 10, 'isServerPack' => true], true],
            'client pack' => [['modId' => 10, 'isServerPack' => false], false],
            'different project' => [['modId' => 11, 'isServerPack' => true], false],
            'different release' => [['modId' => 10, 'isServerPack' => true, 'parentProjectFileId' => 8], false],
        ];
    }

    public function test_only_an_official_download_url_can_supply_a_missing_server_pack_url(): void
    {
        Http::fake([
            'api.curseforge.com/v1/mods/10/files/5' => Http::response(['data' => [
                'id' => 5,
                'fileName' => 'client.zip',
                'downloadUrl' => 'https://edge.forgecdn.net/client.zip',
                'serverPackFileId' => 9,
            ]]),
            'api.curseforge.com/v1/mods/10/files/9' => Http::response(['data' => [
                'id' => 9,
                'fileName' => 'server.zip',
                'isServerPack' => true,
                'parentProjectFileId' => 5,
            ]]),
            'api.curseforge.com/v1/mods/10/files/9/download-url' => Http::sequence()
                ->push(['data' => 'https://edge.forgecdn.net/server.zip'])
                ->push([], 403),
            'api.curseforge.com/v1/mods/10/files?*' => Http::response(['data' => []]),
        ]);
        $source = new CurseForgeSource($this->cache(new CapturingExecutor()));

        self::assertSame('https://edge.forgecdn.net/server.zip', $source->modpackDownloadById('10', '5')['url']);
        $fallback = $source->modpackDownloadById('10', '5');
        self::assertTrue($fallback['has_server_pack']);
        self::assertFalse($fallback['server_pack']);
        self::assertSame('https://edge.forgecdn.net/client.zip', $fallback['url']);
    }

    public function test_missing_curseforge_download_url_is_a_distribution_block(): void
    {
        Http::fake([
            'api.curseforge.com/v1/mods/10/files*' => Http::response(['data' => [[
                'id' => 4,
                'fileName' => 'hidden.jar',
                'displayName' => 'Hidden',
                'downloadUrl' => null,
            ]]]),
        ]);

        $versions = (new CurseForgeSource($this->cache(new CapturingExecutor())))
            ->fetchSourceData(new SourceFetchSpec('curseforge', 'versions', [
                'project_id' => '10',
                'params' => [],
                'project_type' => ProjectType::Mod->value,
            ]), 2.0);

        self::assertSame([], $versions[0]['files']);
        self::assertSame(DownloadUnavailableException::DISTRIBUTION, $versions[0]['download_unavailable']);
    }

    public function test_modpack_search_preserves_api_versions_and_loaders_without_guessing(): void
    {
        Http::fake([
            'api.modrinth.com/v2/search*' => Http::response([
                'hits' => [[
                    'project_id' => 'fo-pack',
                    'slug' => 'fabulously-optimized',
                    'title' => 'Fabulously Optimized',
                    'description' => 'Fast performance modpack',
                    'author' => 'robotkoer',
                    'downloads' => 5000000,
                    'date_modified' => '2026-11-20T00:00:00Z',
                    'versions' => ['1.20.1', '1.21.4', '24w14a', '1.21.1'],
                    'display_categories' => ['fabric', 'quilt', 'optimization'],
                    'categories' => ['fabric', 'optimization'],
                ]],
                'total_hits' => 1,
            ]),
            'api.curseforge.com/v1/mods/search*' => Http::response([
                'data' => [[
                    'id' => 925200,
                    'slug' => 'atm10',
                    'name' => 'All the Mods 10',
                    'summary' => 'Kitchen sink pack',
                    'authors' => [['name' => 'ATMTeam']],
                    'downloadCount' => 1200000,
                    'dateModified' => '2026-11-19T00:00:00Z',
                    'latestFilesIndexes' => [
                        ['gameVersion' => '1.21.1', 'modLoader' => 6],
                        ['gameVersion' => '1.20.1', 'modLoader' => 1],
                    ],
                ]],
                'pagination' => ['totalCount' => 1],
            ]),
            'api.technicpack.net/search*' => Http::response([
                'modpacks' => [[
                    'slug' => 'tekkit-2',
                    'name' => 'Tekkit 2',
                    'iconUrl' => 'https://cdn.technicpack.net/icon.png',
                ]],
            ]),
        ]);

        $container = Container::getInstance();
        $cacheRepo = new LaravelCacheRepository(new ArrayStore());
        $container->instance('cache', $cacheRepo);

        $executor = new class implements SourceFetchExecutorInterface
        {
            public ?ModrinthSource $modrinth = null;

            public ?CurseForgeSource $curseForge = null;

            public function fetch(SourceFetchSpec $spec, float $timeoutSeconds): mixed
            {
                return $spec->sourceKey === 'modrinth'
                    ? $this->modrinth?->fetchSourceData($spec, $timeoutSeconds)
                    : $this->curseForge?->fetchSourceData($spec, $timeoutSeconds);
            }

            public function emptyResult(SourceFetchSpec $spec): mixed
            {
                return ['hits' => [], 'total_hits' => 0];
            }
        };
        $sourceCache = new SourceCache($cacheRepo, new InstalledOperationManager($cacheRepo, app('config')), $executor);

        $modrinth = new ModrinthSource($sourceCache);
        $curseForge = new CurseForgeSource($sourceCache);
        $executor->modrinth = $modrinth;
        $executor->curseForge = $curseForge;

        $catalog = new ModpackCatalog(
            $modrinth,
            $curseForge,
            new FtbModpackSource(),
            new TechnicModpackSource(),
            new AtlauncherModpackSource(),
        );

        $modrinthPage = $catalog->searchPage(new Server(), ModpackProvider::Modrinth, 'fabulously', 1);
        self::assertCount(1, $modrinthPage['hits']);
        self::assertSame(['1.21.4', '1.21.1', '1.20.1'], $modrinthPage['hits'][0]['minecraft_versions']);
        self::assertSame(['fabric', 'quilt'], $modrinthPage['hits'][0]['loaders']);

        $curseForgePage = $catalog->searchPage(new Server(), ModpackProvider::CurseForge, 'atm', 1);
        self::assertCount(1, $curseForgePage['hits']);
        self::assertSame(['1.21.1', '1.20.1'], $curseForgePage['hits'][0]['minecraft_versions']);
        self::assertSame(['neoforge', 'forge'], $curseForgePage['hits'][0]['loaders']);

        $technicPage = $catalog->searchPage(new Server(), ModpackProvider::Technic, 'tekkit', 1);
        self::assertCount(1, $technicPage['hits']);
        self::assertSame([], $technicPage['hits'][0]['minecraft_versions']);
        self::assertSame([], $technicPage['hits'][0]['loaders']);
    }

    public function test_technic_version_selector_skips_solder_metadata_needed_only_for_planning(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.technicpack.net/modpack/tekkit-legends*' => Http::response([
                'name' => 'tekkit-legends', 'minecraft' => '1.4.7', 'version' => '1.1.1',
                'solder' => 'https://solder.technicpack.net/api/',
                'serverPackUrl' => 'https://servers.technicpack.net/Technic/servers/tekkit-legends/Tekkit_Legends_Server_v1.1.1.zip',
            ]),
            'solder.technicpack.net/api/modpack/tekkit-legends/1.1.1' => Http::response(['minecraft' => '1.7.10']),
        ]);
        $cache = $this->cache(new CapturingExecutor());
        $catalog = new ModpackCatalog(
            new ModrinthSource($cache), new CurseForgeSource($cache),
            new FtbModpackSource(), new TechnicModpackSource(), new AtlauncherModpackSource(),
        );

        $versions = $catalog->versionList('technic:tekkit-legends');
        self::assertSame(['1.1.1'], array_column($versions, 'id'));
        self::assertSame(['1.1.1'], array_column($versions, 'label'));
        Http::assertSentCount(1);

        self::assertSame($versions, $catalog->versionList('technic:tekkit-legends', refresh: true));
        Http::assertSentCount(2);
        $plan = $catalog->describe(new Server(), 'technic', 'tekkit-legends', '1.1.1');
        self::assertSame('1.7.10', $plan?->minecraftVersion);
        self::assertSame(['MODPACK_VERSION' => '1.1.1'], $plan?->variables);
        Http::assertSentCount(4);
    }

    #[TestWith(['{}'])]
    #[TestWith(['{"name":true}'])]
    #[TestWith(['{"name":"  "}'])]
    public function test_technic_version_selector_distinguishes_invalid_details_from_a_missing_pack(string $invalidBody): void
    {
        $handler = $this->createMock(ExceptionHandler::class);
        $handler->expects(self::once())->method('report')->with(self::isInstanceOf(ModpackException::class));
        Container::getInstance()->instance(ExceptionHandler::class, $handler);
        Http::preventStrayRequests();
        Http::fakeSequence('api.technicpack.net/modpack/tekkit-legends*')
            ->push(['error' => 'Modpack does not exist'], 404)
            ->push($invalidBody, 200, ['Content-Type' => 'application/json'])
            ->push(['name' => 'tekkit-legends', 'version' => '1.1.1']);
        $cache = $this->cache(new CapturingExecutor());
        $catalog = new ModpackCatalog(
            new ModrinthSource($cache), new CurseForgeSource($cache),
            new FtbModpackSource(), new TechnicModpackSource(), new AtlauncherModpackSource(),
        );

        self::assertSame([], $catalog->versionList('technic:tekkit-legends'));
        try {
            $catalog->versionList('technic:tekkit-legends', refresh: true);
            self::fail('An invalid Technic response was accepted as a valid version result.');
        } catch (VersionSelectionException $exception) {
            self::assertSame(VersionSelectionException::UNAVAILABLE, $exception->reason);
        }

        self::assertSame(['recommended'], array_column($catalog->versionList('technic:tekkit-legends', refresh: true), 'id'));
        Http::assertSentCount(3);
    }

    public function test_technic_search_keeps_the_first_hit_for_each_slug(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.technicpack.net/search*' => Http::response(['modpacks' => [
            ['slug' => 'tekkit-2', 'name' => 'Tekkit 2'],
            ['slug' => ' tekkit-2 ', 'name' => 'Duplicate'],
            ['slug' => 'tekkit-classic', 'name' => 'Tekkit Classic'],
        ]])]);
        $cache = $this->cache(new CapturingExecutor());
        $catalog = new ModpackCatalog(
            new ModrinthSource($cache), new CurseForgeSource($cache),
            new FtbModpackSource(), new TechnicModpackSource(), new AtlauncherModpackSource(),
        );

        $result = $catalog->searchPage(new Server(), ModpackProvider::Technic, 'tekkit', 1);

        self::assertFalse($result['error']);
        self::assertSame(['technic:tekkit-2', 'technic:tekkit-classic'], array_column($result['hits'], 'key'));
        self::assertSame(['Tekkit 2', 'Tekkit Classic'], array_column($result['hits'], 'title'));
        self::assertSame(2, $result['total_hits']);
        Http::assertSentCount(1);
    }

    public function test_technic_search_distinguishes_invalid_responses_from_no_matches(): void
    {
        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldReceive('report')->times(3)->with(Mockery::type(ModpackException::class));
        app()->instance(ExceptionHandler::class, $handler);
        Http::fakeSequence('api.technicpack.net/search*')
            ->push(['error' => 'Service busy'])
            ->push(['modpacks' => (object) []])
            ->push(['modpacks' => null])
            ->push(['modpacks' => []])
            ->push(['modpacks' => [['slug' => 'tekkit-2', 'name' => 'Tekkit 2']]]);
        $catalog = new ModpackCatalog(
            new ModrinthSource($this->cache(new CapturingExecutor())),
            new CurseForgeSource($this->cache(new CapturingExecutor())),
            new FtbModpackSource(), new TechnicModpackSource(), new AtlauncherModpackSource(),
        );

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $page = $catalog->searchPage(new Server(), ModpackProvider::Technic, 'tekkit', 1);
            self::assertTrue($page['error'] ?? false);
            self::assertSame([], $page['hits']);
        }

        $empty = $catalog->searchPage(new Server(), ModpackProvider::Technic, 'tekkit', 1);
        self::assertFalse($empty['error'] ?? false);
        self::assertSame([], $empty['hits']);
        $recovered = $catalog->searchPage(new Server(), ModpackProvider::Technic, 'tekkit', 1);
        self::assertFalse($recovered['error'] ?? false);
        self::assertSame('tekkit-2', $recovered['hits'][0]['project_id']);
    }

    public function test_curseforge_uses_the_official_endpoint_for_a_missing_archive_url(): void
    {
        Http::fake([
            'api.curseforge.com/v1/mods/10/files/9' => Http::response(['data' => [
                'id' => 9,
                'fileName' => 'server.zip',
                'isServerPack' => true,
            ]]),
            'api.curseforge.com/v1/mods/10/files/9/download-url' => Http::sequence()
                ->push(['data' => 'https://edge.forgecdn.net/server.zip'])
                ->push([], 403),
        ]);
        $source = new CurseForgeSource($this->cache(new CapturingExecutor()));

        self::assertSame('https://edge.forgecdn.net/server.zip', $source->modpackDownloadById('10', '9')['url']);
        self::assertNull($source->modpackDownloadById('10', '9'));
    }

    public function test_ftb_latest_action_reads_fresh_versions_instead_of_cached_summary(): void
    {
        $previousCache = app()->bound('cache') ? Cache::getFacadeRoot() : null;
        Cache::swap(new LaravelCacheRepository(new ArrayStore()));
        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldReceive('report')->once()->with(Mockery::type(RequestException::class));
        $handler->shouldReceive('report')->times(3)->with(Mockery::type(ModpackException::class));
        app()->instance(ExceptionHandler::class, $handler);
        try {
            $old = ['id' => 12169, 'name' => '1.0', 'released' => 1700000000];
            $new = ['id' => 12170, 'name' => '1.1', 'released' => 1700000100];
            Http::fake([
                'https://api.feed-the-beast.com/v1/modpacks/public/modpack/18' => Http::sequence()
                    ->push(['id' => 18, 'versions' => [$old]])
                    ->push(['id' => 18, 'versions' => [$old, $new]])
                    ->push([], 503)
                    ->push(['id' => 19, 'versions' => [$new]])
                    ->push(['id' => 18])
                    ->push(['id' => 18, 'versions' => (object) []])
                    ->push(['id' => 18, 'private' => true])
                    ->push(['status' => 'error', 'message' => 'Modpack not found'], 404),
            ]);
            $catalog = new ModpackCatalog(
                new ModrinthSource($this->cache(new CapturingExecutor())),
                new CurseForgeSource($this->cache(new CapturingExecutor())),
                new FtbModpackSource(), new TechnicModpackSource(), new AtlauncherModpackSource(),
            );

            self::assertSame('12169', $catalog->versionList('ftb:18')[0]['id']);
            self::assertSame('12169', $catalog->versionList('ftb:18')[0]['id']);
            Http::assertSentCount(1);
            self::assertSame('12170', $catalog->versionList('ftb:18', refresh: true)[0]['id']);
            self::assertSame('12170', $catalog->versionList('ftb:18')[0]['id']);
            Http::assertSentCount(2);

            for ($attempt = 0; $attempt < 4; $attempt++) {
                try {
                    $catalog->versionList('ftb:18', refresh: true);
                    self::fail('A failed refresh must not turn the old list into the current release selection.');
                } catch (VersionSelectionException $e) {
                    self::assertSame(VersionSelectionException::UNAVAILABLE, $e->reason);
                }
                self::assertSame('12170', $catalog->versionList('ftb:18')[0]['id']);
            }
            Http::assertSentCount(6);
            self::assertSame([], $catalog->versionList('ftb:18', refresh: true));
            self::assertSame([], $catalog->versionList('ftb:18'), 'A confirmed private pack must retire the stale public summary.');
            Http::assertSentCount(8);
        } finally {
            if ($previousCache !== null) {
                Cache::swap($previousCache);
            } else {
                Facade::clearResolvedInstance('cache');
            }
        }
    }

    public function test_ftb_catalog_reports_failed_pack_details_instead_of_no_matches(): void
    {
        Cache::swap(new LaravelCacheRepository(new ArrayStore()));
        try {
            $handler = Mockery::mock(ExceptionHandler::class);
            $handler->shouldReceive('report')->twice()->with(Mockery::type(ModpackException::class));
            app()->instance(ExceptionHandler::class, $handler);
            Http::fake([
                'api.feed-the-beast.com/v1/modpacks/public/modpack/search/*' => Http::sequence()
                    ->push(['status' => 'success', 'packs' => [18]])
                    ->push(['status' => 'success', 'packs' => []])
                    ->push(['status' => 'success']),
                'api.feed-the-beast.com/v1/modpacks/public/modpack/18' => Http::response([], 503),
            ]);
            $catalog = new ModpackCatalog(
                new ModrinthSource($this->cache(new CapturingExecutor())),
                new CurseForgeSource($this->cache(new CapturingExecutor())),
                new FtbModpackSource(), new TechnicModpackSource(), new AtlauncherModpackSource(),
            );

            $search = fn () => $catalog->searchPage(new Server(), ModpackProvider::Ftb, 'unavailable', 1);
            self::assertSame(['hits' => [], 'total_hits' => 0, 'error' => true], $search());
            self::assertSame(['hits' => [], 'total_hits' => 0, 'error' => false], $search());
            self::assertSame(['hits' => [], 'total_hits' => 0, 'error' => true], $search());
            Http::assertSentCount(4);
        } finally {
            Facade::clearResolvedInstance('cache');
        }
    }

    private function cache(SourceFetchExecutorInterface $executor): SourceCache
    {
        $cache = new LaravelCacheRepository(new ArrayStore());

        return new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor);
    }

    private function server(): Server
    {
        $variables = Mockery::mock(HasMany::class);
        $variables->shouldReceive('whereIn')->andReturnSelf();
        $variables->shouldReceive('select')->andReturnSelf();
        $variables->shouldReceive('selectRaw')->andReturnSelf();
        $variables->shouldReceive('pluck')->with('effective_version', 'env_variable')->andReturn(collect(['MINECRAFT_VERSION' => '1.21.1']));
        $egg = new \stdClass();
        $egg->tags = [];
        $egg->inherit_features = [];
        $server = Mockery::mock(Server::class);
        $server->shouldReceive('getKey')->andReturn(1);
        $server->shouldReceive('variables')->andReturn($variables);
        $server->shouldReceive('loadMissing')->andReturnSelf();
        $server->shouldReceive('offsetExists')->with('egg')->andReturn(true);
        $server->shouldReceive('offsetGet')->with('egg')->andReturn($egg);

        return $server;
    }
}

final class CapturingExecutor implements SourceFetchExecutorInterface
{
    public ?SourceFetchSpec $spec = null;

    public function __construct(private readonly array $result = ['hits' => [], 'total_hits' => 0]) {}

    public function fetch(SourceFetchSpec $spec, float $timeoutSeconds): mixed
    {
        $this->spec = $spec;

        return $this->result;
    }

    public function emptyResult(SourceFetchSpec $spec): mixed
    {
        return ['hits' => [], 'total_hits' => 0];
    }
}
