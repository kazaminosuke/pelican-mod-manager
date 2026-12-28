<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use App\Models\Node;
use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Kazaminosuke\ModManager\Contracts\ProjectSourceInterface;
use Kazaminosuke\ModManager\Enums\ProjectSourceKey;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Filament\Server\Pages\ModManagerPage;
use Kazaminosuke\ModManager\Repositories\InstalledMetadataRepository;
use Kazaminosuke\ModManager\Services\InstalledArchiveTransaction;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Services\InstalledProjectService;
use Kazaminosuke\ModManager\Support\InstalledMetadataDocument;
use Kazaminosuke\ModManager\Support\InstalledMetadataReadResult;
use Kazaminosuke\ModManager\Support\InstalledMetadataReadStatus;
use Kazaminosuke\ModManager\Support\InstalledOperationLease;
use Kazaminosuke\ModManager\Support\InstalledScanResult;
use Kazaminosuke\ModManager\Support\PluginBackgroundRunner;
use Kazaminosuke\ModManager\Support\ProjectSourceRegistry;
use Kazaminosuke\ModManager\Support\WingsRemoteFilesystem;
use Kazaminosuke\ModManager\Tests\Support\InstalledDirectoryTransport;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class InstalledScanRevalidationTest extends TestCase
{
    private mixed $previousFacadeApplication = null;

    private ?Container $previousContainer = null;

    private CacheRepository $cache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $this->previousContainer = Container::getInstance();
        $this->cache = new CacheRepository(new ArrayStore());
        $container = new Container();
        $container->instance('cache', $this->cache);
        $container->instance('config', new ConfigRepository([
            'pelican-mod-manager' => ['debug_timing' => false],
        ]));
        Container::setInstance($container);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacadeApplication);
        Container::setInstance($this->previousContainer);
        Mockery::close();

        parent::tearDown();
    }

    public function test_probe_and_scan_reject_a_non_list_wings_directory_response(): void
    {
        $scan = $this->scanFixture(lookupCalls: 0);
        $server = $scan['server'];
        $server->uuid = 'server-test';
        $server->setRelation('node', new Node());
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fakeSequence('https://wings.invalid/api/servers/server-test/files/list-directory?directory=mods')
            ->push('[]', 200)->push('{}', 200)->push('{}', 200);
        $repo = $this->getMockBuilder(DaemonFileRepository::class)->disableOriginalConstructor()
            ->onlyMethods(['getHttpClient'])->getMock();
        $repo->expects(self::exactly(3))->method('getHttpClient')->willReturn($http->baseUrl('https://wings.invalid'));
        $valid = $scan['service']->probeDirectory($server, $repo, ProjectType::Mod);
        self::assertNotNull($valid);
        self::assertNull($scan['service']->probeDirectory($server, $repo, ProjectType::Mod));
        $result = $scan['service']->scanAndImportModsResult($server, $repo, ProjectType::Mod);
        self::assertFalse($result->successful);
        self::assertSame('wings_directory_invalid', $result->failure);
        $http->assertSentCount(3);
    }

    public function test_a_deleted_project_folder_reconciles_as_empty_but_a_missing_server_does_not(): void
    {
        $scan = $this->scanFixture(lookupCalls: 0);
        $server = $scan['server'];
        $server->uuid = 'server-test';
        $server->setRelation('node', new Node());
        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldReceive('report')->once();
        Container::getInstance()->instance(ExceptionHandler::class, $handler);
        $http = new Factory();
        $http->preventStrayRequests();
        $missing = ['error' => 'The requested directory was not found on the server.'];
        $http->fakeSequence('https://wings.invalid/api/servers/server-test/files/list-directory?directory=mods')
            ->push('[]')->push($missing, 404)->push($missing, 404)
            ->push(['error' => 'The requested server was not found.'], 404);
        $repo = $this->getMockBuilder(DaemonFileRepository::class)->disableOriginalConstructor()
            ->onlyMethods(['getHttpClient'])->getMock();
        $repo->expects(self::exactly(4))->method('getHttpClient')->willReturn($http->baseUrl('https://wings.invalid'));

        self::assertSame(
            $scan['service']->probeDirectory($server, $repo, ProjectType::Mod),
            $scan['service']->probeDirectory($server, $repo, ProjectType::Mod),
        );
        $result = $scan['service']->scanAndImportModsResult($server, $repo, ProjectType::Mod);
        self::assertTrue($result->successful);
        self::assertSame(0, $result->diskFileCount);
        self::assertNull($scan['service']->probeDirectory($server, $repo, ProjectType::Mod));
    }

    public function test_unchanged_folder_is_reconciled_without_hashing_lookups_or_a_write(): void
    {
        $scan = $this->scanFixture(lookupCalls: 0);

        $result = $scan['service']->scanAndImportModsResult($scan['server'], $scan['files'], ProjectType::Mod);

        self::assertTrue($result->successful);
        self::assertSame(['mystery.jar'], $result->unknownFiles);
        self::assertSame(2, $result->diskFileCount);
        self::assertSame(0, $scan['service']->hashedFiles);
        self::assertEquals($scan['document']->toArray(), $scan['written']()->toArray());
    }

    public function test_explicit_rescan_rechecks_recent_unknown_files_without_rehashing(): void
    {
        $scan = $this->scanFixture(lookupCalls: 1);

        $result = $scan['service']->scanAndImportModsResult($scan['server'], $scan['files'], ProjectType::Mod, force: true);

        self::assertSame(['mystery.jar'], $result->unknownFiles);
        self::assertSame(0, $scan['service']->hashedFiles);
    }

    public function test_external_file_change_is_hashed_and_identified(): void
    {
        $scan = $this->scanFixture(lookupCalls: 1, extraListing: [
            ['name' => 'added.jar', 'size' => 30, 'modified' => '2026-09-01T00:00:00Z', 'file' => true],
        ]);

        $result = $scan['service']->scanAndImportModsResult($scan['server'], $scan['files'], ProjectType::Mod);

        self::assertSame(['mystery.jar', 'added.jar'], $result->unknownFiles);
        self::assertSame(3, $result->diskFileCount);
        self::assertSame(1, $scan['service']->hashedFiles);
    }

    public function test_idle_installed_page_detects_external_plugin_and_refreshes_after_one_background_scan(): void
    {
        $scan = $this->scanFixture(lookupCalls: 1);
        $server = $scan['server'];
        $files = $scan['files'];
        $files->shouldReceive('getHttpClient')->andReturn(InstalledDirectoryTransport::fromListings($files));
        $files->shouldReceive('getDirectory')->with('plugins')->times(3)->andReturn(
            [],
            [['name' => 'Added.JAR', 'file' => true, 'size' => 30, 'modified' => 'now']],
        );
        $service = $scan['service'];
        $baseline = $service->scanAndImportModsResult($server, $files, ProjectType::Plugin);
        self::assertTrue($baseline->isFresh());
        self::assertSame(0, $baseline->diskFileCount);

        $runner = PluginBackgroundRunner::fake();
        $leases = new InstalledOperationLease($this->cache);
        $manager = new InstalledOperationManager($this->cache, app('config'), $leases, $runner);
        $filament = Mockery::mock();
        $filament->shouldReceive('getTenant')->andReturn($server);
        app()->instance('filament', $filament);
        app()->instance(InstalledOperationManager::class, $manager);
        app()->instance(InstalledProjectService::class, $service);
        app()->instance(DaemonFileRepository::class, $files);

        $page = new class extends ModManagerPage
        {
            public bool $allowed = true;

            public int $flushes = 0;

            public static function detectProjectType(Server $server): ?ProjectType
            {
                return ProjectType::Plugin;
            }

            public function polling(): array
            {
                return $this->tablePollingAttributes();
            }

            public function loadCachedCount(): void
            {
                $this->refreshInstalledScanDataReady();
            }

            protected function canScanInstalledProjects(): bool
            {
                return $this->allowed;
            }

            protected function actorUserIdForScan(): ?int
            {
                return 7;
            }

            public function skipRender($html = null)
            {
                return $this;
            }

            public function flushCachedTableRecords(): void
            {
                $this->flushes++;
            }
        };
        $page->activeTab = 'installed';
        $page->loadCachedCount();
        $page->allowed = false;
        self::assertSame([], $page->polling());
        $page->pollInstalledChanges();
        self::assertCount(0, $runner->spawned);

        $page->allowed = true;
        self::assertSame(['wire:poll.20s.visible' => 'pollInstalledChanges'], $page->polling());
        $page->pollInstalledChanges();
        self::assertSame(['wire:poll.2s' => 'pollInstalledOperation'], $page->polling());
        self::assertCount(1, $runner->spawned);
        self::assertSame(0, $service->hashedFiles, 'A directory probe never downloads plugin contents.');
        self::assertSame(0, $page->installedFilesCount, 'Keep the last result until the worker commits.');

        $payload = $runner->spawned[0]['payload'];
        self::assertFalse($payload['force']);
        self::assertSame(7, $payload['actor_user_id']);
        $claim = $manager->claimQueuedScan(42, ProjectType::Plugin, $payload['dispatch_token']);
        self::assertSame('claimed', $claim['status']);
        self::assertTrue($claim['state']->isBackground());
        $result = $service->scanAndImportModsResult($server, $files, ProjectType::Plugin, revalidate: true);
        self::assertTrue($result->successful);
        self::assertSame(['Added.JAR'], $result->unknownFiles);
        self::assertSame(1, $service->hashedFiles);
        $manager->complete(42, ProjectType::Plugin, InstalledOperationManager::OPERATION_SCAN, [], $claim['lease_token']);
        $manager->releasePendingDispatch(42, ProjectType::Plugin, InstalledOperationManager::OPERATION_SCAN, $payload['dispatch_token']);
        $page->pollInstalledOperation();
        self::assertSame(1, $page->installedFilesCount);
        self::assertSame(1, $page->flushes);
        self::assertSame(['wire:poll.20s.visible' => 'pollInstalledChanges'], $page->polling());
    }

    public function test_same_count_replacement_bypasses_freshness_without_downloading_unchanged_files(): void
    {
        $scan = $this->scanFixture(lookupCalls: 1);
        $service = $scan['service'];
        $previous = $service->scanAndImportModsResult($scan['server'], $scan['files'], ProjectType::Mod);
        self::assertNotNull($previous->directoryFingerprint);
        $response = [
            ['name' => 'mystery.jar', 'size' => 20, 'modified' => '2026-07-02T00:00:00Z', 'file' => true],
            ['name' => 'sodium.jar', 'size' => 10, 'modified' => '2026-07-01T00:00:00Z', 'file' => true],
            ['name' => 'config.jar', 'directory' => true],
            ['name' => 'config.json'],
            ['name' => 'link.jar', 'symlink' => true],
            ['name' => 'disabled.jar.disabled'],
        ];
        $changed = $response;
        $changed[1]['modified'] = '2026-09-01T00:00:00Z';
        $files = Mockery::mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->andReturnSelf();
        $files->shouldReceive('getHttpClient')->andReturn(InstalledDirectoryTransport::fromListings($files));
        $files->shouldReceive('getDirectory')->with('mods')->times(3)->andReturn($response, $changed);

        self::assertSame($previous->directoryFingerprint, $service->probeDirectory($scan['server'], $files, ProjectType::Mod));
        $newFingerprint = $service->probeDirectory($scan['server'], $files, ProjectType::Mod);
        self::assertNotSame($previous->directoryFingerprint, $newFingerprint);
        self::assertSame(0, $service->hashedFiles);

        $result = $service->scanAndImportModsResult($scan['server'], $files, ProjectType::Mod, revalidate: true);
        self::assertSame(1, $service->hashedFiles);
        self::assertSame(2, $result->diskFileCount);
        self::assertSame(['mystery.jar', 'sodium.jar'], $result->unknownFiles);
        self::assertSame([], $scan['written']()->installedMods());
        self::assertSame($newFingerprint, $result->directoryFingerprint);
    }

    public function test_external_deletion_of_the_last_tracked_file_drops_it_without_a_download(): void
    {
        $scan = $this->scanFixture(lookupCalls: 0);
        $service = $scan['service'];
        $previous = $service->scanAndImportModsResult($scan['server'], $scan['files'], ProjectType::Mod);
        $files = Mockery::mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->andReturnSelf();
        $files->shouldReceive('getHttpClient')->andReturn(InstalledDirectoryTransport::fromListings($files));
        $files->shouldReceive('getDirectory')->with('mods')->andReturn([]);

        self::assertNotSame($previous->directoryFingerprint, $service->probeDirectory($scan['server'], $files, ProjectType::Mod));
        $result = $service->scanAndImportModsResult($scan['server'], $files, ProjectType::Mod, revalidate: true);

        self::assertSame(0, $service->hashedFiles);
        self::assertSame(0, $result->diskFileCount);
        self::assertSame([], $scan['written']()->installedMods());
        self::assertSame([], $scan['written']()->unresolvedFiles());
    }

    public function test_datapacks_target_the_configured_world_with_java_property_separators(): void
    {
        foreach ([
            "motd=Welcome \\\n  level-name=just the MOTD\nlevel-name=sur\\\n  vival\n",
            "level-name=survival\nmotd=Welcome \\\n  level-name=just the MOTD\n",
            "level-name:survival\n",
            "level-name\tsurvival\n",
            "# level-name=ignored\r\nlevel-name=old\r\nlevel-name : survival\r\n",
        ] as $properties) {
            $service = $this->scriptedService([]);
            $server = $this->server();
            $files = Mockery::mock(DaemonFileRepository::class);
            $files->shouldReceive('setServer')->with($server)->andReturnSelf();
            $files->shouldReceive('getContent')->once()->with('server.properties')->andReturn($properties);
            $files->shouldReceive('getHttpClient')->andReturn(InstalledDirectoryTransport::fromListings($files));
            $files->shouldReceive('getDirectory')->once()->with('survival/datapacks')->andReturn([]);

            self::assertSame('survival/datapacks', $service->getProjectFolder($server, $files, ProjectType::Datapack));
            self::assertNotNull($service->probeDirectory($server, $files, ProjectType::Datapack));
        }
    }

    public function test_datapack_world_uses_unicode_and_space_escapes_written_by_java(): void
    {
        $service = $this->scriptedService([]);
        $server = $this->server();
        $files = Mockery::mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->andReturnSelf();
        $files->shouldReceive('getContent')->once()->with('server.properties')
            ->andReturn('level-name=\u68EE\ \uD83D\uDE80');
        $files->shouldReceive('getHttpClient')->andReturn(InstalledDirectoryTransport::fromListings($files));
        $files->shouldReceive('getDirectory')->with('森 🚀/datapacks')->andReturn([]);

        self::assertSame('森 🚀/datapacks', $service->getProjectFolder($server, $files, ProjectType::Datapack));
        self::assertNotNull($service->probeDirectory($server, $files, ProjectType::Datapack));
    }

    public function test_malformed_datapack_world_escape_does_not_use_default_world(): void
    {
        $files = Mockery::mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->andReturnSelf();
        $files->shouldReceive('getContent')->once()->with('server.properties')
            ->andReturn('level-name=forest\u12');
        $files->shouldNotReceive('getDirectory');

        $this->expectExceptionMessage('Malformed Java Unicode escape.');
        $this->scriptedService([])->getProjectFolder($this->server(), $files, ProjectType::Datapack);
    }

    public function test_datapack_install_does_not_use_default_world_on_transport_failure(): void
    {
        $server = $this->server();
        $files = Mockery::mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->with($server)->once()->andReturnSelf();
        $files->shouldReceive('getContent')->with('server.properties')->once()->andThrow(
            new ConnectionException('Wings unavailable'),
        );
        $wings = Mockery::mock(WingsRemoteFilesystem::class);
        $wings->shouldNotReceive('findListedFile', 'pullForeground', 'move', 'delete');
        $transaction = new InstalledArchiveTransaction($this->scriptedService([]), $wings);

        $this->expectExceptionMessage('Unable to read the datapack world from server.properties.');
        $transaction->installOrUpdate(
            $server, $files, ProjectType::Datapack,
            ['source' => 'modrinth', 'project_id' => 'dp', 'slug' => 'dp', 'title' => 'Datapack'],
            ['id' => 'v1', 'version_number' => '1.0'],
            ['filename' => 'dp.zip', 'url' => 'https://example.test/dp.zip'],
        );
    }

    public function test_datapack_folder_defaults_only_when_properties_are_missing(): void
    {
        $server = $this->server();
        $files = Mockery::mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->with($server)->once()->andReturnSelf();
        $files->shouldReceive('getContent')->with('server.properties')->once()->andThrow(
            new FileNotFoundException('missing'),
        );

        self::assertSame('world/datapacks', $this->scriptedService([])->getProjectFolder($server, $files, ProjectType::Datapack));
    }

    public function test_datapack_check_uses_current_world_and_only_regular_zip_files(): void
    {
        $service = $this->scriptedService([]);
        $server = $this->server();
        $files = Mockery::mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->andReturnSelf();
        $files->shouldReceive('getContent')->once()->with('server.properties')->andReturn("level-name=myworld\n");
        $files->shouldReceive('getHttpClient')->andReturn(InstalledDirectoryTransport::fromListings($files));
        $files->shouldReceive('getDirectory')->with('myworld/datapacks')->times(4)->andReturn(
            [],
            [['name' => 'not-a-pack.jar'], ['name' => 'folder.zip', 'file' => false]],
            [['name' => 'pack.ZIP', 'size' => 42, 'modified' => 'now']],
            ['error' => 'unavailable'],
        );
        $empty = $service->probeDirectory($server, $files, ProjectType::Datapack);
        self::assertNotNull($empty);
        self::assertSame($empty, $service->probeDirectory($server, $files, ProjectType::Datapack));
        self::assertNotSame($empty, $service->probeDirectory($server, $files, ProjectType::Datapack));
        self::assertNull($service->probeDirectory($server, $files, ProjectType::Datapack));
    }

    public function test_incomplete_listing_signature_still_detects_available_metadata_changes(): void
    {
        $service = $this->scriptedService([]);
        $server = $this->server();
        $files = Mockery::mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->andReturnSelf();
        $files->shouldReceive('getHttpClient')->andReturn(InstalledDirectoryTransport::fromListings($files));
        $files->shouldReceive('getDirectory')->with('plugins')->times(6)->andReturn(
            [['name' => 'plugin.jar', 'size' => 10]],
            [['name' => 'plugin.jar', 'size' => '10']],
            [['name' => 'plugin.jar', 'size' => 11]],
            [['name' => 'plugin.jar', 'modified' => '2026-11-01T00:00:00Z']],
            [['name' => 'plugin.jar', 'modified_at' => '2026-11-01T00:00:00Z']],
            [['name' => 'plugin.jar', 'modified' => '2026-11-02T00:00:00Z']],
        );

        $size = $service->probeDirectory($server, $files, ProjectType::Plugin);
        self::assertNotNull($size);
        self::assertSame($size, $service->probeDirectory($server, $files, ProjectType::Plugin));
        self::assertNotSame($size, $service->probeDirectory($server, $files, ProjectType::Plugin));

        $modified = $service->probeDirectory($server, $files, ProjectType::Plugin);
        self::assertNotNull($modified);
        self::assertSame($modified, $service->probeDirectory($server, $files, ProjectType::Plugin));
        self::assertNotSame($modified, $service->probeDirectory($server, $files, ProjectType::Plugin));

        // Partial evidence is only for the directory probe; it must not
        // qualify the file for reuse of stale hashes or installed identity.
        self::assertNull(InstalledProjectService::fileSignatureFromListing(['size' => 10]));
        self::assertNull(InstalledProjectService::fileSignatureFromListing(['modified' => '2026-11-01T00:00:00Z']));
    }

    public function test_file_recorded_by_an_install_is_trusted_by_its_signature(): void
    {
        $scan = $this->scanFixture(lookupCalls: 0, installedOverrides: [
            // An install records the listed signature and only the hashes its
            // source published.
            'hashes' => ['sha512' => 'a512'],
        ]);

        $result = $scan['service']->scanAndImportModsResult($scan['server'], $scan['files'], ProjectType::Mod);

        self::assertSame(0, $scan['service']->hashedFiles);
        self::assertSame(['mystery.jar'], $result->unknownFiles);
        self::assertSame(['sha512' => 'a512'], $scan['written']()->installedMods()[0]['hashes']);
    }

    public function test_change_time_migrates_legacy_signatures_without_rehashing_and_detects_later_replacement(): void
    {
        foreach ([false, true] as $changed) {
            $scan = $this->scanFixture(
                lookupCalls: $changed ? 1 : 0,
                installedOverrides: $changed ? ['file_signature' => [
                    'size' => 10, 'modified_at' => '2026-07-01T00:00:00Z', 'changed_at' => '2026-07-02T00:00:00Z',
                ]] : [],
                listingChanges: [
                    'sodium.jar' => ['created' => '2026-07-03T00:00:00Z'],
                    'mystery.jar' => ['created' => '2026-07-03T00:00:00Z'],
                ],
            );
            $this->cache->forget($scan['service']->getHashScanCacheKey($scan['server'], ProjectType::Mod));
            $scan['service']->scanAndImportModsResult($scan['server'], $scan['files'], ProjectType::Mod, force: false);
            self::assertSame($changed ? 1 : 0, $scan['service']->hashedFiles);
            $written = $scan['written']();
            $rows = [...$written->installedMods(), ...$written->unresolvedFiles()];
            self::assertCount(2, $rows);
            foreach ($rows as $row) {
                self::assertSame('2026-07-03T00:00:00Z', $row['file_signature']['changed_at']);
            }
        }
    }

    public function test_changed_tracked_file_is_hashed_again(): void
    {
        $scan = $this->scanFixture(lookupCalls: 1, installedOverrides: [
            'file_signature' => ['size' => 10, 'modified_at' => '2026-06-01T00:00:00Z'],
        ]);

        $scan['service']->scanAndImportModsResult($scan['server'], $scan['files'], ProjectType::Mod);

        self::assertSame(1, $scan['service']->hashedFiles);
    }

    #[TestWith(['modrinth', 'sodium', 'catalog'])]
    #[TestWith(['modrinth', 'other-project', null])]
    #[TestWith(['curseforge', 'sodium', null])]
    public function test_rescan_preserves_catalog_origin_only_for_the_same_project(string $oldSource, string $matchedProject, ?string $expectedOrigin): void
    {
        $scan = $this->scanFixture(
            lookupCalls: 1,
            installedOverrides: [
                'source' => $oldSource,
                'managed_by' => 'catalog',
                'file_signature' => ['size' => 10, 'modified_at' => '2026-06-01T00:00:00Z'],
            ],
            versionMatches: ['c512' => ['project_id' => $matchedProject, 'id' => 'v2', 'version_number' => '2.0.0']],
        );

        $result = $scan['service']->scanAndImportModsResult($scan['server'], $scan['files'], ProjectType::Mod);

        self::assertTrue($result->successful);
        self::assertSame(1, $scan['service']->hashedFiles);
        $installed = $scan['written']()->installedMods();
        self::assertCount(1, $installed);
        self::assertSame('modrinth', $installed[0]['source']);
        self::assertSame($matchedProject, $installed[0]['project_id']);
        self::assertSame('v2', $installed[0]['version_id']);
        self::assertSame($expectedOrigin, $installed[0]['managed_by'] ?? null);
    }

    public function test_managed_change_patches_the_cached_result_instead_of_dropping_it(): void
    {
        $service = $this->scriptedService([InstalledScanResult::success(['mystery.jar'], 2)]);
        $server = $this->server();
        $service->scanAndImportModsResult($server, Mockery::mock(DaemonFileRepository::class), ProjectType::Mod);

        $service->applyFileChangeToScanResult($server, ProjectType::Mod, 'sodium.jar', null);
        $service->applyFileChangeToScanResult($server, ProjectType::Mod, null, 'mystery.jar');
        $cached = InstalledScanResult::fromCache($this->cache->get($service->getHashScanCacheKey($server, ProjectType::Mod)));

        self::assertSame(2, $cached?->diskFileCount);
        self::assertSame([], $cached?->unknownFiles);
        self::assertTrue($cached?->isFresh());
        self::assertSame(1, $service->scanExecutions);
    }

    public function test_managed_update_advances_only_a_proven_unchanged_directory_baseline(): void
    {
        foreach (['only-operation', 'changed-before', 'changed-during', 'changed-target', 'stale'] as $case) {
            $service = $this->scriptedService([]);
            $server = $this->server();
            $files = Mockery::mock(DaemonFileRepository::class);
            $files->shouldReceive('setServer')->andReturnSelf();
            $old = ['name' => 'old.jar', 'size' => 42, 'modified' => 'v1'];
            $new = ['name' => 'new.jar', 'size' => 74, 'modified' => 'v2'];
            $untouched = ['name' => 'outside.jar', 'size' => 29, 'modified' => 'before'];
            $external = [...$untouched, 'modified' => 'after'];
            $before = [$old, $untouched];
            $after = [
                $case === 'changed-target' ? [...$new, 'modified' => 'replaced'] : $new,
                $case === 'changed-during' ? $external : $untouched,
            ];
            $listingSnapshots = [
                $before,
                ...($case === 'stale' ? [] : [$case === 'changed-before' ? [$old, $external] : $before]),
                ...(in_array($case, ['changed-before', 'stale'], true) ? [] : [$after]),
                $after,
            ];
            $files->shouldReceive('getHttpClient')->andReturn(InstalledDirectoryTransport::fromListings($files));
            $files->shouldReceive('getDirectory')->with('mods')->times(count($listingSnapshots))->andReturn(...$listingSnapshots);
            $fingerprint = $service->probeDirectory($server, $files, ProjectType::Mod);
            $cacheKey = $service->getHashScanCacheKey($server, ProjectType::Mod);
            $checkedAt = time() - ($case === 'stale' ? InstalledScanResult::FRESH_SECONDS + 1 : 30);
            $cached = InstalledScanResult::success(['outside.jar'], 2, checkedAt: $checkedAt, directoryFingerprint: $fingerprint);
            $this->cache->put($cacheKey, $cached->toCachePayload(), 60);
            $verify = $service->captureManagedArchiveChange($server, $files, ProjectType::Mod, 'mods');

            $service->applyFileChangeToScanResult(
                $server, ProjectType::Mod, 'new.jar', 'old.jar', false, $verify, ['size' => 74, 'modified_at' => 'v2'],
            );

            $updated = InstalledScanResult::fromCache($this->cache->get($cacheKey));
            self::assertSame($checkedAt, $updated?->checkedAt, $case);
            self::assertSame(2, $updated?->diskFileCount, $case);
            self::assertSame(['outside.jar'], $updated?->unknownFiles, $case);
            $afterFingerprint = $service->probeDirectory($server, $files, ProjectType::Mod);
            self::assertSame($case === 'only-operation' ? $afterFingerprint : null, $updated?->directoryFingerprint, $case);

            // The same poll now distinguishes a verified update from a
            // changed or unknown directory; check dispatches, not just the digest.
            $runner = PluginBackgroundRunner::fake();
            $operations = new InstalledOperationManager(new CacheRepository(new ArrayStore()), app('config'), runner: $runner);
            $operation = $operations->watchInstalledDirectory(
                $server, ProjectType::Mod, $updated, 7, static fn (): ?string => $afterFingerprint,
            );
            self::assertSame($case !== 'only-operation', $operation?->isActive() ?? false, $case);
            self::assertCount($case === 'only-operation' ? 0 : 1, $runner->spawned, $case);
        }
    }

    public function test_managed_removal_skips_a_scan_only_when_nothing_else_changed(): void
    {
        foreach (['only-removal', 'outside-added', 'outside-replaced', 'target-present', 'ambiguous-before', 'incomplete-before', 'outside-changed-before'] as $case) {
            $service = $this->scriptedService([]);
            $server = $this->server();
            $files = Mockery::mock(DaemonFileRepository::class);
            $files->shouldReceive('setServer')->andReturnSelf();
            $removed = ['name' => 'old.jar', 'size' => 42, 'modified' => 'v1'];
            $outside = ['name' => 'outside.jar', 'size' => 29, 'modified' => 'before', 'created' => 'before'];
            $replacement = [...$outside, 'created' => 'after'];
            $before = match ($case) {
                'ambiguous-before' => [$removed, [...$removed, 'name' => 'Old.jar'], $outside],
                'incomplete-before' => [$removed, ['name' => 'outside.jar']],
                default => [$removed, $outside],
            };
            $after = match ($case) {
                'outside-added' => [$outside, ['name' => 'extra.jar', 'size' => 12, 'modified' => 'new']],
                'outside-replaced', 'outside-changed-before' => [$replacement],
                'target-present' => $before,
                'incomplete-before' => [['name' => 'outside.jar']],
                default => [$outside],
            };
            $files->shouldReceive('getHttpClient')->andReturn(InstalledDirectoryTransport::fromListings($files));
            $files->shouldReceive('getDirectory')->with('mods')->andReturn($before, $after);
            $cacheKey = $service->getHashScanCacheKey($server, ProjectType::Mod);
            $fingerprint = $service->probeDirectory($server, $files, ProjectType::Mod);
            $this->cache->put($cacheKey, InstalledScanResult::success(
                ['old.jar', 'outside.jar'], 2, directoryFingerprint: $fingerprint,
            )->toCachePayload(), 60);

            $observed = $case === 'outside-changed-before' ? [$removed, $replacement] : $before;
            $verify = $service->captureManagedArchiveChange($server, $files, ProjectType::Mod, 'mods', $observed);
            $service->applyFileChangeToScanResult($server, ProjectType::Mod, null, 'old.jar', false, $verify);

            $updated = InstalledScanResult::fromCache($this->cache->get($cacheKey));
            self::assertSame(1, $updated?->diskFileCount, $case);
            self::assertSame(['outside.jar'], $updated?->unknownFiles, $case);
            $runner = PluginBackgroundRunner::fake();
            $operations = new InstalledOperationManager(new CacheRepository(new ArrayStore()), app('config'), runner: $runner);
            $operations->watchInstalledDirectory(
                $server, ProjectType::Mod, $updated, 7, fn (): ?string => $service->probeDirectory($server, $files, ProjectType::Mod),
            );
            self::assertCount($case === 'only-removal' ? 0 : 1, $runner->spawned, $case);
        }
    }

    public function test_managed_change_without_a_cached_result_writes_nothing(): void
    {
        $service = $this->scriptedService([]);
        $server = $this->server();

        $service->applyFileChangeToScanResult($server, ProjectType::Mod, 'sodium.jar', null);

        self::assertNull($this->cache->get($service->getHashScanCacheKey($server, ProjectType::Mod)));
    }

    public function test_scan_cache_outage_does_not_surface_as_a_managed_mutation_failure(): void
    {
        $service = $this->scriptedService([]);
        $server = $this->server();
        $key = $service->getHashScanCacheKey($server, ProjectType::Mod);
        $failure = new \RuntimeException('Scan cache unavailable');
        $cache = Mockery::mock(CacheRepository::class);
        $cache->shouldReceive('get')->with($key)->once()->andThrow($failure);
        $forgotten = [];
        $cache->shouldReceive('forget')->with($key)->once()->andReturnUsing(function (string $cacheKey) use (&$forgotten): bool {
            $forgotten[] = $cacheKey;

            return true;
        });
        Cache::swap($cache);
        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldReceive('report')->with($failure)->once();
        Container::getInstance()->instance(ExceptionHandler::class, $handler);

        $service->applyFileChangeToScanResult($server, ProjectType::Mod, 'sodium.jar', null);

        self::assertSame([$key], $forgotten);
    }

    public function test_fresh_result_is_reused_and_a_stale_one_is_revalidated(): void
    {
        $service = $this->scriptedService([
            InstalledScanResult::success(['a.jar'], 1),
            InstalledScanResult::success([], 1),
        ]);
        $server = $this->server();
        $files = Mockery::mock(DaemonFileRepository::class);

        $service->scanAndImportModsResult($server, $files, ProjectType::Mod);
        $reused = $service->scanAndImportModsResult($server, $files, ProjectType::Mod);

        self::assertTrue($reused->cacheHit);
        self::assertSame(1, $service->scanExecutions);

        $key = $service->getHashScanCacheKey($server, ProjectType::Mod);
        $this->cache->put($key, [
            ...$this->cache->get($key),
            'checked_at' => time() - InstalledScanResult::FRESH_SECONDS - 1,
        ], 60);

        $revalidated = $service->scanAndImportModsResult($server, $files, ProjectType::Mod);

        self::assertFalse($revalidated->cacheHit);
        self::assertSame([], $revalidated->unknownFiles);
        self::assertSame(2, $service->scanExecutions);
    }

    public function test_explicit_rescan_ignores_a_fresh_result(): void
    {
        $service = $this->scriptedService([
            InstalledScanResult::success(['a.jar'], 1),
            InstalledScanResult::success([], 1),
        ]);
        $server = $this->server();
        $files = Mockery::mock(DaemonFileRepository::class);

        $service->scanAndImportModsResult($server, $files, ProjectType::Mod);
        $service->scanAndImportModsResult($server, $files, ProjectType::Mod, force: true);

        self::assertSame(2, $service->scanExecutions);
    }

    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function test_scan_that_cannot_reuse_a_result_does_not_read_the_result_cache(bool $force, bool $revalidate): void
    {
        $service = $this->scriptedService([InstalledScanResult::success(['new.jar'], 1)]);
        $server = $this->server();
        $key = $service->getHashScanCacheKey($server, ProjectType::Mod);
        $store = new class extends ArrayStore
        {
            /** @var list<string> */
            public array $reads = [];

            public function get($key): mixed
            {
                $this->reads[] = $key;

                return parent::get($key);
            }
        };
        $cache = new CacheRepository($store);
        Cache::swap($cache);

        $result = $service->scanAndImportModsResult(
            $server,
            Mockery::mock(DaemonFileRepository::class),
            ProjectType::Mod,
            force: $force,
            revalidate: $revalidate,
        );

        self::assertTrue($result->successful);
        self::assertSame(1, $service->scanExecutions);
        self::assertNotContains($key, $store->reads);
        self::assertSame(['new.jar'], InstalledScanResult::fromCache($cache->get($key))?->unknownFiles);
    }

    public function test_partial_failure_stays_displayable_but_is_revalidated(): void
    {
        $service = $this->scriptedService([
            InstalledScanResult::failed('hash_lookup_partial_failure', ['a.jar'], 2),
        ]);
        $server = $this->server();

        $result = $service->scanAndImportModsResult($server, Mockery::mock(DaemonFileRepository::class), ProjectType::Mod);
        $cached = InstalledScanResult::fromCache($this->cache->get($service->getHashScanCacheKey($server, ProjectType::Mod)));

        self::assertFalse($result->successful);
        self::assertNotNull($cached);
        self::assertSame(['a.jar'], $cached->unknownFiles);
        self::assertSame(2, $cached->diskFileCount);
        self::assertFalse($cached->isFresh());
    }

    public function test_completed_scan_does_not_publish_a_result_after_losing_its_lease(): void
    {
        $service = $this->scriptedService([
            InstalledScanResult::success(['last-good.jar'], 1),
            InstalledScanResult::success(['obsolete.jar'], 2),
        ]);
        $server = $this->server();
        $files = Mockery::mock(DaemonFileRepository::class);
        $service->scanAndImportModsResult($server, $files, ProjectType::Mod);

        $result = $service->scanAndImportModsResult(
            $server,
            $files,
            ProjectType::Mod,
            heartbeat: static fn (): bool => false,
            revalidate: true,
        );
        $cached = InstalledScanResult::fromCache($this->cache->get($service->getHashScanCacheKey($server, ProjectType::Mod)));

        self::assertSame(2, $service->scanExecutions);
        self::assertFalse($result->successful);
        self::assertSame('scan_ownership_lost', $result->failure);
        self::assertSame(['last-good.jar'], $cached?->unknownFiles);
        self::assertSame(1, $cached?->diskFileCount);
    }

    public function test_transport_failure_keeps_the_previous_result(): void
    {
        $service = $this->scriptedService([
            InstalledScanResult::success(['a.jar'], 4),
            InstalledScanResult::failed('wings_directory_unavailable'),
        ]);
        $server = $this->server();
        $files = Mockery::mock(DaemonFileRepository::class);

        $service->scanAndImportModsResult($server, $files, ProjectType::Mod);
        $service->scanAndImportModsResult($server, $files, ProjectType::Mod, force: true);
        $cached = InstalledScanResult::fromCache($this->cache->get($service->getHashScanCacheKey($server, ProjectType::Mod)));

        self::assertSame(4, $cached?->diskFileCount);
        self::assertSame(['a.jar'], $cached?->unknownFiles);
    }

    public function test_result_cached_before_checked_at_existed_is_stale(): void
    {
        $result = InstalledScanResult::fromCache([
            'schema_version' => 2,
            'successful' => true,
            'unknown_files' => [],
            'disk_file_count' => 1,
        ]);

        self::assertNotNull($result);
        self::assertFalse($result->isFresh());
    }

    /**
     * @param  array<int, array<string, mixed>>  $extraListing
     * @param  array<string, mixed>  $installedOverrides
     * @param  array<string, array<string, string>>  $versionMatches
     * @return array{service: RevalidationTestService, server: Server, files: DaemonFileRepository, document: InstalledMetadataDocument, written: Closure(): InstalledMetadataDocument}
     */
    private function scanFixture(int $lookupCalls, array $extraListing = [], array $installedOverrides = [], array $listingChanges = [], array $versionMatches = []): array
    {
        $signatureA = ['size' => 10, 'modified_at' => '2026-07-01T00:00:00Z'];
        $signatureB = ['size' => 20, 'modified_at' => '2026-07-02T00:00:00Z'];
        $document = InstalledMetadataDocument::empty()
            ->withInstalledMods([[
                'source' => ProjectSourceKey::Modrinth->value,
                'project_id' => 'sodium',
                'project_slug' => 'sodium',
                'project_title' => 'Sodium',
                'version_id' => 'v1',
                'version_number' => '1.0.0',
                'filename' => 'sodium.jar',
                'installed_at' => '2026-07-01T00:00:00+00:00',
                'file_signature' => $signatureA,
                'hashes' => ['murmur2' => '1', 'sha512' => 'a512', 'sha256' => 'a256'],
                ...$installedOverrides,
            ]])
            ->withUnresolvedFiles([[
                'filename' => 'mystery.jar',
                'file_signature' => $signatureB,
                'hashes' => ['murmur2' => '2', 'sha512' => 'b512', 'sha256' => 'b256'],
                'last_checked_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600),
            ]]);
        $server = $this->server();
        $files = Mockery::mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->andReturnSelf();
        $files->shouldReceive('getHttpClient')->andReturn(InstalledDirectoryTransport::fromListings($files));
        $files->shouldReceive('getDirectory')->with('mods')->andReturn([
            ['name' => 'sodium.jar', 'size' => 10, 'modified' => '2026-07-01T00:00:00Z', 'file' => true, ...($listingChanges['sodium.jar'] ?? [])],
            ['name' => 'mystery.jar', 'size' => 20, 'modified' => '2026-07-02T00:00:00Z', 'file' => true, ...($listingChanges['mystery.jar'] ?? [])],
            ...$extraListing,
        ]);
        $written = null;
        $metadata = Mockery::mock(InstalledMetadataRepository::class);
        $metadata->shouldReceive('read')->andReturn(new InstalledMetadataReadResult($document, InstalledMetadataReadStatus::Current));
        $metadata->shouldReceive('mutate')->andReturnUsing(
            function (Server $server, DaemonFileRepository $files, string $folder, Closure $callback) use ($document, &$written): bool {
                $written = $callback($document);

                return true;
            },
        );
        $source = Mockery::mock(ProjectSourceInterface::class);
        $source->shouldReceive('isConfigured')->andReturnTrue();
        $source->shouldReceive('supportsHashLookup')->andReturnTrue();
        $source->shouldReceive('getHashAlgorithm')->andReturn('sha512');
        $source->shouldReceive('getKey')->andReturn(ProjectSourceKey::Modrinth);
        $source->shouldReceive('findVersionsByHash')->times($lookupCalls)->andReturn($versionMatches);
        if ($versionMatches !== []) {
            $source->shouldReceive('getProjectsByIds')->once()->andReturn([]);
        }
        $registry = Mockery::mock(ProjectSourceRegistry::class);
        $registry->shouldReceive('availableFor')->andReturn([$source]);
        $registry->shouldReceive('get')->with(ProjectSourceKey::Spigot)->andReturnNull();

        return [
            'service' => new RevalidationTestService($registry, $metadata),
            'server' => $server,
            'files' => $files,
            'document' => $document,
            'written' => function () use (&$written): InstalledMetadataDocument {
                self::assertInstanceOf(InstalledMetadataDocument::class, $written);

                return $written;
            },
        ];
    }

    /** @param array<int, InstalledScanResult> $results */
    private function scriptedService(array $results): ScriptedScanService
    {
        return new ScriptedScanService(
            Mockery::mock(ProjectSourceRegistry::class),
            Mockery::mock(InstalledMetadataRepository::class),
            $results,
        );
    }

    private function server(): Server
    {
        $server = new Server();
        $server->forceFill(['id' => 42]);

        return $server;
    }
}

class RevalidationTestService extends InstalledProjectService
{
    public int $hashedFiles = 0;

    protected function computeDaemonFileHashes(DaemonFileRepository $fileRepository, Server $server, string $path): array
    {
        $this->hashedFiles++;

        return ['murmur2' => '3', 'sha512' => 'c512', 'sha256' => 'c256'];
    }
}

class ScriptedScanService extends InstalledProjectService
{
    public int $scanExecutions = 0;

    /** @param array<int, InstalledScanResult> $results */
    public function __construct(
        ProjectSourceRegistry $sourceRegistry,
        InstalledMetadataRepository $metadataRepository,
        private array $results,
    ) {
        parent::__construct($sourceRegistry, $metadataRepository);
    }

    protected function performScan(
        Server $server,
        DaemonFileRepository $fileRepository,
        ?ProjectType $type = null,
        bool $force = false,
        ?Closure $onProgress = null,
        ?Closure $heartbeat = null,
    ): InstalledScanResult {
        $this->scanExecutions++;

        return array_shift($this->results) ?? InstalledScanResult::failed('no_scripted_result');
    }
}
