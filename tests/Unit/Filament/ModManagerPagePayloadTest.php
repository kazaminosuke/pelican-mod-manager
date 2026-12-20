<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Filament;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use GuzzleHttp\Psr7\Response;
use Illuminate\Config\Repository as LaravelConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Kazaminosuke\ModManager\Contracts\ProjectSourceInterface;
use Kazaminosuke\ModManager\Enums\InstalledUpdateStatus;
use Kazaminosuke\ModManager\Enums\ProjectOperation;
use Kazaminosuke\ModManager\Enums\ProjectSourceKey;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Filament\Server\Pages\ModManagerPage;
use Kazaminosuke\ModManager\Repositories\InstalledMetadataRepository;
use Kazaminosuke\ModManager\Repositories\ServerModManagerSettingRepository;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Services\InstalledProjectService;
use Kazaminosuke\ModManager\Support\InstalledMetadataDocument;
use Kazaminosuke\ModManager\Support\InstalledMetadataReadResult;
use Kazaminosuke\ModManager\Support\InstalledMetadataReadStatus;
use Kazaminosuke\ModManager\Support\InstalledOperationState;
use Kazaminosuke\ModManager\Support\InstalledScanResult;
use Kazaminosuke\ModManager\Support\ProjectSourceRegistry;
use Kazaminosuke\ModManager\Support\ServerModManagerSettings;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionProperty;

final class TestableModManagerPage extends ModManagerPage
{
    public bool $returnNullInstalledOperationForTest = false;

    public int $installedScanRefreshesForTest = 0;

    public ?bool $mayUpdateForTest = null;

    /** @param array<int, ProjectSourceInterface> $sources */
    public function __construct(private readonly array $sources = []) {}

    protected function getAvailableSources(): array
    {
        return $this->sources;
    }

    /** @return array<int, string> */
    public function catalogSourceKeysForTest(): array
    {
        return array_map(
            static fn (ProjectSourceInterface $source): string => $source->getKey()->value,
            $this->getCatalogSources(),
        );
    }

    public function clampTablePageForTest(int $page, int $total): int
    {
        return $this->clampTablePage($page, $total);
    }

    public static function navigationSortForTest(ProjectType $type, Server $server): int
    {
        return self::navigationSortFor($type, $server);
    }

    public function catalogTabForSourceTest(?string $source): ?string
    {
        return $this->catalogTabForSource($source);
    }

    public function sourceForTabTest(string|int|null $tab): ?string
    {
        return $this->sourceForTab($tab);
    }

    public function syncSourceFromActiveTabForTest(?string $activeTab): ?string
    {
        $this->syncSourceFromActiveTab($activeTab);

        return $this->source;
    }

    public function markOperationHandledForTest(InstalledOperationState $state): void
    {
        $this->markInstalledOperationHandled($state);
    }

    public function shouldPollForTest(?InstalledOperationState $state): bool
    {
        return $this->shouldPollInstalledOperation($state);
    }

    public function applyInstalledOperationForTest(?InstalledOperationState $state): void
    {
        $this->setInstalledOperationState($state);
    }

    /** @param array<string, mixed>|null $previousOperation */
    public function shouldSkipInstalledOperationPollRenderForTest(?array $previousOperation, InstalledOperationState $state): bool
    {
        return $this->shouldSkipInstalledOperationPollRender($previousOperation, $state);
    }

    public function displayProjectFolderForTest(Server $server, DaemonFileRepository $fileRepository, ProjectType $type): ?string
    {
        return $this->getDisplayProjectFolder($server, $fileRepository, $type);
    }

    public function rememberScanCompletionForTest(InstalledOperationState $state): void
    {
        $this->rememberInstalledScanCompletion($state);
    }

    public function shouldShowOperationStatusForTest(): bool
    {
        return $this->shouldShowInstalledOperationStatus();
    }

    /** @return array<string, string> */
    public function operationStatusAttributesForTest(): array
    {
        return $this->installedOperationStatusExtraAttributes();
    }

    public function formatExternalProjectDateForTest(mixed $value): string
    {
        return $this->formatExternalProjectDate($value);
    }

    protected function canManageCurrentProjectOperation(ProjectOperation $operation): bool
    {
        return $operation === ProjectOperation::Update && $this->mayUpdateForTest !== null
            ? $this->mayUpdateForTest
            : parent::canManageCurrentProjectOperation($operation);
    }

    /** @param array<string, mixed> $record */
    public function availableUpdateDescriptionForTest(array $record): ?string
    {
        $this->mayUpdateForTest = true;
        $this->updateStatusByKey['modrinth:project'] = InstalledUpdateStatus::Available;

        return $this->projectRowDescription(['project_id' => 'project'] + $record);
    }

    public function truncateProjectDescriptionForTest(string $value): string
    {
        return $this->truncateProjectDescription($value);
    }

    public function lowercaseInstalledSearchValueForTest(string $value): string
    {
        return $this->lowercaseInstalledSearchValue($value);
    }

    public int $tablePageForTest = 1;

    public ?string $tableSearchForTest = null;

    public function catalogPagesToWarmForTest(bool $includeOtherSources = true): array
    {
        return $this->catalogPagesToWarm($includeOtherSources);
    }

    public function normalizeCatalogPageForTest(mixed $page, ?string $sourceKey = null): int
    {
        return $this->normalizeCatalogPage($page, $sourceKey);
    }

    /** @return array<string, string> */
    public function tablePollingAttributesForTest(): array
    {
        return $this->tablePollingAttributes();
    }

    public function shouldPublishPerformanceProfilerForTest(): bool
    {
        return $this->shouldPublishPerformanceProfiler();
    }

    public function getTablePage(): int
    {
        return $this->tablePageForTest;
    }

    public function getTableSearch(): ?string
    {
        return $this->tableSearchForTest;
    }

    public int $pollEnrichmentSkipRenderCallsForTest = 0;

    public int $flushCachedTableRecordsCallsForTest = 0;

    public ?string $peekedEnrichmentSignatureForTest = null;

    /** @param array<string, mixed> $record */
    public function uninstallFilenameForTest(Server $server, DaemonFileRepository $files, array $record): string
    {
        return $this->getUninstallTarget($server, $files, ProjectType::Plugin, ProjectSourceKey::GitHubReleases, $record)['filename'];
    }

    public function currentInstalledModForOperationForTest(Server $server, DaemonFileRepository $files, ProjectType $type, string $projectId, ProjectSourceKey $source): ?array
    {
        return $this->getCurrentInstalledModForOperation($server, $files, $type, $projectId, $source);
    }

    public function skipRender($html = null)
    {
        $this->pollEnrichmentSkipRenderCallsForTest++;

        return $this;
    }

    public function flushCachedTableRecords(): void
    {
        $this->flushCachedTableRecordsCallsForTest++;
    }

    protected function peekInstalledEnrichmentSignature(): ?string
    {
        return $this->peekedEnrichmentSignatureForTest;
    }

    protected function peekCatalogEnrichmentSignature(): ?string
    {
        return $this->peekedEnrichmentSignatureForTest;
    }

    protected function refreshInstalledOperationState(
        ?InstalledOperationState $scanState = null,
        ?InstalledOperationState $bulkState = null,
        bool $preloaded = false,
    ): ?InstalledOperationState {
        if ($this->returnNullInstalledOperationForTest) {
            $this->installedOperation = null;

            return null;
        }

        return parent::refreshInstalledOperationState($scanState, $bulkState, $preloaded);
    }

    protected function refreshInstalledScanDataReady(): void
    {
        if ($this->returnNullInstalledOperationForTest) {
            $this->installedScanRefreshesForTest++;
            $this->installedFilesCount = 4;
            $this->installedScanDataReady = true;

            return;
        }

        parent::refreshInstalledScanDataReady();
    }
}

class ModManagerPagePayloadTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_catalog_page_uses_livewire_url_sync_without_page_one(): void
    {
        $property = new ReflectionProperty(ModManagerPage::class, 'catalogPage');
        $attribute = $property->getAttributes(Url::class)[0];

        self::assertSame([
            'as' => 'page',
            'history' => true,
            'keep' => false,
            'except' => 1,
        ], $attribute->getArguments());
    }

    public function test_catalog_page_normalization_bounds_direct_url_values_before_search(): void
    {
        $page = new TestableModManagerPage();

        self::assertSame(1, $page->normalizeCatalogPageForTest(-10, ProjectSourceKey::Modrinth->value));
        self::assertSame(10_000, $page->normalizeCatalogPageForTest(PHP_INT_MAX, ProjectSourceKey::Modrinth->value));
        self::assertSame(500, $page->normalizeCatalogPageForTest(501, ProjectSourceKey::CurseForge->value));
        self::assertSame(1, $page->normalizeCatalogPageForTest('not-a-page', ProjectSourceKey::Hangar->value));
    }

    public function test_unknown_files_are_not_part_of_the_livewire_snapshot(): void
    {
        $property = new ReflectionProperty(ModManagerPage::class, 'unknownFiles');

        self::assertTrue($property->isProtected());
        self::assertFalse($property->isPublic());
    }

    public function test_datapack_world_name_is_locked_component_state(): void
    {
        $property = new ReflectionProperty(ModManagerPage::class, 'datapackWorldName');

        self::assertTrue($property->isPublic());
        self::assertFalse($property->isProtected());
        self::assertCount(1, $property->getAttributes(Locked::class));
    }

    public function test_installed_enrichment_signature_is_locked_component_state(): void
    {
        $property = new ReflectionProperty(ModManagerPage::class, 'installedEnrichmentSignature');

        self::assertTrue($property->isPublic());
        self::assertCount(1, $property->getAttributes(Locked::class));
    }

    public function test_display_folder_reuses_the_component_datapack_world_name(): void
    {
        $page = new TestableModManagerPage();
        $page->datapackWorldName = 'custom-world';
        $fileRepository = Mockery::mock(DaemonFileRepository::class);

        self::assertSame(
            'custom-world/datapacks',
            $page->displayProjectFolderForTest(new Server(), $fileRepository, ProjectType::Datapack),
        );
    }

    public function test_datapack_header_handles_unavailable_world_and_uninstall_stops_before_delete(): void
    {
        $previousContainer = Container::getInstance();
        $previousFacadeApplication = Facade::getFacadeApplication();
        $container = new Container();
        $metadata = Mockery::mock(InstalledMetadataRepository::class);
        $metadata->shouldNotReceive('read');
        $service = new InstalledProjectService(Mockery::mock(ProjectSourceRegistry::class), $metadata);
        $server = new Server();
        $files = Mockery::mock(DaemonFileRepository::class);
        $files->shouldNotReceive('deleteFiles');
        $files->shouldReceive('setServer')->with($server)->twice()->andReturnSelf();
        $httpFailure = new RequestException(
            new \Illuminate\Http\Client\Response(new Response(503)),
        );
        $files->shouldReceive('getContent')->with('server.properties')->twice()->andThrow($httpFailure);
        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldReceive('report')->with(Mockery::on(fn (\Exception $error): bool => $error->getPrevious() === $httpFailure))->once();
        $container->instance(InstalledProjectService::class, $service);
        $container->instance(ExceptionHandler::class, $handler);
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        try {
            $page = new TestableModManagerPage();
            self::assertNull($page->displayProjectFolderForTest($server, $files, ProjectType::Datapack));
            self::assertNull($page->displayProjectFolderForTest($server, $files, ProjectType::Datapack));

            $this->expectExceptionMessage('Unable to verify installed project metadata');
            $uninstall = new \ReflectionMethod(ModManagerPage::class, 'performUninstall');
            $uninstall->invoke($page, $server, $files, ['untracked' => true, 'title' => 'test.zip'], ProjectType::Datapack);
        } finally {
            Facade::clearResolvedInstance(InstalledProjectService::class);
            Container::setInstance($previousContainer);
            Facade::setFacadeApplication($previousFacadeApplication);
        }
    }

    #[TestWith([[['name' => 'Example.jar', 'file' => true]], false])]
    #[TestWith([[['name' => 'example.jar', 'file' => false, 'directory' => true]], false])]
    #[TestWith([[['name' => 'example.jar', 'file' => true, 'symlink' => true]], false])]
    #[TestWith([[['name' => 'example.jar', 'file' => false]], false])]
    #[TestWith([[['name' => 'example.jar', 'file' => true, 'mode' => 'prw-------']], false])]
    #[TestWith([[['name' => 'example.jar', 'file' => true, 'size' => 11]], false])]
    #[TestWith([[['name' => 'example.jar', 'file' => true, 'size' => 10, 'modified' => 'old', 'created' => 'new-change']], false])]
    #[TestWith([[], true])]
    public function test_uninstall_never_sends_delete_for_a_changed_or_missing_archive(array $listing, bool $absent): void
    {
        $previousContainer = Container::getInstance();
        $previousFacade = Facade::getFacadeApplication();
        $container = new Container();
        $service = Mockery::mock(InstalledProjectService::class);
        $server = new Server();
        $files = Mockery::mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->with($server)->andReturnSelf();
        $files->shouldReceive('getDirectory')->with('plugins')->andReturn($listing);
        $files->shouldNotReceive('deleteFiles');
        if ($absent) {
            $service->shouldReceive('removeModMetadata')->once()->andReturn(true);
            $service->shouldReceive('applyFileChangeToScanResult')->once()->with($server, ProjectType::Plugin, null, 'example.jar', false, null);
        } else {
            $service->shouldNotReceive('removeModMetadata');
            $service->shouldNotReceive('applyFileChangeToScanResult');
        }
        $service->shouldNotReceive('captureManagedArchiveChange');
        $service->shouldReceive('getProjectFolder')->andReturn('plugins');
        $original = ['source' => 'modrinth', 'project_id' => 'example', 'project_slug' => 'example',
            'project_title' => 'Example', 'filename' => 'example.jar', 'version_id' => 'v1',
            'version_number' => '1.0', 'installed_at' => '2026-07-01T00:00:00Z',
            'file_signature' => ['size' => 10, 'modified_at' => 'old', 'changed_at' => 'old-change']];
        $document = InstalledMetadataDocument::empty()->withInstalledMods([$original]);
        $service->shouldReceive('getInstalledMetadataReadResult')->andReturn(
            new InstalledMetadataReadResult($document, InstalledMetadataReadStatus::Current),
        );
        $container->instance(InstalledProjectService::class, $service);
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        try {
            if (!$absent) {
                $this->expectExceptionMessage('Rescan installed files before uninstalling.');
            }
            $page = new TestableModManagerPage();
            $page->returnNullInstalledOperationForTest = true;
            $unknownFiles = new ReflectionProperty(ModManagerPage::class, 'unknownFiles');
            $unknownFiles->setValue($page, ['example.jar', 'other.jar']);
            (new \ReflectionMethod(ModManagerPage::class, 'performUninstall'))->invoke(
                $page, $server, $files, ['project_id' => 'example', 'source' => 'modrinth'], ProjectType::Plugin,
            );
            self::assertSame(['other.jar'], $unknownFiles->getValue($page));
        } finally {
            Facade::clearResolvedInstance(InstalledProjectService::class);
            Container::setInstance($previousContainer);
            Facade::setFacadeApplication($previousFacade);
        }
    }

    #[TestWith(['[]', true])]
    #[TestWith(['[{"name":"Example.jar","file":true}]', false])]
    #[TestWith(['[{"name":"example.jar","file":true,"size":99}]', false])]
    #[TestWith(['[{"file":true}]', false])]
    #[TestWith(['{}', false])]
    #[TestWith(['{"result":[]}', false])]
    #[TestWith(['[', false])]
    #[TestWith(['[]', false, 500])]
    #[TestWith([null, false])]
    public function test_uninstall_reconciles_only_after_confirming_absence(?string $body, bool $absent, int $status = 200): void
    {
        $previousContainer = Container::getInstance();
        $previousFacade = Facade::getFacadeApplication();
        $container = new Container();
        $service = Mockery::mock(InstalledProjectService::class);
        $server = new Server();
        $files = Mockery::mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->with($server)->andReturnSelf();
        $lost = new ConnectionException('Lost deletion acknowledgement');
        $listing = [['name' => 'example.jar', 'file' => true]];
        $files->shouldReceive('getDirectory')->with('plugins')->once()->ordered()->andReturn($listing);
        $files->shouldReceive('deleteFiles')->once()->ordered()->with('/', ['plugins/example.jar'])->andThrow($lost);
        $server->uuid = 'server-test';
        $recheck = $files->shouldReceive('getHttpClient')->withNoArgs()->once()->ordered();
        if ($body === null) {
            $recheck->andThrow(new \RuntimeException('Listing unavailable'));
        } else {
            $http = new Factory();
            $http->preventStrayRequests();
            $http->fake(['https://wings.invalid/api/servers/server-test/files/list-directory?directory=plugins' => $http->response($body, $status, ['Content-Type' => 'application/json'])]);
            $recheck->andReturn($http->baseUrl('https://wings.invalid'));
        }
        $verify = static fn (): ?string => 'verified';
        $service->shouldReceive('captureManagedArchiveChange')->once()->with($server, $files, ProjectType::Plugin, 'plugins', $listing)->andReturn($verify);
        if ($absent) {
            $service->shouldReceive('removeModMetadata')->once()->with($server, $files, 'example', ProjectType::Plugin, ProjectSourceKey::Modrinth)->andReturn(true);
            $service->shouldReceive('applyFileChangeToScanResult')->once()->with($server, ProjectType::Plugin, null, 'example.jar', false, null);
        } else {
            $service->shouldNotReceive('removeModMetadata');
            $service->shouldNotReceive('applyFileChangeToScanResult');
        }
        $service->shouldReceive('getProjectFolder')->andReturn('plugins');
        $installed = ['source' => 'modrinth', 'project_id' => 'example', 'project_slug' => 'example',
            'project_title' => 'Example', 'filename' => 'example.jar', 'version_id' => 'v1',
            'version_number' => '1.0', 'installed_at' => '2026-07-01T00:00:00Z',
            'file_signature' => ['size' => 10, 'modified_at' => 'old', 'changed_at' => 'old-change']];
        $document = InstalledMetadataDocument::empty()->withInstalledMods([$installed]);
        $service->shouldReceive('getInstalledMetadataReadResult')->andReturn(
            new InstalledMetadataReadResult($document, InstalledMetadataReadStatus::Current),
        );
        $container->instance(InstalledProjectService::class, $service);
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        try {
            $page = new TestableModManagerPage();
            $page->returnNullInstalledOperationForTest = true;
            $statuses = new ReflectionProperty(ModManagerPage::class, 'updateStatusByKey');
            $versions = new ReflectionProperty(ModManagerPage::class, 'latestVersionsCache');
            $statuses->setValue($page, ['modrinth:example' => InstalledUpdateStatus::Checking, 'hangar:example' => InstalledUpdateStatus::Checking]);
            $versions->setValue($page, ['modrinth:example' => ['id' => 'v2'], 'hangar:example' => ['id' => 'v3']]);

            try {
                (new \ReflectionMethod(ModManagerPage::class, 'performUninstall'))->invoke(
                    $page, $server, $files, ['project_id' => 'example', 'source' => 'modrinth'], ProjectType::Plugin,
                );
            } catch (ConnectionException $failure) {
                self::assertFalse($absent);
                self::assertSame($lost, $failure);

                return;
            }
            self::assertTrue($absent);
            self::assertSame(['hangar:example' => InstalledUpdateStatus::Checking], $statuses->getValue($page));
            self::assertSame(['hangar:example' => ['id' => 'v3']], $versions->getValue($page));
        } finally {
            Facade::clearResolvedInstance(InstalledProjectService::class);
            Container::setInstance($previousContainer);
            Facade::setFacadeApplication($previousFacade);
        }

    }

    public function test_uninstall_forgets_only_the_deleted_projects_update_status(): void
    {
        $previousContainer = Container::getInstance();
        $previousFacade = Facade::getFacadeApplication();
        $container = new Container();
        $service = Mockery::mock(InstalledProjectService::class);
        $server = new Server();
        $files = Mockery::mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->with($server)->andReturnSelf();
        $files->shouldReceive('getDirectory')->with('plugins')->andReturn([['name' => 'example.jar', 'file' => true]]);
        $files->shouldReceive('deleteFiles')->once()->with('/', ['plugins/example.jar'])->andReturn(new \Illuminate\Http\Client\Response(new Response(204)));
        $service->shouldReceive('removeModMetadata')->once()->with($server, $files, 'example', ProjectType::Plugin, ProjectSourceKey::Modrinth)->andReturn(true);
        $verify = static fn (): ?string => 'verified';
        $service->shouldReceive('captureManagedArchiveChange')->once()->with($server, $files, ProjectType::Plugin, 'plugins', [['name' => 'example.jar', 'file' => true]])->andReturn($verify);
        $service->shouldReceive('applyFileChangeToScanResult')->once()->with($server, ProjectType::Plugin, null, 'example.jar', false, $verify);
        $service->shouldReceive('getProjectFolder')->andReturn('plugins');
        $installed = ['source' => 'modrinth', 'project_id' => 'example', 'project_slug' => 'example',
            'project_title' => 'Example', 'filename' => 'example.jar', 'version_id' => 'v1',
            'version_number' => '1.0', 'installed_at' => '2026-07-01T00:00:00Z',
            'file_signature' => ['size' => 10, 'modified_at' => 'old', 'changed_at' => 'old-change']];
        $document = InstalledMetadataDocument::empty()->withInstalledMods([$installed]);
        $service->shouldReceive('getInstalledMetadataReadResult')->andReturn(
            new InstalledMetadataReadResult($document, InstalledMetadataReadStatus::Current),
        );
        $container->instance(InstalledProjectService::class, $service);
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        try {
            $page = new TestableModManagerPage();
            $page->returnNullInstalledOperationForTest = true;
            $statuses = new ReflectionProperty(ModManagerPage::class, 'updateStatusByKey');
            $versions = new ReflectionProperty(ModManagerPage::class, 'latestVersionsCache');
            $statuses->setValue($page, ['modrinth:example' => InstalledUpdateStatus::Checking, 'hangar:example' => InstalledUpdateStatus::Checking]);
            $versions->setValue($page, ['modrinth:example' => ['id' => 'v2'], 'hangar:example' => ['id' => 'v3']]);

            (new \ReflectionMethod(ModManagerPage::class, 'performUninstall'))->invoke(
                $page, $server, $files, ['project_id' => 'example', 'source' => 'modrinth'], ProjectType::Plugin,
            );
            self::assertSame(['hangar:example' => InstalledUpdateStatus::Checking], $statuses->getValue($page));
            self::assertSame(['hangar:example' => ['id' => 'v3']], $versions->getValue($page));
        } finally {
            Facade::clearResolvedInstance(InstalledProjectService::class);
            Container::setInstance($previousContainer);
            Facade::setFacadeApplication($previousFacade);
        }
    }

    public function test_uninstall_retries_only_metadata_and_reports_persistent_failure(): void
    {
        foreach ([true, false] as $retrySucceeded) {
            $previousContainer = Container::getInstance();
            $previousFacade = Facade::getFacadeApplication();
            $container = new Container();
            $service = Mockery::mock(InstalledProjectService::class);
            $server = new Server();
            $files = Mockery::mock(DaemonFileRepository::class);
            $files->shouldReceive('setServer')->with($server)->andReturnSelf();
            $files->shouldReceive('getDirectory')->with('plugins')->andReturn([
                ['name' => 'example.jar', 'file' => true],
            ]);
            $files->shouldReceive('deleteFiles')->once()->with('/', ['plugins/example.jar'])
                ->andReturn(new \Illuminate\Http\Client\Response(new Response(204)));
            $service->shouldReceive('removeModMetadata')->twice()->andReturn(false, $retrySucceeded);
            $verify = static fn (): ?string => 'verified';
            $service->shouldReceive('captureManagedArchiveChange')->once()->andReturn($verify);
            $service->shouldReceive('applyFileChangeToScanResult')->once()->with($server, ProjectType::Plugin, null, 'example.jar', false, $retrySucceeded ? $verify : null);
            $logger = Mockery::mock(LoggerInterface::class);
            $logger->shouldReceive('warning')->times($retrySucceeded ? 0 : 1);
            $container->instance('log', $logger);
            $service->shouldReceive('getProjectFolder')->andReturn('plugins');
            $original = ['source' => 'modrinth', 'project_id' => 'example', 'project_slug' => 'example',
                'project_title' => 'Example', 'filename' => 'example.jar', 'version_id' => 'v1',
                'version_number' => '1.0', 'installed_at' => '2026-07-01T00:00:00Z'];
            $document = InstalledMetadataDocument::empty()->withInstalledMods([$original]);
            $service->shouldReceive('getInstalledMetadataReadResult')->andReturn(
                new InstalledMetadataReadResult($document, InstalledMetadataReadStatus::Current),
            );
            $container->instance(InstalledProjectService::class, $service);
            Container::setInstance($container);
            Facade::setFacadeApplication($container);

            try {
                $page = new TestableModManagerPage();
                $page->returnNullInstalledOperationForTest = true;
                try {
                    (new \ReflectionMethod(ModManagerPage::class, 'performUninstall'))->invoke(
                        $page, $server, $files, ['project_id' => 'example', 'source' => 'modrinth'], ProjectType::Plugin,
                    );
                    self::assertTrue($retrySucceeded, 'A partial uninstall must not report success.');
                } catch (\Exception $error) {
                    self::assertFalse($retrySucceeded);
                    self::assertStringContainsString('The archive was removed, but its installed metadata could not be saved.', $error->getMessage());
                }
            } finally {
                Facade::clearResolvedInstance(InstalledProjectService::class);
                Facade::clearResolvedInstance('log');
                Container::setInstance($previousContainer);
                Facade::setFacadeApplication($previousFacade);
            }
        }
    }

    public function test_cached_installed_tab_badge_reads_current_scan_count(): void
    {
        $previousContainer = Container::getInstance();
        $container = new Container();
        $container->instance('translator', new Translator(new ArrayLoader(), 'en'));
        Container::setInstance($container);

        try {
            $page = new class extends ModManagerPage
            {
                protected function getCatalogSources(): array
                {
                    return [];
                }

                protected function canScanInstalledProjects(): bool
                {
                    return true;
                }

                public function applyScanResultForTest(?InstalledScanResult $scanResult): void
                {
                    $this->setInstalledScanResult($scanResult);
                }
            };

            $tab = $page->getCachedTabs()['installed'];
            self::assertNull($tab->getBadge());

            $page->applyScanResultForTest(InstalledScanResult::success([], 4));
            self::assertSame('4', $tab->getBadge());
            self::assertTrue($page->installedScanDataReady);

            $page->applyScanResultForTest(InstalledScanResult::success([], 0));
            self::assertSame('0', $tab->getBadge());

            $page->applyScanResultForTest(null);
            self::assertNull($tab->getBadge());
            self::assertFalse($page->installedScanDataReady);
            self::assertSame($tab, $page->getCachedTabs()['installed']);
        } finally {
            Container::setInstance($previousContainer);
        }
    }

    public function test_catalog_tab_keeps_polling_an_active_automatic_scan(): void
    {
        $page = new class extends ModManagerPage
        {
            public function shouldPollForTest(?InstalledOperationState $state): bool
            {
                return $this->shouldPollInstalledOperation($state);
            }
        };
        $page->activeTab = 'modrinth';

        $state = InstalledOperationState::queued(
            InstalledOperationManager::OPERATION_SCAN,
            42,
            ProjectType::Mod,
        );

        self::assertTrue($page->shouldPollForTest($state));
    }

    public function test_active_operation_poll_skips_render_only_when_its_payload_is_unchanged(): void
    {
        $page = new TestableModManagerPage();
        $page->activeTab = 'installed';
        $queued = InstalledOperationState::queued(
            InstalledOperationManager::OPERATION_SCAN,
            42,
            ProjectType::Plugin,
        );
        $page->applyInstalledOperationForTest($queued);

        self::assertTrue($page->shouldSkipInstalledOperationPollRenderForTest($queued->toCachePayload(), $queued));

        $running = $queued->running(10);
        $page->applyInstalledOperationForTest($running);

        self::assertFalse($page->shouldSkipInstalledOperationPollRenderForTest($queued->toCachePayload(), $running));
        self::assertTrue($page->shouldSkipInstalledOperationPollRenderForTest($running->toCachePayload(), $running));

        $completed = $running->completed();
        $page->applyInstalledOperationForTest($completed);

        self::assertFalse($page->shouldSkipInstalledOperationPollRenderForTest($running->toCachePayload(), $completed));
    }

    public function test_catalog_scan_progress_skips_render_while_installed_and_bulk_progress_do_not(): void
    {
        $page = new TestableModManagerPage();
        $page->activeTab = ProjectSourceKey::Modrinth->value;
        $queuedScan = InstalledOperationState::queued(
            InstalledOperationManager::OPERATION_SCAN,
            42,
            ProjectType::Plugin,
        );
        $runningScan = $queuedScan->running(10);
        $page->applyInstalledOperationForTest($runningScan);

        self::assertTrue($page->shouldSkipInstalledOperationPollRenderForTest($queuedScan->toCachePayload(), $runningScan));

        $page->activeTab = 'installed';
        self::assertFalse($page->shouldSkipInstalledOperationPollRenderForTest($queuedScan->toCachePayload(), $runningScan));

        $page->activeTab = ProjectSourceKey::Modrinth->value;
        $queuedBulk = InstalledOperationState::queued(
            InstalledOperationManager::OPERATION_BULK_UPDATE,
            42,
            ProjectType::Plugin,
        );
        $runningBulk = $queuedBulk->running(10);
        $page->applyInstalledOperationForTest($runningBulk);

        self::assertFalse($page->shouldSkipInstalledOperationPollRenderForTest($queuedBulk->toCachePayload(), $runningBulk));
        self::assertFalse($page->shouldSkipInstalledOperationPollRenderForTest($runningScan->toCachePayload(), $runningScan->completed()));
    }

    public function test_scan_status_is_visible_only_when_installed_tab_observes_the_scan(): void
    {
        $page = new TestableModManagerPage();
        $scan = InstalledOperationState::queued(
            InstalledOperationManager::OPERATION_SCAN,
            42,
            ProjectType::Plugin,
        );

        $page->activeTab = ProjectSourceKey::Modrinth->value;
        $page->applyInstalledOperationForTest($scan);
        self::assertFalse($page->shouldShowOperationStatusForTest());
        self::assertNull($page->observedInstalledScan);

        $page->activeTab = 'installed';
        $page->applyInstalledOperationForTest($scan);
        self::assertTrue($page->shouldShowOperationStatusForTest());
        self::assertNotNull($page->observedInstalledScan);
    }

    public function test_scan_completion_is_short_lived_and_uses_an_absolute_deadline(): void
    {
        $page = new TestableModManagerPage();
        $page->activeTab = 'installed';
        $scan = InstalledOperationState::queued(
            InstalledOperationManager::OPERATION_SCAN,
            42,
            ProjectType::Datapack,
            now: new \DateTimeImmutable('-1 minute'),
        );
        $page->applyInstalledOperationForTest($scan);
        $completed = $scan->completed([], new \DateTimeImmutable('-1 second'));
        $page->applyInstalledOperationForTest($completed);
        $page->rememberScanCompletionForTest($completed);

        self::assertTrue($page->shouldShowOperationStatusForTest());
        $firstAttributes = $page->operationStatusAttributesForTest();
        $secondAttributes = $page->operationStatusAttributesForTest();
        self::assertSame($firstAttributes, $secondAttributes);
        self::assertArrayHasKey('x-init', $firstAttributes);
        self::assertStringContainsString('Date.now()', $firstAttributes['x-init']);

        $page->activeTab = ProjectSourceKey::Modrinth->value;
        self::assertFalse($page->shouldShowOperationStatusForTest());
    }

    public function test_expired_scan_completion_is_not_rendered(): void
    {
        $page = new TestableModManagerPage();
        $page->activeTab = 'installed';
        $scan = InstalledOperationState::queued(
            InstalledOperationManager::OPERATION_SCAN,
            42,
            ProjectType::Datapack,
            now: new \DateTimeImmutable('-2 minutes'),
        );
        $page->applyInstalledOperationForTest($scan);
        $completed = $scan->completed([], new \DateTimeImmutable('-30 seconds'));
        $page->applyInstalledOperationForTest($completed);
        $page->rememberScanCompletionForTest($completed);

        self::assertFalse($page->shouldShowOperationStatusForTest());
        self::assertSame([], $page->operationStatusAttributesForTest());
    }

    /**
     * Regression: an expired scan cache queued a scan on every page load
     * and showed "Scanning installed files queued" although nothing changed.
     * A background revalidation now stays out of the UI entirely.
     */
    public function test_background_scan_revalidation_is_not_rendered_or_announced(): void
    {
        $page = new TestableModManagerPage();
        $page->activeTab = 'installed';
        $scan = InstalledOperationState::queued(
            InstalledOperationManager::OPERATION_SCAN,
            42,
            ProjectType::Mod,
            ['background' => true],
        );

        $page->applyInstalledOperationForTest($scan);

        self::assertFalse($page->shouldShowOperationStatusForTest());
        self::assertTrue($page->pollInstalledOperations);
        self::assertTrue($page->shouldSkipInstalledOperationPollRenderForTest($page->installedOperation, $scan->running()));

        $completed = $scan->running()->completed(['background' => true]);
        $page->applyInstalledOperationForTest($completed);
        $page->rememberScanCompletionForTest($completed);

        self::assertFalse($page->shouldShowOperationStatusForTest());
    }

    public function test_explicit_scan_status_is_still_rendered(): void
    {
        $page = new TestableModManagerPage();
        $page->activeTab = 'installed';

        $page->applyInstalledOperationForTest(InstalledOperationState::queued(
            InstalledOperationManager::OPERATION_SCAN,
            42,
            ProjectType::Mod,
            ['background' => false],
        ));

        self::assertTrue($page->shouldShowOperationStatusForTest());
    }

    public function test_bulk_update_status_remains_rendered(): void
    {
        $page = new TestableModManagerPage();

        $page->installedOperation = InstalledOperationState::queued(
            InstalledOperationManager::OPERATION_BULK_UPDATE,
            42,
            ProjectType::Datapack,
        )->toCachePayload();
        self::assertTrue($page->shouldShowOperationStatusForTest());
    }

    public function test_finished_bulk_update_status_is_not_left_visible(): void
    {
        $page = new TestableModManagerPage();
        $page->installedOperation = InstalledOperationState::queued(
            InstalledOperationManager::OPERATION_BULK_UPDATE,
            42,
            ProjectType::Datapack,
        )->failed('failed')->toCachePayload();

        self::assertFalse($page->shouldShowOperationStatusForTest());
    }

    public function test_missing_shared_terminal_operation_refreshes_the_durable_scan_badge(): void
    {
        $page = new TestableModManagerPage();
        $page->returnNullInstalledOperationForTest = true;
        $page->pollInstalledOperations = true;

        $page->pollInstalledOperation();

        self::assertSame(1, $page->installedScanRefreshesForTest);
        self::assertSame(4, $page->installedFilesCount);
        self::assertTrue($page->installedScanDataReady);
        self::assertFalse($page->pollInstalledOperations);
    }

    public function test_malformed_external_dates_do_not_break_table_state_formatting(): void
    {
        $page = new TestableModManagerPage();

        self::assertSame('', $page->formatExternalProjectDateForTest('not-a-date'));
        self::assertSame('', $page->formatExternalProjectDateForTest(''));
        self::assertNotSame('', $page->formatExternalProjectDateForTest('2026-08-01T00:00:00Z'));
    }

    public function test_update_icon_does_not_duplicate_version_text_in_project_description(): void
    {
        $page = new TestableModManagerPage();

        self::assertSame('Project summary', $page->availableUpdateDescriptionForTest(['description' => 'Project summary']));
        self::assertNull($page->availableUpdateDescriptionForTest([]));
    }

    public function test_installed_search_and_description_helpers_are_unicode_safe(): void
    {
        $page = new TestableModManagerPage();
        $description = str_repeat('あ', 61);
        $truncated = $page->truncateProjectDescriptionForTest($description);

        self::assertSame(function_exists('mb_strtolower') ? 'éclair' : 'Éclair', $page->lowercaseInstalledSearchValueForTest('ÉCLAIR'));
        self::assertStringEndsWith('...', $truncated);
        self::assertSame(1, preg_match('//u', $truncated));
    }

    public function test_mutating_operation_reads_current_authoritative_metadata(): void
    {
        $previousContainer = Container::getInstance();
        $previousFacadeApplication = Facade::getFacadeApplication();
        $container = new Container();
        $service = Mockery::mock(InstalledProjectService::class);
        $server = new Server();
        $files = Mockery::mock(DaemonFileRepository::class);
        $document = InstalledMetadataDocument::fromArray(['schema_version' => 2, 'installed_mods' => [[
            'project_id' => 'project',
            'project_slug' => 'project',
            'project_title' => 'Project',
            'version_id' => 'old',
            'version_number' => '1.0.0',
            'filename' => 'old.jar',
            'installed_at' => '2026-08-01T00:00:00Z',
            'source' => ProjectSourceKey::GitHubReleases->value,
        ]]]);
        self::assertNotNull($document);
        $service->shouldReceive('getInstalledMetadataReadResult')
            ->once()
            ->with($server, $files, ProjectType::Plugin)
            ->andReturn(new InstalledMetadataReadResult($document, InstalledMetadataReadStatus::Current));
        $container->instance(InstalledProjectService::class, $service);
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        try {
            $installed = (new TestableModManagerPage())->currentInstalledModForOperationForTest(
                $server,
                $files,
                ProjectType::Plugin,
                'project',
                ProjectSourceKey::GitHubReleases,
            );

            self::assertSame('old.jar', $installed['filename']);
        } finally {
            Facade::clearResolvedInstance(InstalledProjectService::class);
            Container::setInstance($previousContainer);
            Facade::setFacadeApplication($previousFacadeApplication);
        }
    }

    public function test_uninstall_resolves_current_archive_and_protects_newly_tracked_files(): void
    {
        $previousContainer = Container::getInstance();
        $previousFacadeApplication = Facade::getFacadeApplication();
        $container = new Container();
        $service = Mockery::mock(InstalledProjectService::class);
        $server = new Server();
        $files = Mockery::mock(DaemonFileRepository::class);
        $document = InstalledMetadataDocument::fromArray(['schema_version' => 2, 'installed_mods' => [[
            'project_id' => 'project',
            'project_slug' => 'project',
            'project_title' => 'Project',
            'version_id' => 'new',
            'version_number' => '2.0.0',
            'filename' => 'New.jar',
            'installed_at' => '2026-08-01T00:00:00Z',
            'source' => ProjectSourceKey::GitHubReleases->value,
        ]]]);
        self::assertNotNull($document);
        $service->shouldReceive('getInstalledMetadataReadResult')
            ->times(3)
            ->with($server, $files, ProjectType::Plugin)
            ->andReturn(new InstalledMetadataReadResult($document, InstalledMetadataReadStatus::Current));
        $container->instance(InstalledProjectService::class, $service);
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        try {
            $page = new TestableModManagerPage();
            self::assertSame('New.jar', $page->uninstallFilenameForTest($server, $files, [
                'project_id' => 'project', 'filename' => 'old.jar',
            ]));
            self::assertSame('Custom.jar', $page->uninstallFilenameForTest($server, $files, [
                'title' => 'Custom.jar', 'untracked' => true,
            ]));
            $this->expectExceptionMessage('This file is now tracked.');
            $page->uninstallFilenameForTest($server, $files, ['title' => 'New.jar', 'untracked' => true]);
        } finally {
            Facade::clearResolvedInstance(InstalledProjectService::class);
            Container::setInstance($previousContainer);
            Facade::setFacadeApplication($previousFacadeApplication);
        }
    }

    public function test_mutating_operation_accepts_missing_metadata_as_an_empty_install(): void
    {
        $previousContainer = Container::getInstance();
        $previousFacadeApplication = Facade::getFacadeApplication();
        $container = new Container();
        $service = Mockery::mock(InstalledProjectService::class);
        $server = new Server();
        $files = Mockery::mock(DaemonFileRepository::class);
        $service->shouldReceive('getInstalledMetadataReadResult')
            ->once()
            ->with($server, $files, ProjectType::Plugin)
            ->andReturn(new InstalledMetadataReadResult(
                InstalledMetadataDocument::empty(),
                InstalledMetadataReadStatus::Missing,
            ));
        $container->instance(InstalledProjectService::class, $service);
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        try {
            self::assertNull((new TestableModManagerPage())->currentInstalledModForOperationForTest(
                $server,
                $files,
                ProjectType::Plugin,
                'project',
                ProjectSourceKey::GitHubReleases,
            ));
        } finally {
            Facade::clearResolvedInstance(InstalledProjectService::class);
            Container::setInstance($previousContainer);
            Facade::setFacadeApplication($previousFacadeApplication);
        }
    }

    public function test_catalog_tabs_exclude_sources_without_search_capability(): void
    {
        $page = $this->pageWithSources([
            $this->source(ProjectSourceKey::Modrinth, supportsSearch: true),
            $this->source(ProjectSourceKey::GitHubReleases, supportsSearch: false),
        ]);

        self::assertSame([ProjectSourceKey::Modrinth->value], $page->catalogSourceKeysForTest());
    }

    public function test_multi_source_catalog_defaults_to_the_first_visible_source(): void
    {
        $page = $this->pageWithSources([
            $this->source(ProjectSourceKey::CurseForge, supportsSearch: true),
            $this->source(ProjectSourceKey::Modrinth, supportsSearch: true),
        ]);

        self::assertSame(ProjectSourceKey::CurseForge->value, $page->getDefaultActiveTab());
    }

    public function test_catalog_source_is_canonicalized_for_url_and_installed_has_no_source(): void
    {
        $previousContainer = Container::getInstance();
        $container = new Container();
        $container->instance('translator', new Translator(new ArrayLoader(), 'en'));
        Container::setInstance($container);

        try {
            $page = $this->pageWithSources([
                $this->source(ProjectSourceKey::CurseForge, supportsSearch: true),
                $this->source(ProjectSourceKey::Modrinth, supportsSearch: true),
            ]);

            self::assertSame(ProjectSourceKey::CurseForge->value, $page->catalogTabForSourceTest(ProjectSourceKey::CurseForge->value));
            self::assertSame(ProjectSourceKey::CurseForge->value, $page->sourceForTabTest(ProjectSourceKey::CurseForge->value));
            self::assertNull($page->catalogTabForSourceTest('missing-source'));
            self::assertNull($page->catalogTabForSourceTest('installed'));
            self::assertNull($page->sourceForTabTest('installed'));
            self::assertSame(ProjectSourceKey::Modrinth->value, $page->syncSourceFromActiveTabForTest(ProjectSourceKey::Modrinth->value));
            self::assertNull($page->syncSourceFromActiveTabForTest('installed'));

            $singleSourcePage = $this->pageWithSources([
                $this->source(ProjectSourceKey::Modrinth, supportsSearch: true),
            ]);
            self::assertSame('all', $singleSourcePage->catalogTabForSourceTest(ProjectSourceKey::Modrinth->value));
            self::assertSame(ProjectSourceKey::Modrinth->value, $singleSourcePage->sourceForTabTest('all'));
        } finally {
            Container::setInstance($previousContainer);
        }
    }

    public function test_out_of_range_table_pages_are_clamped_to_the_last_real_page(): void
    {
        $page = new TestableModManagerPage();

        self::assertSame(71, $page->clampTablePageForTest(72, 1416));
        self::assertSame(71, $page->clampTablePageForTest(71, 1416));
        self::assertSame(1, $page->clampTablePageForTest(4, 0));
    }

    public function test_navigation_sort_uses_a_distinct_setting_for_each_project_type(): void
    {
        $previousContainer = Container::getInstance();
        $previousFacadeApplication = Facade::getFacadeApplication();
        $container = new Container();
        $config = new LaravelConfigRepository([
            'pelican-mod-manager' => [
                'navigation_sort' => [
                    'mod' => 10,
                    'plugin' => 20,
                    'datapack' => 30,
                ],
            ],
        ]);
        $container->instance('config', $config);
        $settings = Mockery::mock(new ServerModManagerSettings(new ServerModManagerSettingRepository()));
        $settings->shouldReceive('navigationSort')
            ->andReturnUsing(static fn (Server $server, ProjectType $type): int => (int) $config->get('pelican-mod-manager.navigation_sort.'.$type->value));
        $container->instance(ServerModManagerSettings::class, $settings);
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        try {
            $server = new Server();
            self::assertSame(10, TestableModManagerPage::navigationSortForTest(ProjectType::Mod, $server));
            self::assertSame(20, TestableModManagerPage::navigationSortForTest(ProjectType::Plugin, $server));
            self::assertSame(30, TestableModManagerPage::navigationSortForTest(ProjectType::Datapack, $server));
        } finally {
            Container::setInstance($previousContainer);
            Facade::setFacadeApplication($previousFacadeApplication);
        }
    }

    public function test_terminal_dispatch_failure_is_marked_handled_without_polling_again(): void
    {
        $page = new TestableModManagerPage();
        $page->pollInstalledOperations = true;
        $failed = InstalledOperationState::queued(
            InstalledOperationManager::OPERATION_SCAN,
            42,
            ProjectType::Datapack,
        )->failed('dispatch_failed');

        $page->markOperationHandledForTest($failed);

        self::assertSame($failed->operation.':'.$failed->terminalReceipt(), $page->handledInstalledOperation);
        self::assertFalse($page->pollInstalledOperations);
        self::assertFalse($page->shouldPollForTest($failed));
    }

    public function test_enrichment_poll_skips_render_when_the_visible_payload_is_unchanged(): void
    {
        $page = new TestableModManagerPage();
        $page->activeTab = 'installed';
        $page->pollEnrichment = true;
        $page->installedEnrichmentSignature = 'same-payload';
        $page->peekedEnrichmentSignatureForTest = 'same-payload';

        $this->isolatedEnrichmentPoll($page);

        self::assertSame(1, $page->pollEnrichmentSkipRenderCallsForTest);
        self::assertSame(0, $page->flushCachedTableRecordsCallsForTest);
        self::assertTrue($page->pollEnrichment);
        self::assertSame('same-payload', $page->installedEnrichmentSignature);
    }

    public function test_enrichment_poll_renders_when_a_background_fill_lands(): void
    {
        $page = new TestableModManagerPage();
        $page->activeTab = 'installed';
        $page->pollEnrichment = true;
        $page->installedEnrichmentSignature = 'placeholders';
        $page->peekedEnrichmentSignatureForTest = 'filled-icons';

        $page->pollEnrichment();

        self::assertSame(0, $page->pollEnrichmentSkipRenderCallsForTest);
        self::assertSame(1, $page->flushCachedTableRecordsCallsForTest);
        self::assertSame('filled-icons', $page->installedEnrichmentSignature);
    }

    public function test_enrichment_poll_on_a_catalog_tab_skips_render_when_the_payload_is_unchanged(): void
    {
        $page = new TestableModManagerPage();
        $page->activeTab = ProjectSourceKey::Modrinth->value;
        $page->pollEnrichment = true;
        $page->installedEnrichmentSignature = 'same-payload';
        $page->peekedEnrichmentSignatureForTest = 'same-payload';

        $this->isolatedEnrichmentPoll($page);

        self::assertSame(1, $page->pollEnrichmentSkipRenderCallsForTest);
        self::assertSame(0, $page->flushCachedTableRecordsCallsForTest);
        self::assertTrue($page->pollEnrichment);
        self::assertSame('same-payload', $page->installedEnrichmentSignature);
    }

    public function test_enrichment_poll_on_a_catalog_tab_reloads_pending_version_badges(): void
    {
        $page = new TestableModManagerPage();
        $page->activeTab = ProjectSourceKey::Modrinth->value;
        $page->pollEnrichment = true;
        $page->installedEnrichmentSignature = 'stale';
        $page->peekedEnrichmentSignatureForTest = 'filled';

        $page->pollEnrichment();

        self::assertTrue($page->pollEnrichment);
        self::assertSame('filled', $page->installedEnrichmentSignature);
        self::assertSame(0, $page->pollEnrichmentSkipRenderCallsForTest);
        self::assertSame(1, $page->flushCachedTableRecordsCallsForTest);
    }

    public function test_enrichment_poll_on_a_catalog_tab_is_idle_when_nothing_is_pending(): void
    {
        $page = new TestableModManagerPage();
        $page->activeTab = ProjectSourceKey::Modrinth->value;
        $page->pollEnrichment = false;
        $page->installedEnrichmentSignature = 'stale';

        $page->pollEnrichment();

        self::assertFalse($page->pollEnrichment);
        self::assertNull($page->installedEnrichmentSignature);
        self::assertSame(0, $page->flushCachedTableRecordsCallsForTest);
    }

    public function test_operation_poll_is_the_only_timer_when_operation_and_enrichment_are_pending(): void
    {
        $page = new TestableModManagerPage();
        $page->pollInstalledOperations = true;
        $page->pollEnrichment = true;

        self::assertSame(
            ['wire:poll.2s' => 'pollInstalledOperation'],
            $page->tablePollingAttributesForTest(),
        );

        $page->pollInstalledOperations = false;
        self::assertSame(
            ['wire:poll.5s' => 'pollEnrichment'],
            $page->tablePollingAttributesForTest(),
        );

        $page->pollEnrichment = false;
        self::assertSame([], $page->tablePollingAttributesForTest());
    }

    public function test_catalog_warm_skips_the_active_source_landing_page(): void
    {
        $page = $this->pageWithSources([
            $this->source(ProjectSourceKey::CurseForge, true),
            $this->source(ProjectSourceKey::Modrinth, true),
            $this->source(ProjectSourceKey::Hangar, true),
        ]);
        $page->activeTab = ProjectSourceKey::CurseForge->value;

        self::assertSame([
            ['sourceKey' => 'hangar', 'page' => 1],
            ['sourceKey' => 'modrinth', 'page' => 1],
            ['sourceKey' => 'curseforge', 'page' => 2],
        ], $page->catalogPagesToWarmForTest());
    }

    public function test_catalog_warm_skips_unconfigured_sources(): void
    {
        $page = $this->pageWithSources([
            $this->source(ProjectSourceKey::CurseForge, true, true),
            $this->source(ProjectSourceKey::Modrinth, true, false),
        ]);
        $page->activeTab = ProjectSourceKey::CurseForge->value;

        self::assertSame([
            ['sourceKey' => 'curseforge', 'page' => 2],
        ], $page->catalogPagesToWarmForTest());
    }

    public function test_catalog_warm_prefers_the_next_page_then_the_previous_page(): void
    {
        $page = $this->pageWithSources([
            $this->source(ProjectSourceKey::CurseForge, true),
            $this->source(ProjectSourceKey::Modrinth, true),
        ]);
        $page->activeTab = ProjectSourceKey::Modrinth->value;
        $page->tablePageForTest = 250;

        self::assertSame([
            ['sourceKey' => 'curseforge', 'page' => 1],
            ['sourceKey' => 'modrinth', 'page' => 251],
            ['sourceKey' => 'modrinth', 'page' => 249],
        ], $page->catalogPagesToWarmForTest());
        self::assertSame([
            ['sourceKey' => 'modrinth', 'page' => 251],
            ['sourceKey' => 'modrinth', 'page' => 249],
        ], $page->catalogPagesToWarmForTest(false));
    }

    public function test_catalog_warm_keeps_modrinth_pages_beyond_the_curseforge_index_cap(): void
    {
        $page = $this->pageWithSources([
            $this->source(ProjectSourceKey::Modrinth, true),
        ]);
        $page->activeTab = ProjectSourceKey::Modrinth->value;
        $page->tablePageForTest = 501;

        self::assertSame([
            ['sourceKey' => 'modrinth', 'page' => 502],
            ['sourceKey' => 'modrinth', 'page' => 500],
        ], $page->catalogPagesToWarmForTest());
    }

    public function test_catalog_warm_does_not_queue_curseforge_pages_past_the_api_cap(): void
    {
        $page = $this->pageWithSources([
            $this->source(ProjectSourceKey::CurseForge, true),
        ]);
        $page->activeTab = ProjectSourceKey::CurseForge->value;
        $page->tablePageForTest = 500;

        self::assertSame([
            ['sourceKey' => 'curseforge', 'page' => 499],
        ], $page->catalogPagesToWarmForTest());
    }

    public function test_catalog_warm_skips_adjacent_pages_when_searching(): void
    {
        $page = $this->pageWithSources([
            $this->source(ProjectSourceKey::CurseForge, true),
            $this->source(ProjectSourceKey::Modrinth, true),
        ]);
        $page->activeTab = ProjectSourceKey::CurseForge->value;
        $page->tablePageForTest = 3;
        $page->tableSearchForTest = 'jei';

        self::assertSame([
            ['sourceKey' => 'modrinth', 'page' => 1],
        ], $page->catalogPagesToWarmForTest());
        self::assertSame([], $page->catalogPagesToWarmForTest(false));
    }

    public function test_directory_poll_only_skips_the_matching_components_unbundled_render(): void
    {
        $poll = ['method' => 'pollInstalledChanges', 'params' => []];
        $action = ['method' => 'loadTable', 'params' => []];
        $component = static fn (string $id, array $calls, array $updates = []): array => [
            'snapshot' => json_encode(['memo' => ['id' => $id]], JSON_THROW_ON_ERROR),
            'calls' => $calls,
            'updates' => $updates,
        ];
        foreach ([
            'isolated' => [[$component('pmm', [$poll])], 1],
            'wrong component first' => [[$component('other', [$poll]), $component('pmm', [$poll, $action])], 0],
            'unrelated component first' => [[$component('other', [$action]), $component('pmm', [$poll])], 1],
            'same component an action' => [[$component('pmm', [$poll, $action])], 0],
            'same component model update' => [[$component('pmm', [$poll], ['tableSearch' => 'sodium'])], 0],
            'malformed snapshot' => [[['snapshot' => '{', 'calls' => [$poll], 'updates' => []]], 0],
        ] as $description => [$components, $count]) {
            $page = new TestableModManagerPage();
            $page->setId('pmm');
            $page->pollInstalledOperations = true; // This directory poll is a no-op.
            $this->withPollRequest($components, fn () => $page->pollInstalledChanges());

            self::assertSame($count, $page->pollEnrichmentSkipRenderCallsForTest, $description);
        }
    }

    private function withPollRequest(array $components, callable $callback): void
    {
        $previous = Container::getInstance();
        $container = new Container();
        $container->instance('request', Request::create('/livewire/update', 'POST', ['components' => $components]));
        Container::setInstance($container);
        try {
            $callback();
        } finally {
            Container::setInstance($previous);
        }
    }

    private function isolatedEnrichmentPoll(TestableModManagerPage $page): void
    {
        $page->setId('pmm');
        $this->withPollRequest([[
            'snapshot' => json_encode(['memo' => ['id' => 'pmm']], JSON_THROW_ON_ERROR),
            'updates' => [],
            'calls' => [['method' => 'pollEnrichment', 'params' => []]],
        ]], fn () => $page->pollEnrichment());
    }

    public function test_profiler_is_not_published_for_enrichment_polls(): void
    {
        $previousContainer = Container::getInstance();
        $previousFacade = Facade::getFacadeApplication();
        $request = Request::create('/livewire/update', 'POST', [
            'components' => [[
                'calls' => [['method' => 'pollEnrichment', 'params' => []]],
            ]],
        ]);
        $container = new Container();
        $container->instance('request', $request);
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        try {
            $page = new TestableModManagerPage();
            self::assertFalse($page->shouldPublishPerformanceProfilerForTest());

            $listRequest = Request::create('/livewire/update', 'POST', [
                'components' => [[
                    'calls' => [['method' => 'loadTable', 'params' => []]],
                ]],
            ]);
            $container->instance('request', $listRequest);
            self::assertTrue($page->shouldPublishPerformanceProfilerForTest());
        } finally {
            Container::setInstance($previousContainer);
            Facade::setFacadeApplication($previousFacade);
        }
    }

    public function test_catalog_records_peek_latest_versions_instead_of_blocking(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/src/Filament/Server/Pages/ModManagerPage.php');

        self::assertStringContainsString('$this->peekVisibleLatestVersions($hits, $server, $type);', $source);
        self::assertStringContainsString('$this->hydrateVisibleInstalledModsIndex($records, $server, $type);', $source);
        self::assertStringNotContainsString('function warmVisibleLatestVersions', $source);
    }

    public function test_resource_pack_deferred_load_does_not_use_archive_scan_cache(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/src/Filament/Server/Pages/ModManagerPage.php');
        $start = strpos($source, 'public function loadTable(): void');
        $end = strpos($source, 'public function applyTableColumnManager(', $start);

        self::assertIsInt($start);
        self::assertIsInt($end);
        $loadTable = substr($source, $start, $end - $start);

        self::assertStringContainsString('if ($type === ProjectType::ResourcePack)', $loadTable);
        self::assertStringContainsString('$this->getInstalledModsMetadata();', $loadTable);
        self::assertStringContainsString('ModManager::getHashScanCacheKey($server, $type)', $loadTable);
    }

    public function test_curseforge_datapack_external_links_use_the_data_packs_namespace(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/src/Filament/Server/Pages/ModManagerPage.php');

        self::assertStringContainsString("ProjectType::Datapack->value => 'data-packs'", $source);
        self::assertStringNotContainsString("ProjectType::Datapack->value => 'texture-packs'", $source);
    }

    public function test_initial_installed_tab_shows_checking_status_before_scan_data_is_ready(): void
    {
        $page = $this->pageWithSources([]);
        $page->activeTab = 'installed';
        $page->installedOperation = null;
        $page->installedScanDataReady = false;
        $page->pollInstalledOperations = true;

        self::assertTrue($page->shouldShowOperationStatusForTest());

        // Once scan data is ready and no active operation is running, hide it.
        $page->installedScanDataReady = true;
        self::assertFalse($page->shouldShowOperationStatusForTest());

        // Queue-warning state also remains visible when data is not ready.
        $page->installedScanDataReady = false;
        $page->pollInstalledOperations = false;
        $page->operationQueueWarningShown = true;
        self::assertTrue($page->shouldShowOperationStatusForTest());

        // Catalog tabs stay free of scan status indicators.
        $page->activeTab = 'modrinth';
        self::assertFalse($page->shouldShowOperationStatusForTest());
    }

    public function test_retry_delayed_enrichment_uses_gentle_poll_and_refreshes_when_signature_changes(): void
    {
        $page = $this->pageWithSources([]);
        $page->activeTab = 'installed';
        $page->pollInstalledOperations = false;
        $page->pollEnrichment = false;
        $page->pollEnrichmentRetry = true;
        $page->installedEnrichmentSignature = 'cooldown-sig';

        self::assertSame(['wire:poll.10s' => 'pollEnrichment'], $page->tablePollingAttributesForTest());

        // While signature is unchanged during cooldown, pollEnrichment skips re-render.
        $page->peekedEnrichmentSignatureForTest = 'cooldown-sig';
        $this->isolatedEnrichmentPoll($page);
        self::assertSame(1, $page->pollEnrichmentSkipRenderCallsForTest);
        self::assertSame(0, $page->flushCachedTableRecordsCallsForTest);

        // Once cooldown expires or metadata arrives, signature changes and table records flush.
        $page->peekedEnrichmentSignatureForTest = 'recovered-sig';
        $this->isolatedEnrichmentPoll($page);
        self::assertSame(1, $page->pollEnrichmentSkipRenderCallsForTest);
        self::assertSame(1, $page->flushCachedTableRecordsCallsForTest);
        self::assertSame('recovered-sig', $page->installedEnrichmentSignature);
    }

    /** @param array<int, ProjectSourceInterface> $sources */
    private function pageWithSources(array $sources): TestableModManagerPage
    {
        return new TestableModManagerPage($sources);
    }

    private function source(ProjectSourceKey $key, bool $supportsSearch, bool $configured = true): ProjectSourceInterface
    {
        $source = Mockery::mock(ProjectSourceInterface::class);
        $source->shouldReceive('getKey')->andReturn($key);
        $source->shouldReceive('getLabel')->andReturn($key->value);
        $source->shouldReceive('supportsSearch')->andReturn($supportsSearch);
        $source->shouldReceive('isConfigured')->andReturn($configured);

        return $source;
    }
}
