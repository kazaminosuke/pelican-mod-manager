<?php

namespace Kazaminosuke\ModManager\Filament\Server\Pages;

use App\Enums\SubuserPermission;
use App\Filament\Admin\Resources\Plugins\PluginResource;
use App\Filament\Server\Resources\Files\Pages\ListFiles;
use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use App\Services\Backups\InitiateBackupService;
use App\Traits\Filament\BlockAccessInConflict;
use Exception;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ViewField;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Resources\Concerns\HasTabs;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\ArrayRecord;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\TextSize;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Kazaminosuke\ModManager\Contracts\ProjectSourceInterface;
use Kazaminosuke\ModManager\Enums\InstalledUpdateStatus;
use Kazaminosuke\ModManager\Enums\MinecraftLoader;
use Kazaminosuke\ModManager\Enums\ModpackProvider;
use Kazaminosuke\ModManager\Enums\ProjectOperation;
use Kazaminosuke\ModManager\Enums\ProjectSourceKey;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Exceptions\CurseForgeManualFileException;
use Kazaminosuke\ModManager\Exceptions\DownloadUnavailableException;
use Kazaminosuke\ModManager\Exceptions\InstalledOperationBusyException;
use Kazaminosuke\ModManager\Exceptions\ModpackException;
use Kazaminosuke\ModManager\Exceptions\ProjectDownloadFailedException;
use Kazaminosuke\ModManager\Exceptions\VersionSelectionException;
use Kazaminosuke\ModManager\Facades\ModManager;
use Kazaminosuke\ModManager\Filament\Actions\CatalogRowAction;
use Kazaminosuke\ModManager\Filament\Components\ModpackCatalogTable;
use Kazaminosuke\ModManager\Jobs\BackgroundJob;
use Kazaminosuke\ModManager\Jobs\WarmCatalogSearch;
use Kazaminosuke\ModManager\ModManagerPlugin;
use Kazaminosuke\ModManager\Services\CalcitePluginConfiguration;
use Kazaminosuke\ModManager\Services\CurseForgeManualFiles;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Services\InstalledProjectMutationService;
use Kazaminosuke\ModManager\Services\InstalledProjectService;
use Kazaminosuke\ModManager\Services\InstalledProjectUpdateService;
use Kazaminosuke\ModManager\Services\ModpackCatalog;
use Kazaminosuke\ModManager\Services\ModpackDeployment;
use Kazaminosuke\ModManager\Services\ModpackInstallCoordinator;
use Kazaminosuke\ModManager\Services\ModpackInventory;
use Kazaminosuke\ModManager\Services\ModpackProvisioning;
use Kazaminosuke\ModManager\Services\ModpackUpdateWorkflow;
use Kazaminosuke\ModManager\Services\ResourcePackService;
use Kazaminosuke\ModManager\Services\ServerJarDetector;
use Kazaminosuke\ModManager\Services\VersionLookupCoordinator;
use Kazaminosuke\ModManager\Sources\CalciteSource;
use Kazaminosuke\ModManager\Sources\CurseForgeSource;
use Kazaminosuke\ModManager\Sources\HangarSource;
use Kazaminosuke\ModManager\Sources\ModrinthSource;
use Kazaminosuke\ModManager\Sources\SpigotSource;
use Kazaminosuke\ModManager\Support\CacheProfile;
use Kazaminosuke\ModManager\Support\CacheVersion;
use Kazaminosuke\ModManager\Support\CalciteUpdateReview;
use Kazaminosuke\ModManager\Support\CatalogCompatibilityOverride;
use Kazaminosuke\ModManager\Support\CatalogFields;
use Kazaminosuke\ModManager\Support\CatalogTileColumns;
use Kazaminosuke\ModManager\Support\CatalogVersionSelection;
use Kazaminosuke\ModManager\Support\CurseForgeFile;
use Kazaminosuke\ModManager\Support\EggProfileResolver;
use Kazaminosuke\ModManager\Support\InstalledMetadataDocument;
use Kazaminosuke\ModManager\Support\InstalledMetadataIndex;
use Kazaminosuke\ModManager\Support\InstalledMetadataReadStatus;
use Kazaminosuke\ModManager\Support\InstalledOperationLease;
use Kazaminosuke\ModManager\Support\InstalledOperationState;
use Kazaminosuke\ModManager\Support\InstalledScanResult;
use Kazaminosuke\ModManager\Support\LoaderCompatibility;
use Kazaminosuke\ModManager\Support\MinecraftVersionResolver;
use Kazaminosuke\ModManager\Support\ProjectIconUrl;
use Kazaminosuke\ModManager\Support\ProjectOperationAuthorizer;
use Kazaminosuke\ModManager\Support\ProjectPrimaryFile;
use Kazaminosuke\ModManager\Support\ProjectSourceRegistry;
use Kazaminosuke\ModManager\Support\RequestPerformanceProfiler;
use Kazaminosuke\ModManager\Support\ServerModManagerSettings;
use Kazaminosuke\ModManager\Support\WingsRemoteFilesystem;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithoutUrlPagination;
use RuntimeException;
use Throwable;

class ModManagerPage extends Page implements HasTable
{
    use BlockAccessInConflict;
    use HasTabs {
        HasTabs::updatedActiveTab as protected baseUpdatedActiveTab;
    }
    use InteractsWithTable {
        InteractsWithTable::applyTableColumnManager as protected baseApplyTableColumnManager;
        InteractsWithTable::bootedInteractsWithTable as protected baseBootedInteractsWithTable;
        InteractsWithTable::loadTable as protected baseLoadTable;
        InteractsWithTable::resetTableColumnManager as protected baseResetTableColumnManager;
        InteractsWithTable::removeTableFilter as protected baseRemoveTableFilter;
        InteractsWithTable::resolveTableRecord as protected baseResolveTableRecord;
        InteractsWithTable::updatedTableFilters as protected baseUpdatedTableFilters;
        InteractsWithTable::updatedTableSearch as protected baseUpdatedTableSearch;
    }
    use WithoutUrlPagination;

    /** Keep every catalog source and the table paginator on the same page size. */
    private const TABLE_PAGE_SIZE = 20;

    /** Bound direct URL input before it can become an upstream API offset. */
    private const MAX_CATALOG_PAGE = 10_000;

    /** CurseForge rejects index + page size values above 10,000. */
    private const MAX_CURSEFORGE_CATALOG_PAGE = 500;

    /** The catalog table has no Filament query-string identifier. */
    private const TABLE_PAGINATOR_NAME = 'page';

    /** A success outcome remains visible long enough to be read, but never persists. */
    private const INSTALLED_SCAN_COMPLETION_VISIBLE_SECONDS = 5;

    /** @var array<int, array{source: string, project_id: string, project_slug: string, project_title: string, version_id: string, version_number: string, filename: string, installed_at: string, author?: string}>|null */
    protected ?array $installedModsMetadata = null;

    /** @var array<string, array<string, mixed>>|null */
    protected ?array $installedModsIndex = null;

    /**
     * Current-page row index for project icons, rebuilt once per table render.
     *
     * @var array<string, int>|null
     */
    protected ?array $projectIconRowIndexMap = null;

    /** @var array<string, CatalogVersionSelection> Cache for version data by "source:project_id" */
    protected array $versionsCache = [];

    /** @var array<string, array<string, mixed>|null> Latest compatible version by "source:project_id" */
    protected array $latestVersionsCache = [];

    /**
     * Keys ("source:project_id") whose latest-version lookup was stale
     * or missing on the non-blocking peek path - a background
     * revalidation was queued rather than fetched inline. Set only by
     * peekVisibleLatestVersions() for both Installed and catalog rows.
     *
     * @var array<string, true>
     */
    protected array $pendingLatestVersionKeys = [];

    /** @var array<string, InstalledUpdateStatus> Request-local row states; never serialize candidate files to Livewire. */
    protected array $updateStatusByKey = [];

    /** @var array<int, ProjectSourceInterface>|null */
    protected ?array $availableSources = null;

    /** @var array<int, ProjectSourceInterface>|null */
    protected ?array $catalogSources = null;

    protected ?ProjectSourceInterface $currentSource = null;

    protected ?string $currentSourceTab = null;

    /** @var array<string, string>|null */
    protected ?array $catalogCategoryOptions = null;

    protected ?string $catalogCategoryOptionsKey = null;

    /** @var array<string, bool> */
    protected array $projectOperationPermissionMemo = [];

    /** @var array<string, Carbon|null> */
    protected array $externalProjectDateMemo = [];

    /** @var array<string> */
    protected array $unknownFiles = [];

    private bool $catalogSearchFailed = false;

    private bool $catalogFilteredPageEmpty = false;

    /**
     * The catalog sort is deliberately separate from Filament's table filters:
     * it changes result ordering but never narrows the result set.
     */
    #[Url(as: 'sort', history: true, keep: false, except: 'downloads')]
    public string $catalogSort = 'downloads';

    /** @var array<string, string> Browser-visible options for the toolbar select. */
    public array $catalogSortOptions = [];

    /** Shared catalog presentation mode ('list' table or 'panel' tile grid). */
    public string $catalogView = CatalogTileColumns::VIEW_LIST;

    /** Catalog filters are shareable and participate in browser back/forward. */
    #[Url(as: 'filters', history: true, keep: false)]
    public ?array $tableFilters = null;

    /** Catalog source only; Installed intentionally clears this query value. */
    #[Url(as: 'source', history: true, keep: false)]
    public ?string $source = null;

    /** Catalog page; page 1 is intentionally omitted from the URL. */
    #[Url(as: 'page', history: true, keep: false, except: 1)]
    public int $catalogPage = 1;

    /** Catalog-only compatibility overrides; null means use auto-detection. */
    #[Url(as: 'mc', history: true, keep: false)]
    public ?string $minecraftVersionOverride = null;

    #[Url(as: 'loader', history: true, keep: false)]
    public ?string $loaderOverride = null;

    protected bool $syncingCatalogUrl = false;

    /** Keep the default catalog source omitted while restoring a URL pop. */
    protected bool $preservingDefaultCatalogSource = false;

    /** Null until a successful installed-scan cache provides the Wings file count. */
    public ?int $installedFilesCount = null;

    /** @var array<string, mixed>|null Browser-safe status payload for the active background operation. */
    public ?array $installedOperation = null;

    /** Prevent a completed operation from refreshing the deferred table more than once. */
    public ?string $handledInstalledOperation = null;

    /**
     * The scan operation observed while this component was on the Installed
     * tab. Its queued-at timestamp is immutable across the scan lifecycle,
     * so it identifies one scan without exposing daemon details.
     */
    public ?string $observedInstalledScan = null;

    /**
     * @var array<string, mixed>|null A short-lived successful scan outcome
     *                                for the Installed tab only. It is component-local so an old
     *                                completion message never returns after a browser reload.
     */
    public ?array $installedScanCompletion = null;

    /** Avoid repeating the operator-facing queue configuration warning in one component session. */
    public bool $operationQueueWarningShown = false;

    /** Enable polling only while an Installed operation needs observation. */
    public bool $pollInstalledOperations = false;

    /** Detect a scan completed by another browser even when the count is unchanged. */
    #[Locked]
    public ?string $installedInventorySignature = null;

    /**
     * Enable a coarser, independent poll only while the Installed tab has
     * rows still waiting on a background enrichment fetch (icon/downloads/
     * date_modified or the latest-version/update badge). Deliberately kept
     * separate from pollInstalledOperations, which tracks scan/bulk-update
     * job state rather than passive cache-fill progress.
     */
    public bool $pollEnrichment = false;

    /**
     * Gentle follow-up poll while installed rows are in a short source-cache
     * failure cooldown (`retry_delayed`). Does not dispatch upstream requests
     * during cooldown; once the cooldown expires, pollEnrichment() re-peeks,
     * queues one retry warm job, and refreshes the table when metadata lands.
     */
    public bool $pollEnrichmentRetry = false;

    /**
     * Hash of the visible enrichment payload. Compared on pollEnrichment()
     * so an unchanged pending fill does not remorph the table every five
     * seconds. Shared by Installed and Catalog.
     */
    #[Locked]
    public ?string $installedEnrichmentSignature = null;

    /** Recheck settled badges even if the Installed directory never changes. */
    #[Locked]
    public ?int $nextInstalledUpdateCheck = null;

    /** The precise project and release pair in the open update dialog. */
    #[Locked]
    public ?string $updateReview = null;

    /** The installed and selected releases that a Versions action reviews. */
    #[Locked]
    public ?string $manualVersionReview = null;

    #[Locked]
    public array $bulkCalciteReview = [];

    /** @var array<string, array<string, mixed>> Confirmed Calcite configuration snapshots, keyed by plugin ID. */
    #[Locked]
    public array $calciteSettingsReviews = [];

    #[Locked]
    public ?array $calciteInstallReview = null;

    /**
     * Compact catalog-row identities used by pollEnrichment() to peek
     * latest-version fills without repeating search().
     *
     * @var array<int, array{project_id: string, source: string}>
     */
    #[Locked]
    public array $catalogEnrichmentPeekKeys = [];

    /**
     * The Spigot records the current Livewire snapshot actually rendered.
     * Filament must resolve actions against these stable IDs even if SWR
     * refreshes, reorders, or temporarily loses the server-side search page.
     *
     * @var array<string, array<string, mixed>>
     */
    #[Locked]
    public array $renderedSpigotRecords = [];

    /** Whether a still-valid scan result already exists, independent of background-operation state. */
    public bool $installedScanDataReady = false;

    /** Whether reading installed metadata failed during this request (Wings/read error). */
    protected bool $installedMetadataReadFailed = false;

    /**
     * The scan result read during this request. Not a Livewire property: it
     * is only used to decide whether this request should queue a scan.
     */
    protected ?InstalledScanResult $loadedInstalledScanResult = null;

    protected ?InstalledOperationState $preloadedModpackOperationState = null;

    /** Per-request timing state used only by temporary initial-load diagnostics. */
    protected bool $modManagerTimingEnabled = false;

    protected float $modManagerTimingStartedAt = 0.0;

    protected string $modManagerTimingRequestId = '';

    protected int $modManagerTimingVersionLookups = 0;

    protected int $modManagerTimingVersionLookupDurationMs = 0;

    /** Dispatch the initial catalog warm only after Filament has initialized the table. */
    protected bool $catalogWarmPending = false;

    /**
     * Display-only component state. Keeping this in the Livewire snapshot
     * avoids another server.properties read for every poll request; a page
     * reload still resolves the current value from Wings.
     */
    #[Locked]
    public ?string $datapackWorldName = null;

    protected bool $datapackWorldReadFailed = false;

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-packages';

    protected static ?string $slug = 'mod-manager';

    public static function getNavigationSort(): ?int
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return static::navigationSortFor(static::detectProjectType($server) ?? ProjectType::Mod, $server);
    }

    /**
     * The sidebar sorts by this value, and ShiftCoreNavigationRows (wired
     * through ModManagerPlugin::register() -> tenantMiddleware()) pushes any
     * core page sharing the number down first, so the value configured in
     * the admin tab lands on its literal row: 10 renders as the tenth entry
     * from the top, 11 as the eleventh. The middleware only claims rows for
     * pages whose canAccess() passes, so a hidden manager page never
     * displaces a core row.
     */
    protected static function navigationSortFor(ProjectType $type, Server $server): int
    {
        return app(ServerModManagerSettings::class)->navigationSort($server, $type);
    }

    /** @return array<int, ProjectType> */
    protected static function enabledProjectTypesForAccess(): array
    {
        return [ProjectType::Mod, ProjectType::Plugin];
    }

    protected static function detectProjectType(Server $server): ?ProjectType
    {
        return ProjectType::fromServer($server);
    }

    /**
     * Stage 8: an egg profile the auto-detection cascade recognizes as
     * plausibly Minecraft-related, but can't place automatically (a
     * modpack egg, or one this plugin has simply never seen before), still
     * makes this page accessible - content() then renders the manual-setup
     * notice/form instead of the normal catalog, rather than hiding the
     * page entirely the way an egg with nothing at all to do with
     * Minecraft correctly still does.
     *
     * MinecraftDatapackPage overrides needsManualEggSetup() back to always
     * false: the manual-setup prompt only ever appears once, on this page,
     * not duplicated on the datapack page too - see that class.
     */
    public static function canAccess(): bool
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        $settings = app(ServerModManagerSettings::class);

        $hasEnabledPageType = false;
        foreach (static::enabledProjectTypesForAccess() as $enabledType) {
            if ($settings->isTypeEnabled($server, $enabledType)) {
                $hasEnabledPageType = true;

                break;
            }
        }

        if (!$hasEnabledPageType) {
            return false;
        }

        $type = static::detectProjectType($server);

        return parent::canAccess()
            && ($type === null || $settings->isTypeEnabled($server, $type))
            && ($type !== null || static::needsManualEggSetup($server));
    }

    protected static function needsManualEggSetup(Server $server): bool
    {
        if (!(bool) config('pelican-mod-manager.egg_autodetect_enabled', true)) {
            return false;
        }

        return EggProfileResolver::resolve($server)->needsManualSetup();
    }

    public static function getNavigationLabel(): string
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        $type = static::detectProjectType($server);

        return $type?->getLabel() ?? 'Managed';
    }

    public static function getModelLabel(): string
    {
        return static::getNavigationLabel();
    }

    public static function getPluralModelLabel(): string
    {
        return static::getNavigationLabel();
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    public function boot(): void
    {
        $this->modManagerTimingEnabled = (bool) config('pelican-mod-manager.debug_timing', false);

        if (!$this->modManagerTimingEnabled) {
            return;
        }

        $this->modManagerTimingStartedAt = microtime(true);
        $this->modManagerTimingRequestId = bin2hex(random_bytes(6));
        $this->modManagerTimingVersionLookups = 0;
        $this->modManagerTimingVersionLookupDurationMs = 0;

        request()->attributes->set('mmr_timing_request_id', $this->modManagerTimingRequestId);
        request()->attributes->set('mmr_timing_started_at', $this->modManagerTimingStartedAt);
        RequestPerformanceProfiler::start($this->modManagerTimingRequestId);
    }

    public function rendering($view): void
    {
        RequestPerformanceProfiler::markRenderStart();
    }

    public function rendered($view, $html): void
    {
        RequestPerformanceProfiler::markRenderEnd();

        $previous = $this->renderedSpigotRecords;
        $this->renderedSpigotRecords = [];
        if (!$this->isSpigotCatalog()) {
            return;
        }

        $keyName = ArrayRecord::getKeyName();
        foreach ($this->cachedTableRecords ?? [] as $record) {
            if (is_array($record) && ($record['source'] ?? null) === ProjectSourceKey::Spigot->value && isset($record[$keyName])) {
                $this->renderedSpigotRecords[$record[$keyName]] = array_intersect_key($record, array_flip([
                    $keyName, 'source', 'project_id', 'title', 'slug', 'project_type',
                ]));
            }
        }

        // A modal can remain open while polling renders a refreshed page.
        $mountedKey = $this->mountedActions[0]['context']['recordKey'] ?? null;
        if (is_string($mountedKey) && isset($previous[$mountedKey])) {
            $this->renderedSpigotRecords[$mountedKey] ??= $previous[$mountedKey];
        }
    }

    private function isSpigotCatalog(): bool
    {
        return $this->activeTab !== 'installed' && $this->getCurrentSource() instanceof SpigotSource;
    }

    protected function resolveTableRecord(?string $key): Model|array|null
    {
        if ($this->isSpigotCatalog()) {
            return $key === null ? null : ($this->renderedSpigotRecords[$key] ?? null);
        }

        return $this->baseResolveTableRecord($key);
    }

    public function dehydrate(): void
    {
        if (!$this->isModManagerTimingEnabled()) {
            return;
        }

        $filterState = $this->tableFilters ?? [];
        RequestPerformanceProfiler::mergeContext([
            'source' => $this->activeTab,
            'page' => (int) $this->getTablePage(),
            'search' => (string) $this->getTableSearch(),
            'filters' => $filterState,
            'sort' => $this->catalogSort,
            'table_loaded' => (bool) $this->isTableLoaded,
            'php_ms' => $this->getModManagerTimingElapsedMs(),
            'version_lookup_count' => $this->modManagerTimingVersionLookups,
            'version_lookup_ms' => $this->modManagerTimingVersionLookupDurationMs,
        ]);

        Log::info('Mod manager timing', [
            'stage' => 'total_component_request',
            'request_id' => $this->modManagerTimingRequestId,
            'duration_ms' => $this->getModManagerTimingElapsedMs(),
            'request_path' => request()->path(),
            'table_loaded' => $this->isTableLoaded,
            'version_lookup_count' => $this->modManagerTimingVersionLookups,
            'version_lookup_duration_ms' => $this->modManagerTimingVersionLookupDurationMs,
        ]);

        if ($this->shouldPublishPerformanceProfiler()) {
            $this->dispatch(RequestPerformanceProfiler::EVENT, snapshot: RequestPerformanceProfiler::snapshot());
        }
    }

    /**
     * @return array<int, string>
     */
    protected function currentLivewireCallMethods(): array
    {
        $components = request()->input('components');
        if (!is_array($components) || $components === []) {
            return [];
        }

        $calls = $components[0]['calls'] ?? [];
        if (!is_array($calls)) {
            return [];
        }

        $methods = [];
        foreach ($calls as $call) {
            if (is_array($call) && is_string($call['method'] ?? null) && $call['method'] !== '') {
                $methods[] = $call['method'];
            }
        }

        return $methods;
    }

    private function isSoleLivewirePoll(string $method): bool
    {
        if (!app()->bound('request')) {
            return false;
        }

        $components = request()->input('components');
        $id = $this->getId();
        if (!is_array($components) || !is_string($id) || $id === '') {
            return false;
        }

        $matched = false;
        foreach ($components as $component) {
            $snapshot = $component['snapshot'] ?? null;
            if (!is_string($snapshot) || (json_decode($snapshot, true)['memo']['id'] ?? null) !== $id) {
                continue;
            }

            $calls = $component['calls'] ?? null;
            if ($matched || ($component['updates'] ?? null) !== []
                || !is_array($calls) || !array_is_list($calls) || count($calls) !== 1
                || ($calls[0]['method'] ?? null) !== $method) {
                return false;
            }

            $matched = true;
        }

        return $matched;
    }

    protected function shouldPublishPerformanceProfiler(): bool
    {
        $methods = $this->currentLivewireCallMethods();
        if ($methods === []) {
            return true;
        }

        foreach ($methods as $method) {
            if (!in_array($method, ['pollInstalledOperation', 'pollEnrichment', 'pollInstalledChanges'], true)) {
                return true;
            }
        }

        return false;
    }

    protected function getModManagerTimingElapsedMs(?float $timestamp = null): int
    {
        if (!$this->isModManagerTimingEnabled()) {
            return 0;
        }

        return (int) round((($timestamp ?? microtime(true)) - $this->modManagerTimingStartedAt) * 1000);
    }

    protected function isModManagerTimingEnabled(): bool
    {
        return $this->modManagerTimingEnabled;
    }

    public function mount(): void
    {
        $this->refreshInstalledScanDataReady();
        $this->loadDefaultActiveTab();
        $this->restoreCatalogStateFromUrl();
        $this->normalizeCatalogMultiSelectState();
        $requestedSort = request()->query->has('sort')
            ? $this->catalogSort
            : session()->get($this->getCatalogSortSessionKey(), 'downloads');
        $this->refreshCatalogSortOptions();
        $this->catalogSort = $this->normalizeCatalogSort($requestedSort);
        $this->catalogView = CatalogTileColumns::resolveInitialView();
        $this->rejectUnauthorizedInstalledTab();
        $this->normalizeCatalogCompatibilityOverrides();
        $this->configureCatalogCompatibilityOverride();
        $this->warmInstalledStateIfMissing();
        $this->catalogPage = $this->normalizeCatalogPage($this->catalogPage, $this->source);
        $this->paginators[self::TABLE_PAGINATOR_NAME] = $this->catalogPage;
        $this->refreshInstalledOperationState();
        $this->scheduleInstalledDirectoryCheck();
        $this->scheduleServerJarCheck();

        $this->catalogWarmPending = true;
    }

    /** The loader this page manages, the plugin API on a hybrid's plugin page. */
    protected static function pageLoader(Server $server): ?MinecraftLoader
    {
        return MinecraftLoader::forType($server, static::detectProjectType($server) ?? ProjectType::Mod);
    }

    /**
     * An egg that needs manual setup never gets an installed scan, which is
     * where the server JAR is otherwise re-checked. Ask the background
     * runner once instead; the page never waits for it.
     */
    protected function scheduleServerJarCheck(): void
    {
        if (!ServerJarDetector::enabled()) {
            return;
        }

        /** @var Server $server */
        $server = Filament::getTenant();
        if (!static::needsManualEggSetup($server)) {
            return;
        }

        try {
            app(InstalledOperationManager::class)->startBackgroundJob(
                BackgroundJob::IDENTIFY_SERVER_JAR,
                ['server_id' => (int) $server->getKey()],
                'identify-server-jar:'.$server->getKey(),
                600,
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function toggleCatalogView(): void
    {
        $this->changeCatalogView(
            $this->catalogView === CatalogTileColumns::VIEW_PANEL
                ? CatalogTileColumns::VIEW_LIST
                : CatalogTileColumns::VIEW_PANEL,
        );
    }

    public function restoreLegacyCatalogView(): void
    {
        if (CatalogTileColumns::storedView() === null) {
            $this->changeCatalogView(CatalogTileColumns::VIEW_PANEL);
        }
    }

    private function changeCatalogView(string $view): void
    {
        $this->syncCatalogView(CatalogTileColumns::storeView($view));
    }

    #[On(CatalogTileColumns::VIEW_CHANGED_EVENT)]
    public function syncCatalogView(mixed $view = null): void
    {
        $normalized = CatalogTileColumns::normalizeView($view);
        if ($this->catalogView === $normalized) {
            return;
        }

        $wasTileView = $this->isCatalogTileView();
        $this->catalogView = $normalized;
        if ($wasTileView === $this->isCatalogTileView()) {
            return;
        }

        if (isset($this->table)) {
            $this->table = $this->table($this->makeTable());
            $this->syncTableColumnManagerAfterViewChange();
        }

        $this->flushCachedTableRecords();
    }

    protected function syncTableColumnManagerAfterViewChange(): void
    {
        if (!isset($this->table) || $this->getTable()->hasColumnsLayout()) {
            return;
        }

        $this->cachedDefaultTableColumnState = null;
        $this->tableColumnsToggleStateByName = null;
        $this->initTableColumnManager();
    }

    public function hydrate(): void
    {
        $this->normalizeCatalogCompatibilityOverrides();
        $this->configureCatalogCompatibilityOverride();
    }

    /**
     * InteractsWithTable initializes its typed $table property in this hook,
     * which runs after the page's mount() method. Defer the initial warm until
     * that initialization has completed; subsequent Livewire updates already
     * hydrate the table before their updated* hooks run.
     */
    public function bootedInteractsWithTable(): void
    {
        $this->baseBootedInteractsWithTable();

        if (!$this->catalogWarmPending) {
            return;
        }

        $this->catalogWarmPending = false;
        $this->dispatchCatalogWarm();
    }

    /**
     * Warm likely-next catalog pages in the background. Hangar's
     * /projects call is ~1s, so its jobs are started first instead of
     * waiting behind Modrinth. All sources warm through persisted jobs.
     * The active source's current page is fetched by records()/loadTable.
     */
    protected function dispatchCatalogWarm(bool $includeOtherSources = true): void
    {
        if (!(bool) config('pelican-mod-manager.warm_catalog_enabled', true)) {
            return;
        }

        // A missing background dispatcher would run this inline, during mount(),
        // defeating the entire point (and potentially blocking this
        // request on a throttled or slow upstream call).
        $operations = app(InstalledOperationManager::class);
        if (!$operations->supportsAsyncDispatch()) {
            return;
        }

        /** @var Server $server */
        $server = Filament::getTenant();
        $type = static::detectProjectType($server);

        if (!$type) {
            return;
        }

        $loader = $type->getLoaderSlug($server);
        $mcVersion = ModManager::getMinecraftVersion($server);

        if ((!$loader && $type !== ProjectType::ResourcePack) || !$mcVersion) {
            return;
        }

        $loader ??= $type->value;

        foreach ($this->catalogPagesToWarm($includeOtherSources) as $page) {
            $source = $this->catalogSourceByKey($page['sourceKey']);
            if ($source !== null && $source->hasFreshCachedSearch(
                $server,
                $type,
                $page['page'],
                null,
                ['sort' => $this->catalogSort],
            )) {
                continue;
            }

            $job = new WarmCatalogSearch(
                $server->id,
                $page['sourceKey'],
                $type->value,
                $page['page'],
                $loader,
                $mcVersion,
                $this->catalogSort,
                $this->hasCatalogCompatibilityOverride(),
            );
            $operations->startBackgroundJob(
                BackgroundJob::WARM_SEARCH,
                [
                    'server_id' => $server->id,
                    'source_key' => $page['sourceKey'],
                    'project_type' => $type->value,
                    'page' => $page['page'],
                    'loader' => $loader,
                    'mc_version' => $mcVersion,
                    'sort' => $this->catalogSort,
                    'uses_compatibility_override' => $this->hasCatalogCompatibilityOverride(),
                ],
                $job->uniqueId(),
                $job->uniqueFor,
            );
        }
    }

    /**
     * Pages the current visit should warm in the background. The active
     * source's current page is omitted: records() (or the deferred
     * loadTable that follows a cold miss) already performs that fetch.
     *
     * Adjacent pages (p+1, then p-1) are queued only for the default
     * unfiltered catalog. Search/filter combinations use different cache
     * keys than WarmCatalogSearch, so prefetching them would spend the
     * throttle on unused entries.
     *
     * @return array<int, array{sourceKey: string, page: int}>
     */
    protected function catalogPagesToWarm(bool $includeOtherSources = true): array
    {
        $activeSourceKey = $this->getCurrentSource()?->getKey()->value;
        $otherSourcePages = [];
        $activeSourcePages = [];

        foreach ($this->getCatalogSources() as $source) {
            if (!$source->isConfigured() || !$source->supportsSearch()) {
                continue;
            }

            $sourceKey = $source->getKey()->value;

            if ($sourceKey === $activeSourceKey) {
                if ($this->shouldWarmAdjacentCatalogPages()) {
                    $activeSourcePages = $this->adjacentCatalogPagesToWarm(
                        $sourceKey,
                        $this->currentCatalogPageForWarm(),
                    );
                }

                continue;
            }

            if ($includeOtherSources) {
                $otherSourcePages[] = ['sourceKey' => $sourceKey, 'page' => 1];
            }
        }

        $pages = [...$otherSourcePages, ...$activeSourcePages];

        // Hangar search is the slowest catalog request. Preserve its former
        // dispatch priority without exposing a misleading immediate/queued
        // split: every target below is still the same queued job.
        return [
            ...array_values(array_filter(
                $pages,
                static fn (array $page): bool => $page['sourceKey'] === ProjectSourceKey::Hangar->value,
            )),
            ...array_values(array_filter(
                $pages,
                static fn (array $page): bool => $page['sourceKey'] !== ProjectSourceKey::Hangar->value,
            )),
        ];
    }

    protected function shouldWarmAdjacentCatalogPages(): bool
    {
        if (trim((string) $this->getTableSearch()) !== '') {
            return false;
        }

        return !collect($this->tableFilters ?? [])->flatten()->contains(
            static fn (mixed $value): bool => is_scalar($value) && trim((string) $value) !== '',
        );
    }

    protected function currentCatalogPageForWarm(): int
    {
        return $this->normalizeCatalogPage(
            $this->getTablePage(),
            $this->getCurrentSource()?->getKey()->value,
        );
    }

    /**
     * @return array<int, array{sourceKey: string, page: int}>
     */
    protected function adjacentCatalogPagesToWarm(string $sourceKey, int $currentPage): array
    {
        $currentPage = max(1, $currentPage);
        // CurseForge rejects index + pageSize above 10,000 (page 500 at
        // 20 hits). Do not apply that clamp to Modrinth: later pages stay
        // browsable and can still be warmed.
        $maxPage = $sourceKey === ProjectSourceKey::CurseForge->value ? 500 : null;
        $pages = [];
        $nextPage = $currentPage + 1;

        if ($maxPage === null || $nextPage <= $maxPage) {
            $pages[] = ['sourceKey' => $sourceKey, 'page' => $nextPage];
        }

        $previousPage = $currentPage - 1;

        if ($previousPage >= 1 && ($maxPage === null || $previousPage <= $maxPage)) {
            $pages[] = ['sourceKey' => $sourceKey, 'page' => $previousPage];
        }

        return $pages;
    }

    protected function catalogSourceByKey(string $sourceKey): ?ProjectSourceInterface
    {
        foreach ($this->getCatalogSources() as $source) {
            if ($source->getKey()->value === $sourceKey) {
                return $source;
            }
        }

        return null;
    }

    /**
     * A cheap cache-only check (no Wings API call, unlike the deferred
     * table's own scan) so the very first render already knows whether a
     * valid scan result exists - without this, installedScanDataReady stays
     * at its default false until the deferred table's records() closure
     * runs, so the status badge visibly flashes its "checking" state before
     * disappearing a moment later even when the data was ready all along.
     */
    protected function refreshInstalledScanDataReady(): void
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        $type = static::detectProjectType($server);

        if (!$type) {
            return;
        }

        if ($type === ProjectType::ResourcePack) {
            $this->getInstalledModsMetadata();

            return;
        }

        $scanCacheKey = ModManager::getHashScanCacheKey($server, $type);
        $this->setInstalledScanResult(InstalledScanResult::fromCache(Cache::get($scanCacheKey)), $server);
    }

    /**
     * Warm installed state from any Catalog entry point, not only after the
     * Installed tab is opened. A fresh scan result makes this a cheap no-op.
     * A missing result queues one visible scan; a stale result queues a
     * background revalidation while the cached data stays on screen. The
     * operation manager coalesces and throttles concurrent page loads.
     */
    protected function warmInstalledStateIfMissing(): void
    {
        $this->dispatchInstalledScanIfDue();
    }

    protected function dispatchInstalledScanIfDue(): void
    {
        if (!$this->canScanInstalledProjects()) {
            return;
        }

        /** @var Server $server */
        $server = Filament::getTenant();
        $type = static::detectProjectType($server);

        if ($type === ProjectType::ResourcePack) {
            return;
        }

        if (!$type) {
            return;
        }

        $actorUserId = $this->actorUserIdForScan();

        if ($actorUserId === null) {
            return;
        }

        $dispatch = app(InstalledOperationManager::class)->dispatchScanIfDue(
            $server,
            $type,
            $this->loadedInstalledScanResult,
            $actorUserId,
        );

        if ($dispatch === null) {
            return;
        }

        $state = $dispatch['state'];

        if ($state !== null) {
            $this->setInstalledOperationState($state);
        }

        // Without a scheduler a stale result simply stays on screen; only a
        // missing result needs the operator-facing warning.
        if ($dispatch['reason'] === 'sync_queue' && $this->loadedInstalledScanResult === null) {
            $this->operationQueueWarningShown = true;
            $this->pollInstalledOperations = false;

            Notification::make()
                ->title(trans('pelican-mod-manager::strings.operations.queue_required'))
                ->danger()
                ->send();
        }
    }

    protected function setInstalledScanResult(?InstalledScanResult $scanResult, ?Server $server = null): void
    {
        // A managed update can change the version without changing the
        // file listing, so acknowledge metadata and scan observations together.
        $this->installedInventorySignature = $scanResult === null ? null : hash('sha256', serialize([
            $scanResult->toCachePayload(),
            $server === null ? 0 : CacheVersion::hydration($server),
        ]));
        $this->loadedInstalledScanResult = $scanResult;
        $this->installedScanDataReady = $scanResult !== null;
        $this->installedFilesCount = $scanResult?->diskFileCount;
    }

    /** @return array<string, string> */
    protected function getCatalogSortOptions(): array
    {
        return match ($this->getCurrentSource()?->getKey()) {
            ProjectSourceKey::Modrinth => [
                'relevance' => trans('pelican-mod-manager::strings.table.sort.relevance'),
                'downloads' => trans('pelican-mod-manager::strings.table.sort.downloads'),
                'follows' => trans('pelican-mod-manager::strings.table.sort.follows'),
                'newest' => trans('pelican-mod-manager::strings.table.sort.newest'),
                'updated' => trans('pelican-mod-manager::strings.table.sort.updated'),
            ],
            ProjectSourceKey::CurseForge => [
                'relevance' => trans('pelican-mod-manager::strings.table.sort.relevance'),
                'popularity' => trans('pelican-mod-manager::strings.table.sort.popularity'),
                'updated' => trans('pelican-mod-manager::strings.table.sort.updated'),
                'created' => trans('pelican-mod-manager::strings.table.sort.created'),
                'downloads' => trans('pelican-mod-manager::strings.table.sort.downloads'),
            ],
            ProjectSourceKey::Hangar => [
                'stars' => trans('pelican-mod-manager::strings.table.sort.stars'),
                'recent_downloads' => trans('pelican-mod-manager::strings.table.sort.recent_downloads'),
                'downloads' => trans('pelican-mod-manager::strings.table.sort.downloads'),
                'updated' => trans('pelican-mod-manager::strings.table.sort.updated'),
                'newest' => trans('pelican-mod-manager::strings.table.sort.newest'),
            ],
            ProjectSourceKey::Calcite => [
                'relevance' => trans('pelican-mod-manager::strings.table.sort.relevance'),
                'updated' => trans('pelican-mod-manager::strings.table.sort.updated'),
            ],
            ProjectSourceKey::Spigot => [
                'downloads' => trans('pelican-mod-manager::strings.table.sort.downloads'),
                'updated' => trans('pelican-mod-manager::strings.table.sort.updated'),
                'newest' => trans('pelican-mod-manager::strings.table.sort.newest'),
            ],
            default => [
                'downloads' => trans('pelican-mod-manager::strings.table.sort.downloads'),
            ],
        };
    }

    protected function refreshCatalogSortOptions(): void
    {
        $this->catalogSortOptions = $this->getCatalogSortOptions();
    }

    protected function normalizeCatalogSort(mixed $sort): string
    {
        return is_string($sort) && array_key_exists($sort, $this->getCatalogSortOptions())
            ? $sort
            : 'downloads';
    }

    protected function getCatalogSortSessionKey(): string
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return 'pelican-mod-manager.catalog-sort.'.$server->getKey();
    }

    public function updatedCatalogSort(mixed $sort): void
    {
        $this->isTableLoaded = false;
        $this->catalogSort = $this->normalizeCatalogSort($sort);
        $this->refreshCatalogSortOptions();
        session()->put($this->getCatalogSortSessionKey(), $this->catalogSort);

        $this->resetPage(self::TABLE_PAGINATOR_NAME);
        $this->flushCachedTableRecords();
        $this->dispatchCatalogWarm();
    }

    public function updatedActiveTab(?string $activeTab): void
    {
        if ($activeTab === 'installed' && !$this->canScanInstalledProjects()) {
            $this->activeTab = $this->getDefaultActiveTab();
            $activeTab = is_string($this->activeTab) ? $this->activeTab : null;
        }

        $catalogPageBeforeTabChange = $this->catalogPage;
        $preserveCatalogPage = $this->shouldPreserveCatalogPageOnTabChange($activeTab);

        // Scan progress and its brief success outcome belong exclusively to
        // the Installed tab. Do not let a tab switch make a catalog visitor
        // see an operation that finished while they were browsing sources.
        if ($activeTab !== 'installed') {
            $this->observedInstalledScan = null;
            $this->installedScanCompletion = null;
            $this->installedEnrichmentSignature = null;
            $this->nextInstalledUpdateCheck = null;
        }

        $this->currentSource = null;
        $this->currentSourceTab = null;
        $this->catalogCategoryOptions = null;
        $this->catalogCategoryOptionsKey = null;
        $this->projectIconRowIndexMap = null;

        // Let Filament defer uncached catalog records on the new tab.
        $this->isTableLoaded = false;

        // HasTabs::updatedActiveTab() (aliased above) already resets the table's
        // page - each tab (source or "installed") paginates its own independent
        // result set, so a page number from the previous tab has no meaning here
        // (e.g. leaving Modrinth on page 909 and switching to a CurseForge tab
        // with far fewer results) - plus resets the column manager state. It was
        // being silently dropped by this method overriding it without calling it.
        $this->baseUpdatedActiveTab();
        $this->configureCatalogCompatibilityOverride();
        // A tab change starts a new result set. Let Livewire initialize page 1
        // from its default instead of carrying a literal `page=1` into the
        // URL, especially for Installed where page and source are not
        // meaningful query state.
        unset($this->paginators[self::TABLE_PAGINATOR_NAME]);
        $this->catalogPage = 1;
        $this->refreshInstalledScanDataReady();
        $this->warmInstalledStateIfMissing();
        $this->refreshInstalledOperationState();
        $this->scheduleInstalledDirectoryCheck();

        // Category IDs and the Modrinth-only environment filter are scoped to
        // a source tab, so discard them before Filament rebuilds the form.
        // Catalog sorting is an independent Livewire property and stays intact.
        $this->tableFilters = [];
        $this->tableDeferredFilters = [];
        $this->refreshCatalogSortOptions();
        $this->catalogSort = $this->normalizeCatalogSort($this->catalogSort);
        if (isset($this->table)) {
            $this->table = $this->table($this->makeTable());
            $this->syncTableColumnManagerAfterViewChange();
        }
        $this->resetTable();
        $this->queueHeaderScroll();
        $this->dispatchCatalogWarm();
        $this->syncSourceFromActiveTab($activeTab);
        // resetTable() above resets the paginator after the earlier lifecycle
        // hook, so clear it once more before Livewire serializes the URL.
        if ($preserveCatalogPage) {
            $this->paginators[self::TABLE_PAGINATOR_NAME] = $catalogPageBeforeTabChange;
            $this->catalogPage = $catalogPageBeforeTabChange;
        } else {
            unset($this->paginators[self::TABLE_PAGINATOR_NAME]);
            $this->catalogPage = 1;
        }
    }

    protected function shouldPreserveCatalogPageOnTabChange(?string $activeTab): bool
    {
        if ($activeTab === null || $activeTab === 'installed' || $this->catalogPage <= 1) {
            return false;
        }

        $tabSource = $this->sourceForTab($activeTab);

        return $this->source === $tabSource
            || ($this->source === null && $activeTab === $this->getDefaultActiveTab());
    }

    public function updatedSource(?string $source): void
    {
        if ($this->syncingCatalogUrl) {
            return;
        }

        $tab = $this->catalogTabForSource($source);
        $preserveDefaultCatalogSource = false;

        if ($tab === null) {
            $this->syncingCatalogUrl = true;
            $this->source = null;
            unset($this->paginators[self::TABLE_PAGINATOR_NAME]);
            $this->catalogPage = 1;
            $this->syncingCatalogUrl = false;
            $tab = $this->getDefaultActiveTab();
            $preserveDefaultCatalogSource = true;
        }

        if ($this->activeTab === $tab) {
            return;
        }

        $this->syncingCatalogUrl = true;
        $this->activeTab = $tab;
        $this->syncingCatalogUrl = false;

        $this->preservingDefaultCatalogSource = $preserveDefaultCatalogSource;

        try {
            $this->updatedActiveTab($tab);
        } finally {
            $this->preservingDefaultCatalogSource = false;
        }
    }

    public function updatedPaginators($page, $pageName): void
    {
        if ($pageName !== self::TABLE_PAGINATOR_NAME) {
            return;
        }

        $this->catalogPage = $this->normalizeCatalogPage($page, $this->source);
        $this->isTableLoaded = false;
        $this->queueHeaderScroll();
        $this->dispatchCatalogWarm(includeOtherSources: false);
    }

    public function updatedCatalogPage($page): void
    {
        $page = $this->normalizeCatalogPage($page, $this->source);
        $this->catalogPage = $page;
        $this->paginators[self::TABLE_PAGINATOR_NAME] = $page;
    }

    /**
     * Keep the paginator out of Livewire's built-in URL hook. Livewire's
     * PaginationUrl drops the `except` option while installing that hook, so
     * page 1 would remain in the URL. The public catalogPage property above
     * uses the normal Url attribute instead.
     *
     * @return array<string, never>
     */
    public function queryStringHandlesPagination(): array
    {
        return [];
    }

    protected function normalizeCatalogPage(mixed $page, ?string $sourceKey = null): int
    {
        $page = is_numeric($page) ? (int) $page : 1;
        $maximum = $sourceKey === ProjectSourceKey::CurseForge->value
            ? self::MAX_CURSEFORGE_CATALOG_PAGE
            : self::MAX_CATALOG_PAGE;

        return min($maximum, max(1, $page));
    }

    /**
     * Complete Filament's deferred initial table load, then resize the
     * newly-morphed table content just as we do after other table updates.
     */
    public function loadTable(): void
    {
        $startedAt = $this->isModManagerTimingEnabled() ? microtime(true) : 0.0;

        /** @var Server $server */
        $server = Filament::getTenant();
        $type = static::detectProjectType($server);

        if ($type === ProjectType::ResourcePack) {
            // Resource packs have no archive scan cache. Their direct
            // URL/SHA-1 metadata is the installed-state source of truth.
            $this->getInstalledModsMetadata();
        } else {
            $scanResult = $type === null
                ? null
                : InstalledScanResult::fromCache(
                    Cache::get(ModManager::getHashScanCacheKey($server, $type)),
                );
            $this->setInstalledScanResult($scanResult, $server);
        }

        if ($this->isModManagerTimingEnabled()) {
            Log::info('Mod manager timing', [
                'stage' => 'load_table_prepare',
                'request_id' => $this->modManagerTimingRequestId,
                'active_tab' => $this->activeTab,
                'started_after_ms' => $this->getModManagerTimingElapsedMs($startedAt),
                'finished_after_ms' => $this->getModManagerTimingElapsedMs(),
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]);
        }

        $this->baseLoadTable();
    }

    /**
     * Filament's deferred column manager does not update a
     * `tableColumnManager*` property. Its Alpine component directly invokes
     * this method via `$wire.call()` after copying its deferred state to
     * `tableColumns`, so this is the post-morph hook that actually runs when
     * the user presses "Apply columns".
     *
     * @param  array<int, array<string, mixed>>|null  $state
     */
    public function applyTableColumnManager(?array $state = null, bool $wasReordered = false): void
    {
        if (isset($this->table) && $this->getTable()->hasColumnsLayout()) {
            return;
        }

        $this->baseApplyTableColumnManager($state, $wasReordered);
    }

    public function resetTableColumnManager(): void
    {
        if (isset($this->table) && $this->getTable()->hasColumnsLayout()) {
            return;
        }

        $this->baseResetTableColumnManager();
    }

    public function updatedTableSearch(): void
    {
        $this->isTableLoaded = false;

        // CanSearchRecords::updatedTableSearch() (aliased above, since it's
        // pulled into InteractsWithTable from a nested trait) persists the
        // search term to the session and resets the page - both silently
        // dropped if this override doesn't call it. No queueHeaderScroll()
        // here unlike the other two triggers: yanking the page's scroll
        // position while the user is actively typing in the search box
        // would be disruptive, whereas a row count change is the whole
        // point of searching.
        $this->baseUpdatedTableSearch();
    }

    public function updatedTableFilters(): void
    {
        $this->isTableLoaded = false;
        $this->baseUpdatedTableFilters();
    }

    public function removeTableFilter(string $filterName, ?string $field = null, bool $isRemovingAllFilters = false): void
    {
        if (is_string($field) && str_starts_with($field, 'value__')) {
            $value = substr($field, 7);
            $values = $this->catalogFilterValues($this->tableFilters ?? [], $filterName);
            $this->tableFilters[$filterName]['values'] = array_values(array_filter(
                $values,
                static fn (string $candidate): bool => $candidate !== $value,
            ));
            $this->isTableLoaded = false;
            $this->tableDeferredFilters = $this->tableFilters;
            $this->applyTableFilters();
            $this->flushCachedTableRecords();

            return;
        }

        if ($filterName === 'catalog_advanced' && is_string($field) && str_starts_with($field, 'exclude__')) {
            $value = substr($field, 9);
            $values = $this->catalogAdvancedFilterValues($this->tableFilters ?? [], 'exclude_disclosures');
            $this->tableFilters['catalog_advanced']['exclude_disclosures'] = array_values(array_filter(
                $values,
                static fn (string $candidate): bool => $candidate !== $value,
            ));
            $this->isTableLoaded = false;
            $this->tableDeferredFilters = $this->tableFilters;
            $this->applyTableFilters();
            $this->flushCachedTableRecords();

            return;
        }

        $this->baseRemoveTableFilter($filterName, $field, $isRemovingAllFilters);
    }

    /**
     * Scroll a table page change to Filament's page title after layout settles.
     */
    protected function queueHeaderScroll(): void
    {
        $this->js("window.dispatchEvent(new CustomEvent('mmr:scroll-header'))");
    }

    /**
     * Sources enabled in this server's Mod Manager settings that support the
     * current page's project type. Provider capability and configuration are
     * still evaluated by ProjectSourceRegistry.
     *
     * @return array<int, ProjectSourceInterface>
     */
    protected function getAvailableSources(): array
    {
        if ($this->availableSources !== null) {
            return $this->availableSources;
        }

        /** @var Server $server */
        $server = Filament::getTenant();
        $type = static::detectProjectType($server);

        return $this->availableSources = $type
            ? app(ProjectSourceRegistry::class)->availableFor($server, $type)
            : [];
    }

    /**
     * Sources that can power a browsable catalog tab. Sources such as GitHub
     * Releases remain available for installed-file provenance and their
     * direct-tracking action, but must not produce an always-empty tab.
     *
     * @return array<int, ProjectSourceInterface>
     */
    protected function getCatalogSources(): array
    {
        if ($this->catalogSources !== null) {
            return $this->catalogSources;
        }

        return $this->catalogSources = array_values(array_filter(
            $this->getAvailableSources(),
            static fn (ProjectSourceInterface $source): bool => $source->supportsSearch(),
        ));
    }

    /**
     * The source backing the currently active tab. When only one catalog
     * source is available, it is used regardless of the tab key, since the
     * tab is the source's own catalog label rather than a per-source key.
     */
    protected function getCurrentSource(): ?ProjectSourceInterface
    {
        if ($this->currentSource !== null && $this->currentSourceTab === $this->activeTab) {
            return $this->currentSource;
        }

        $sources = $this->getCatalogSources();

        if (count($sources) <= 1) {
            $this->currentSource = $sources[0] ?? null;
            $this->currentSourceTab = $this->activeTab;

            return $this->currentSource;
        }

        foreach ($sources as $source) {
            if ($source->getKey()->value === $this->activeTab) {
                $this->currentSource = $source;
                $this->currentSourceTab = $this->activeTab;

                return $source;
            }
        }

        $this->currentSource = null;
        $this->currentSourceTab = $this->activeTab;

        return null;
    }

    /**
     * Catalog tabs are ordered by ProjectSourceRegistry. The first configured
     * catalog source is the initial tab, matching the visible tab order.
     */
    public function getDefaultActiveTab(): string|int|null
    {
        $sources = $this->getCatalogSources();

        if (count($sources) > 1) {
            return $sources[0]->getKey()->value;
        }

        return array_key_first($this->getCachedTabs());
    }

    protected function restoreCatalogStateFromUrl(): void
    {
        if ($this->source === null) {
            return;
        }

        $tab = $this->catalogTabForSource($this->source);

        if ($tab === null) {
            $this->source = null;
            unset($this->paginators[self::TABLE_PAGINATOR_NAME]);
            $this->catalogPage = 1;

            return;
        }

        $this->source = $this->sourceForTab($tab);
        $this->activeTab = $tab;
    }

    protected function rejectUnauthorizedInstalledTab(): void
    {
        if ($this->activeTab !== 'installed' || $this->canScanInstalledProjects()) {
            return;
        }

        $this->activeTab = $this->getDefaultActiveTab();
        $this->source = $this->sourceForTab($this->activeTab);
    }

    protected function catalogTabForSource(?string $source): ?string
    {
        if ($source === null || $source === '') {
            return null;
        }

        $sources = $this->getCatalogSources();

        if (count($sources) <= 1) {
            $onlySource = $sources[0]?->getKey()->value;

            return in_array($source, ['all', $onlySource], true) ? 'all' : null;
        }

        return array_key_exists($source, $this->getCachedTabs()) && $source !== 'installed'
            ? $source
            : null;
    }

    protected function sourceForTab(string|int|null $tab): ?string
    {
        if (!is_string($tab) || $tab === 'installed') {
            return null;
        }

        // With one source the visible catalog tab is named `all`, but the
        // source still has a stable URL identity. Keep an explicit source
        // selection copyable without leaking it into the Installed tab.
        if ($tab === 'all') {
            return $this->getCatalogSources()[0]?->getKey()->value;
        }

        return $this->catalogTabForSource($tab) === $tab ? $tab : null;
    }

    protected function syncSourceFromActiveTab(?string $activeTab): void
    {
        if ($this->syncingCatalogUrl || $this->preservingDefaultCatalogSource) {
            return;
        }

        $this->syncingCatalogUrl = true;
        $this->source = $this->sourceForTab($activeTab);
        $this->syncingCatalogUrl = false;
    }

    protected function getSourceLabel(?string $sourceKey): string
    {
        if (!$sourceKey) {
            return '';
        }

        $key = ProjectSourceKey::tryFrom($sourceKey);
        $source = $key ? app(ProjectSourceRegistry::class)->get($key) : null;

        return $source?->getLabel() ?? ucfirst($sourceKey);
    }

    /**
     * One tab per searchable source (when more than one is enabled for this
     * egg), plus the "Installed" tab with the cached scan's file count. A
     * source requiring setup is excluded by ProjectSourceRegistry, so no
     * unusable tab remains. When only one catalog source is available, its
     * label is shown instead of a misleading generic "All" tab.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $sources = $this->getCatalogSources();
        $tabs = [];

        if (count($sources) <= 1) {
            $tabs['all'] = Tab::make(($sources[0] ?? null)?->getLabel() ?? trans('pelican-mod-manager::strings.page.view_all'));
        } else {
            foreach ($sources as $source) {
                $tabs[$source->getKey()->value] = Tab::make($source->getLabel());
            }
        }

        if ($this->canScanInstalledProjects()) {
            // Filament caches the tab definition. Read the current scan count
            // at render time rather than changing Filament's internal cache.
            $tabs['installed'] = Tab::make(trans('pelican-mod-manager::strings.page.view_installed'))
                ->badge(fn (): ?int => $this->installedFilesCount !== null && $this->installedFilesCount >= 0
                    ? $this->installedFilesCount
                    : null);
        }

        return $tabs;
    }

    /**
     * Clamp stale/direct paginator state to a real page. LengthAwarePaginator
     * accepts a current page beyond its last page, which otherwise produces
     * an empty table with a misleading "0 to 0" summary.
     */
    protected function clampTablePage(int $page, int $total): int
    {
        $lastPage = max(1, (int) ceil($total / self::TABLE_PAGE_SIZE));

        return min(max(1, $page), $lastPage);
    }

    protected function synchronizeTablePage(int $page, int $total): int
    {
        $clampedPage = $this->clampTablePage($page, $total);

        if ($clampedPage !== $page) {
            // This runs from the records() callback itself. setPage() would
            // invoke updatedPaginators(), which deliberately returns this
            // table to deferred loading and discards the valid page we can
            // already render in this same response. Keep Livewire's public
            // paginator state in sync directly instead.
            $this->paginators[self::TABLE_PAGINATOR_NAME] = $clampedPage;
            $this->catalogPage = $clampedPage;
        }

        return $clampedPage;
    }

    private function readInstalledDisplayCache(string $key): mixed
    {
        try {
            return Cache::get($key);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    private function writeInstalledDisplayCache(string $key, int|\DateTimeInterface $ttl): void
    {
        try {
            Cache::put($key, $this->installedModsMetadata, $ttl);
        } catch (Throwable $exception) {
            // An advisory cache failure does not invalidate the Wings read.
            report($exception);
        }
    }

    /** @return array<int, array{source: string, project_id: string, project_slug: string, project_title: string, version_id: string, version_number: string, filename: string, installed_at: string}> */
    protected function getInstalledModsMetadata(): array
    {
        if (!$this->canScanInstalledProjects()) {
            return [];
        }

        if ($this->installedModsMetadata === null) {
            $startedAt = $this->isModManagerTimingEnabled() ? microtime(true) : 0.0;

            /** @var Server $server */
            $server = Filament::getTenant();
            /** @var DaemonFileRepository $fileRepository */
            $fileRepository = app(DaemonFileRepository::class);

            $type = static::detectProjectType($server);

            if ($type === ProjectType::ResourcePack) {
                $generation = CacheVersion::hydration($server);
                $cacheKey = "installed_metadata_display:v3:{$server->id}:resourcepack:{$generation}";
                $cached = $this->readInstalledDisplayCache($cacheKey);

                if (is_array($cached)) {
                    $this->installedModsMetadata = $cached;
                    $this->installedFilesCount = count($cached);
                    $this->installedScanDataReady = true;
                    $this->installedMetadataReadFailed = false;
                } else {
                    try {
                        $installed = app(ResourcePackService::class)->getActive($server, $fileRepository);
                        $this->installedModsMetadata = $installed === null ? [] : [$installed];
                        $this->installedFilesCount = $installed === null ? 0 : 1;
                        $this->installedScanDataReady = true;
                        $this->installedMetadataReadFailed = false;
                    } catch (Exception $exception) {
                        if (function_exists('report') && app()->bound(ExceptionHandler::class)) {
                            report($exception);
                        }
                        $this->installedModsMetadata = [];
                        $this->installedFilesCount = -1;
                        $this->installedScanDataReady = false;
                        $this->installedMetadataReadFailed = true;
                    }

                    if ($this->installedScanDataReady) {
                        $this->writeInstalledDisplayCache($cacheKey, InstalledOperationManager::DIRECTORY_PROBE_INTERVAL_SECONDS);
                    }
                }

                if ($this->installedScanDataReady) {
                    $this->installedInventorySignature = hash('sha256', serialize($this->installedModsMetadata));
                    app(InstalledMetadataIndex::class)->prime(
                        $server,
                        ProjectType::ResourcePack,
                        $generation,
                        $this->installedModsMetadata,
                    );
                }

                return $this->installedModsMetadata;
            }

            $generation = CacheVersion::hydration($server);
            $typeKey = $type instanceof ProjectType ? $type->value : 'unknown';
            $cacheKey = "installed_metadata_display:v2:{$server->id}:{$typeKey}:{$generation}";
            $cached = $this->readInstalledDisplayCache($cacheKey);
            $cacheHit = is_array($cached);
            $metadataStatus = 'cache';
            $canPrimeIndex = $cacheHit;

            if ($cacheHit) {
                $this->installedModsMetadata = $cached;
                $this->installedMetadataReadFailed = false;
            } else {
                $metadataResult = ModManager::getInstalledMetadataReadResult($server, $fileRepository, $type);
                $this->installedModsMetadata = $metadataResult->document->installedMods();
                $metadataStatus = $metadataResult->status->value;
                $this->installedMetadataReadFailed = !$metadataResult->isAuthoritative();

                // Never turn a transient Wings/metadata read failure into an
                // hour of an apparently empty Installed tab. A valid empty
                // current/legacy document remains authoritative and cacheable.
                //
                // The generation stamp in $cacheKey already invalidates this
                // entry on every write (install/update/uninstall/scan - see
                // InstalledMetadataRepository::write()), so this TTL is only
                // a safety net for edits made outside the plugin (e.g. via
                // the file manager). "Rescan" (scan_mods, below) writes the
                // metadata document unconditionally and so doubles as a
                // manual refresh for that case.
                if ($metadataResult->isAuthoritative()) {
                    $this->writeInstalledDisplayCache($cacheKey, now()->addHour());
                    $canPrimeIndex = true;
                }
            }

            if ($canPrimeIndex && $type instanceof ProjectType) {
                app(InstalledMetadataIndex::class)->prime(
                    $server,
                    $type,
                    $generation,
                    $this->installedModsMetadata,
                );
            }

            if ($this->isModManagerTimingEnabled()) {
                Log::info('Mod manager timing', [
                    'stage' => 'installed_metadata',
                    'request_id' => $this->modManagerTimingRequestId,
                    'cache_hit' => $cacheHit,
                    'metadata_status' => $metadataStatus,
                    'started_after_ms' => $this->getModManagerTimingElapsedMs($startedAt),
                    'finished_after_ms' => $this->getModManagerTimingElapsedMs(),
                    'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                    'entries' => count($this->installedModsMetadata),
                ]);
            }
        }

        return $this->installedModsMetadata;
    }

    /** @return array{source: string, project_id: string, project_slug: string, project_title: string, version_id: string, version_number: string, filename: string, installed_at: string, author?: string}|null */
    protected function getInstalledMod(string $projectId, string $sourceKey = ''): ?array
    {
        $sourceKey = $sourceKey !== '' ? $sourceKey : ProjectSourceKey::Modrinth->value;
        if ($this->installedModsIndex === null) {
            $this->installedModsIndex = [];

            foreach ($this->getInstalledModsMetadata() as $mod) {
                $key = ($mod['source'] ?? ProjectSourceKey::Modrinth->value).':'.$mod['project_id'];
                $this->installedModsIndex[$key] = $mod;
            }
        }

        return $this->installedModsIndex[$sourceKey.':'.$projectId] ?? null;
    }

    /**
     * Build only the current catalog page's installed-membership map. The
     * complete Wings metadata document is decoded once per hydration
     * generation, then later catalog renders use cache multi-get for their
     * visible identities. Installed-tab and mutation workflows deliberately
     * keep their authoritative full-document reads.
     *
     * @param array<int, array<string, mixed>> $records
     */
    protected function hydrateVisibleInstalledModsIndex(array $records, Server $server, ProjectType $type): void
    {
        if ($type === ProjectType::ResourcePack
            || $this->installedModsMetadata !== null
            || !$this->canScanInstalledProjects()) {
            return;
        }

        $identities = [];

        foreach ($records as $record) {
            $projectId = $record['project_id'] ?? null;
            $sourceKey = $record['source'] ?? null;

            if (is_string($projectId) && $projectId !== ''
                && is_string($sourceKey) && ProjectSourceKey::tryFrom($sourceKey) !== null) {
                $identities[] = InstalledMetadataIndex::identity($sourceKey, $projectId);
            }
        }

        if ($identities === []) {
            $this->installedModsIndex = [];

            return;
        }

        /** @var DaemonFileRepository $fileRepository */
        $fileRepository = app(DaemonFileRepository::class);
        $this->installedModsIndex = app(InstalledMetadataIndex::class)->getMany(
            $server,
            $type,
            CacheVersion::hydration($server),
            $identities,
            fn () => ModManager::getInstalledMetadataReadResult($server, $fileRepository, $type),
        );
    }

    /**
     * Read the metadata document directly before a mutating operation. The
     * component-local metadata cache is deliberately suitable for rendering,
     * but it must not decide whether a concurrent install is an Install or
     * Update operation (nor which old archive needs removing).
     *
     * @return array<string, mixed>|null
     *
     * @throws Exception
     */
    protected function getCurrentInstalledModForOperation(
        Server $server,
        DaemonFileRepository $fileRepository,
        ProjectType $type,
        string $projectId,
        ProjectSourceKey $sourceKey,
    ): ?array {
        if ($type === ProjectType::ResourcePack) {
            // There is only one active resource pack. Return it regardless of
            // the requested project so replacing a pack is authorized as an
            // update and does not leave the old URL/hash behind.
            return app(ResourcePackService::class)->getInstalled($server, $fileRepository);
        }

        $document = $this->getAuthoritativeInstalledDocument($server, $fileRepository, $type);

        foreach ($document->installedMods() as $installedMod) {
            if (($installedMod['project_id'] ?? null) === $projectId
                && ($installedMod['source'] ?? ProjectSourceKey::Modrinth->value) === $sourceKey->value) {
                return $installedMod;
            }
        }

        return null;
    }

    private function getAuthoritativeInstalledDocument(
        Server $server,
        DaemonFileRepository $fileRepository,
        ProjectType $type,
    ): InstalledMetadataDocument {
        $result = ModManager::getInstalledMetadataReadResult($server, $fileRepository, $type);

        if (!$result->isAuthoritative() && $result->status !== InstalledMetadataReadStatus::Missing) {
            throw new Exception('Unable to verify installed project metadata');
        }

        return $result->document;
    }

    protected function forgetInstalledModsMetadata(): void
    {
        $this->installedModsMetadata = null;
        $this->installedModsIndex = null;
    }

    protected function forgetVersionCaches(): void
    {
        $this->versionsCache = [];
        $this->latestVersionsCache = [];
        $this->pendingLatestVersionKeys = [];
        $this->updateStatusByKey = [];
    }

    protected function forgetVersionCache(string $cacheIndex): void
    {
        unset($this->versionsCache[$cacheIndex]);
        unset($this->latestVersionsCache[$cacheIndex], $this->pendingLatestVersionKeys[$cacheIndex], $this->updateStatusByKey[$cacheIndex]);
    }

    protected function getCachedVersions(string $projectId, string $sourceKey): CatalogVersionSelection
    {
        $cacheIndex = "$sourceKey:$projectId";

        if (!isset($this->versionsCache[$cacheIndex])) {
            $startedAt = $this->isModManagerTimingEnabled() ? microtime(true) : 0.0;

            /** @var Server $server */
            $server = Filament::getTenant();
            $type = static::detectProjectType($server);
            $source = app(ProjectSourceRegistry::class)->getByValue($sourceKey);

            if (!$source || !$type || !in_array($source, $this->getAvailableSources(), true)) {
                throw new VersionSelectionException(VersionSelectionException::UNAVAILABLE);
            }

            $this->versionsCache[$cacheIndex] = CatalogVersionSelection::forDialog($source, $projectId, $server, $type);

            if ($this->isModManagerTimingEnabled()) {
                $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
                $this->modManagerTimingVersionLookups++;
                $this->modManagerTimingVersionLookupDurationMs += $durationMs;

                Log::info('Mod manager timing', [
                    'stage' => 'record_version_lookup',
                    'request_id' => $this->modManagerTimingRequestId,
                    'source' => $sourceKey,
                    'project_id' => $projectId,
                    'started_after_ms' => $this->getModManagerTimingElapsedMs($startedAt),
                    'finished_after_ms' => $this->getModManagerTimingElapsedMs(),
                    'duration_ms' => $durationMs,
                    'versions_count' => count($this->versionsCache[$cacheIndex]->versions),
                ]);
            }
        }

        return $this->versionsCache[$cacheIndex];
    }

    /** @return array<string, mixed>|null */
    protected function getCachedLatestVersion(string $projectId, string $sourceKey): ?array
    {
        $cacheIndex = "$sourceKey:$projectId";

        if (!array_key_exists($cacheIndex, $this->latestVersionsCache)) {
            $startedAt = $this->isModManagerTimingEnabled() ? microtime(true) : 0.0;
            $installedMod = $this->getInstalledMod($projectId, $sourceKey);

            /** @var Server $server */
            $server = Filament::getTenant();
            $type = static::detectProjectType($server);
            $result = ($installedMod !== null && $type !== null)
                ? app(VersionLookupCoordinator::class)->lookupInstalled([$installedMod], $server, $type)
                : null;

            $this->latestVersionsCache[$cacheIndex] = $result?->version($cacheIndex);
            if ($installedMod !== null) {
                $this->updateStatusByKey[$cacheIndex] = isset($result?->failures()[$cacheIndex])
                    ? InstalledUpdateStatus::Failed
                    : InstalledUpdateStatus::compare($installedMod, $this->latestVersionsCache[$cacheIndex]);
            }
            if ($this->isModManagerTimingEnabled()) {
                $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
                $this->modManagerTimingVersionLookups++;
                $this->modManagerTimingVersionLookupDurationMs += $durationMs;

                Log::info('Mod manager timing', [
                    'stage' => 'record_version_lookup',
                    'request_id' => $this->modManagerTimingRequestId,
                    'source' => $sourceKey,
                    'project_id' => $projectId,
                    'started_after_ms' => $this->getModManagerTimingElapsedMs($startedAt),
                    'finished_after_ms' => $this->getModManagerTimingElapsedMs(),
                    'duration_ms' => $durationMs,
                    'versions_count' => $this->latestVersionsCache[$cacheIndex] === null ? 0 : 1,
                    'coordinated' => true,
                ]);
            }
        }

        return $this->latestVersionsCache[$cacheIndex];
    }

    /**
     * @param array<string, mixed>|null $installed
     * @param array<string, mixed>|null $latest
     */
    private function updateReviewKey(?array $installed, ?array $latest): string
    {
        return hash('sha256', json_encode([
            $installed['source'] ?? null, $installed['project_id'] ?? null,
            // The old and new labels are what the confirmation displays.
            // Providers can edit release metadata without changing the ID.
            $installed['version_id'] ?? null, $installed['version_number'] ?? null,
            $latest['id'] ?? null, $latest['version_number'] ?? null, $latest['calcite_variant'] ?? null,
            $latest['calcite_previous_variant'] ?? null,
        ], JSON_THROW_ON_ERROR));
    }

    private function canEditCalciteSettings(): bool
    {
        $server = Filament::getTenant();
        $actor = user();

        return $server instanceof Server && $actor !== null
            && static::detectProjectType($server) === ProjectType::Plugin
            && ProjectType::Plugin->getFileExtension($server) === '.calcite'
            && $this->canManageProjectOperation($server, ProjectOperation::Update)
            && ($actor->isRootAdmin() || ($actor->can(SubuserPermission::FileReadContent, $server)
                && $actor->can(SubuserPermission::FileUpdate, $server) && $actor->can(SubuserPermission::FileCreate, $server)));
    }

    private function reviewCalciteAction(DaemonFileRepository $files, ?array $installed, ?array $candidate): ?array
    {
        if ($candidate === null || !isset($candidate['calcite_variant'])) {
            return null;
        }
        /** @var Server $server */
        $server = Filament::getTenant();
        $document = $this->getAuthoritativeInstalledDocument($server, $files, ProjectType::Plugin);
        $review = InstalledProjectUpdateService::calciteReview($server, $document, $installed, $candidate);
        $this->authorizeCalciteDependencies($server, $review);

        return $review;
    }

    private function mountCalciteReview(Action $action, DaemonFileRepository $files, ?array $installed, ?array $candidate): void
    {
        $this->calciteInstallReview = null;
        try {
            $this->calciteInstallReview = $this->reviewCalciteAction($files, $installed, $candidate);
        } catch (Exception $error) {
            Notification::make()->title(trans('pelican-mod-manager::strings.version.calcite_review_failed'))
                ->body($error->getMessage())->danger()->send();
            $action->cancel();
        }
    }

    private function calciteActionDescription(string $fallback): string
    {
        $description = $this->calciteInstallReview === null ? $fallback : $this->calciteReviewDescription($this->calciteInstallReview);

        return trim($description.' '.trans('pelican-mod-manager::strings.calcite.restart_required'));
    }

    private function authorizeCalciteDependencies(Server $server, ?array $review): void
    {
        foreach ($review['steps'] ?? [] as $step) {
            $this->authorizeProjectOperation($server, $step['update'] ? ProjectOperation::Update : ProjectOperation::Install);
        }
    }

    private function calciteReviewDescription(array $review): string
    {
        if (isset($review['error'])) {
            return $review['error'];
        }

        if (isset($review['steps'])) {
            return implode(' ', array_map(fn (array $step): string => $step['id'].' '.$step['version'].'. '
                .($step['review'] === null ? '' : $this->calciteReviewDescription($step['review'])), $review['steps']));
        }

        $transition = $review['current'] !== null && $review['from'] !== $review['to']
            ? trans('pelican-mod-manager::strings.version.calcite_variant_changed', [
                'from' => $review['from'] ?? trans('pelican-mod-manager::strings.page.unknown'),
                'to' => $review['to'],
            ])
            : '';
        $risk = $review['to'] === CalciteSource::TRUSTED_NATIVE
            ? trans('pelican-mod-manager::strings.version.calcite_trusted_native')
            : '';

        $added = ($review['added'] ?? []) === [] ? '' : trans('pelican-mod-manager::strings.calcite.added_capabilities', [
            'capabilities' => implode(', ', $review['added']),
        ]);

        return trim($transition.' '.$risk.' '.$added);
    }

    /**
     * One line of the bulk update's Calcite review. Only the scalar fields
     * go to the translator: a review also carries lists (added
     * capabilities, dependency steps) that it cannot substitute.
     *
     * @param array<string, mixed> $review
     */
    protected function calciteBulkReviewItem(array $review): string
    {
        return trans('pelican-mod-manager::strings.version.calcite_bulk_item', [
            'title' => (string) ($review['title'] ?? $review['project_id'] ?? ''),
            'project_id' => (string) ($review['project_id'] ?? ''),
            'current' => (string) ($review['current'] ?? trans('pelican-mod-manager::strings.page.unknown')),
            'target' => (string) ($review['target'] ?? ''),
            'risk' => $this->calciteReviewDescription($review),
        ]);
    }

    private function notifyManualVersionReviewChanged(): void
    {
        $this->forgetInstalledModsMetadata();
        $this->forgetVersionCaches();
        $this->flushCachedTableRecords();
        Notification::make()
            ->title(trans('pelican-mod-manager::strings.notifications.update_changed'))
            ->warning()
            ->send();
    }

    /** @param array<string, mixed> $record */
    protected function updateStatus(array $record): ?InstalledUpdateStatus
    {
        $projectId = $record['project_id'] ?? null;
        if (!is_string($projectId) || $projectId === '' || ($record['untracked'] ?? false)) {
            return null;
        }

        $source = $record['source'] ?? ProjectSourceKey::Modrinth->value;
        $key = "$source:$projectId";
        if (!isset($this->updateStatusByKey[$key]) && $this->getInstalledMod($projectId, $source) !== null) {
            // Rehydrating a single mounted action can bypass the page peek.
            $this->getCachedLatestVersion($projectId, $source);
        }

        return $this->updateStatusByKey[$key] ?? null;
    }

    /**
     * Non-blocking latest-version lookup used by both the Installed tab
     * and catalog rows that overlap installed projects, so a cold cache
     * never blocks the response. A fresh cache hit is used immediately;
     * a stale or missing batch queues a background revalidation and leaves
     * the entry out of latestVersionsCache entirely (see
     * updateStatus()) so it isn't mistaken for a confirmed
     * no-update result.
     *
     * @param  array<int, array<string, mixed>>  $records
     * @return bool Whether any of the given records is still pending.
     */
    protected function peekVisibleLatestVersions(array $records, Server $server, ProjectType $type): bool
    {
        $this->hydrateVisibleInstalledModsIndex($records, $server, $type);

        $installedMods = [];

        foreach ($records as $record) {
            $projectId = $record['project_id'] ?? null;
            $sourceKey = $record['source'] ?? null;

            if (!is_string($projectId) || $projectId === '' || !is_string($sourceKey) || $sourceKey === '') {
                continue;
            }

            $cacheIndex = "$sourceKey:$projectId";
            if (array_key_exists($cacheIndex, $this->latestVersionsCache) && !isset($this->pendingLatestVersionKeys[$cacheIndex])) {
                continue;
            }

            $installedMod = $this->getInstalledMod($projectId, $sourceKey);
            if ($installedMod !== null) {
                $installedMods[$cacheIndex] = $installedMod;
            }
        }

        if ($installedMods === []) {
            return $this->pendingLatestVersionKeys !== [];
        }

        $startedAt = $this->isModManagerTimingEnabled() ? microtime(true) : 0.0;
        $result = app(VersionLookupCoordinator::class)->peekInstalled(array_values($installedMods), $server, $type);
        if ($this->activeTab === 'installed') {
            $profile = CacheProfile::InstalledLatest;
            $this->nextInstalledUpdateCheck = now()->getTimestamp() + ($result->failures() === []
                ? $profile->freshTtlSeconds()
                : $profile->failureMarkerTtlSeconds());
        }

        foreach ($installedMods as $cacheIndex => $installedMod) {
            if ($result->isPending($cacheIndex)) {
                $this->pendingLatestVersionKeys[$cacheIndex] = true;
                $this->updateStatusByKey[$cacheIndex] = InstalledUpdateStatus::Checking;

                continue;
            }

            unset($this->pendingLatestVersionKeys[$cacheIndex]);
            $this->latestVersionsCache[$cacheIndex] = $result->version($cacheIndex);
            $this->updateStatusByKey[$cacheIndex] = isset($result->failures()[$cacheIndex])
                ? InstalledUpdateStatus::Failed
                : InstalledUpdateStatus::compare($installedMod, $this->latestVersionsCache[$cacheIndex]);
        }

        if ($this->isModManagerTimingEnabled()) {
            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

            Log::info('Mod manager timing', [
                'stage' => 'record_version_lookup_peek',
                'request_id' => $this->modManagerTimingRequestId,
                'source' => 'coordinator',
                'started_after_ms' => $this->getModManagerTimingElapsedMs($startedAt),
                'finished_after_ms' => $this->getModManagerTimingElapsedMs(),
                'duration_ms' => $durationMs,
                'project_count' => count($installedMods),
                'resolved_count' => count($result->versions()),
                'unresolved_count' => count($result->unresolvedKeys()),
                'failed_count' => count($result->failures()),
                'pending_count' => count($result->pendingKeys()),
            ]);
        }

        return $this->pendingLatestVersionKeys !== [];
    }

    protected function getCachedDatapackWorldName(Server $server, DaemonFileRepository $fileRepository): ?string
    {
        if ($this->datapackWorldName === null && !$this->datapackWorldReadFailed) {
            try {
                $this->datapackWorldName = ModManager::getDatapackWorldName($server, $fileRepository);
            } catch (Exception $exception) {
                // A transient read should not break the page or open a
                // guessed world. Retry on the next Livewire request.
                $this->datapackWorldReadFailed = true;
                report($exception);
            }
        }

        return $this->datapackWorldName;
    }

    /**
     * Resolve a folder for display-only UI such as header actions. Mutating
     * operations continue to resolve the folder at execution time.
     */
    protected function getDisplayProjectFolder(
        Server $server,
        DaemonFileRepository $fileRepository,
        ProjectType $type,
    ): ?string {
        if ($type === ProjectType::Datapack) {
            $world = $this->getCachedDatapackWorldName($server, $fileRepository);

            return $world === null ? null : $world.'/datapacks';
        }

        return ModManager::getProjectFolder($server, $fileRepository, $type);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function getPrimaryFile(mixed $files): ?array
    {
        return ProjectPrimaryFile::fromFiles($files);
    }

    /**
     * The warning for a build whose distributor lists only a loader this
     * server can also run (a Fabric build on Quilt, a Spigot plugin on
     * Paper), or null when the build names the server's own loader.
     *
     * @param array<string, mixed> $versionData
     */
    protected function loaderConfirmationWarning(array $versionData, Server $server, ProjectType $type, ?string $key = null, array $replace = []): ?string
    {
        if (($versionData['calcite_variant'] ?? null) === CalciteSource::TRUSTED_NATIVE) {
            return trans('pelican-mod-manager::strings.version.calcite_trusted_native');
        }

        $listed = LoaderCompatibility::buildLoaders($versionData);
        $loader = $listed !== null ? $type->getLoaderSlug($server) : null;
        if ($listed === null || LoaderCompatibility::confirmation($type, $loader, $listed) !== LoaderCompatibility::UNCONFIRMED) {
            return null;
        }

        $label = static fn (string $value): string => MinecraftLoader::tryFrom($value)?->getLabel() ?? Str::headline($value);

        return trans('pelican-mod-manager::strings.version.'.($key ?? 'loader_unconfirmed'), $replace + [
            'loader' => $label((string) $loader),
            'listed' => implode(', ', array_map($label, $listed)),
        ]);
    }

    /**
     * The newest compatible version an install can actually download.
     *
     * The list is read for this action (fresh when possible, never an empty
     * list standing in for a slow or failing source). Some listed versions
     * have no downloadable file: a Spigot resource can be premium or hosted
     * outside Spigot, CurseForge authors can disable third-party downloads,
     * and a GitHub release may carry no JAR. Those are skipped, matching the
     * update checks, which only offer installable versions. A Spigot resource
     * that was refused on purpose raises {@see DownloadUnavailableException}
     * instead of looking like a URL that disappeared.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    protected function latestInstallableVersion(
        ProjectSourceInterface $source,
        string $projectId,
        Server $server,
        ProjectType $type,
    ): array {
        $versions = CatalogVersionSelection::compatible($source, $projectId, $server, $type);

        if ($versions === []) {
            throw new VersionSelectionException(VersionSelectionException::NO_MATCH);
        }

        $blocked = [];
        $manualVersion = null;
        $unconfirmed = null;

        foreach ($versions as $version) {
            $reason = $version['download_unavailable'] ?? null;
            if (DownloadUnavailableException::isSupportedReason($reason)) {
                $blocked[(string) $reason] = true;
            } elseif (ProjectPrimaryFile::fromVersion($version) !== null) {
                // One click installs the newest build that names this
                // server's loader; a compatible-only build is the fallback.
                $listed = LoaderCompatibility::buildLoaders($version);
                if ($listed === null || LoaderCompatibility::confirmation($type, $type->getLoaderSlug($server), $listed) !== LoaderCompatibility::UNCONFIRMED) {
                    return $version;
                }
                $unconfirmed ??= $version;

                continue;
            }

            if ($source instanceof CurseForgeSource && $type === ProjectType::Mod) {
                $manualVersion ??= $version;
            }
        }

        if ($unconfirmed !== null) {
            return $unconfirmed;
        }

        if ($manualVersion !== null) {
            return $manualVersion;
        }

        if (count($blocked) === 1) {
            $manualDownloadUrl = $source instanceof SpigotSource && count($versions) === 1
                ? ($versions[0]['manual_download_url'] ?? null)
                : null;
            throw new DownloadUnavailableException(
                (string) array_key_first($blocked),
                is_string($manualDownloadUrl) ? $manualDownloadUrl : null,
            );
        }

        throw new VersionSelectionException(VersionSelectionException::NO_FILE);
    }

    /**
     * Resolve and verify a version selected in the Versions modal at click
     * time so incomplete or unverified modal entries are checked before
     * attempting a pull.
     *
     * @param  array<string, mixed>  $versionData
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    protected function modalInstallableVersion(
        ProjectSourceInterface $source,
        string $projectId,
        array $versionData,
        Server $server,
        ProjectType $type,
    ): array {
        if ($source instanceof SpigotSource) {
            $versionData = $source->resolveInstallableVersion($projectId, $versionData, $server, $type);
        } elseif ($this->getPrimaryFile($versionData['files'] ?? null) === null) {
            $versions = CatalogVersionSelection::compatible($source, $projectId, $server, $type);
            $targetId = (string) ($versionData['id'] ?? '');
            foreach ($versions as $candidate) {
                if (!is_array($candidate)) {
                    continue;
                }

                if ($targetId === '' || (string) ($candidate['id'] ?? '') === $targetId) {
                    $versionData = $candidate;

                    break;
                }
            }
        }

        $reason = $versionData['download_unavailable'] ?? null;
        if (DownloadUnavailableException::isSupportedReason($reason)) {
            throw new DownloadUnavailableException(
                (string) $reason,
                $source instanceof SpigotSource ? ($versionData['manual_download_url'] ?? null) : null,
            );
        }

        if (ProjectPrimaryFile::fromVersion($versionData) !== null) {
            return $versionData;
        }

        throw new VersionSelectionException(VersionSelectionException::NO_FILE);
    }

    /**
     * @param  array<string, mixed>  $version
     *
     * @throws Exception
     */
    private function curseForgeModFile(ProjectSourceInterface $source, ProjectType $type, string $projectId, array $version): ?CurseForgeFile
    {
        if (!$source instanceof CurseForgeSource || $type !== ProjectType::Mod || ProjectPrimaryFile::fromVersion($version) !== null) {
            return null;
        }

        $fileId = (string) ($version['id'] ?? '');
        if (preg_match('/^[1-9][0-9]{0,9}$/D', $projectId) !== 1 || preg_match('/^[1-9][0-9]{0,9}$/D', $fileId) !== 1) {
            throw new Exception('Invalid CurseForge project or file ID.');
        }
        $dependency = $source->getInstallFile((int) $projectId, (int) $fileId);
        if ($dependency->url === null && !$dependency->canUpload()) {
            throw new CurseForgeManualFileException($dependency, $dependency->pendingReason());
        }

        return $dependency;
    }

    /** @return array<string, mixed>|null */
    private function primaryFileForCurseForgeMod(?CurseForgeFile $dependency, array $version): ?array
    {
        return $dependency === null ? ProjectPrimaryFile::fromVersion($version) : [
            'filename' => $dependency->filename, 'size' => $dependency->size, 'hashes' => $dependency->hashes,
            'url' => $dependency->url,
        ];
    }

    protected function validateFilename(string $filename): string
    {
        if ($filename === '' || $filename === '.' || str_contains($filename, "\0") || str_contains($filename, '..') || str_contains($filename, '/') || str_contains($filename, '\\')) {
            throw new Exception('Invalid filename: potential path traversal detected');
        }

        return basename($filename);
    }

    /** @param array<string, mixed> $record */
    protected function getExternalProjectUrl(array $record): ?string
    {
        $sourceKey = $record['source'] ?? null;
        $slug = $record['slug'] ?? null;

        if (!$sourceKey || !$slug) {
            return null;
        }

        /** @var Server $server */
        $server = Filament::getTenant();
        $type = static::detectProjectType($server);
        $projectType = $type?->value ?? ($record['project_type'] ?? 'mod');

        return match ($sourceKey) {
            ProjectSourceKey::Modrinth->value => "https://modrinth.com/{$projectType}/{$slug}",
            ProjectSourceKey::CurseForge->value => 'https://www.curseforge.com/minecraft/'.match ($projectType) {
                ProjectType::Plugin->value => 'bukkit-plugins',
                ProjectType::Datapack->value => 'data-packs',
                ProjectType::ResourcePack->value => 'texture-packs',
                default => 'mc-mods',
            }."/{$slug}",
            ProjectSourceKey::Hangar->value => empty($record['author']) ? null : "https://hangar.papermc.io/{$record['author']}/{$slug}",
            ProjectSourceKey::Spigot->value => 'https://www.spigotmc.org/resources/'.($record['project_id'] ?? $slug).'/',
            ProjectSourceKey::GitHubReleases->value => "https://github.com/{$slug}",
            ProjectSourceKey::Calcite->value => 'https://calcitemc.com/plugins/'.rawurlencode($slug),
            default => null,
        };
    }

    protected function canManageProjectOperation(Server $server, ProjectOperation $operation): bool
    {
        $memoKey = $server->getKey().':'.$operation->value;
        if (array_key_exists($memoKey, $this->projectOperationPermissionMemo)) {
            return $this->projectOperationPermissionMemo[$memoKey];
        }

        return $this->projectOperationPermissionMemo[$memoKey] = app(ProjectOperationAuthorizer::class)
            ->allows(user(), $server, $operation);
    }

    protected function canManageCurrentProjectOperation(ProjectOperation $operation): bool
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return $this->canManageProjectOperation($server, $operation);
    }

    protected function canManageInstallOrUpdate(Server $server): bool
    {
        return $this->canManageProjectOperation($server, ProjectOperation::Install)
            || $this->canManageProjectOperation($server, ProjectOperation::Update);
    }

    protected function canManageCurrentInstallOrUpdate(): bool
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return $this->canManageInstallOrUpdate($server);
    }

    protected function canScanInstalledProjects(): bool
    {
        try {
            $server = Filament::getTenant();

            return $server instanceof Server
                && $this->canManageProjectOperation($server, ProjectOperation::Scan);
        } catch (Throwable) {
            return false;
        }
    }

    protected function actorUserIdForScan(): ?int
    {
        $id = user()?->getKey();

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    protected function authorizeProjectOperation(Server $server, ProjectOperation $operation): void
    {
        abort_unless($this->canManageProjectOperation($server, $operation), 403);
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $versionData
     * @param  array<string, mixed>  $primaryFile
     * @param  array<string, mixed>|null  $installedMod
     *
     * @throws Exception
     */
    private function performInstallOrUpdate(
        Server $server,
        DaemonFileRepository $fileRepository,
        array $record,
        array $versionData,
        array $primaryFile,
        ?array $installedMod,
        ?CurseForgeFile $manualFile = null,
        ?string $calciteApproval = null,
    ): void {
        $type = static::detectProjectType($server);
        if (!$type) {
            throw new Exception('Server does not support managed projects');
        }

        $this->authorizeProjectOperation(
            $server,
            $installedMod === null ? ProjectOperation::Install : ProjectOperation::Update,
        );

        $safeNewFilename = $this->validateFilename((string) ($primaryFile['filename'] ?? ''));

        if ($type === ProjectType::ResourcePack) {
            $operation = $installedMod === null
                ? InstalledOperationLease::OPERATION_INSTALL
                : InstalledOperationLease::OPERATION_UPDATE;

            app(InstalledOperationLease::class)->run(
                (int) $server->getKey(),
                $type,
                $operation,
                fn (): array => app(ResourcePackService::class)->installOrUpdate(
                    $server,
                    $fileRepository,
                    $record,
                    $versionData,
                    $primaryFile,
                    $installedMod,
                ),
                InstalledOperationLease::FOREGROUND_WAIT_SECONDS,
            );

            $this->forgetInstalledModsMetadata();
            $this->forgetVersionCaches();
            $this->flushCachedTableRecords();

            return;
        }

        app(InstalledProjectMutationService::class)->installOrUpdate(
            $server,
            $fileRepository,
            $type,
            $record,
            $versionData,
            $installedMod,
            $primaryFile,
            $manualFile,
            $calciteApproval,
        );

        // The install transaction already applied this file to the cached
        // scan result, so no rescan of the whole folder is needed.
        $this->refreshInstalledScanDataReady();
        $this->warmInstalledStateIfMissing();
        $this->unknownFiles = array_values(
            array_filter($this->unknownFiles, fn (string $filename) => strtolower($filename) !== strtolower($safeNewFilename))
        );
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function performUninstall(
        Server $server,
        DaemonFileRepository $fileRepository,
        array $record,
        ProjectType $type,
    ): void {
        if ($type === ProjectType::ResourcePack) {
            app(ResourcePackService::class)->uninstall(
                $server,
                $fileRepository,
                (string) ($record['source'] ?? ''),
                (string) ($record['project_id'] ?? ''),
            );
            $this->forgetInstalledModsMetadata();
            $this->forgetVersionCaches();
            $this->installedFilesCount = 0;
            $this->installedScanDataReady = true;
            $this->flushCachedTableRecords();

            return;
        }

        $sourceKey = ProjectSourceKey::tryFrom($record['source'] ?? '') ?? ProjectSourceKey::Modrinth;
        ['filename' => $safeFilename, 'signature' => $signature] = $this->getUninstallTarget($server, $fileRepository, $type, $sourceKey, $record);
        $folder = ModManager::getProjectFolder($server, $fileRepository, $type);
        if ($type === ProjectType::Plugin && str_ends_with(strtolower($safeFilename), '.calcite') && $type->getFileExtension($server) === '.calcite') {
            $document = $this->getAuthoritativeInstalledDocument($server, $fileRepository, $type);
            $calcite = app(CalciteSource::class);
            $installed = CalciteSource::installedById($document);
            $calcite->assertKnownInventory($server, $fileRepository, $installed);
            $calcite->assertRemovalAllowed($installed, $record['project_id'] ?? throw new RuntimeException('Scan this Calcite bundle before deleting it.'));

        }

        // Unlike file-only lookups, this check must see directories: Wings
        // deletes recursively and the old archive's name may now be a folder.
        $listing = app(WingsRemoteFilesystem::class)->listDirectory($fileRepository, $server, $folder);
        $listed = null;
        foreach ($listing as $item) {
            $name = $item['name'] ?? null;
            if (!is_string($name) || strcasecmp($name, $safeFilename) !== 0) {
                continue;
            }
            if ($name === $safeFilename) {
                $listed = $item;

                break;
            }
            $listed ??= $item;
        }

        $projects = app(InstalledProjectService::class);
        $verifyRemoval = null;
        if ($listed !== null) {
            $mode = $listed['mode'] ?? null;
            // Wings' file flag means non-directory, not necessarily regular.
            if ($listed['name'] !== $safeFilename
                || ($listed['directory'] ?? $listed['is_directory'] ?? false) !== false
                || ($listed['symlink'] ?? $listed['is_symlink'] ?? false) !== false
                || ($listed['file'] ?? $listed['is_file'] ?? false) !== true
                || InstalledProjectService::listingConflictsWithRecordedSignature($listed, $signature)
                || ($mode !== null && (!is_string($mode) || preg_match('/\A(?:-|[ualgt]+)[rwx-]{9}\z/', $mode) !== 1))) {
                throw new Exception('The installed archive has changed. Rescan installed files before uninstalling.');
            }

            $verifyRemoval = $projects->captureManagedArchiveChange($server, $fileRepository, $type, $folder, $listing);
            try {
                $fileRepository->setServer($server)
                    ->deleteFiles('/', [$folder.'/'.$safeFilename])
                    ->throw();
            } catch (ConnectionException $error) {
                // Do not repeat a destructive request whose outcome is unknown.
                try {
                    // Preserve the JSON root type: Panel's getDirectory()
                    // decodes both [] and {} into the same PHP array.
                    $response = $fileRepository->setServer($server)->getHttpClient()
                        ->get("/api/servers/{$server->uuid}/files/list-directory", ['directory' => $folder]);
                    $after = $response->status() === 200 ? json_decode($response->body()) : null;
                } catch (Exception|\TypeError) {
                    throw $error;
                }
                if (!is_array($after)) {
                    throw $error;
                }
                foreach ($after as $item) {
                    $name = $item instanceof \stdClass ? ($item->name ?? null) : null;
                    if (!is_string($name) || $name === '' || strcasecmp($name, $safeFilename) === 0) {
                        throw $error;
                    }
                }

                // Absence is confirmed, but the cached directory snapshot may
                // have changed independently. Do not preserve its fingerprint.
                $verifyRemoval = null;
            }
        }

        $metadataRemoved = true;
        if (!empty($record['project_id'])) {
            $metadataRemoved = ModManager::removeModMetadata($server, $fileRepository, $record['project_id'], $type, $sourceKey);
            if (!$metadataRemoved) {
                // The archive is already gone. Retry only the idempotent
                // metadata edit, not the destructive file operation.
                $metadataRemoved = ModManager::removeModMetadata($server, $fileRepository, $record['project_id'], $type, $sourceKey);
            }
        }

        // Reflect only the removed file; this runs under the operation lease.
        $projects->applyFileChangeToScanResult($server, $type, null, $safeFilename, false, $metadataRemoved ? $verifyRemoval : null);
        $this->refreshInstalledScanDataReady();
        $this->unknownFiles = array_values(
            array_filter($this->unknownFiles, fn (string $filename) => strtolower($filename) !== strtolower($safeFilename))
        );

        if (!$metadataRemoved) {
            Log::warning('Failed to remove mod metadata after successful file deletion', [
                'project_id' => $record['project_id'],
                'source' => $sourceKey->value,
                'server_id' => $server->id,
            ]);

            if (is_array($this->installedModsMetadata)) {
                $this->installedModsMetadata = array_values(
                    array_filter(
                        $this->installedModsMetadata,
                        fn ($mod) => !($mod['project_id'] === $record['project_id'] && ($mod['source'] ?? ProjectSourceKey::Modrinth->value) === $sourceKey->value)
                    )
                );
            }
        } else {
            $this->forgetInstalledModsMetadata();
        }

        if (!empty($record['project_id'])) {
            $this->forgetVersionCache("{$sourceKey->value}:{$record['project_id']}");
        }

        if ($this->activeTab === 'installed') {
            $this->flushCachedTableRecords();
        }

        if (!$metadataRemoved) {
            throw new Exception('The archive was removed, but its installed metadata could not be saved. Rescan installed files to reconcile the list.');
        }
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array{filename: string, signature: mixed}
     *
     * @throws Exception
     */
    protected function getUninstallTarget(
        Server $server,
        DaemonFileRepository $fileRepository,
        ProjectType $type,
        ProjectSourceKey $sourceKey,
        array $record,
    ): array {
        if (($record['untracked'] ?? false) === true) {
            $filename = $this->validateFilename((string) ($record['title'] ?? ''));
            $document = $this->getAuthoritativeInstalledDocument($server, $fileRepository, $type);
            if ($document->installedModOwningFilename($filename) !== null) {
                throw new Exception('This file is now tracked. Refresh the page and try again.');
            }

            return ['filename' => $filename, 'signature' => null];
        }

        if (empty($record['project_id'])) {
            throw new Exception('Missing project ID for uninstall');
        }

        // Resolve the actual filename under the operation lease, not via the
        // catalog/installed-page snapshot. The action removes a project.
        $installedMod = $this->getCurrentInstalledModForOperation($server, $fileRepository, $type, $record['project_id'], $sourceKey);

        if ($installedMod === null) {
            throw new Exception('Mod not found in metadata');
        }

        return [
            'filename' => $this->validateFilename($installedMod['filename']),
            'signature' => $installedMod['file_signature'] ?? null,
        ];
    }

    /**
     * Whether ->records()'s current (activeTab, page, search, filters,
     * sort) already has real data available with no upstream I/O required,
     * so ->deferLoading() can be skipped and this response can go out with
     * real records already in place instead of paying for the second
     * Livewire round trip (wire:init="loadTable") a deferred table always
     * costs.
     *
     * The Installed tab uses a separate scan-result cache and renders its
     * records or scan state immediately.
     */
    protected function hasWarmRecordsCache(): bool
    {
        if ($this->activeTab === 'installed') {
            return false;
        }

        /** @var Server $server */
        $server = Filament::getTenant();
        $type = static::detectProjectType($server);
        $currentSource = $this->getCurrentSource();

        if (!$type || !$currentSource || !$currentSource->isConfigured() || !$currentSource->supportsSearch()) {
            // records() resolves this to an empty paginator with no cache
            // lookup at all - nothing a deferred round trip would hide.
            return true;
        }

        return $currentSource->hasCachedSearch(
            $server,
            $type,
            (int) $this->getTablePage(),
            $this->getTableSearch(),
            $this->catalogSearchFilters(),
        );
    }

    protected function lowercaseInstalledSearchValue(string $value): string
    {
        return function_exists('mb_strtolower')
            ? mb_strtolower($value, 'UTF-8')
            : strtolower($value);
    }

    /**
     * @param  array<int, array<string, mixed>>  $installedMods
     * @param  array<int, string>  $unknownFiles
     * @return array{mods: array<int, array<string, mixed>>, unknown: array<int, string>}
     */
    protected function applyInstalledSearch(array $installedMods, array $unknownFiles, ?string $search): array
    {
        if ($search === null || $search === '') {
            return [
                'mods' => array_values($installedMods),
                'unknown' => array_values($unknownFiles),
            ];
        }

        $searchLower = $this->lowercaseInstalledSearchValue($search);

        return [
            'mods' => array_values(array_filter($installedMods, function (array $mod) use ($searchLower) {
                return str_contains($this->lowercaseInstalledSearchValue($mod['project_title'] ?? ''), $searchLower)
                    || str_contains($this->lowercaseInstalledSearchValue($mod['project_slug'] ?? ''), $searchLower);
            })),
            'unknown' => array_values(array_filter(
                $unknownFiles,
                fn (string $filename) => str_contains($this->lowercaseInstalledSearchValue($filename), $searchLower),
            )),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $installedMods
     * @return array<int, array<string, mixed>>
     */
    protected function installedModsInSourceOrder(array $installedMods): array
    {
        $installedBySource = [];
        foreach ($installedMods as $installedMod) {
            $sourceKey = $installedMod['source'] ?? ProjectSourceKey::Modrinth->value;
            $installedBySource[$sourceKey][] = $installedMod;
        }

        return $installedBySource !== []
            ? array_merge(...array_values($installedBySource))
            : [];
    }

    /**
     * @param  array<int, array<string, mixed>>  $projects
     */
    protected function enrichmentSignatureFromProjects(array $projects, bool $latestPending): string
    {
        $parts = [];

        foreach ($projects as $project) {
            $parts[] = implode("\1", [
                (string) ($project['project_id'] ?? ''),
                (string) ($project['source'] ?? ''),
                (string) ($project['icon_url'] ?? ''),
                (string) ($project['description'] ?? ''),
                (string) ($project['downloads'] ?? ''),
                (string) ($project['date_modified'] ?? ''),
                !empty($project['enrichment_pending']) ? '1' : '0',
                !empty($project['retry_delayed']) ? '1' : '0',
            ]);
        }

        // One source may settle while another is still pending. The old
        // aggregate flag alone suppressed that row's update until all settled.
        $parts[] = $latestPending ? '1' : '0';
        $parts[] = $this->catalogEnrichmentSignatureFromHits($projects);

        return hash('sha256', implode("\n", $parts));
    }

    /**
     * @param  array<int, array<string, mixed>>  $hits
     * @return array<int, array{project_id: string, source: string}>
     */
    protected function catalogEnrichmentPeekKeysFromHits(array $hits): array
    {
        $keys = [];

        foreach ($hits as $hit) {
            $projectId = $hit['project_id'] ?? null;
            $sourceKey = $hit['source'] ?? null;

            if (!is_string($projectId) || $projectId === '' || !is_string($sourceKey) || $sourceKey === '') {
                continue;
            }

            $keys[] = [
                'project_id' => $projectId,
                'source' => $sourceKey,
            ];
        }

        return $keys;
    }

    /**
     * @param  array<int, array<string, mixed>>  $hits
     */
    protected function catalogEnrichmentSignatureFromHits(array $hits): string
    {
        $pending = [];
        $resolved = [];

        foreach ($hits as $hit) {
            $projectId = $hit['project_id'] ?? null;
            $sourceKey = $hit['source'] ?? null;

            if (!is_string($projectId) || $projectId === '' || !is_string($sourceKey) || $sourceKey === '') {
                continue;
            }

            $cacheIndex = "$sourceKey:$projectId";

            if (isset($this->pendingLatestVersionKeys[$cacheIndex])) {
                $pending[] = $cacheIndex;
            }

            $version = $this->latestVersionsCache[$cacheIndex] ?? null;
            $resolved[$cacheIndex] = [
                $this->updateStatusByKey[$cacheIndex]->value ?? null,
                $version['id'] ?? null,
                $version['version_number'] ?? null,
            ];
        }

        sort($pending);
        ksort($resolved);

        return hash('sha256', json_encode([$pending, $resolved], JSON_THROW_ON_ERROR));
    }

    protected function peekCatalogEnrichmentSignature(): ?string
    {
        try {
            /** @var Server $server */
            $server = Filament::getTenant();
            $type = static::detectProjectType($server);
            $hits = $this->catalogEnrichmentPeekKeys;

            if ($hits !== [] && $type !== null) {
                $this->peekVisibleLatestVersions($hits, $server, $type);
            }

            return $this->catalogEnrichmentSignatureFromHits($hits);
        } catch (Exception) {
            return null;
        }
    }

    protected function peekInstalledEnrichmentSignature(): ?string
    {
        try {
            /** @var Server $server */
            $server = Filament::getTenant();
            $type = static::detectProjectType($server);
            $search = $this->getTableSearch();
            $page = (int) $this->getTablePage();
            $installedMods = $this->getInstalledModsMetadata();
            $filtered = $this->applyInstalledSearch($installedMods, [], $search);
            $pagedInstalledMods = array_slice(
                $this->installedModsInSourceOrder($filtered['mods']),
                ($page - 1) * self::TABLE_PAGE_SIZE,
                self::TABLE_PAGE_SIZE,
            );

            if ($pagedInstalledMods !== [] && $type !== null) {
                $this->peekVisibleLatestVersions($pagedInstalledMods, $server, $type);
            }

            $projects = $pagedInstalledMods !== []
                ? app(ProjectSourceRegistry::class)->peekInstalled($pagedInstalledMods, $server)
                : [];

            return $this->enrichmentSignatureFromProjects(
                $projects,
                $this->pendingLatestVersionKeys !== [],
            );
        } catch (Exception) {
            return null;
        }
    }

    /** @param array<string, mixed> $record */
    protected function projectIconImgAttributes(array $record): array
    {
        return ProjectIconUrl::imgAttributes($this->projectIconRowIndex($record));
    }

    /** @param array<string, mixed> $record */
    protected function projectIconRowIndex(array $record): int
    {
        if ($this->projectIconRowIndexMap === null) {
            $this->projectIconRowIndexMap = [];
            $index = 0;

            foreach ($this->getTableRecords() as $row) {
                if (is_array($row)) {
                    $this->projectIconRowIndexMap[$this->projectIconRecordKey($row)] = $index;
                }
                $index++;
            }
        }

        return $this->projectIconRowIndexMap[$this->projectIconRecordKey($record)] ?? PHP_INT_MAX;
    }

    /** @param array<string, mixed> $record */
    protected function projectIconRecordKey(array $record): string
    {
        return ($record['source'] ?? '')."\0".($record['project_id'] ?? '')."\0".($record['title'] ?? '');
    }

    /**
     * Keep status text when the update icon cannot convey it, including for
     * read-only users. Both list and tile previews render plain escaped text.
     *
     * @param array<string, mixed> $record
     */
    protected function projectRowDescription(array $record): ?string
    {
        if ($record['untracked'] ?? false) {
            return trans('pelican-mod-manager::strings.badges.untracked');
        }

        $description = $record['description'] ?? null;
        $description = is_string($description) && trim($description) !== ''
            ? $this->truncateProjectDescription($description)
            : null;
        $projectId = $record['project_id'] ?? '';
        $source = $record['source'] ?? ProjectSourceKey::Modrinth->value;
        $key = "$source:$projectId";
        $status = $this->updateStatusByKey[$key] ?? null;
        if ($status === null || ($status === InstalledUpdateStatus::Available
            && $this->canManageCurrentProjectOperation(ProjectOperation::Update))) {
            return $description;
        }

        $installed = $this->getInstalledMod($projectId, $source);
        $label = trans('pelican-mod-manager::strings.badges.update_'.$status->value, [
            'old_version' => Str::limit((string) ($installed['version_number'] ?? ''), 42),
            'new_version' => Str::limit((string) ($this->latestVersionsCache[$key]['version_number'] ?? ''), 42),
        ]);

        return $description === null ? $label : $label.' · '.$description;
    }

    protected function truncateProjectDescription(string $description): string
    {
        return Str::limit($description, 120, '...');
    }

    protected function parseExternalProjectDate(mixed $value): ?Carbon
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $key = trim($value);
        if (array_key_exists($key, $this->externalProjectDateMemo)) {
            return $this->externalProjectDateMemo[$key];
        }

        try {
            return $this->externalProjectDateMemo[$key] = Carbon::parse($key, 'UTC');
        } catch (Exception) {
            return $this->externalProjectDateMemo[$key] = null;
        }
    }

    protected function formatExternalProjectDate(mixed $value): string
    {
        return $this->parseExternalProjectDate($value)?->diffForHumans() ?? '';
    }

    /**
     * Resource packs have one metadata entry and no managed archive scan.
     * Keep the normal installed-table enrichment path, but never ask Wings to
     * enumerate the resourcepacks directory or write the mod metadata file.
     */
    protected function resourcePackRecords(Server $server, ?string $search, int $page): LengthAwarePaginator
    {
        $this->unknownFiles = [];
        $this->pollInstalledOperations = false;

        $filtered = $this->applyInstalledSearch(
            $this->getInstalledModsMetadata(),
            [],
            $search,
        );
        $installedMods = $this->installedModsInSourceOrder($filtered['mods']);
        $page = $this->synchronizeTablePage($page, count($installedMods));
        $pagedInstalledMods = array_slice(
            $installedMods,
            ($page - 1) * self::TABLE_PAGE_SIZE,
            self::TABLE_PAGE_SIZE,
        );

        $enrichmentPending = false;
        if ($pagedInstalledMods !== []) {
            $enrichmentPending = $this->peekVisibleLatestVersions($pagedInstalledMods, $server, ProjectType::ResourcePack);
        }

        $projects = $pagedInstalledMods
            ? app(ProjectSourceRegistry::class)->peekInstalled($pagedInstalledMods, $server)
            : [];

        $enrichmentRetryDelayed = false;
        foreach ($projects as $project) {
            if ($project['enrichment_pending'] ?? false) {
                $enrichmentPending = true;
            }
            if ($project['retry_delayed'] ?? false) {
                $enrichmentRetryDelayed = true;
            }
        }

        $supportsAsync = app(InstalledOperationManager::class)->supportsAsyncDispatch();
        $this->pollEnrichment = $enrichmentPending && $supportsAsync;
        $this->pollEnrichmentRetry = !$this->pollEnrichment && $enrichmentRetryDelayed && $supportsAsync;
        $this->installedEnrichmentSignature = $this->enrichmentSignatureFromProjects(
            $projects,
            $this->pendingLatestVersionKeys !== [],
        );

        return new LengthAwarePaginator($projects, count($installedMods), self::TABLE_PAGE_SIZE, $page);
    }

    /**
     * @throws Exception
     */
    public function table(Table $table): Table
    {
        return $table
            ->records(function (?string $search, int $page) {
                $this->projectIconRowIndexMap = null;

                /** @var Server $server */
                $server = Filament::getTenant();
                $type = static::detectProjectType($server);

                if ($this->activeTab === 'installed') {
                    if ($type === ProjectType::ResourcePack) {
                        return $this->resourcePackRecords($server, $search, $page);
                    }

                    $perPage = self::TABLE_PAGE_SIZE;
                    $scanCacheKey = ModManager::getHashScanCacheKey($server, $type);
                    $operations = app(InstalledOperationManager::class);
                    $snapshot = $operations->installedTabCacheSnapshot($server, $type, $scanCacheKey);
                    $scanResult = InstalledScanResult::fromCache($snapshot['scan_result']);
                    $this->setInstalledScanResult($scanResult, $server);
                    $installedMods = $this->getInstalledModsMetadata();
                    $unknownFiles = $scanResult === null ? [] : $scanResult->unknownFiles;
                    $this->unknownFiles = $unknownFiles;

                    $scanState = $snapshot['scan'];

                    // A fresh result queues nothing. A missing one queues a
                    // visible scan; a stale one a background revalidation.
                    $dispatch = !$scanState?->isActive() && $this->canScanInstalledProjects()
                        ? $operations->dispatchScanIfDue($server, $type, $scanResult, $this->actorUserIdForScan())
                        : null;

                    if ($dispatch !== null) {
                        $scanState = $dispatch['state'] ?? $scanState;

                        if ($dispatch['reason'] === 'sync_queue'
                            && $scanResult === null
                            && !$this->operationQueueWarningShown) {
                            $this->operationQueueWarningShown = true;
                            Notification::make()
                                ->title(trans('pelican-mod-manager::strings.operations.queue_required'))
                                ->warning()
                                ->send();
                        }
                    }

                    // Use the same operation priority when rendering and polling.
                    // A completed scan must not hide an active update or install.
                    $this->preloadedModpackOperationState = $snapshot['modpack'];
                    $state = $this->refreshInstalledOperationState($scanState, $snapshot['bulk'], true);
                    if ($state === null) {
                        if ($scanResult === null && $scanState?->status === InstalledOperationState::STATUS_FAILED) {
                            // Notification acknowledgment is shared across tabs,
                            // but does not turn a failed scan into a running one.
                            $this->installedOperation = $scanState->toCachePayload();
                            $this->pollInstalledOperations = false;
                        } else {
                            $this->pollInstalledOperations = $scanResult === null && !$this->operationQueueWarningShown;
                        }
                    }

                    $filtered = $this->applyInstalledSearch($installedMods, $unknownFiles, $search);
                    $installedMods = $filtered['mods'];
                    $unknownFiles = $filtered['unknown'];

                    // hydrateInstalled()/peekInstalled() group records by source.
                    // Reproduce that ordering before pagination, then hydrate only
                    // this page's records instead of every installed project on
                    // every request.
                    $orderedInstalledMods = $this->installedModsInSourceOrder($installedMods);
                    $totalCount = count($orderedInstalledMods) + count($unknownFiles);
                    $page = $this->synchronizeTablePage($page, $totalCount);
                    $offset = ($page - 1) * $perPage;
                    $pagedInstalledMods = array_slice($orderedInstalledMods, $offset, $perPage);

                    // Neither call below performs an upstream fetch: both are
                    // cache-only reads that queue a background revalidation on a
                    // miss instead of blocking the response (see SourceCache::
                    // peekLatest()). pollEnrichment drives a self-terminating
                    // poll (see getHeaderActions()/EmbeddedTable wrapper) that
                    // reloads the table once the background fills land.
                    $enrichmentPending = false;

                    if ($pagedInstalledMods !== [] && $type !== null) {
                        $enrichmentPending = $this->peekVisibleLatestVersions($pagedInstalledMods, $server, $type);
                    }

                    $projects = $pagedInstalledMods
                        ? app(ProjectSourceRegistry::class)->peekInstalled($pagedInstalledMods, $server)
                        : [];

                    $enrichmentRetryDelayed = false;
                    foreach ($projects as $project) {
                        if ($project['enrichment_pending'] ?? false) {
                            $enrichmentPending = true;
                        }
                        if ($project['retry_delayed'] ?? false) {
                            $enrichmentRetryDelayed = true;
                        }
                    }

                    // A missing background dispatcher cannot complete a deferred
                    // metadata fill, so polling it would only repeat the same
                    // cache reads and table render indefinitely.
                    $supportsAsync = $operations->supportsAsyncDispatch();
                    $this->pollEnrichment = $enrichmentPending && $supportsAsync;
                    $this->pollEnrichmentRetry = !$this->pollEnrichment && $enrichmentRetryDelayed && $supportsAsync;
                    $this->installedEnrichmentSignature = $this->enrichmentSignatureFromProjects(
                        $projects,
                        $this->pendingLatestVersionKeys !== [],
                    );

                    $unknownOffset = max(0, $offset - count($orderedInstalledMods));
                    $remainingSlots = $perPage - count($pagedInstalledMods);
                    foreach (array_slice($unknownFiles, $unknownOffset, $remainingSlots) as $filename) {
                        $projects[] = [
                            'project_id' => null,
                            'slug' => null,
                            'title' => $filename,
                            'description' => null,
                            'icon_url' => null,
                            'author' => null,
                            'downloads' => null,
                            'date_modified' => null,
                            'source' => null,
                            'untracked' => true,
                        ];
                    }

                    return new LengthAwarePaginator($projects, $totalCount, $perPage, $page);
                }

                $this->catalogSearchFailed = false;
                $this->catalogFilteredPageEmpty = false;
                $currentSource = $this->getCurrentSource();

                $catalogStartedAt = $this->isModManagerTimingEnabled() ? microtime(true) : 0.0;

                if (!$type || !$currentSource || !$currentSource->isConfigured() || !$currentSource->supportsSearch()) {
                    $this->pollEnrichment = false;
                    $this->pollEnrichmentRetry = false;
                    $this->catalogEnrichmentPeekKeys = [];
                    $this->installedEnrichmentSignature = null;

                    return new LengthAwarePaginator([], 0, self::TABLE_PAGE_SIZE, $this->synchronizeTablePage($page, 0));
                }

                // Treat the URL/paginator as untrusted input. This second
                // boundary also protects direct Livewire calls that bypassed
                // mount()/updatedCatalogPage().
                $page = $this->normalizeCatalogPage($page, $currentSource->getKey()->value);
                $this->paginators[self::TABLE_PAGINATOR_NAME] = $page;
                $this->catalogPage = $page;

                $searchCatalog = fn (int $catalogPage): array => $currentSource->search(
                    $server,
                    $type,
                    $catalogPage,
                    $search,
                    $this->catalogSearchFilters(),
                );
                $requestedPage = $page;
                $response = $searchCatalog($page);
                if (!($response['error'] ?? false)) {
                    $page = $this->synchronizeTablePage($page, (int) $response['total_hits']);
                    if ($page !== $requestedPage && $response['total_hits'] > 0) {
                        $response = $searchCatalog($page);
                    }
                }
                $this->catalogSearchFailed = ($response['error'] ?? false) === true;
                $this->catalogFilteredPageEmpty = ($response['empty_filtered_page'] ?? false) === true;

                if ($this->isModManagerTimingEnabled()) {
                    RequestPerformanceProfiler::mergeContext([
                        'source' => $currentSource->getKey()->value,
                        'hits' => count($response['hits']),
                    ]);
                    Log::info('Mod manager timing', [
                        'stage' => 'catalog_records',
                        'request_id' => $this->modManagerTimingRequestId,
                        'source' => $currentSource->getKey()->value,
                        'started_after_ms' => $this->getModManagerTimingElapsedMs($catalogStartedAt),
                        'finished_after_ms' => $this->getModManagerTimingElapsedMs(),
                        'duration_ms' => (int) round((microtime(true) - $catalogStartedAt) * 1000),
                        'hits' => count($response['hits']),
                    ]);
                }

                $hits = array_map(function (array $hit) use ($currentSource) {
                    $hit['source'] = $currentSource->getKey()->value;
                    if ($currentSource instanceof SpigotSource) {
                        $hit[ArrayRecord::getKeyName()] = 'spigot:'.$hit['project_id'];
                    }

                    return $hit;
                }, $response['hits']);

                // Catalog update badges overlap installed projects. Do not
                // block first paint on those lookups: peek queues a
                // background fill and pollEnrichment reloads the row once
                // it lands, same as the Installed tab.
                $this->pendingLatestVersionKeys = [];
                $versionPending = $this->peekVisibleLatestVersions($hits, $server, $type);
                $this->pollEnrichment = $versionPending
                    && app(InstalledOperationManager::class)->supportsAsyncDispatch();
                $this->pollEnrichmentRetry = false;
                $this->catalogEnrichmentPeekKeys = $this->catalogEnrichmentPeekKeysFromHits($hits);
                $this->installedEnrichmentSignature = $this->catalogEnrichmentSignatureFromHits($hits);

                return new LengthAwarePaginator($hits, $response['total_hits'], self::TABLE_PAGE_SIZE, $page);
            })
            // An empty pending scan has its own status inside the table.
            // Installed records and operation state already load from the
            // scan cache. Let the same response render rows or the empty state.
            ->deferLoading(fn (): bool => $this->activeTab !== 'installed' && !$this->hasWarmRecordsCache())
            ->paginated([self::TABLE_PAGE_SIZE])
            // Filament's Select uses a fixed Floating UI strategy inside this
            // positioning context, so its option panel can escape the
            // overflow-constrained filters form without custom coordinates or
            // client-side DOM movement.
            ->extraAttributes(['class' => 'fi-fixed-positioning-context'])
            ->filtersFormWidth(Width::Large)
            ->filtersFormColumns(['default' => 1, 'md' => 2])
            ->filtersFormMaxHeight('calc(100dvh - 8rem)')
            ->filtersTriggerAction(fn (Action $action): Action => $action->extraAttributes(
                fn (): array => [
                    // Filament renders an integer zero as a filled badge. Add
                    // the server-computed count to its standard icon button so
                    // CSS can suppress only that empty-state badge without any
                    // client-side DOM post-processing.
                    'data-mmr-active-filters' => (string) $this->getTable()->getActiveFiltersCount(),
                ],
            ))
            ->filters([
                SelectFilter::make('catalog_version')
                    ->label(trans('pelican-mod-manager::strings.table.filters.minecraft_version'))
                    ->options(fn () => $this->getCatalogVersionFilterOptions())
                    ->placeholder(fn (): string => $this->catalogVersionFilterPlaceholder())
                    ->multiple()
                    // The server version is the placeholder and the source's
                    // fallback, not a selected chip that mixes with the next pick.
                    ->indicateUsing(fn (SelectFilter $filter, array $state): array => $this->catalogSelectionIndicators($filter, $state))
                    ->modifyFormFieldUsing(fn (Select $field): Select => $this->getCurrentSource() instanceof CurseForgeSource
                        ? $field->maxItems(4)
                        : $field)
                    ->searchable()
                    ->preload()
                    ->visible(fn () => $this->catalogFilterVisible() && $this->getCatalogVersionOptions() !== []),
                SelectFilter::make('catalog_loader')
                    ->label(trans('pelican-mod-manager::strings.table.filters.loader'))
                    ->options(fn () => $this->getCatalogLoaderFilterOptions())
                    ->placeholder(fn (): string => $this->catalogLoaderFilterPlaceholder())
                    ->multiple()
                    ->indicateUsing(fn (SelectFilter $filter, array $state): array => $this->catalogSelectionIndicators($filter, $state))
                    ->modifyFormFieldUsing(fn (Select $field): Select => $this->getCurrentSource() instanceof CurseForgeSource
                        ? $field->maxItems(5)
                        : $field)
                    ->searchable()
                    ->preload()
                    ->visible(fn () => $this->catalogFilterVisible() && $this->getCatalogLoaderFilterOptions() !== []),
                SelectFilter::make('catalog_platform')
                    ->label(trans('pelican-mod-manager::strings.table.filters.platform'))
                    ->options(fn () => $this->getCatalogPlatformFilterOptions())
                    ->placeholder(fn (): string => $this->catalogPlatformFilterPlaceholder())
                    ->multiple()
                    ->indicateUsing(fn (SelectFilter $filter, array $state): array => $this->catalogSelectionIndicators($filter, $state))
                    ->searchable()
                    ->preload()
                    ->visible(fn () => $this->catalogFilterVisible() && $this->getCatalogPlatformFilterOptions() !== []),
                SelectFilter::make('catalog_category')
                    ->label(trans('pelican-mod-manager::strings.table.filters.category'))
                    ->options(fn () => $this->getCatalogCategoryOptions())
                    ->placeholder(fn (): string => $this->catalogAllFilterPlaceholder())
                    ->multiple()
                    ->indicateUsing(fn (SelectFilter $filter, array $state): array => $this->catalogSelectionIndicators($filter, $state))
                    ->searchable()
                    ->preload()
                    ->visible(fn () => $this->catalogFilterVisible() && $this->getCatalogCategoryOptions() !== []),
                SelectFilter::make('catalog_feature')
                    ->label(trans('pelican-mod-manager::strings.table.filters.feature'))
                    ->options(fn () => $this->getModrinthCategoryGroupOptions('features'))
                    ->placeholder(fn (): string => $this->catalogAllFilterPlaceholder())
                    ->multiple()
                    ->indicateUsing(fn (SelectFilter $filter, array $state): array => $this->catalogSelectionIndicators($filter, $state))
                    ->visible(fn () => $this->catalogFilterVisible() && $this->getModrinthCategoryGroupOptions('features') !== []),
                SelectFilter::make('catalog_resolution')
                    ->label(trans('pelican-mod-manager::strings.table.filters.resolution'))
                    ->options(fn () => $this->getModrinthCategoryGroupOptions('resolutions'))
                    ->placeholder(fn (): string => $this->catalogAllFilterPlaceholder())
                    ->multiple()
                    ->indicateUsing(fn (SelectFilter $filter, array $state): array => $this->catalogSelectionIndicators($filter, $state))
                    ->visible(fn () => $this->catalogFilterVisible() && $this->getModrinthCategoryGroupOptions('resolutions') !== []),
                SelectFilter::make('catalog_environment')
                    ->label(trans('pelican-mod-manager::strings.table.filters.environment'))
                    ->options([
                        'server' => trans('pelican-mod-manager::strings.table.filters.environment_server'),
                        'client' => trans('pelican-mod-manager::strings.table.filters.environment_client'),
                    ])
                    ->placeholder(fn (): string => $this->catalogAllFilterPlaceholder())
                    ->visible(fn () => $this->catalogFilterVisible()
                        && $this->getCurrentSource()?->getKey() === ProjectSourceKey::Modrinth
                        && $this->currentProjectType() === ProjectType::Mod),
                Filter::make('catalog_advanced')
                    ->schema([
                        Select::make('license')
                            ->label(trans('pelican-mod-manager::strings.table.filters.license'))
                            ->placeholder(fn (): string => $this->catalogAllFilterPlaceholder())
                            ->options(fn () => $this->getCatalogLicenseOptions())
                            ->searchable()
                            ->native(false),
                        Select::make('exclude_disclosures')
                            ->label(trans('pelican-mod-manager::strings.table.filters.exclude_disclosures'))
                            ->placeholder(trans('pelican-mod-manager::strings.table.filters.none'))
                            ->options(fn () => $this->getCatalogDisclosureOptions())
                            ->multiple()
                            ->searchable()
                            ->native(false),
                        TextInput::make('min_downloads')
                            ->label(trans('pelican-mod-manager::strings.table.filters.min_downloads'))
                            ->numeric()
                            ->minValue(0),
                        TextInput::make('min_follows')
                            ->label(trans('pelican-mod-manager::strings.table.filters.min_followers'))
                            ->numeric()
                            ->minValue(0),
                        DatePicker::make('created_after')
                            ->label(trans('pelican-mod-manager::strings.table.filters.created_after'))
                            ->displayFormat(fn (): ?string => $this->catalogDateDisplayFormat())
                            ->native(false),
                        DatePicker::make('updated_after')
                            ->label(trans('pelican-mod-manager::strings.table.filters.updated_after'))
                            ->displayFormat(fn (): ?string => $this->catalogDateDisplayFormat())
                            ->native(false),
                    ])
                    ->columns(['default' => 1, 'md' => 2])
                    ->columnSpanFull()
                    ->indicateUsing(function (array $state): array {
                        $indicators = [];
                        $labels = [
                            'license' => trans('pelican-mod-manager::strings.table.filters.license'),
                            'min_downloads' => trans('pelican-mod-manager::strings.table.filters.min_downloads'),
                            'min_follows' => trans('pelican-mod-manager::strings.table.filters.min_followers'),
                            'created_after' => trans('pelican-mod-manager::strings.table.filters.created_after'),
                            'updated_after' => trans('pelican-mod-manager::strings.table.filters.updated_after'),
                        ];
                        foreach ($labels as $field => $label) {
                            if (filled($state[$field] ?? null)) {
                                $value = in_array($field, ['created_after', 'updated_after'], true)
                                    ? $this->formatCatalogDateFilter($state[$field])
                                    : (string) $state[$field];
                                $indicators[] = Indicator::make($label.': '.$value)->removeField($field);
                            }
                        }
                        foreach ((array) ($state['exclude_disclosures'] ?? []) as $disclosure) {
                            $label = $this->getCatalogDisclosureOptions()[(string) $disclosure] ?? null;
                            if ($label !== null) {
                                $indicators[] = Indicator::make($label)->removeField('exclude__'.(string) $disclosure);
                            }
                        }

                        return $indicators;
                    })
                    ->visible(fn () => $this->catalogFilterVisible() && $this->getCurrentSource() instanceof ModrinthSource),
                SelectFilter::make('catalog_hangar_platform')
                    ->label(trans('pelican-mod-manager::strings.table.filters.platform'))
                    ->options(fn () => $this->getHangarPlatformOptions())
                    ->placeholder(fn (): string => $this->catalogHangarPlatformFilterPlaceholder())
                    ->visible(fn () => $this->catalogFilterVisible() && $this->getHangarPlatformOptions() !== []),
                SelectFilter::make('catalog_hangar_category')
                    ->label(trans('pelican-mod-manager::strings.table.filters.category'))
                    ->options(fn () => $this->getHangarCategoryOptions())
                    ->placeholder(fn (): string => $this->catalogAllFilterPlaceholder())
                    ->visible(fn () => $this->catalogFilterVisible() && $this->getHangarCategoryOptions() !== []),
                SelectFilter::make('catalog_hangar_tag')
                    ->label(trans('pelican-mod-manager::strings.table.filters.tag'))
                    ->options(fn () => $this->getHangarTagOptions())
                    ->placeholder(fn (): string => $this->catalogAllFilterPlaceholder())
                    ->visible(fn () => $this->catalogFilterVisible() && $this->getHangarTagOptions() !== []),
            ])
            ->emptyState(fn () => $this->showInstalledScanInEmptyState()
                ? view('pelican-mod-manager::components.installed-operation-status', $this->installedOperationStatusViewData(inTable: true))
                : null)
            ->emptyStateIcon(function (): ?string {
                if ($this->activeTab === 'installed') {
                    return $this->installedEmptyStateIcon();
                }

                return null;
            })
            ->emptyStateHeading(function (): ?string {
                if ($this->activeTab === 'installed') {
                    return $this->installedEmptyStateHeading();
                }

                if ($this->catalogSearchFailed) {
                    return trans('pelican-mod-manager::strings.page.catalog_unavailable');
                }

                if ($this->catalogFilteredPageEmpty) {
                    return trans('pelican-mod-manager::strings.page.catalog_filtered_page_empty');
                }

                $currentSource = $this->getCurrentSource();

                if ($currentSource && !$currentSource->isConfigured()) {
                    return trans('pelican-mod-manager::strings.page.source_not_configured_heading');
                }

                return null;
            })
            ->emptyStateDescription(function (): ?string {
                if ($this->activeTab === 'installed') {
                    return $this->installedEmptyStateDescription();
                }

                if ($this->catalogFilteredPageEmpty) {
                    return trans('pelican-mod-manager::strings.page.catalog_filtered_page_empty_description');
                }

                $currentSource = $this->getCurrentSource();

                if ($currentSource && !$currentSource->isConfigured()) {
                    return trans('pelican-mod-manager::strings.page.source_not_configured');
                }

                return null;
            })
            ->columns($this->isCatalogTileView()
                ? CatalogTileColumns::columns(
                    iconImgAttributes: fn (array $record): array => $this->projectIconImgAttributes($record),
                    formatDate: fn ($state): string => $this->formatExternalProjectDate($state),
                    dateTooltip: function ($state) use ($table): string {
                        $date = $this->parseExternalProjectDate($state);

                        return $date?->timezone(user()->timezone ?? 'UTC')->format($table->getDefaultDateTimeDisplayFormat()) ?? '';
                    },
                    descriptionFormatter: $this->projectRowDescription(...),
                )
                : [
                    ImageColumn::make('icon_url')
                        ->label('')
                        // ImageColumn omits its <img> when the state is blank. A
                        // local SVG keeps the common placeholder structure without
                        // an external request or visible "No image" text.
                        ->defaultImageUrl(ProjectIconUrl::placeholderDataUri())
                        ->alignCenter()
                        // The client-side stale preview updates only values in the
                        // real Filament cell. Keep this selector independent of
                        // Filament's generated HTML below the cell.
                        ->extraCellAttributes(['data-mmr-swr-cell' => 'icon', 'class' => 'mmr-project-icon-cell'])
                        ->extraImgAttributes(fn (array $record): array => $this->projectIconImgAttributes($record)),
                    TextColumn::make('title')
                        ->label(trans('pelican-mod-manager::strings.table.columns.title'))
                        ->searchable()
                        ->wrap()
                        ->lineClamp(1)
                        ->extraCellAttributes(['data-mmr-swr-cell' => 'title'])
                        ->description(function (array $record): ?string {
                            return $this->projectRowDescription($record);
                        }),
                    TextColumn::make('source')
                        ->label(trans('pelican-mod-manager::strings.table.columns.source'))
                        ->badge()
                        ->extraCellAttributes(['data-mmr-swr-cell' => 'source'])
                        ->formatStateUsing(fn (?string $state) => $this->getSourceLabel($state))
                        ->color(fn (?string $state) => match ($state) {
                            'modrinth' => 'success',
                            'curseforge' => 'warning',
                            'hangar' => 'info',
                            'spigot' => 'primary',
                            'github_releases' => 'gray',
                            default => 'gray',
                        })
                        ->visible(fn () => $this->activeTab === 'installed' && count($this->getAvailableSources()) > 1)
                        ->toggleable(),
                    TextColumn::make('author')
                        ->label(trans('pelican-mod-manager::strings.table.columns.author'))
                        ->extraCellAttributes(['data-mmr-swr-cell' => 'author'])
                        ->toggleable(),
                    TextColumn::make('downloads')
                        ->label(trans('pelican-mod-manager::strings.table.columns.downloads'))
                        ->numeric()
                        ->prefix(new HtmlString('<span class="mmr-stat-icon" data-mmr-stat-icon="downloads" aria-hidden="true"></span>'))
                        ->extraCellAttributes(['data-mmr-swr-cell' => 'downloads'])
                        ->toggleable(),
                    TextColumn::make('date_modified')
                        ->label(trans('pelican-mod-manager::strings.table.columns.date_modified'))
                        ->prefix(new HtmlString('<span class="mmr-stat-icon" data-mmr-stat-icon="calendar" aria-hidden="true"></span>'))
                        ->formatStateUsing(fn ($state): string => $this->formatExternalProjectDate($state))
                        ->tooltip(function ($state) use ($table): string {
                            $date = $this->parseExternalProjectDate($state);

                            return $date?->timezone(user()->timezone ?? 'UTC')->format($table->getDefaultDateTimeDisplayFormat()) ?? '';
                        })
                        ->extraCellAttributes(['data-mmr-swr-cell' => 'date_modified'])
                        ->toggleable(),
                ])
            ->contentGrid(fn (): ?array => $this->isCatalogTileView() ? CatalogTileColumns::contentGrid() : null)
            ->recordActionsAlignment(Alignment::End->value)
            ->recordUrl(function (array $record) {
                if (!empty($record['unavailable']) || ($record['untracked'] ?? false)) {
                    return null;
                }

                return $this->getExternalProjectUrl($record);
            }, true)
            ->recordActions([
                Action::make('calcite_plugin_settings')
                    ->label(trans('pelican-mod-manager::strings.calcite.settings'))
                    ->icon('tabler-shield-cog')
                    ->visible(function (array $record): bool {
                        $server = Filament::getTenant();
                        $type = $server instanceof Server ? static::detectProjectType($server) : null;

                        return $this->activeTab === 'installed'
                            && $type === ProjectType::Plugin
                            && $type->getFileExtension($server) === '.calcite'
                            && ($record['source'] ?? null) === ProjectSourceKey::Calcite->value
                            && !empty($record['project_id'])
                            && $this->getInstalledMod($record['project_id'], ProjectSourceKey::Calcite->value) !== null;
                    })
                    ->authorize(fn (): bool => $this->canEditCalciteSettings())
                    ->modalHeading(fn (array $record): string => trans('pelican-mod-manager::strings.calcite.settings_for', [
                        'plugin' => $record['title'] ?? $record['project_id'],
                    ]))
                    ->modalDescription(trans('pelican-mod-manager::strings.calcite.settings_description'))
                    ->modalSubmitActionLabel(trans('pelican-mod-manager::strings.calcite.save_settings'))
                    ->mountUsing(function (Action $action, Schema $schema, array $record, DaemonFileRepository $files): void {
                        /** @var Server $server */
                        $server = Filament::getTenant();
                        $id = (string) $record['project_id'];
                        try {
                            $current = $this->getCurrentInstalledModForOperation($server, $files, ProjectType::Plugin, $id, ProjectSourceKey::Calcite);
                            $versionId = $current['version_id'] ?? throw new RuntimeException('Calcite plugin is no longer installed.');
                            $source = app(CalciteSource::class);
                            $requested = $source->installedCapabilities($id, $versionId);
                            $variant = $source->installedVariant($id, $versionId, $server) ?? 'Unknown';
                            $review = app(CalcitePluginConfiguration::class)
                                ->review($server, $files, $id, $requested, $variant);
                            $review['version_id'] = $versionId;
                            $this->calciteSettingsReviews = [$id => $review];
                            $schema->fill([
                                'trusted' => $review['trusted'],
                                'wasm' => $review['wasm_listed'],
                                'grant' => array_values(array_intersect($review['grant'], $requested)),
                                'deny' => array_values(array_intersect($review['deny'], $requested)),
                            ]);
                        } catch (Throwable $exception) {
                            report($exception);
                            Notification::make()->title(trans('pelican-mod-manager::strings.calcite.settings_failed'))->danger()->send();
                            $action->cancel();
                        }
                    })
                    ->schema(function (array $record): array {
                        $review = fn (): array => $this->calciteSettingsReviews[(string) ($record['project_id'] ?? '')] ?? [];
                        $requested = fn (): array => $review()['requested'] ?? [];
                        $granted = fn (): array => $review()['granted'] ?? [];

                        return [
                            TextEntry::make('requested_capabilities')
                                ->label(trans('pelican-mod-manager::strings.calcite.requested_capabilities'))
                                ->state(fn (): string => $requested() === [] ? trans('pelican-mod-manager::strings.calcite.none') : implode(', ', $requested())),
                            TextEntry::make('effective_capabilities')
                                ->label(trans('pelican-mod-manager::strings.calcite.effective_capabilities'))
                                ->state(fn (): string => $granted() === [] ? trans('pelican-mod-manager::strings.calcite.none') : implode(', ', $granted())),
                            TextEntry::make('wasm_wildcard')
                                ->visible(fn (): bool => $review()['wasm_wildcard'] ?? false)
                                ->hiddenLabel()
                                ->state(trans('pelican-mod-manager::strings.calcite.wasm_wildcard')),
                            Toggle::make('trusted')->label(trans('pelican-mod-manager::strings.calcite.trust_native')),
                            Toggle::make('wasm')->label(trans('pelican-mod-manager::strings.calcite.force_wasm')),
                            CheckboxList::make('grant')
                                ->label(trans('pelican-mod-manager::strings.calcite.grant_capabilities'))
                                ->options(fn (): array => array_combine($requested(), $requested()))
                                ->live()
                                // A capability is either granted or denied, never both.
                                ->disableOptionWhen(fn (string $value, Get $get): bool => in_array($value, (array) $get('deny'), true))
                                ->columns(2),
                            CheckboxList::make('deny')
                                ->label(trans('pelican-mod-manager::strings.calcite.deny_capabilities'))
                                ->options(fn (): array => array_combine($requested(), $requested()))
                                ->live()
                                ->disableOptionWhen(fn (string $value, Get $get): bool => in_array($value, (array) $get('grant'), true))
                                ->columns(2),
                            TextEntry::make('restart_notice')
                                ->hiddenLabel()
                                ->color('warning')
                                ->state(trans('pelican-mod-manager::strings.calcite.restart_required')),
                        ];
                    })
                    ->action(function (array $record, array $data, DaemonFileRepository $files): void {
                        abort_unless($this->canEditCalciteSettings(), 403);
                        /** @var Server $server */
                        $server = Filament::getTenant();
                        $id = (string) $record['project_id'];
                        $review = $this->calciteSettingsReviews[$id] ?? null;
                        if ($review === null) {
                            throw new RuntimeException(trans('pelican-mod-manager::strings.calcite.settings_failed'));
                        }
                        try {
                            app(InstalledOperationLease::class)->run((int) $server->getKey(), ProjectType::Plugin,
                                InstalledOperationLease::OPERATION_UPDATE, function () use ($server, $files, $id, $review, $data): void {
                                    $current = $this->getCurrentInstalledModForOperation($server, $files, ProjectType::Plugin, $id, ProjectSourceKey::Calcite);
                                    if (($current['version_id'] ?? null) !== $review['version_id']) {
                                        throw new RuntimeException(trans('pelican-mod-manager::strings.version.calcite_review_required'));
                                    }
                                    app(CalciteSource::class)->assertInstalledBundle($server, $files, $current);
                                    if (($data['wasm'] ?? false) && !$review['wasm_listed']
                                        && !app(CalciteSource::class)->hasWasmBuild($id, $review['version_id'])) {
                                        throw new RuntimeException(trans('pelican-mod-manager::strings.calcite.no_wasm_build'));
                                    }
                                    app(CalcitePluginConfiguration::class)->apply(
                                        $server,
                                        $files,
                                        $id,
                                        (array) $review['requested'],
                                        (string) $review['variant'],
                                        (string) $review['token'],
                                        (bool) ($data['trusted'] ?? false),
                                        (bool) ($data['wasm'] ?? false),
                                        (array) ($data['grant'] ?? []),
                                        (array) ($data['deny'] ?? []),
                                    );
                                }, InstalledOperationLease::FOREGROUND_WAIT_SECONDS);
                            Notification::make()->title(trans('pelican-mod-manager::strings.calcite.settings_saved'))
                                ->body(trans('pelican-mod-manager::strings.calcite.restart_required'))->success()->send();
                        } catch (InstalledOperationBusyException $exception) {
                            $this->notifyProjectOperationFailure($exception, 'install_failed', $record);
                        } catch (Exception $exception) {
                            // Saving settings is not an install: say what failed, and why
                            // when the reason is one of the checks above.
                            report($exception);
                            Notification::make()
                                ->title(trans('pelican-mod-manager::strings.calcite.settings_save_failed'))
                                ->body($exception instanceof RuntimeException ? $exception->getMessage() : null)
                                ->danger()
                                ->send();
                        } finally {
                            unset($this->calciteSettingsReviews[$id]);
                        }
                    }),
                CatalogRowAction::compact('versions', 'info')
                    ->tooltip(trans('pelican-mod-manager::strings.actions.versions'))
                    ->modalHeading(fn (array $record): string => $record['title'] ?? trans('pelican-mod-manager::strings.actions.versions'))
                    ->hidden(fn (array $record): bool => $record['untracked'] ?? false)
                    ->modalSubmitAction(false)
                    ->schema(function (array $record) {
                        $sourceKey = $record['source'] ?? ProjectSourceKey::Modrinth->value;
                        try {
                            $selection = $this->getCachedVersions((string) $record['project_id'], $sourceKey);
                            if ($selection->versions === []) {
                                throw new VersionSelectionException(VersionSelectionException::NO_MATCH);
                            }
                        } catch (VersionSelectionException|DownloadUnavailableException $exception) {
                            // Filament treats an empty schema as an action without
                            // a dialog, making the Versions button look inert.
                            return [
                                TextEntry::make('versions_unavailable')
                                    ->hiddenLabel()
                                    ->color('warning')
                                    ->state($this->versionSelectionMessage($record, $exception, dialog: true)),
                            ];
                        }

                        $installedMod = $this->getInstalledMod($record['project_id'], $sourceKey);
                        $installedVersionId = $installedMod['version_id'] ?? null;

                        $sections = [];
                        $spigotWarning = null;
                        if ($selection->unlistedSpigotMinecraft !== null) {
                            $spigotWarning = trans('pelican-mod-manager::strings.version.spigot_not_tested', [
                                'minecraft' => $selection->unlistedSpigotMinecraft,
                            ]);
                            $sections[] = TextEntry::make('spigot_project_tests')
                                ->hiddenLabel()
                                ->color('warning')
                                ->state($spigotWarning);
                        }
                        $warning = null;
                        if ($selection->unverified) {
                            $warning = trans('pelican-mod-manager::strings.version.unverified', [
                                'target' => $this->catalogCompatibilityLabel(),
                            ]);
                            $sections[] = TextEntry::make('unverified_plugin')
                                ->hiddenLabel()
                                ->color('warning')
                                ->state($warning);
                        }

                        /** @var Server $dialogServer */
                        $dialogServer = Filament::getTenant();
                        $dialogType = static::detectProjectType($dialogServer);
                        $previousCalciteVariant = $sourceKey === ProjectSourceKey::Calcite->value && $installedMod !== null
                            ? app(CalciteSource::class)->installedVariant($record['project_id'], $installedVersionId, $dialogServer)
                            : null;
                        foreach ($selection->versions as $versionIndex => $versionData) {
                            if ($sourceKey === ProjectSourceKey::Calcite->value) {
                                $versionData['calcite_previous_variant'] = $previousCalciteVariant;
                            }
                            $calciteReview = CalciteUpdateReview::forVersion($installedMod, $versionData);
                            $sectionComponents = [
                                TextEntry::make('type_' . $versionIndex)
                                    ->label(trans('pelican-mod-manager::strings.version.type'))
                                    ->state($versionData['version_type'] ?? '')
                                    ->badge()
                                    ->color(match ($versionData['version_type'] ?? '') {
                                        'release' => 'success',
                                        'beta' => 'warning',
                                        'alpha' => 'danger',
                                        default => 'gray',
                                    }),
                                TextEntry::make('downloads_' . $versionIndex)
                                    ->label(trans('pelican-mod-manager::strings.version.downloads'))
                                    ->state($versionData['downloads'] ?? 0)
                                    ->icon('tabler-download')
                                    ->numeric(),
                                TextEntry::make('published_' . $versionIndex)
                                    ->label(trans('pelican-mod-manager::strings.version.published'))
                                    ->state(fn (): string => $this->formatExternalProjectDate($versionData['date_published'] ?? null)),
                            ];

                            if ($selection->unverified) {
                                $listed = array_filter((array) ($versionData['game_versions'] ?? []), 'is_string');
                                $sectionComponents[] = TextEntry::make('game_versions_' . $versionIndex)
                                    ->label(trans('pelican-mod-manager::strings.table.filters.minecraft_version'))
                                    ->state(implode(', ', $listed) ?: trans('pelican-mod-manager::strings.page.unknown'));
                            }

                            $loaderWarning = $selection->unverified || $dialogType === null
                                ? null
                                : $this->loaderConfirmationWarning($versionData, $dialogServer, $dialogType);
                            if ($calciteReview !== null) {
                                $loaderWarning = $this->calciteReviewDescription($calciteReview);
                            }
                            if ($loaderWarning !== null) {
                                $sectionComponents[] = TextEntry::make('loader_unconfirmed_' . $versionIndex)
                                    ->hiddenLabel()
                                    ->color('warning')
                                    ->state($loaderWarning);
                            }

                            if (isset($versionData['calcite_variant'])) {
                                $sectionComponents[] = TextEntry::make('calcite_variant_' . $versionIndex)
                                    ->hiddenLabel()
                                    ->state($versionData['calcite_variant']);
                            }

                            if (!empty($versionData['changelog'])) {
                                $sectionComponents[] = TextEntry::make('changelog_' . $versionIndex)
                                    ->label(trans('pelican-mod-manager::strings.version.changelog'))
                                    ->state($versionData['changelog'])
                                    ->markdown();
                            }

                            $blocked = $versionData['download_unavailable'] ?? null;
                            $blockMessage = DownloadUnavailableException::isSupportedReason($blocked)
                                ? $this->downloadUnavailableMessage((string) $blocked)
                                : null;

                            if (($versionData['id'] ?? null) === $installedVersionId) {
                                $headerAction = Action::make('installed_' . $versionIndex)
                                    ->label(trans('pelican-mod-manager::strings.actions.installed'))
                                    ->icon('tabler-check')
                                    ->color('success')
                                    ->disabled();
                                $sectionIcon = 'tabler-check';
                                $sectionIconColor = 'success';
                            } else {
                                // A refresh can reorder the list between selection and
                                // confirmation. Never install a different row by index.
                                $actionKey = hash('sha256', implode(':', [
                                    $sourceKey, $record['project_id'], $versionData['id'], (int) $selection->unverified, $calciteReview['token'] ?? '',
                                ]));
                                $headerAction = Action::make('install_version_' . $actionKey)
                                    ->label(trans($installedMod !== null
                                        ? 'pelican-mod-manager::strings.version.change'
                                        : 'pelican-mod-manager::strings.actions.install'))
                                    ->icon('tabler-download')
                                    ->authorize(fn (): bool => $this->canManageCurrentInstallOrUpdate())
                                    ->mountUsing(function (Action $action, DaemonFileRepository $files) use ($installedMod, $versionData): void {
                                        $this->mountCalciteReview($action, $files, $installedMod, $versionData);
                                        $this->manualVersionReview = $installedMod === null ? null : $this->updateReviewKey($installedMod, $versionData);
                                    })
                                    ->action(function (DaemonFileRepository $fileRepository) use ($record, $versionData, $sourceKey) {
                                        try {
                                            /** @var Server $server */
                                            $server = Filament::getTenant();

                                            $type = static::detectProjectType($server);
                                            if (!$type) {
                                                throw new Exception('Server does not support managed projects');
                                            }

                                            $sourceEnum = ProjectSourceKey::tryFrom($sourceKey) ?? ProjectSourceKey::Modrinth;

                                            $installedMod = $this->getCurrentInstalledModForOperation(
                                                $server,
                                                $fileRepository,
                                                $type,
                                                $record['project_id'],
                                                $sourceEnum,
                                            );

                                            // Match the catalog: for resource packs, stored metadata is
                                            // only shown as installed if server.properties still uses it.
                                            $reviewedInstalled = $installedMod;
                                            if ($type === ProjectType::ResourcePack && $installedMod !== null
                                                && !app(ResourcePackService::class)->matchesActiveSettings($server, $fileRepository, $installedMod)) {
                                                $reviewedInstalled = null;
                                            }
                                            $currentReview = ($reviewedInstalled['project_id'] ?? null) === $record['project_id']
                                                && ($reviewedInstalled['source'] ?? null) === $sourceEnum->value
                                                ? $this->updateReviewKey($reviewedInstalled, $versionData)
                                                : null;
                                            if ($this->manualVersionReview !== $currentReview) {
                                                $this->notifyManualVersionReviewChanged();

                                                return;
                                            }

                                            $source = app(ProjectSourceRegistry::class)->get($sourceEnum);
                                            if (!$source) {
                                                throw new VersionSelectionException(VersionSelectionException::UNAVAILABLE);
                                            }

                                            $dependency = $this->curseForgeModFile($source, $type, (string) $record['project_id'], $versionData);
                                            if ($dependency === null) {
                                                $versionData = $this->modalInstallableVersion(
                                                    $source,
                                                    (string) ($record['project_id'] ?? ''),
                                                    $versionData,
                                                    $server,
                                                    $type,
                                                );
                                            }

                                            if (!isset($versionData['id'], $versionData['version_number'])) {
                                                throw new Exception('Invalid version data structure');
                                            }

                                            $primaryFile = $this->primaryFileForCurseForgeMod($dependency, $versionData);

                                            if (!$primaryFile) {
                                                throw new VersionSelectionException(VersionSelectionException::NO_FILE);
                                            }

                                            if ($currentReview !== null && $currentReview !== $this->updateReviewKey($reviewedInstalled, $versionData)) {
                                                $this->notifyManualVersionReviewChanged();

                                                return;
                                            }

                                            $this->performInstallOrUpdate($server, $fileRepository, $record, $versionData, $primaryFile, $installedMod,
                                                $dependency?->url === null ? $dependency : null, $this->calciteInstallReview['token'] ?? null);

                                            $this->forgetInstalledModsMetadata();
                                            $this->forgetVersionCaches();
                                            $this->flushCachedTableRecords();

                                            Notification::make()
                                                ->title(trans('pelican-mod-manager::strings.notifications.install_success'))
                                                ->body(trans('pelican-mod-manager::strings.notifications.install_success_body', [
                                                    'name' => $record['title'],
                                                    'version' => $versionData['version_number'],
                                                ]))
                                                ->success()
                                                ->send();
                                        } catch (Exception $exception) {
                                            $this->forgetInstalledModsMetadata();
                                            $this->forgetVersionCaches();
                                            $this->flushCachedTableRecords();

                                            $this->notifyProjectOperationFailure($exception, 'install_failed', $record);
                                        }
                                    });
                                if ($sourceKey === ProjectSourceKey::Calcite->value) {
                                    $headerAction->requiresConfirmation()->modalDescription(fn (): string => $this->calciteActionDescription($loaderWarning ?? ''));
                                } elseif ($selection->unverified) {
                                    $headerAction
                                        ->disabled($blockMessage !== null || ProjectPrimaryFile::fromVersion($versionData) === null)
                                        ->color('warning')
                                        ->requiresConfirmation()
                                        ->modalHeading(trans('pelican-mod-manager::strings.version.confirm', [
                                            'version' => $versionData['version_number'] ?? $versionData['id'],
                                        ]))
                                        ->modalDescription($warning);
                                    $blockMessage ??= ProjectPrimaryFile::fromVersion($versionData) === null
                                        ? trans('pelican-mod-manager::strings.version.no_file')
                                        : null;
                                }
                                if ($sourceKey !== ProjectSourceKey::Calcite->value && $loaderWarning !== null && $installedMod === null) {
                                    $headerAction
                                        ->color('warning')
                                        ->requiresConfirmation()
                                        ->modalHeading(trans('pelican-mod-manager::strings.version.confirm', [
                                            'version' => $versionData['version_number'] ?? $versionData['id'],
                                        ]))
                                        ->modalDescription($loaderWarning);
                                }
                                if ($sourceKey !== ProjectSourceKey::Calcite->value && $installedMod !== null) {
                                    $change = trans('pelican-mod-manager::strings.version.change');
                                    $summary = trans('pelican-mod-manager::strings.version.change_description', [
                                        'old_version' => $installedMod['version_number'] ?? $installedVersionId ?? trans('pelican-mod-manager::strings.page.unknown'),
                                        'new_version' => $versionData['version_number'] ?? $versionData['id'],
                                    ]);
                                    $headerAction
                                        ->requiresConfirmation()
                                        ->modalHeading($change)
                                        ->modalSubmitActionLabel($change)
                                        ->modalDescription(trim($summary.' '.($warning ?? $loaderWarning ?? $spigotWarning ?? '')));
                                }
                                $sectionIcon = null;
                                $sectionIconColor = null;
                            }

                            $headerActions = [$headerAction];
                            if ($blockMessage !== null && ($versionData['id'] ?? null) !== $installedVersionId) {
                                $officialPage = $this->getExternalProjectUrl($record);
                                $id = (string) ($versionData['id'] ?? '');
                                if ($officialPage !== null && $sourceKey === ProjectSourceKey::CurseForge->value
                                    && preg_match('/^[1-9][0-9]{0,9}$/D', $id) === 1) {
                                    $officialPage .= '/files/'.$id;
                                }
                                if ($officialPage !== null) {
                                    $headerActions[] = Action::make('manual_download_'.$versionIndex)
                                        ->label(trans('pelican-mod-manager::strings.notifications.open_download_source'))
                                        ->url($officialPage)->openUrlInNewTab();
                                }
                            }

                            $section = Section::make($versionData['version_number'] ?? '')
                                ->description($blockMessage)
                                ->headerActions($headerActions)
                                ->schema($sectionComponents)
                                ->collapsible()
                                ->collapsed(!($versionData['featured'] ?? false));

                            if ($sectionIcon !== null) {
                                $section = $section->icon($sectionIcon)->iconColor($sectionIconColor);
                            }

                            $sections[] = $section;
                        }

                        return $sections;
                    }),
                CatalogRowAction::compact('install_latest', 'success')
                    ->tooltip(trans('pelican-mod-manager::strings.actions.install_latest'))
                    ->authorize(fn (): bool => $this->canManageCurrentInstallOrUpdate())
                    ->hidden(fn (array $record): bool => $record['untracked'] ?? false)
                    ->visible(function (array $record) {
                        if (empty($record['project_id']) || ($record['source'] ?? null) === ProjectSourceKey::Calcite->value) {
                            return false;
                        }

                        return is_null($this->getInstalledMod($record['project_id'], $record['source'] ?? ProjectSourceKey::Modrinth->value));
                    })
                    ->action(function (array $record, DaemonFileRepository $fileRepository) {
                        try {
                            /** @var Server $server */
                            $server = Filament::getTenant();
                            $type = static::detectProjectType($server);

                            $sourceKey = ProjectSourceKey::tryFrom($record['source'] ?? '') ?? ProjectSourceKey::Modrinth;
                            $source = app(ProjectSourceRegistry::class)->get($sourceKey);

                            if (!$source || !$type) {
                                throw new VersionSelectionException(VersionSelectionException::UNAVAILABLE);
                            }

                            $latestVersion = $this->latestInstallableVersion($source, $record['project_id'], $server, $type);

                            if (!isset($latestVersion['id'], $latestVersion['version_number'], $latestVersion['files'])) {
                                throw new Exception('Invalid version data structure');
                            }

                            $dependency = $this->curseForgeModFile($source, $type, (string) $record['project_id'], $latestVersion);
                            $primaryFile = $this->primaryFileForCurseForgeMod($dependency, $latestVersion);

                            if (!$primaryFile) {
                                throw new VersionSelectionException(VersionSelectionException::NO_FILE);
                            }

                            $installedMod = $this->getCurrentInstalledModForOperation(
                                $server,
                                $fileRepository,
                                $type,
                                $record['project_id'],
                                $sourceKey,
                            );

                            $this->performInstallOrUpdate($server, $fileRepository, $record, $latestVersion, $primaryFile, $installedMod,
                                $dependency?->url === null ? $dependency : null);

                            $this->forgetInstalledModsMetadata();
                            $this->forgetVersionCaches();

                            $loaderWarning = $this->loaderConfirmationWarning($latestVersion, $server, $type, 'loader_unconfirmed_installed', [
                                'name' => $record['title'],
                                'version' => $latestVersion['version_number'],
                            ]);
                            Notification::make()
                                ->title(trans('pelican-mod-manager::strings.notifications.install_success'))
                                ->body($loaderWarning ?? trans('pelican-mod-manager::strings.notifications.install_success_body', [
                                    'name' => $record['title'],
                                    'version' => $latestVersion['version_number'],
                                ]))
                                ->status($loaderWarning !== null ? 'warning' : 'success')
                                ->send();
                        } catch (Exception $exception) {
                            $this->forgetInstalledModsMetadata();
                            $this->forgetVersionCaches();

                            $this->notifyProjectOperationFailure($exception, 'install_failed', $record);
                        }
                    }),
                CatalogRowAction::compact('update', 'warning')
                    ->tooltip(trans('pelican-mod-manager::strings.actions.update'))
                    ->authorize(fn (): bool => $this->canManageCurrentProjectOperation(ProjectOperation::Update))
                    ->hidden(fn (array $record): bool => $record['untracked'] ?? false)
                    ->visible(fn (array $record): bool => $this->updateStatus($record)?->canUpdate() === true)
                    ->requiresConfirmation()
                    ->mountUsing(function (Action $action, array $record, DaemonFileRepository $files): void {
                        $source = $record['source'] ?? ProjectSourceKey::Modrinth->value;
                        $this->mountCalciteReview($action, $files, $this->getInstalledMod($record['project_id'], $source),
                            $this->getCachedLatestVersion($record['project_id'], $source));
                        $this->updateReview = $this->updateReviewKey(
                            $this->getInstalledMod($record['project_id'], $source),
                            $this->getCachedLatestVersion($record['project_id'], $source),
                        );
                    })
                    ->modalHeading(trans('pelican-mod-manager::strings.modals.update_heading'))
                    ->modalDescription(function (array $record) {
                        $sourceKey = $record['source'] ?? ProjectSourceKey::Modrinth->value;
                        $installedMod = $this->getInstalledMod($record['project_id'], $sourceKey);
                        $latestVersion = $this->getCachedLatestVersion($record['project_id'], $sourceKey);

                        /** @var Server $server */
                        $server = Filament::getTenant();
                        $type = static::detectProjectType($server);
                        $loaderWarning = $latestVersion !== null && $type !== null
                            ? $this->loaderConfirmationWarning($latestVersion, $server, $type)
                            : null;

                        if ($latestVersion !== null && ($review = CalciteUpdateReview::forVersion($installedMod, $latestVersion)) !== null) {
                            $loaderWarning = $this->calciteReviewDescription($review);
                        }

                        if ($sourceKey === ProjectSourceKey::Calcite->value) {
                            $loaderWarning = $this->calciteActionDescription($loaderWarning ?? '');
                        }

                        return trim(trans('pelican-mod-manager::strings.modals.update_description', [
                            'old_version' => $installedMod['version_number'] ?? trans('pelican-mod-manager::strings.page.unknown'),
                            'new_version' => $latestVersion['version_number'] ?? trans('pelican-mod-manager::strings.page.unknown'),
                        ]).' '.($loaderWarning ?? ''));
                    })
                    ->action(function (array $record, DaemonFileRepository $fileRepository) {
                        $sourceKey = ProjectSourceKey::tryFrom($record['source'] ?? '') ?? ProjectSourceKey::Modrinth;
                        $cacheIndex = $sourceKey->value.':'.$record['project_id'];

                        try {
                            /** @var Server $server */
                            $server = Filament::getTenant();
                            $type = static::detectProjectType($server);

                            if (!$type) {
                                throw new Exception('Source unavailable');
                            }

                            $installedMod = $this->getCurrentInstalledModForOperation(
                                $server,
                                $fileRepository,
                                $type,
                                $record['project_id'],
                                $sourceKey,
                            );

                            if (!$installedMod) {
                                throw new Exception('Mod not found in metadata');
                            }

                            $source = app(ProjectSourceRegistry::class)->get($sourceKey);

                            if (!$source) {
                                throw new Exception('Source unavailable');
                            }

                            $latestVersion = $this->getCachedLatestVersion($record['project_id'], $sourceKey->value);
                            // Recheck against authoritative installed metadata. Never
                            // substitute another release after the user confirms.
                            if ($this->updateReview !== $this->updateReviewKey($installedMod, $latestVersion)
                                || !InstalledUpdateStatus::compare($installedMod, $latestVersion)->canUpdate()) {
                                $this->forgetInstalledModsMetadata();
                                $this->forgetVersionCache($cacheIndex);
                                $this->flushCachedTableRecords();
                                Notification::make()
                                    ->title(trans('pelican-mod-manager::strings.notifications.update_changed'))
                                    ->warning()
                                    ->send();

                                return;
                            }

                            if (!isset($latestVersion['id'], $latestVersion['version_number'], $latestVersion['files'])) {
                                throw new Exception('Invalid version data structure');
                            }

                            $dependency = $this->curseForgeModFile($source, $type, (string) $record['project_id'], $latestVersion);
                            $primaryFile = $this->primaryFileForCurseForgeMod($dependency, $latestVersion);

                            if (!$primaryFile) {
                                throw new Exception('No downloadable file found');
                            }

                            $this->performInstallOrUpdate($server, $fileRepository, $record, $latestVersion, $primaryFile, $installedMod,
                                $dependency?->url === null ? $dependency : null,
                                $this->calciteInstallReview['token'] ?? null);

                            $this->forgetInstalledModsMetadata();
                            $this->forgetVersionCache($cacheIndex);

                            Notification::make()
                                ->title(trans('pelican-mod-manager::strings.notifications.update_success'))
                                ->body(trans('pelican-mod-manager::strings.notifications.update_success_body', [
                                    'version' => $latestVersion['version_number'],
                                ]))
                                ->success()
                                ->send();
                        } catch (Exception $exception) {
                            $this->forgetInstalledModsMetadata();
                            $this->forgetVersionCache($cacheIndex);

                            $this->notifyProjectOperationFailure($exception, 'update_failed', $record);
                        }
                    }),
                CatalogRowAction::compact('installed', 'success')
                    ->tooltip(trans('pelican-mod-manager::strings.actions.installed'))
                    ->disabled()
                    ->hidden(fn (array $record): bool => $record['untracked'] ?? false)
                    ->visible(fn (array $record): bool => $this->updateStatus($record)?->canUpdate() === false),
                CatalogRowAction::compact('uninstall', 'danger')
                    ->tooltip(trans('pelican-mod-manager::strings.actions.uninstall'))
                    ->authorize(fn (): bool => $this->canManageCurrentProjectOperation(ProjectOperation::Delete))
                    ->visible(function (array $record) {
                        if (($record['untracked'] ?? false) === true) {
                            return true;
                        }

                        if (empty($record['project_id'])) {
                            return false;
                        }

                        return !is_null($this->getInstalledMod($record['project_id'], $record['source'] ?? ProjectSourceKey::Modrinth->value));
                    })
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record) => trans('pelican-mod-manager::strings.modals.uninstall_heading'))
                    ->modalDescription(fn (array $record) => trans('pelican-mod-manager::strings.modals.uninstall_description', ['name' => $record['title']])
                        .(($record['source'] ?? null) === ProjectSourceKey::Calcite->value ? ' '.trans('pelican-mod-manager::strings.calcite.restart_required') : ''))
                    ->action(function (array $record, DaemonFileRepository $fileRepository) {
                        try {
                            /** @var Server $server */
                            $server = Filament::getTenant();
                            $this->authorizeProjectOperation($server, ProjectOperation::Delete);

                            $type = static::detectProjectType($server);
                            if (!$type) {
                                throw new Exception('Server does not support managed projects');
                            }

                            app(InstalledOperationLease::class)->run(
                                (int) $server->getKey(),
                                $type,
                                InstalledOperationLease::OPERATION_UNINSTALL,
                                function () use ($server, $fileRepository, $record, $type): void {
                                    $this->performUninstall($server, $fileRepository, $record, $type);
                                },
                                InstalledOperationLease::FOREGROUND_WAIT_SECONDS,
                            );
                            $this->warmInstalledStateIfMissing();

                            Notification::make()
                                ->title(trans('pelican-mod-manager::strings.notifications.uninstall_success'))
                                ->body(trans('pelican-mod-manager::strings.notifications.uninstall_success_body', [
                                    'name' => $record['title'],
                                ]))
                                ->success()
                                ->send();
                        } catch (Exception $exception) {
                            $this->forgetInstalledModsMetadata();
                            $this->forgetVersionCaches();

                            if ($this->activeTab === 'installed') {
                                $this->flushCachedTableRecords();
                            }

                            $this->notifyProjectOperationFailure($exception, 'uninstall_failed');
                        }
                    }),
            ]);
    }

    /** @return array<string, string> */
    protected function getCatalogCategoryOptions(): array
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        $sourceKey = $this->getCurrentSource()?->getKey()?->value;
        $typeValue = static::detectProjectType($server)?->value;
        $memoKey = ($sourceKey ?? '').':'.($typeValue ?? '');
        if ($this->catalogCategoryOptions !== null && $this->catalogCategoryOptionsKey === $memoKey) {
            return $this->catalogCategoryOptions;
        }

        $this->catalogCategoryOptionsKey = $memoKey;

        $type = static::detectProjectType($server);
        if ($type === null) {
            return $this->catalogCategoryOptions = [];
        }

        $source = $this->getCurrentSource();

        return $this->catalogCategoryOptions = match ($source?->getKey()) {
            ProjectSourceKey::Modrinth => $this->getModrinthCategoryGroupOptions('categories'),
            ProjectSourceKey::CurseForge => $source instanceof CurseForgeSource
                ? $source->catalogCategoryOptions($type)
                : [],
            ProjectSourceKey::Calcite => $source instanceof CalciteSource ? $source->catalogCategoryOptions() : [],
            default => [],
        };
    }

    protected function isCatalogTileView(): bool
    {
        return $this->activeTab !== 'installed'
            && $this->catalogView === CatalogTileColumns::VIEW_PANEL;
    }

    /** @return array<string, string> */
    protected function getCatalogVersionOptions(): array
    {
        $source = $this->getCurrentSource();

        return match (true) {
            $source instanceof ModrinthSource => $source->catalogVersionOptions(),
            $source instanceof CurseForgeSource => $source->catalogVersionOptions(),
            $source instanceof HangarSource => $source->catalogVersionOptions($this->effectiveHangarPlatform()),
            default => [],
        };
    }

    /** @return array<string, string> */
    protected function getCatalogVersionFilterOptions(): array
    {
        $options = $this->getCatalogVersionOptions();
        if ($options === []) {
            return [];
        }

        return [CatalogFields::VERSION_ALL => $this->catalogAllFilterPlaceholder()] + $options;
    }

    protected function catalogAllFilterPlaceholder(): string
    {
        return trans('pelican-mod-manager::strings.table.filters.all');
    }

    protected function catalogVersionFilterPlaceholder(): string
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        $source = $this->getCurrentSource();
        if ($source instanceof HangarSource) {
            $selectedPlatform = $this->catalogFilterValue($this->tableFilters ?? [], 'catalog_hangar_platform');

            return $source->catalogAutomaticVersion($server, $selectedPlatform) ?? $this->catalogAllFilterPlaceholder();
        }

        return MinecraftVersionResolver::resolve($server) ?? $this->catalogAllFilterPlaceholder();
    }

    protected function catalogLoaderFilterPlaceholder(): string
    {
        return $this->catalogLoaderPlaceholderFromOptions($this->getCatalogLoaderFilterOptions());
    }

    protected function catalogPlatformFilterPlaceholder(): string
    {
        return $this->catalogLoaderPlaceholderFromOptions($this->getCatalogPlatformFilterOptions());
    }

    /** @param array<string, string> $options */
    protected function catalogLoaderPlaceholderFromOptions(array $options): string
    {
        $value = $this->catalogLoaderValueForOptions($options);

        return $value !== null
            ? $options[$value]
            : $this->catalogAllFilterPlaceholder();
    }

    /** @param array<string, string> $options */
    protected function catalogLoaderValueForOptions(array $options): ?string
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        $loader = static::pageLoader($server);
        if ($loader === null) {
            return null;
        }

        if (array_key_exists($loader->value, $options)) {
            return $loader->value;
        }

        foreach ($options as $value => $label) {
            if (strcasecmp($label, $loader->getLabel()) === 0) {
                return $value;
            }
        }

        return null;
    }

    protected function catalogHangarPlatformFilterPlaceholder(): string
    {
        $platform = $this->effectiveHangarPlatform();

        return $this->getHangarPlatformOptions()[$platform] ?? $this->catalogAllFilterPlaceholder();
    }

    /** @return array<string, string> */
    protected function getCatalogLoaderFilterOptions(): array
    {
        $source = $this->getCurrentSource();
        $type = $this->currentProjectType();

        return match (true) {
            $source instanceof ModrinthSource && $type !== null => $source->catalogLoaderOptions($type),
            $source instanceof CurseForgeSource && $type === ProjectType::Mod => $source->catalogLoaderOptions(),
            default => [],
        };
    }

    /** @return array<string, string> */
    protected function getCatalogPlatformFilterOptions(): array
    {
        $source = $this->getCurrentSource();
        $type = $this->currentProjectType();

        return $source instanceof ModrinthSource && $type === ProjectType::Plugin
            ? $source->catalogLoaderOptions($type, platforms: true)
            : [];
    }

    /** @return array<string, string> */
    protected function getModrinthCategoryGroupOptions(string $group): array
    {
        $source = $this->getCurrentSource();
        $type = $this->currentProjectType();
        if (!$source instanceof ModrinthSource || $type === null) {
            return [];
        }

        return $source->catalogCategoryGroups($type)[$group] ?? [];
    }

    /** @return array<string, string> */
    protected function getCatalogLicenseOptions(): array
    {
        $source = $this->getCurrentSource();
        if (!$source instanceof ModrinthSource) {
            return [];
        }

        return ['__open_source__' => trans('pelican-mod-manager::strings.table.filters.open_source')]
            + $source->catalogLicenseOptions();
    }

    /** @return array<string, string> */
    protected function getCatalogDisclosureOptions(): array
    {
        if (!$this->getCurrentSource() instanceof ModrinthSource) {
            return [];
        }

        return [
            'ai_content' => trans('pelican-mod-manager::strings.table.filters.disclosures.ai_content'),
            'advertisements' => trans('pelican-mod-manager::strings.table.filters.disclosures.advertisements'),
            'epilepsy_triggers' => trans('pelican-mod-manager::strings.table.filters.disclosures.epilepsy_triggers'),
            'system_interactions' => trans('pelican-mod-manager::strings.table.filters.disclosures.system_interactions'),
            'telemetry' => trans('pelican-mod-manager::strings.table.filters.disclosures.telemetry'),
            'derivative_work' => trans('pelican-mod-manager::strings.table.filters.disclosures.derivative_work'),
            'paid_features' => trans('pelican-mod-manager::strings.table.filters.disclosures.paid_features'),
            'archived' => trans('pelican-mod-manager::strings.table.filters.disclosures.archived'),
        ];
    }

    /** @return array<string, string> */
    protected function getHangarPlatformOptions(): array
    {
        $source = $this->getCurrentSource();

        return $source instanceof HangarSource ? $source->catalogPlatformOptions() : [];
    }

    /** @return array<string, string> */
    protected function getHangarCategoryOptions(): array
    {
        $source = $this->getCurrentSource();

        return $source instanceof HangarSource ? $source->catalogCategoryOptions() : [];
    }

    /** @return array<string, string> */
    protected function getHangarTagOptions(): array
    {
        $source = $this->getCurrentSource();

        return $source instanceof HangarSource ? $source->catalogTagOptions() : [];
    }

    protected function effectiveHangarPlatform(): string
    {
        $selected = $this->catalogFilterValue($this->tableFilters ?? [], 'catalog_hangar_platform');
        if ($selected !== null) {
            return $selected;
        }

        /** @var Server $server */
        $server = Filament::getTenant();

        return match (static::pageLoader($server)) {
            MinecraftLoader::Velocity => 'VELOCITY',
            MinecraftLoader::Waterfall => 'WATERFALL',
            default => 'PAPER',
        };
    }

    protected function catalogFilterVisible(): bool
    {
        return $this->activeTab !== 'installed'
            && $this->getCurrentSource()?->getKey() !== ProjectSourceKey::GitHubReleases;
    }

    protected function currentProjectType(): ?ProjectType
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return static::detectProjectType($server);
    }

    /** @param array<string, mixed> $state */
    protected function catalogFilterValue(array $state, string $name): ?string
    {
        $value = $state[$name]['value'] ?? null;

        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    /** @param array<string, mixed> $state
     *  @return array<int, string>
     */
    protected function catalogFilterValues(array $state, string $name): array
    {
        $values = $state[$name]['values'] ?? ($state[$name]['value'] ?? []);
        $values = is_array($values) ? $values : [$values];

        return array_values(array_filter(array_map(
            static fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '',
            is_array($values) ? $values : [],
        )));
    }

    /**
     * Filament stored single-select table filters under `value` before the
     * catalog compatibility filters became multi-select fields. Normalize
     * those old URL snapshots at the boundary so the form, indicators, and
     * provider query all observe the same `values` shape.
     */
    protected function normalizeCatalogMultiSelectState(): void
    {
        if (!is_array($this->tableFilters)) {
            return;
        }

        foreach ([
            'catalog_version',
            'catalog_loader',
            'catalog_platform',
            'catalog_category',
            'catalog_feature',
            'catalog_resolution',
        ] as $name) {
            $filter = $this->tableFilters[$name] ?? null;
            if (!is_array($filter) || array_key_exists('values', $filter) || !array_key_exists('value', $filter)) {
                continue;
            }

            $value = $filter['value'];
            $filter['values'] = is_array($value)
                ? $value
                : (filled($value) ? [$value] : []);
            unset($filter['value']);
            $this->tableFilters[$name] = $filter;
        }
    }

    /** @return array<int, Indicator> */
    protected function catalogSelectionIndicators(SelectFilter $filter, array $state): array
    {
        $options = collect($filter->getOptions())
            ->mapWithKeys(fn (string|array $label, string $value): array => is_array($label) ? $label : [$value => $label]);

        $values = array_key_exists('values', $state)
            ? $state['values']
            : (array_key_exists('value', $state) ? [$state['value']] : []);

        return collect((array) $values)
            ->filter(fn (mixed $value): bool => is_scalar($value) && $options->has((string) $value))
            ->map(fn (mixed $value): Indicator => Indicator::make((string) $options->get((string) $value))
                ->removeField('value__'.(string) $value))
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    protected function catalogSearchFilters(): array
    {
        $state = $this->tableFilters ?? [];

        return [
            'sort' => $this->catalogSort,
            'versions' => $this->catalogFilterValues($state, 'catalog_version'),
            'loaders' => $this->catalogFilterValues($state, 'catalog_loader'),
            'platforms' => $this->catalogFilterValues($state, 'catalog_platform'),
            'categories' => $this->catalogFilterValues($state, 'catalog_category'),
            'features' => $this->catalogFilterValues($state, 'catalog_feature'),
            'resolutions' => $this->catalogFilterValues($state, 'catalog_resolution'),
            'environment' => $this->catalogFilterValue($state, 'catalog_environment'),
            'license' => $this->catalogAdvancedFilterValue($state, 'license'),
            'exclude_disclosures' => $this->catalogAdvancedFilterValues($state, 'exclude_disclosures'),
            'min_downloads' => $this->catalogAdvancedFilterValue($state, 'min_downloads'),
            'min_follows' => $this->catalogAdvancedFilterValue($state, 'min_follows'),
            'created_after' => $this->catalogAdvancedFilterValue($state, 'created_after'),
            'updated_after' => $this->catalogAdvancedFilterValue($state, 'updated_after'),
            'platform' => $this->catalogFilterValue($state, 'catalog_hangar_platform'),
            'category' => $this->catalogFilterValue($state, 'catalog_hangar_category'),
            'tag' => $this->catalogFilterValue($state, 'catalog_hangar_tag'),
        ];
    }

    /** @param array<string, mixed> $state */
    protected function catalogAdvancedFilterValue(array $state, string $name): ?string
    {
        $value = $state['catalog_advanced'][$name] ?? null;

        if (!is_scalar($value) || trim((string) $value) === '') {
            return null;
        }

        $value = trim((string) $value);
        if (!in_array($name, ['created_after', 'updated_after'], true)) {
            return $value;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }
    }

    protected function catalogDateDisplayFormat(): ?string
    {
        return app()->getLocale() === 'ja' ? 'Y年n月j日以降' : null;
    }

    protected function formatCatalogDateFilter(mixed $value): string
    {
        try {
            $date = Carbon::parse((string) $value)->locale(app()->getLocale());
        } catch (Throwable) {
            return (string) $value;
        }

        if (app()->getLocale() === 'ja') {
            return $date->format('Y年n月j日').'以降';
        }

        return $date->isoFormat('LL');
    }

    /** @param array<string, mixed> $state
     *  @return array<int, string>
     */
    protected function catalogAdvancedFilterValues(array $state, string $name): array
    {
        $values = $state['catalog_advanced'][$name] ?? [];

        return array_values(array_filter(array_map(
            static fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '',
            is_array($values) ? $values : [],
        )));
    }

    /** @return array<string, string> */
    protected function getCatalogLoaderOverrideOptions(): array
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        $type = static::detectProjectType($server);
        $source = $this->getCurrentSource()?->getKey();

        if ($source === ProjectSourceKey::Modrinth && $this->getCurrentSource() instanceof ModrinthSource && $type !== null) {
            $metadataOptions = $this->getCurrentSource()->catalogLoaderOptions($type)
                + ($type === ProjectType::Plugin ? $this->getCurrentSource()->catalogLoaderOptions($type, platforms: true) : []);

            return array_filter(
                $metadataOptions,
                static fn (string $label, string $value): bool => MinecraftLoader::tryFrom($value) !== null,
                ARRAY_FILTER_USE_BOTH,
            );
        }

        $loaders = match (true) {
            $type === ProjectType::Mod && in_array($source, [ProjectSourceKey::Modrinth, ProjectSourceKey::CurseForge], true) => [
                MinecraftLoader::NeoForge,
                MinecraftLoader::Forge,
                MinecraftLoader::Fabric,
                MinecraftLoader::Quilt,
            ],
            $type === ProjectType::Plugin && $source === ProjectSourceKey::Modrinth => [
                MinecraftLoader::Paper,
                MinecraftLoader::Purpur,
                MinecraftLoader::Folia,
                MinecraftLoader::Spigot,
                MinecraftLoader::Bukkit,
                MinecraftLoader::Sponge,
                MinecraftLoader::Velocity,
                MinecraftLoader::Waterfall,
                MinecraftLoader::Bungeecord,
            ],
            $type === ProjectType::Plugin && $source === ProjectSourceKey::Hangar => [
                MinecraftLoader::Paper,
                MinecraftLoader::Velocity,
                MinecraftLoader::Waterfall,
            ],
            default => [],
        };

        $options = [];
        foreach ($loaders as $loader) {
            $options[$loader->value] = $loader->getLabel();
        }

        return $options;
    }

    protected function canOverrideCatalogVersion(): bool
    {
        $source = $this->getCurrentSource();

        return $this->activeTab !== 'installed'
            && $source?->supportsSearch() === true
            && !$source instanceof CalciteSource;
    }

    protected function hasCatalogCompatibilityOverride(): bool
    {
        return ($this->canOverrideCatalogVersion() && $this->minecraftVersionOverride !== null)
            || ($this->loaderOverride !== null && array_key_exists($this->loaderOverride, $this->getCatalogLoaderOverrideOptions()));
    }

    protected function normalizeCatalogCompatibilityOverrides(): void
    {
        $version = is_string($this->minecraftVersionOverride) ? trim($this->minecraftVersionOverride) : '';
        $this->minecraftVersionOverride = $version !== '' && preg_match('/^[0-9A-Za-z._+\-]{1,32}$/', $version) === 1
            ? $version
            : null;

        $loader = is_string($this->loaderOverride) ? trim($this->loaderOverride) : '';
        $this->loaderOverride = MinecraftLoader::tryFrom($loader)?->value;
    }

    protected function configureCatalogCompatibilityOverride(): void
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        if (!$this->canOverrideCatalogVersion()) {
            $this->minecraftVersionOverride = null;
        }
        if ($this->loaderOverride !== null
            && !array_key_exists($this->loaderOverride, $this->getCatalogLoaderOverrideOptions())) {
            $this->loaderOverride = null;
        }

        CatalogCompatibilityOverride::set(
            $server,
            $this->minecraftVersionOverride,
            $this->loaderOverride,
        );
    }

    protected function automaticMinecraftVersion(): string
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return CatalogCompatibilityOverride::without(
            $server,
            fn (): string => MinecraftVersionResolver::resolve($server) ?? trans('pelican-mod-manager::strings.page.unknown'),
        );
    }

    protected function automaticMinecraftLoader(): string
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return CatalogCompatibilityOverride::without(
            $server,
            fn (): string => static::pageLoader($server)?->getLabel() ?? trans('pelican-mod-manager::strings.page.unknown'),
        );
    }

    protected function catalogCompatibilityLabel(): string
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        $version = MinecraftVersionResolver::resolve($server) ?? trans('pelican-mod-manager::strings.page.unknown');
        $type = static::detectProjectType($server);

        if (!in_array($type, [ProjectType::Mod, ProjectType::Plugin], true)) {
            return $version;
        }

        $loader = static::pageLoader($server)?->getLabel();

        return $loader === null ? $version : "$version · $loader";
    }

    public function applyCatalogCompatibilityOverride(array $data): void
    {
        $this->minecraftVersionOverride = $this->canOverrideCatalogVersion()
            ? ($data['minecraft_version'] ?? null)
            : null;
        $this->loaderOverride = array_key_exists((string) ($data['loader'] ?? ''), $this->getCatalogLoaderOverrideOptions())
            ? (string) $data['loader']
            : null;
        $this->normalizeCatalogCompatibilityOverrides();
        $this->configureCatalogCompatibilityOverride();
        $this->refreshCatalogAfterCompatibilityChange();
    }

    public function resetCatalogCompatibilityOverride(): void
    {
        $this->minecraftVersionOverride = null;
        $this->loaderOverride = null;
        $this->configureCatalogCompatibilityOverride();
        $this->refreshCatalogAfterCompatibilityChange();
    }

    private function refreshCatalogAfterCompatibilityChange(): void
    {
        $this->isTableLoaded = false;
        $this->catalogPage = 1;
        unset($this->paginators[self::TABLE_PAGINATOR_NAME]);
        $this->forgetVersionCaches();
        $this->flushCachedTableRecords();
        $this->dispatchCatalogWarm(false);
    }

    protected function catalogCompatibilityOverrideAction(): Action
    {
        return Action::make('catalogCompatibilityOverride')
            ->label(fn (): string => $this->hasCatalogCompatibilityOverride()
                ? trans('pelican-mod-manager::strings.table.override.active')
                : trans('pelican-mod-manager::strings.table.override.label'))
            ->icon('tabler-adjustments-horizontal')
            ->color(fn (): string => $this->hasCatalogCompatibilityOverride() ? 'warning' : 'gray')
            ->visible(fn (): bool => $this->canOverrideCatalogVersion() || $this->getCatalogLoaderOverrideOptions() !== [])
            ->modalHeading(trans('pelican-mod-manager::strings.table.override.heading'))
            ->modalDescription(trans('pelican-mod-manager::strings.table.override.description'))
            ->modalWidth(Width::Small)
            ->modalSubmitActionLabel(trans('pelican-mod-manager::strings.table.override.apply'))
            ->fillForm(fn (): array => [
                'minecraft_version' => $this->minecraftVersionOverride,
                'loader' => $this->loaderOverride,
            ])
            ->schema([
                Select::make('minecraft_version')
                    ->label(trans('pelican-mod-manager::strings.table.override.minecraft_version'))
                    ->helperText(fn (): string => trans('pelican-mod-manager::strings.table.override.automatic_value', ['value' => $this->automaticMinecraftVersion()]))
                    ->placeholder(fn (): string => trans('pelican-mod-manager::strings.table.override.auto'))
                    ->options(fn (): array => $this->getCatalogVersionOptions())
                    ->searchable()
                    ->native(false)
                    ->visible(fn (): bool => $this->canOverrideCatalogVersion()),
                Select::make('loader')
                    ->label(trans('pelican-mod-manager::strings.table.override.loader'))
                    ->helperText(fn (): string => trans('pelican-mod-manager::strings.table.override.automatic_value', ['value' => $this->automaticMinecraftLoader()]))
                    ->placeholder(fn (): string => trans('pelican-mod-manager::strings.table.override.auto'))
                    ->options(fn (): array => $this->getCatalogLoaderOverrideOptions())
                    ->searchable()
                    ->native(false)
                    ->visible(fn (): bool => $this->getCatalogLoaderOverrideOptions() !== []),
            ])
            ->extraModalFooterActions([
                Action::make('reset_catalog_compatibility_override')
                    ->label(trans('pelican-mod-manager::strings.table.override.reset'))
                    ->color('gray')
                    ->action(fn () => $this->resetCatalogCompatibilityOverride())
                    ->cancelParentActions(),
            ])
            ->action(fn (array $data) => $this->applyCatalogCompatibilityOverride($data));
    }

    protected function getHeaderActions(): array
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        $type = static::detectProjectType($server);
        if (!$type) {
            return [];
        }

        /** @var DaemonFileRepository $fileRepository */
        $fileRepository = app(DaemonFileRepository::class);
        $folder = $this->getDisplayProjectFolder($server, $fileRepository, $type);

        $githubSource = app(ProjectSourceRegistry::class)->get(ProjectSourceKey::GitHubReleases);
        $availableSourceKeys = array_map(fn (ProjectSourceInterface $source) => $source->getKey()->value, $this->getAvailableSources());
        $githubAvailable = $githubSource
            && $githubSource->supportsProjectType($type)
            && in_array(ProjectSourceKey::GitHubReleases->value, $availableSourceKeys, true);

        return [
            Action::make('install_modpack')
                ->label(trans('pelican-mod-manager::strings.modpack_updates.choose'))
                ->icon('tabler-packages')
                ->modalWidth(Width::FiveExtraLarge)
                ->modalHeading(trans('pelican-mod-manager::strings.modpack_updates.choose'))
                ->modalDescription(trans('pelican-mod-manager::strings.modpack_updates.setup_warning'))
                ->modalSubmitAction(false)
                ->schema([
                    Hidden::make('provider')
                        ->default(function () use ($server): string {
                            $provider = explode(':', $this->currentModpackSelection($server) ?? '', 2)[0];

                            return array_key_exists($provider, app(ModpackCatalog::class)->archiveProviders()) ? $provider : 'modrinth';
                        })
                        ->dehydrated(false),
                    Hidden::make('project_title')
                        ->default(fn () => $this->currentModpackTitle($server))
                        ->dehydrated(false),
                    ViewField::make('project')
                        ->hiddenLabel()
                        ->view('pelican-mod-manager::components.modpack-catalog-field')
                        ->viewData(fn (Get $get, ViewField $component): array => $this->modpackCatalogViewData($server, $get, $component))
                        ->default(fn () => $this->currentModpackSelection($server))
                        ->required(),
                    Hidden::make('version')
                        ->required(),
                    Hidden::make('confirm_server_compatibility')
                        ->default(false),
                ])
                ->action(function (array $data) use ($server): void {
                    try {
                        $this->authorizeModpackChange($server);
                        app(ModpackInstallCoordinator::class)->queuePreview(
                            $server,
                            (string) ($data['project'] ?? ''),
                            (string) ($data['version'] ?? ''),
                            (bool) ($data['confirm_server_compatibility'] ?? false),
                        );
                        $this->notifyInstalledOperationDispatched([
                            'dispatched' => true,
                            'reason' => null,
                            'state' => $this->refreshInstalledOperationState(),
                        ]);
                    } catch (ModpackException $exception) {
                        Notification::make()
                            ->title(trans('pelican-mod-manager::strings.notifications.install_failed'))
                            ->body($exception->getMessage())
                            ->warning()
                            ->send();
                    } catch (Exception $exception) {
                        $this->notifyProjectOperationFailure($exception, 'install_failed');
                    }
                })
                ->visible(fn () => $type === ProjectType::Mod
                    && $this->canManageModpackChange($server)),
            Action::make('open_folder')
                ->label(fn () => trans('pelican-mod-manager::strings.page.open_folder', ['folder' => $folder]))
                ->tooltip(fn () => trans('pelican-mod-manager::strings.page.open_folder', ['folder' => $folder]))
                ->icon('tabler-folder-open')
                ->url(fn () => $folder === null ? null : ListFiles::getUrl(['path' => $folder]), true)
                ->visible(fn () => $folder !== null && $type !== ProjectType::ResourcePack),
            Action::make('track_github_repo')
                ->label(trans('pelican-mod-manager::strings.actions.track_github_repo'))
                ->icon('tabler-brand-github')
                ->authorize(fn (): bool => $this->canManageInstallOrUpdate($server))
                ->disabled(fn () => !$githubSource?->isConfigured())
                ->tooltip(fn () => $githubSource?->isConfigured() ? null : trans('pelican-mod-manager::strings.page.source_not_configured'))
                ->schema([
                    TextInput::make('repository')
                        ->label(trans('pelican-mod-manager::strings.page.github_repo_label'))
                        ->placeholder('owner/repo')
                        ->helperText(trans('pelican-mod-manager::strings.page.github_repo_helper'))
                        ->required(),
                ])
                ->action(function (array $data, DaemonFileRepository $fileRepository) use ($server, $type, $githubSource) {
                    try {
                        if (!$githubSource) {
                            throw new Exception('GitHub Releases source not available');
                        }

                        $project = $githubSource->resolveProjectByIdentifier(trim($data['repository']));

                        if (!$project) {
                            throw new Exception('Repository not found');
                        }

                        $versions = $githubSource->getVersions($project['project_id'], $server, $type);

                        if (empty($versions) || !isset($versions[0]['id'], $versions[0]['version_number'], $versions[0]['files'])) {
                            throw new Exception('No installable release found for this repository');
                        }

                        $latestVersion = $versions[0];
                        $primaryFile = $this->getPrimaryFile($latestVersion['files']);

                        if (!$primaryFile) {
                            throw new Exception('No downloadable file found');
                        }

                        $record = [
                            'project_id' => $project['project_id'],
                            'slug' => $project['slug'],
                            'title' => $project['title'],
                            'author' => $project['author'] ?? null,
                            'source' => ProjectSourceKey::GitHubReleases->value,
                        ];

                        $installedMod = $this->getCurrentInstalledModForOperation(
                            $server,
                            $fileRepository,
                            $type,
                            $record['project_id'],
                            ProjectSourceKey::GitHubReleases,
                        );

                        $this->performInstallOrUpdate($server, $fileRepository, $record, $latestVersion, $primaryFile, $installedMod);

                        $this->forgetInstalledModsMetadata();
                        $this->forgetVersionCaches();
                        $this->flushCachedTableRecords();

                        Notification::make()
                            ->title(trans('pelican-mod-manager::strings.notifications.install_success'))
                            ->body(trans('pelican-mod-manager::strings.notifications.install_success_body', [
                                'name' => $project['title'],
                                'version' => $latestVersion['version_number'],
                            ]))
                            ->success()
                            ->send();
                    } catch (Exception $exception) {
                        $this->notifyProjectOperationFailure($exception, 'install_failed');
                    }
                })
                ->visible(fn () => $githubAvailable && $this->canManageInstallOrUpdate($server)),
            Action::make('update_all')
                ->label(fn () => trans(match ($type) {
                    ProjectType::Plugin => 'pelican-mod-manager::strings.actions.update_all_plugins',
                    ProjectType::Datapack => 'pelican-mod-manager::strings.actions.update_all_datapacks',
                    default => 'pelican-mod-manager::strings.actions.update_all_mods',
                }))
                ->icon('tabler-download')
                ->color('warning')
                ->requiresConfirmation()
                ->authorize(fn (): bool => $this->canManageProjectOperation($server, ProjectOperation::Update))
                ->mountUsing(function (Action $action, DaemonFileRepository $files) use ($server, $type): void {
                    $this->bulkCalciteReview = [];
                    if ($type !== ProjectType::Plugin || $type->getFileExtension($server) !== '.calcite') {
                        return;
                    }

                    try {
                        $this->bulkCalciteReview = app(InstalledProjectUpdateService::class)->reviewBulkUpdate($server, $files, $type);
                        foreach ($this->bulkCalciteReview as $review) {
                            $this->authorizeCalciteDependencies($server, $review);
                        }
                    } catch (Throwable $exception) {
                        report($exception);
                        Notification::make()->title(trans('pelican-mod-manager::strings.version.calcite_review_failed'))->danger()->send();
                        $action->cancel();
                    }
                })
                ->schema(fn (): array => $type !== ProjectType::Plugin || $type->getFileExtension($server) !== '.calcite' ? [] : [
                    TextEntry::make('calcite_bulk_restart')->hiddenLabel()->state(trans('pelican-mod-manager::strings.calcite.restart_required')),
                    TextEntry::make('calcite_bulk_risks')
                        ->visible(fn (): bool => $this->bulkCalciteReview !== [])
                        ->label(trans('pelican-mod-manager::strings.version.calcite_bulk_risks'))
                        ->listWithLineBreaks()
                        ->bulleted()
                        ->state(fn (): array => array_map($this->calciteBulkReviewItem(...), $this->bulkCalciteReview)),
                ])
                ->action(function () use ($server, $type) {
                    $this->authorizeProjectOperation($server, ProjectOperation::Update);

                    $approvals = array_column($this->bulkCalciteReview, 'token', 'project_id');
                    $this->bulkCalciteReview = [];
                    $dispatch = app(InstalledOperationManager::class)->dispatchBulkUpdate($server, $type, $approvals);
                    $this->notifyInstalledOperationDispatched($dispatch);
                })
                ->visible(fn () => static::detectProjectType($server) !== null
                    && $this->activeTab === 'installed'
                    && static::detectProjectType($server) !== ProjectType::ResourcePack
                    && $this->canManageProjectOperation($server, ProjectOperation::Update)),
            Action::make('scan_mods')
                ->label(fn () => $this->getRescanActionLabel($type))
                ->tooltip(fn () => $this->getRescanActionLabel($type))
                ->icon('tabler-search')
                ->authorize(fn (): bool => $this->canScanInstalledProjects())
                ->action(function () use ($server, $type) {
                    $this->authorizeProjectOperation($server, ProjectOperation::Scan);

                    $dispatch = app(InstalledOperationManager::class)->dispatchScan(
                        $server,
                        $type,
                        force: true,
                        actorUserId: $this->actorUserIdForScan(),
                    );
                    $this->notifyInstalledOperationDispatched($dispatch);
                })
                ->visible(fn () => static::detectProjectType($server) !== null
                    && static::detectProjectType($server) !== ProjectType::ResourcePack
                    && $this->canScanInstalledProjects()),
        ];
    }

    private ?array $modpackInventoryForRequest = null;

    public bool $confirmModpackSwitch = false;

    public bool $startAfterModpackUpdate = false;

    private function currentModpack(Server $server): array
    {
        return $this->modpackInventoryForRequest ??= (function () use ($server) {
            $inventory = app(ModpackInventory::class);
            $state = $inventory->read($server);
            if ($state['inventory'] === null) {
                // Every render of a Mod page reaches this point. After a failed
                // probe, wait a minute before asking Wings again, so an offline
                // node or a broken marker does not slow down every catalog click.
                $pauseKey = 'modpack-legacy-unavailable:'.$server->uuid;
                try {
                    $paused = Cache::has($pauseKey);
                } catch (Throwable) {
                    $paused = false;
                }
                if ($paused) {
                    $state['legacy_unavailable'] = true;
                } else {
                    try {
                        $state['inventory'] = $inventory->legacy($server, app(DaemonFileRepository::class));
                    } catch (Throwable) {
                        // Keep the normal Mod/Plugin catalog available while Wings is unreachable.
                        $state['legacy_unavailable'] = true;
                        try {
                            Cache::put($pauseKey, true, 60);
                        } catch (Throwable) {
                            // The next render probes again.
                        }
                    }
                }
            }

            return $state;
        })();
    }

    private function currentModpackSelection(Server $server): ?string
    {
        $current = $this->currentModpack($server)['inventory'];

        return $current === null ? null : $current['provider'].':'.$current['pack_id'];
    }

    private function currentModpackTitle(Server $server): ?string
    {
        $current = $this->currentModpack($server)['inventory'];
        if ($current === null) {
            return null;
        }

        $name = trim((string) ($current['title'] ?? $current['name'] ?? ''));

        return $name !== '' ? $name : $current['pack_id'];
    }

    public function selectModpackRelease(
        string $projectKey,
        string $title,
        string $versionId,
        bool $confirmCompatibility = false,
    ): void {
        $mountedIndex = null;
        foreach ($this->mountedActions as $index => $action) {
            if (($action['name'] ?? null) === 'install_modpack') {
                $mountedIndex = $index;
                break;
            }
        }

        if ($mountedIndex === null) {
            return;
        }

        $this->mountedActions[$mountedIndex]['data']['project'] = $projectKey;
        $this->mountedActions[$mountedIndex]['data']['project_title'] = $title;
        $this->mountedActions[$mountedIndex]['data']['version'] = $versionId;
        $this->mountedActions[$mountedIndex]['data']['confirm_server_compatibility'] = $confirmCompatibility;

        $this->callMountedAction();
    }

    protected function isInstalledScanInProgress(): bool
    {
        if (is_array($this->installedOperation)
            && ($this->installedOperation['operation'] ?? null) === InstalledOperationManager::OPERATION_SCAN
            && in_array($this->installedOperation['status'] ?? null, [
                InstalledOperationState::STATUS_QUEUED,
                InstalledOperationState::STATUS_RUNNING,
            ], true)) {
            return true;
        }

        /** @var Server|null $server */
        $server = Filament::getTenant();
        $type = $server instanceof Server ? static::detectProjectType($server) : null;

        return $this->installedOperation === null
            && $type !== ProjectType::ResourcePack
            && !$this->installedScanDataReady
            && $this->pollInstalledOperations;
    }

    protected function isInstalledScanFailed(): bool
    {
        if (is_array($this->installedOperation)
            && ($this->installedOperation['operation'] ?? null) === InstalledOperationManager::OPERATION_SCAN
            && ($this->installedOperation['status'] ?? null) === InstalledOperationState::STATUS_FAILED) {
            return true;
        }

        return is_array($this->installedScanCompletion)
            && ($this->installedScanCompletion['status'] ?? null) === InstalledOperationState::STATUS_FAILED;
    }

    protected function showInstalledScanInEmptyState(): bool
    {
        return $this->activeTab === 'installed' && !$this->installedScanDataReady
            && !$this->operationQueueWarningShown && $this->isInstalledScanInProgress();
    }

    protected function installedEmptyStateIcon(): string
    {
        if ($this->installedMetadataReadFailed || $this->isInstalledScanFailed()) {
            return 'tabler-alert-triangle';
        }

        if (filled(trim((string) $this->getTableSearch()))) {
            return 'tabler-search';
        }

        /** @var Server|null $server */
        $server = Filament::getTenant();
        $type = $server instanceof Server ? static::detectProjectType($server) : null;

        return match ($type) {
            ProjectType::Datapack => 'tabler-file-zip',
            ProjectType::ResourcePack => 'tabler-photo',
            default => 'tabler-packages',
        };
    }

    protected function installedEmptyStateHeading(): string
    {
        if ($this->installedMetadataReadFailed || $this->isInstalledScanFailed()) {
            return trans('pelican-mod-manager::strings.table.empty.installed_error_heading');
        }

        if (filled(trim((string) $this->getTableSearch()))) {
            return trans('pelican-mod-manager::strings.table.empty.installed_search_heading');
        }

        /** @var Server|null $server */
        $server = Filament::getTenant();
        $type = $server instanceof Server ? static::detectProjectType($server) : null;

        $key = match ($type) {
            ProjectType::Plugin => 'installed_plugin',
            ProjectType::Datapack => 'installed_datapack',
            ProjectType::ResourcePack => 'installed_resourcepack',
            default => 'installed_mod',
        };

        return trans('pelican-mod-manager::strings.table.empty.'.$key);
    }

    protected function installedEmptyStateDescription(): string
    {
        if ($this->installedMetadataReadFailed || $this->isInstalledScanFailed()) {
            return trans('pelican-mod-manager::strings.table.empty.installed_error_description');
        }

        if (filled(trim((string) $this->getTableSearch()))) {
            return trans('pelican-mod-manager::strings.table.empty.installed_search_description');
        }

        return trans('pelican-mod-manager::strings.table.empty.installed_description');
    }

    /** @return array<string, mixed> */
    private function modpackCatalogViewData(Server $server, Get $get, ViewField $component): array
    {
        $provider = ModpackProvider::tryFrom((string) $get('provider')) ?? ModpackProvider::Modrinth;
        $serverKey = $server->getKey();
        $selectedVersion = $get('version');

        return [
            'mode' => ModpackCatalogTable::MODE_SERVER,
            'provider' => $provider->value,
            'query' => '',
            'minecraft' => null,
            'loader' => null,
            'serverId' => is_numeric($serverKey) ? (int) $serverKey : null,
            'selectedVersion' => is_scalar($selectedVersion) && (string) $selectedVersion !== '' ? (string) $selectedVersion : null,
            'titleStatePath' => $component->resolveRelativeStatePath('project_title'),
            'versionStatePath' => $component->resolveRelativeStatePath('version'),
            'tableKey' => 'server-modpack-'.hash('sha256', serialize([$serverKey, $provider->value])),
        ];
    }

    private function modpackPermission(Server $server): ProjectOperation
    {
        $current = $this->currentModpack($server);

        return $current['inventory'] === null && !($current['legacy_unavailable'] ?? false) ? ProjectOperation::Install : ProjectOperation::Update;
    }

    private function canManageModpackChange(Server $server): bool
    {
        return $this->canManageProjectOperation($server, $this->modpackPermission($server));
    }

    private function authorizeModpackChange(Server $server): void
    {
        abort_unless(static::detectProjectType($server) === ProjectType::Mod, 403);
        $this->authorizeProjectOperation($server, $this->modpackPermission($server));
    }

    private function modpackPanelState(Server $server): ?InstalledOperationState
    {
        // As in polling, ignore queued/running cache entries whose lease has
        // expired. Otherwise an interrupted worker hides both recovery actions.
        $operation = InstalledOperationManager::OPERATION_MODPACK;

        return app(InstalledOperationManager::class)->states($server, ProjectType::Mod, [$operation])[$operation];
    }

    protected function modpackUpdatePanel(Server $server): array
    {
        $current = $this->currentModpack($server);
        $workflow = app(ModpackUpdateWorkflow::class);
        $review = $this->canManageModpackChange($server) ? $workflow->review($server) : null;
        $state = $review === null ? null : $this->modpackPanelState($server);
        if ($state?->isActive() || app(InstalledOperationManager::class)->waitingCurseForgeModpack($server) !== null) {
            $review = null;
        }

        return [
            'current' => $current,
            'review' => $review,
            'backup' => $review === null ? null : $workflow->backup($server, $review),
            'canBackup' => user()->can(SubuserPermission::BackupCreate, $server),
            'canViewBackups' => user()->can(SubuserPermission::BackupRead, $server),
            'canStart' => user()->can(SubuserPermission::ControlStart, $server),
            'canRecover' => $this->canManageModpackChange($server) && (
                ($current['recovery']['backup'] ?? null) === null || user()->can(SubuserPermission::BackupRestore, $server)
            ),
        ];
    }

    public function createModpackUpdateBackup(string $token): void
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        $this->authorizeModpackChange($server);
        abort_unless(user()->can(SubuserPermission::BackupCreate, $server), 403);
        $this->runModpackUpdateAction(fn () => app(ModpackUpdateWorkflow::class)->createBackup($server, $token, app(InitiateBackupService::class)));
    }

    public function applyModpackUpdate(string $token): void
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        $this->authorizeModpackChange($server);
        $actor = null;
        if ($this->startAfterModpackUpdate) {
            abort_unless(user()->can(SubuserPermission::ControlStart, $server), 403);
            $actor = (int) user()->getKey();
        }
        // Keep the choices when Apply is refused, for example while the server
        // is still running, so the next attempt does what was asked.
        if ($this->runModpackUpdateAction(fn () => app(ModpackUpdateWorkflow::class)->approve($server, $token, $this->confirmModpackSwitch, $actor))) {
            $this->confirmModpackSwitch = $this->startAfterModpackUpdate = false;
        }
    }

    public function confirmModpackBackupRestored(string $token): void
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        $this->authorizeModpackChange($server);
        if (($this->currentModpack($server)['recovery']['backup'] ?? null) !== null) {
            abort_unless(user()->can(SubuserPermission::BackupRestore, $server), 403);
        }
        $this->runModpackUpdateAction(fn () => app(ModpackUpdateWorkflow::class)->confirmRestored(
            $server, $token, app(ModpackDeployment::class), app(DaemonFileRepository::class),
        ));
        $this->modpackInventoryForRequest = null;
    }

    public function cancelModpackUpdate(string $token): void
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        $this->authorizeModpackChange($server);
        if ($this->runModpackUpdateAction(fn () => app(ModpackUpdateWorkflow::class)->cancel($server, $token))) {
            $this->confirmModpackSwitch = $this->startAfterModpackUpdate = false;
        }
    }

    private function runModpackUpdateAction(callable $action): bool
    {
        $succeeded = false;
        try {
            $action();
            $succeeded = true;
        } catch (ModpackException $exception) {
            Notification::make()->title($exception->getMessage())->warning()->send();
        } catch (Exception $exception) {
            $this->notifyProjectOperationFailure($exception, 'install_failed');
        }
        $this->refreshInstalledOperationState();

        return $succeeded;
    }

    /** @return array<string, mixed> */
    protected function curseForgeManualPanel(Server $server): array
    {
        $operations = app(InstalledOperationManager::class);
        $plan = $operations->waitingCurseForgeModpack($server);
        $state = $plan === null ? null : $this->modpackPanelState($server);
        $managed = ($plan['selection']['managed_initial'] ?? false) === true;

        return [
            'plan' => $state?->isActive() ? null : $plan,
            'failed' => $state?->status === InstalledOperationState::STATUS_FAILED,
            'managed' => $managed,
            'canUpload' => $managed && user()->can(SubuserPermission::FileCreate, $server),
            'filesUrl' => $plan === null || $managed ? '' : ListFiles::getUrl(),
        ];
    }

    public function uploadCurseForgeDependencyAction(): Action
    {
        $prefix = 'pelican-mod-manager::strings.curseforge_manual.';

        return Action::make('uploadCurseForgeDependency')
            ->label(trans($prefix.'upload_jar'))
            ->authorize(function (): bool {
                $server = Filament::getTenant();

                return $server instanceof Server
                    && static::detectProjectType($server) === ProjectType::Mod
                    && app(ModpackProvisioning::class)->acceptsManualFiles($server)
                    && $this->canManageModpackChange($server)
                    && user()->can(SubuserPermission::FileCreate, $server);
            })
            ->schema([
                FileUpload::make('jar')->label(trans($prefix.'upload_jar'))
                    ->storeFiles(false)->maxSize(CurseForgeManualFiles::MAX_FILE_BYTES / 1024)->required(),
            ])
            ->action(function (array $data, array $arguments) use ($prefix): void {
                /** @var Server $server */
                $server = Filament::getTenant();
                $file = $data['jar'] ?? null;
                if (!$file instanceof TemporaryUploadedFile) {
                    return;
                }

                try {
                    $this->stageCurseForgeDependency($server, $file, $arguments);
                    Notification::make()->title(trans($prefix.'upload_received'))->success()->send();
                } catch (CurseForgeManualFileException $exception) {
                    Notification::make()->title(trans($prefix.'reasons.'.$exception->reason))->warning()->send();
                } catch (ModpackException) {
                    $this->notifyStaleCurseForgePlan();
                } catch (Exception $exception) {
                    $this->notifyProjectOperationFailure($exception, 'install_failed');
                }
            });
    }

    /** @param array<string, mixed> $arguments */
    private function stageCurseForgeDependency(Server $server, TemporaryUploadedFile $upload, array $arguments): void
    {
        $leases = app(InstalledOperationLease::class);
        $id = $server->getKey();
        $lease = $leases->tryAcquire($id, ProjectType::Mod, InstalledOperationLease::OPERATION_MODPACK)
            ?? throw new InstalledOperationBusyException();
        try {
            $plan = app(InstalledOperationManager::class)->waitingCurseForgeModpack($server);
            $token = $arguments['token'] ?? null;
            $path = $arguments['path'] ?? null;
            $fresh = $server->fresh();
            if ($fresh === null || !app(ModpackProvisioning::class)->acceptsManualFiles($fresh)
                || ($plan['selection']['managed_initial'] ?? false) !== true
                || !is_string($token) || !hash_equals($plan['token'], $token) || !is_string($path)) {
                throw new ModpackException('The pending modpack is unavailable.');
            }

            $details = collect($plan['files'])->firstWhere('staging_path', $path);
            if ($details === null) {
                throw new ModpackException('The requested file is not pending.');
            }
            $file = new CurseForgeFile(
                projectId: $details['project_id'], fileId: $details['file_id'], filename: $details['filename'],
                size: $details['size'], hashes: $details['hashes'], reason: 'distribution',
            );
            $source = $upload->readStream();
            if (!is_resource($source)) {
                throw new CurseForgeManualFileException($file, 'storage_error');
            }
            $stream = Utils::streamFor($source);
            try {
                app(CurseForgeManualFiles::class)->stageUpload($fresh, app(DaemonFileRepository::class), $file, $stream, $upload->getSize());
            } finally {
                $stream->close();
            }
        } finally {
            $leases->release($id, ProjectType::Mod, $lease);
        }
    }

    public function resumeCurseForgeModpack(string $token): void
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        abort_unless(static::detectProjectType($server) === ProjectType::Mod, 403);
        $this->authorizeModpackChange($server);
        $dispatched = app(InstalledOperationManager::class)->resumeCurseForgeModpack($server, $token);
        $this->refreshInstalledOperationState();
        if (!$dispatched) {
            $this->notifyStaleCurseForgePlan();
        }
    }

    public function cancelCurseForgeModpack(string $token): void
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        abort_unless(static::detectProjectType($server) === ProjectType::Mod, 403);
        $this->authorizeModpackChange($server);
        if (!app(InstalledOperationManager::class)->cancelCurseForgeModpack($server, $token)) {
            $this->notifyStaleCurseForgePlan();
        }
        $this->refreshInstalledOperationState();
    }

    private function notifyStaleCurseForgePlan(): void
    {
        Notification::make()
            ->title(trans('pelican-mod-manager::strings.curseforge_manual.retry_unavailable'))
            ->warning()
            ->send();
    }

    public function content(Schema $schema): Schema
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        $type = static::detectProjectType($server);

        if ($type === null) {
            // Only reachable via needsManualEggSetup() - canAccess() already
            // guarantees that when detectProjectType() is null.
            return $this->eggManualSetupContent($schema, $server);
        }

        return $schema
            ->components([
                Grid::make(match ($type) {
                    ProjectType::Datapack => 4,
                    ProjectType::ResourcePack => 2,
                    default => 3,
                })
                    ->extraAttributes(['class' => 'mmr-page-header'])
                    ->schema([
                        TextEntry::make('minecraft_version')
                            ->label(trans('pelican-mod-manager::strings.page.minecraft_version'))
                            ->state(fn () => ModManager::getMinecraftVersion($server) ?? trans('pelican-mod-manager::strings.page.unknown'))
                            ->badge()
                            ->size(TextSize::Large),
                        ...($type === ProjectType::Datapack ? [
                            TextEntry::make('world')
                                ->label(trans('pelican-mod-manager::strings.page.world'))
                                ->state(fn (DaemonFileRepository $fileRepository) => $this->getCachedDatapackWorldName($server, $fileRepository)
                                    ?? trans('pelican-mod-manager::strings.page.unknown'))
                                ->badge()
                                ->size(TextSize::Large),
                        ] : []),
                        ...($type !== ProjectType::ResourcePack ? [
                            TextEntry::make('loader')
                                ->label(trans('pelican-mod-manager::strings.page.loader'))
                                ->state(fn () => static::pageLoader($server)?->getLabel() ?? trans('pelican-mod-manager::strings.page.unknown'))
                                ->icon(function () use ($server) {
                                    $loader = static::pageLoader($server);
                                    if (!$loader) {
                                        return null;
                                    }
                                    $name = strtolower($loader->name);
                                    $path = plugin_path('pelican-mod-manager', 'resources/icons/loaders/' . $name . '.svg');

                                    return file_exists($path) ? 'mcloader-' . $name : null;
                                })
                                // Stage 8 diagnostic (依頼 I): says which
                                // detection tier decided the shown type/loader.
                                ->tooltip(fn () => trans('pelican-mod-manager::strings.page.resolved_by', ['source' => $this->eggResolutionSourceLabel($server)]))
                                ->badge()
                                ->size(TextSize::Large)
                                ->extraAttributes(['class' => 'mcloader-badge']),
                        ] : []),
                        TextEntry::make('installed')
                            // $type is non-null for the rest of this method
                            // (see the early return above), so unlike
                            // getNavigationLabel()'s/getExternalProjectUrl()'s
                            // own $type?-> uses, this one is provably dead
                            // defensiveness - confirmed by PHPStan flagging
                            // it once that guard was added.
                            ->label(fn () => trans('pelican-mod-manager::strings.page.installed', ['type' => $type->getLabel()]))
                            ->state(fn () => match (true) {
                                $this->installedFilesCount === null => '…',
                                $this->installedFilesCount < 0 => trans('pelican-mod-manager::strings.page.unknown'),
                                default => $this->installedFilesCount,
                            })
                            ->badge()
                            ->size(TextSize::Large),
                    ]),
                $this->getTabsContentComponent(),
                View::make('pelican-mod-manager::components.modpack-update')
                    ->visible(fn (): bool => $type === ProjectType::Mod)
                    ->viewData(fn (): array => $this->modpackUpdatePanel($server)),
                View::make('pelican-mod-manager::components.curseforge-manual')
                    ->visible(fn (): bool => $type === ProjectType::Mod && $this->canManageModpackChange($server))
                    ->viewData(fn (): array => $this->curseForgeManualPanel($server)),
                Section::make()
                    ->extraAttributes(fn () => $this->installedOperationStatusExtraAttributes())
                    ->schema([
                        View::make('pelican-mod-manager::components.installed-operation-status')
                            ->viewData(fn (): array => $this->installedOperationStatusViewData()),
                    ])
                    // Bulk-update progress remains useful in the page body.
                    // A scan uses this same position, but only while the
                    // Installed tab is open (including its brief success
                    // outcome); catalog tabs stay free of scan state.
                    ->visible(fn () => $this->shouldShowInstalledOperationStatus()
                        && !($this->showInstalledScanInEmptyState() && $this->getTableRecords()->isEmpty())),
                Group::make([
                    EmbeddedTable::make(),
                ])->extraAttributes(fn () => array_merge([
                    'class' => 'mmr-table-scroll-ctn',
                    // Filament interpolates attributes into rendered markup.
                    // Use a quote-free key so every user's server stays a
                    // separate cache scope in the browser.
                    'data-mmr-swr-scope' => hash('sha256', json_encode([
                        'user_id' => (string) user()->getKey(),
                        'server_id' => (string) $server->getKey(),
                        // Same as the 'installed' TextEntry's label above:
                        // $type is non-null for the rest of this method.
                        'project_type' => $type->value,
                    ], JSON_THROW_ON_ERROR)),
                    // This class is what the external stylesheet's flex layout
                    // and table-layout.js both hang off, so the table
                    // fills the remaining viewport and the paginator stays
                    // put. Deliberately nothing is queued from PHP for it:
                    // the space above the table depends on the topbar, the
                    // sidebar mode and this page's own header wrapping, none
                    // of which change when a table updates, and re-measuring
                    // per update is what previously coupled the layout to
                    // render timing. A ResizeObserver covers the cases that
                    // do change it.
                ], $this->tablePollingAttributes())),
            ]);
    }

    /** @return array<string, string> */
    protected function tablePollingAttributes(): array
    {
        if ($this->pollInstalledOperations) {
            // Operation progress wins while both activities are pending. Its
            // terminal render flushes table records, after which the existing
            // enrichment poll resumes if background fills are still pending.
            return ['wire:poll.2s' => 'pollInstalledOperation'];
        }

        if ($this->pollEnrichment) {
            return ['wire:poll.5s' => 'pollEnrichment'];
        }

        if ($this->pollEnrichmentRetry) {
            return ['wire:poll.10s' => 'pollEnrichment'];
        }

        if ($this->activeTab === 'installed' && $this->canScanInstalledProjects()) {
            return ['wire:poll.20s.visible' => 'pollInstalledChanges'];
        }

        return [];
    }

    /**
     * Stage 8's GUI fallback: rendered instead of the normal catalog/
     * Installed content when EggProfileResolver could not place this
     * server's egg automatically but judged it plausibly Minecraft-related
     * (see needsManualEggSetup()/canAccess()). Whoever can edit gets an
     * inline form scoped to just this server's egg (egg_id is fixed, not
     * user-selectable - contrast the admin settings screen's version of
     * this same schema, which lets an admin pick any egg); everyone else
     * sees a read-only notice, with a link to the settings screen for an
     * admin whose edit check itself failed (see canEditEggProfile()).
     */
    protected function eggManualSetupContent(Schema $schema, Server $server): Schema
    {
        $canEdit = $this->canEditEggProfile($server);
        $isAdmin = (bool) user()?->isAdmin();

        $noticeEntries = [
            TextEntry::make('egg_manual_setup_notice')
                ->hiddenLabel()
                ->state(trans('pelican-mod-manager::strings.page.egg_manual_setup_heading').' — '.trans('pelican-mod-manager::strings.page.egg_manual_setup_description'))
                ->icon('tabler-alert-triangle')
                ->color('warning'),
        ];

        if (!$canEdit && !$isAdmin) {
            $noticeEntries[] = TextEntry::make('egg_manual_setup_readonly')
                ->hiddenLabel()
                ->state(trans('pelican-mod-manager::strings.page.egg_manual_setup_readonly'))
                ->color('gray');
        }

        $actions = [];

        if ($canEdit) {
            $actions[] = Action::make('configure_egg_profile')
                ->label(trans('pelican-mod-manager::strings.settings.egg_profiles'))
                ->color('primary')
                ->icon('tabler-egg')
                ->modalHeading(trans('pelican-mod-manager::strings.settings.egg_profiles_confirmation_heading'))
                ->modalDescription(trans('pelican-mod-manager::strings.page.egg_manual_setup_form_warning'))
                ->schema(ModManagerPlugin::eggProfileFormSchema(includeEggSelect: false))
                ->fillForm(function () use ($server): array {
                    $server->loadMissing('egg');

                    return ModManagerPlugin::eggProfileDefaults($server->egg);
                })
                ->action(function (array $data) use ($server): void {
                    $server->loadMissing('egg');

                    if ($server->egg === null) {
                        return;
                    }

                    $data['egg_id'] = $server->egg->getKey();
                    ModManagerPlugin::saveEggProfile($data);

                    // The resolver memoizes per (server, egg) for the life
                    // of this request - without clearing it, the very next
                    // read (this same Livewire action's re-render) would
                    // still see the pre-save result.
                    EggProfileResolver::clear();
                });
        } elseif ($isAdmin) {
            // canEdit failed for an admin only when the toggle is on and
            // this specific server falls outside their node access (see
            // canEditEggProfile()) - the settings screen's own version of
            // this form isn't server-scoped, so it works regardless.
            $actions[] = Action::make('goto_egg_settings')
                ->label(trans('pelican-mod-manager::strings.page.egg_manual_setup_admin_action'))
                ->color('gray')
                ->icon('tabler-settings')
                ->url(fn () => PluginResource::getUrl('index', panel: 'admin'));
        }

        return $schema->components([
            Section::make()
                ->schema([
                    ...$noticeEntries,
                    ...($actions ? [Actions::make($actions)] : []),
                ]),
        ]);
    }

    protected function canEditEggProfile(Server $server): bool
    {
        $user = user();

        return $user !== null
            && app(ProjectOperationAuthorizer::class)->allowsEggProfileEdit($user, $server);
    }

    /**
     * Stage 8 diagnostic (see the loader TextEntry's tooltip in content()).
     * Checked independently of EggProfileResolver's own memoized result so
     * this never triggers a profile-database/manual-table lookup for the
     * (overwhelmingly common) case where the egg's own explicit features/
     * tags already answered the question - matching ProjectType::
     * fromServer()'s/MinecraftLoader::fromServer()'s own explicit-first
     * short-circuit exactly.
     */
    protected function eggResolutionSourceLabel(Server $server): string
    {
        $server->loadMissing('egg');

        if (ProjectType::fromServerExplicit($server) !== null || MinecraftLoader::fromTags($server->egg->tags ?? []) !== null) {
            return trans('pelican-mod-manager::strings.page.resolved_by_explicit');
        }

        if (!(bool) config('pelican-mod-manager.egg_autodetect_enabled', true)) {
            return trans('pelican-mod-manager::strings.page.resolved_by_none');
        }

        $source = EggProfileResolver::resolve($server)->source;

        return trans('pelican-mod-manager::strings.page.resolved_by_'.$source);
    }

    protected function getRescanActionLabel(?ProjectType $type): string
    {
        return trans(match ($type) {
            ProjectType::Plugin => 'pelican-mod-manager::strings.actions.rescan_plugins_for_updates',
            ProjectType::Datapack => 'pelican-mod-manager::strings.actions.rescan_datapacks_for_updates',
            default => 'pelican-mod-manager::strings.actions.rescan_mods_for_updates',
        });
    }

    protected function getInstalledOperationFingerprint(InstalledOperationState $state): string
    {
        return $state->operation.':'.$state->terminalReceipt();
    }

    protected function markInstalledOperationHandled(InstalledOperationState $state): void
    {
        $this->handledInstalledOperation = $this->getInstalledOperationFingerprint($state);
        $this->pollInstalledOperations = false;
    }

    protected function acknowledgeTerminalInstalledOperation(InstalledOperationState $state): bool
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        $operations = app(InstalledOperationManager::class);
        if ($state->operation === InstalledOperationManager::OPERATION_MODPACK
            && $state->status === InstalledOperationState::STATUS_FAILED
            && $operations->waitingCurseForgeModpack($server) !== null) {
            return true;
        }

        return $operations->acknowledgeTerminal($state);
    }

    protected function getInstalledScanFingerprint(InstalledOperationState $state): string
    {
        return implode(':', [
            $state->operation,
            $state->serverId,
            $state->projectType->value,
            $state->queuedAt,
        ]);
    }

    protected function setInstalledOperationState(?InstalledOperationState $state): void
    {
        $this->installedOperation = $state?->toCachePayload();
        $this->pollInstalledOperations = $this->shouldPollInstalledOperation($state);

        if ($state?->operation !== InstalledOperationManager::OPERATION_SCAN
            || !$state->isActive()
            || $state->isBackground()) {
            return;
        }

        // A new scan supersedes any prior short-lived success outcome. Only
        // remember it when Installed is actually open; a catalog visitor
        // should never inherit scan UI after changing tabs.
        $this->installedScanCompletion = null;
        $this->observedInstalledScan = $this->activeTab === 'installed'
            ? $this->getInstalledScanFingerprint($state)
            : null;
    }

    protected function rememberInstalledScanCompletion(InstalledOperationState $state): void
    {
        if ($state->operation !== InstalledOperationManager::OPERATION_SCAN
            || $state->status !== InstalledOperationState::STATUS_COMPLETED
            || $this->activeTab !== 'installed'
            || $this->observedInstalledScan !== $this->getInstalledScanFingerprint($state)) {
            return;
        }

        $this->installedScanCompletion = $state->toCachePayload();
    }

    /** Let the cached table paint first, without waiting for Wings on mount or a tab change. */
    private function scheduleInstalledDirectoryCheck(): void
    {
        if ($this->loadedInstalledScanResult !== null && !$this->pollInstalledOperations && $this->canScanInstalledProjects()) {
            $this->js('$wire.pollInstalledChanges()');
        }
    }

    public function pollInstalledChanges(): void
    {
        // A post-render check may be bundled with Filament's deferred
        // loadTable or another action. Never suppress that action's render.
        if (!$this->checkInstalledChanges() && $this->isSoleLivewirePoll('pollInstalledChanges')) {
            $this->skipRender();
        }
    }

    private function checkInstalledChanges(): bool
    {
        if ($this->pollInstalledOperations || !$this->canScanInstalledProjects()) {
            return false;
        }

        /** @var Server $server */
        $server = Filament::getTenant();
        $type = static::detectProjectType($server);
        $actor = $this->actorUserIdForScan();
        if (!$type || !$actor) {
            return false;
        }

        $before = $this->installedInventorySignature;
        $wasReady = $this->installedScanDataReady;
        if ($type === ProjectType::ResourcePack && app(InstalledOperationLease::class)->isHeld((int) $server->getKey(), $type)) {
            return false;
        }

        $this->refreshInstalledScanDataReady();
        if ($type->usesArchiveMetadata()) {
            $state = app(InstalledOperationManager::class)->watchInstalledDirectory(
                $server,
                $type,
                $this->loadedInstalledScanResult,
                $actor,
                static fn (): ?string => app(InstalledProjectService::class)->probeDirectory(
                    $server,
                    app(DaemonFileRepository::class),
                    $type,
                ),
            );
            if ($state?->isActive()) {
                $this->setInstalledOperationState($state);
            }
        }

        // Reuse the visible directory poll. Only a due render peeks at
        // the provider caches and queues missing or stale entries.
        $updatesDue = $this->nextInstalledUpdateCheck !== null && now()->getTimestamp() >= $this->nextInstalledUpdateCheck;
        // Re-reading the same resource pack after a transient Wings failure
        // keeps its content signature but changes what the table can display.
        if ($before !== $this->installedInventorySignature || $wasReady !== $this->installedScanDataReady || $updatesDue) {
            if ($type->usesArchiveMetadata() && $before !== $this->installedInventorySignature) {
                $this->forgetInstalledModsMetadata();
            }
            $this->nextInstalledUpdateCheck = null;
            $this->forgetVersionCaches();
            $this->flushCachedTableRecords();

            return true;
        }

        return $this->pollInstalledOperations;
    }

    public function pollInstalledOperation(): void
    {
        $previousOperation = $this->installedOperation;
        $state = $this->refreshInstalledOperationState();

        if ($state === null) {
            // Another browser may have acknowledged the terminal state first. The durable scan
            // result is still the source of truth for this tab's count badge.
            $this->refreshInstalledScanDataReady();

            if ($previousOperation !== null) {
                $this->forgetInstalledModsMetadata();
                $this->forgetVersionCaches();
                $this->flushCachedTableRecords();
            }

            $this->pollInstalledOperations = false;

            return;
        }

        if (in_array($state->status, [InstalledOperationState::STATUS_WAITING_FILES, InstalledOperationState::STATUS_WAITING_REVIEW], true)) {
            $this->pollInstalledOperations = false;

            return;
        }

        if (!$state->isFinished()) {
            $this->pollInstalledOperations = true;

            // Avoid rebuilding the complete component (including catalog cards
            // and image nodes) when this poll cannot change visible state.
            // shouldSkipInstalledOperationPollRender() retains normal renders
            // for Installed scan progress, bulk progress, and completion.
            if ($this->shouldSkipInstalledOperationPollRender($previousOperation, $state)
                && $this->isSoleLivewirePoll('pollInstalledOperation')) {
                $this->skipRender();
            }

            return;
        }

        $fingerprint = $this->getInstalledOperationFingerprint($state);
        if ($this->handledInstalledOperation === $fingerprint) {
            return;
        }

        $this->markInstalledOperationHandled($state);
        $this->rememberInstalledScanCompletion($state);
        // Catalog records do not read the Installed scan cache themselves.
        // Refresh it explicitly so the header badge changes in this same
        // Livewire poll response, without requiring a page reload or an
        // Installed-tab visit.
        $this->refreshInstalledScanDataReady();
        $this->forgetInstalledModsMetadata();
        $this->forgetVersionCaches();
        // A poll response re-renders the component already. Invalidate only
        // the records cache so the table sees the new scan data while keeping
        // the active page, search term, and catalog filters intact.
        $this->flushCachedTableRecords();
        if ($this->acknowledgeTerminalInstalledOperation($state)) {
            $this->notifyInstalledOperationFinished($state);
        }

        if ($state->operation === InstalledOperationManager::OPERATION_BULK_UPDATE
            && $state->status === InstalledOperationState::STATUS_COMPLETED) {
            $this->warmInstalledStateIfMissing();
        }
    }

    /** @param array<string, mixed>|null $previousOperation */
    protected function shouldSkipInstalledOperationPollRender(?array $previousOperation, InstalledOperationState $state): bool
    {
        // Scan progress is intentionally not shown outside Installed. While a
        // catalog is open, intermediate queued/running updates therefore do
        // not need to rebuild the catalog table or its image DOM. A terminal
        // state still renders below so the count badge and cache refresh are
        // applied immediately.
        if ($state->isActive()
            && $state->operation === InstalledOperationManager::OPERATION_SCAN
            && ($this->activeTab !== 'installed' || $state->isBackground())) {
            return true;
        }

        return $state->isActive() && $this->installedOperation === $previousOperation;
    }

    /**
     * Invalidate the table records so a background enrichment fill (project
     * metadata or a latest-version lookup queued by SourceCache::peekLatest())
     * that landed since the last render becomes visible. The poll request
     * itself re-renders the component; unlike resetTable(), this preserves
     * the Installed table's current page, search, and filters.
     *
     * When the peeked payload is unchanged, skip the remorph so in-flight
     * icons are not decoded again while the fill is still pending.
     */
    public function pollEnrichment(): void
    {
        if ($this->activeTab !== 'installed') {
            if (!$this->pollEnrichment) {
                $this->installedEnrichmentSignature = null;
                $this->catalogEnrichmentPeekKeys = [];

                return;
            }

            $signature = $this->peekCatalogEnrichmentSignature();
            if ($signature !== null && $signature === $this->installedEnrichmentSignature) {
                if ($this->isSoleLivewirePoll('pollEnrichment')) {
                    $this->skipRender();
                }

                return;
            }

            $this->installedEnrichmentSignature = $signature;
            $this->flushCachedTableRecords();

            return;
        }

        // Reuse the active timer while enrichment is pending instead of
        // starving directory checks or adding a second concurrent timer.
        if ($this->checkInstalledChanges()) {
            return;
        }

        $signature = $this->peekInstalledEnrichmentSignature();
        if (($this->pollEnrichment || $this->pollEnrichmentRetry)
            && $signature !== null
            && $signature === $this->installedEnrichmentSignature) {
            if ($this->isSoleLivewirePoll('pollEnrichment')) {
                $this->skipRender();
            }

            return;
        }

        $this->installedEnrichmentSignature = $signature;
        $this->flushCachedTableRecords();
    }

    protected function refreshInstalledOperationState(
        ?InstalledOperationState $scanState = null,
        ?InstalledOperationState $bulkState = null,
        bool $preloaded = false,
    ): ?InstalledOperationState {
        /** @var Server $server */
        $server = Filament::getTenant();
        $type = static::detectProjectType($server);

        if (!$type) {
            $this->installedOperation = null;
            $this->pollInstalledOperations = false;

            return null;
        }

        $operations = app(InstalledOperationManager::class);
        $modpackState = $preloaded ? $this->preloadedModpackOperationState : null;
        $this->preloadedModpackOperationState = null;

        if (!$preloaded) {
            $fetched = $operations->states($server, $type, [
                InstalledOperationManager::OPERATION_SCAN,
                InstalledOperationManager::OPERATION_BULK_UPDATE,
                InstalledOperationManager::OPERATION_MODPACK,
            ]);
            $scanState = $fetched[InstalledOperationManager::OPERATION_SCAN];
            $bulkState = $fetched[InstalledOperationManager::OPERATION_BULK_UPDATE];
            $modpackState = $fetched[InstalledOperationManager::OPERATION_MODPACK];
        }

        [$scanState, $bulkState, $modpackState] = $operations->withoutAcknowledgedTerminals([$scanState, $bulkState, $modpackState]);

        // A catalog-triggered scan must not hide a user-requested modpack
        // result or the transition back to waiting after file validation.
        if ($modpackState !== null && ($modpackState->isActive()
            || ($modpackState->isFinished() && $this->shouldPollInstalledOperation($modpackState)))) {
            $this->setInstalledOperationState($modpackState);

            return $modpackState;
        }

        // Waiting Modpack actions have their own panels and do not drive polling.
        if ($modpackState !== null && !$modpackState->isActive() && !$modpackState->isFinished()) {
            $modpackState = null;
        }
        // An automatic scan may wait in the queue while an explicit bulk
        // update holds the lease. Keep its progress and result in front.
        if ($bulkState?->isActive() || ($scanState?->isBackground()
            && $bulkState?->isFinished() && $this->shouldPollInstalledOperation($bulkState))) {
            $this->setInstalledOperationState($bulkState);

            return $bulkState;
        }

        if ($scanState?->isActive()) {
            $this->setInstalledOperationState($scanState);

            return $scanState;
        }

        $states = array_values(array_filter([
            $scanState,
            $bulkState,
            $modpackState,
        ]));

        usort($states, function (InstalledOperationState $left, InstalledOperationState $right): int {
            if ($left->isActive() !== $right->isActive()) {
                return $left->isActive() ? -1 : 1;
            }

            return strcmp(
                $right->finishedAt ?? $right->startedAt ?? $right->queuedAt,
                $left->finishedAt ?? $left->startedAt ?? $left->queuedAt,
            );
        });

        $state = $states[0] ?? null;
        $this->setInstalledOperationState($state);

        return $state;
    }

    /**
     * Scan progress is inline only while Installed is open. Bulk-update
     * progress intentionally keeps its existing page-level visibility.
     */
    protected function shouldShowInstalledOperationStatus(): bool
    {
        if (in_array($this->installedOperation['operation'] ?? null, [
            InstalledOperationManager::OPERATION_BULK_UPDATE,
            InstalledOperationManager::OPERATION_MODPACK,
        ], true)) {
            return in_array($this->installedOperation['status'] ?? null, [
                InstalledOperationState::STATUS_QUEUED,
                InstalledOperationState::STATUS_RUNNING,
            ], true);
        }

        if ($this->activeTab !== 'installed') {
            return false;
        }

        $operation = $this->getInstalledOperationDisplayPayload();

        if ($operation === null) {
            return !$this->installedScanDataReady
                && ($this->pollInstalledOperations || $this->operationQueueWarningShown);
        }

        if (($operation['operation'] ?? null) !== InstalledOperationManager::OPERATION_SCAN
            // A background revalidation refreshes data already on screen.
            || (($operation['result']['background'] ?? false) === true)) {
            return false;
        }

        $status = $operation['status'] ?? null;

        return in_array($status, [
            InstalledOperationState::STATUS_QUEUED,
            InstalledOperationState::STATUS_RUNNING,
        ], true)
            || ($status === InstalledOperationState::STATUS_COMPLETED
                && $this->isInstalledScanCompletionVisible());
    }

    /** @return array<string, mixed>|null */
    protected function getInstalledOperationDisplayPayload(): ?array
    {
        return $this->isInstalledScanCompletionVisible()
            ? $this->installedScanCompletion
            : $this->installedOperation;
    }

    protected function isInstalledScanCompletionVisible(): bool
    {
        $completion = $this->installedScanCompletion;
        $finishedAt = $completion['finished_at'] ?? null;

        if ($this->activeTab !== 'installed'
            || in_array($this->installedOperation['status'] ?? null, [
                InstalledOperationState::STATUS_QUEUED,
                InstalledOperationState::STATUS_RUNNING,
            ], true)
            || ($completion['operation'] ?? null) !== InstalledOperationManager::OPERATION_SCAN
            || ($completion['status'] ?? null) !== InstalledOperationState::STATUS_COMPLETED
            || !is_string($finishedAt)) {
            return false;
        }

        try {
            return Carbon::parse($finishedAt)
                ->addSeconds(self::INSTALLED_SCAN_COMPLETION_VISIBLE_SECONDS)
                ->isFuture();
        } catch (Exception) {
            return false;
        }
    }

    /** @return array<string, string> */
    protected function installedOperationStatusExtraAttributes(): array
    {
        if (!$this->isInstalledScanCompletionVisible()) {
            return [];
        }

        try {
            $finishedAt = Carbon::parse($this->installedScanCompletion['finished_at']);
        } catch (Exception) {
            return [];
        }

        // The deadline is absolute, not "now + five seconds". Livewire can
        // re-render during the outcome window, but that must not reset its
        // timer and make the completion badge stick around indefinitely.
        $deadline = $finishedAt
            ->addSeconds(self::INSTALLED_SCAN_COMPLETION_VISIBLE_SECONDS)
            ->getTimestamp() * 1000;

        return [
            'x-data' => '{}',
            'x-init' => 'const remaining = Math.max(0, '.$deadline.' - Date.now()); if (remaining === 0) { $el.remove(); } else { setTimeout(() => $el.remove(), remaining); }',
        ];
    }

    /** @return array{inTable: bool, loading: bool, icon: ?string, color: string, message: string} */
    protected function installedOperationStatusViewData(bool $inTable = false): array
    {
        $status = $this->getInstalledOperationDisplayPayload()['status'] ?? null;
        $warning = $status === null && $this->operationQueueWarningShown;

        return [
            'inTable' => $inTable,
            'loading' => $status === InstalledOperationState::STATUS_RUNNING || ($status === null && !$warning),
            'icon' => match ($status) {
                InstalledOperationState::STATUS_QUEUED => 'tabler-clock',
                InstalledOperationState::STATUS_COMPLETED => 'tabler-check',
                InstalledOperationState::STATUS_FAILED => 'tabler-alert-triangle',
                default => $warning ? 'tabler-alert-triangle' : null,
            },
            'color' => match ($status) {
                InstalledOperationState::STATUS_RUNNING => 'info',
                InstalledOperationState::STATUS_COMPLETED => 'success',
                InstalledOperationState::STATUS_FAILED => 'danger',
                default => $warning ? 'danger' : 'gray',
            },
            'message' => $this->installedOperationStatus(),
        ];
    }

    protected function shouldPollInstalledOperation(?InstalledOperationState $state): bool
    {
        if ($state === null) {
            // A valid scan result already covers this case, so there is
            // nothing to poll for. Without this, a caller like mount() that
            // already knows installedScanDataReady is true would still enable
            // polling here until the next request corrected it.
            return $this->activeTab === 'installed'
                && !$this->operationQueueWarningShown
                && !$this->installedScanDataReady;
        }

        if ($state->isActive()) {
            return true;
        }
        if (in_array($state->status, [InstalledOperationState::STATUS_WAITING_FILES, InstalledOperationState::STATUS_WAITING_REVIEW], true)) {
            return false;
        }

        return $this->handledInstalledOperation !== $this->getInstalledOperationFingerprint($state);
    }

    protected function installedOperationLabel(string $operation): string
    {
        $key = match ($operation) {
            InstalledOperationManager::OPERATION_BULK_UPDATE => 'bulk_update',
            InstalledOperationManager::OPERATION_MODPACK => 'modpack_install',
            default => 'scan',
        };

        return trans('pelican-mod-manager::strings.operations.'.$key);
    }

    protected function installedOperationStatus(): string
    {
        $installedOperation = $this->getInstalledOperationDisplayPayload();

        if ($installedOperation === null) {
            return trans($this->operationQueueWarningShown
                ? 'pelican-mod-manager::strings.operations.queue_required'
                : 'pelican-mod-manager::strings.operations.checking');
        }

        $operation = $this->installedOperationLabel((string) ($installedOperation['operation'] ?? ''));
        $status = $installedOperation['status'] ?? null;
        $phase = $installedOperation['result']['phase'] ?? null;
        if ($status === InstalledOperationState::STATUS_RUNNING
            && ($installedOperation['operation'] ?? null) === InstalledOperationManager::OPERATION_MODPACK
            && in_array($phase, ['resuming', 'loader', 'downloading', 'verifying', 'installing'], true)) {
            return trans('pelican-mod-manager::strings.modpacks.phases.'.$phase);
        }
        $progress = (int) ($installedOperation['progress'] ?? 0);
        $total = $installedOperation['total'] ?? null;

        return match ($status) {
            InstalledOperationState::STATUS_QUEUED => trans('pelican-mod-manager::strings.operations.queued', compact('operation')),
            InstalledOperationState::STATUS_RUNNING => is_int($total) && $total > 0
                ? trans('pelican-mod-manager::strings.operations.running_progress', compact('operation', 'progress', 'total'))
                : trans('pelican-mod-manager::strings.operations.running', compact('operation')),
            InstalledOperationState::STATUS_COMPLETED => trans('pelican-mod-manager::strings.operations.completed', compact('operation')),
            InstalledOperationState::STATUS_FAILED => trans('pelican-mod-manager::strings.operations.failed', compact('operation')),
            default => '',
        };
    }

    protected function notifyInstalledOperationFinished(InstalledOperationState $state): void
    {
        // A background revalidation keeps the previous data on screen and is
        // retried automatically, so its outcome is not announced.
        if ($state->isBackground()) {
            return;
        }

        if ($state->status === InstalledOperationState::STATUS_FAILED) {
            Notification::make()
                ->title(trans('pelican-mod-manager::strings.operations.failed', [
                    'operation' => $this->installedOperationLabel($state->operation),
                ]))
                ->body($state->operation === InstalledOperationManager::OPERATION_MODPACK
                    && in_array($state->error, ['modpack_rejected', 'server_install_unfinished'], true)
                    ? ($state->result['message'] ?? null) : null)
                ->danger()
                ->send();

            return;
        }

        if ($state->operation === InstalledOperationManager::OPERATION_MODPACK) {
            $installed = (int) ($state->result['installed'] ?? 0);
            $skipped = (int) ($state->result['skipped'] ?? 0);
            $optionalUnavailable = [];
            foreach ($state->result['warnings'] ?? [] as $warning) {
                if (is_string($warning) && preg_match('~^unavailable:([0-9]+/[0-9]+):[a-z_]+$~D', $warning, $match) === 1) {
                    $optionalUnavailable[] = $match[1];
                }
            }
            $body = trans('pelican-mod-manager::strings.notifications.modpack_install_success_body', [
                'name' => (string) ($state->result['name'] ?? ''),
                'version' => (string) ($state->result['version'] ?? ''),
                'installed' => $installed,
                'skipped' => $skipped,
            ]);
            $notification = Notification::make()->title(trans('pelican-mod-manager::strings.notifications.modpack_install_success'));
            if ($optionalUnavailable !== []) {
                $body .= ' '.trans('pelican-mod-manager::strings.curseforge_manual.optional_skipped', [
                    'files' => implode(', ', array_unique($optionalUnavailable)),
                ]);
                $notification->warning();
            } else {
                $notification->success();
            }
            if (isset($state->result['mods']) && is_array($state->result['mods'])) {
                $body .= ' '.trans('pelican-mod-manager::strings.modpack_updates.result', [
                    'removed' => $state->result['mods']['delete'] ?? 0, 'conflicts' => $state->result['mods']['conflict'] ?? 0,
                ]);
            }
            if (in_array('power-start-failed', $state->result['warnings'] ?? [], true)) {
                $body .= ' '.trans('pelican-mod-manager::strings.modpack_updates.start_failed');
                $notification->warning();
            }
            $notification->body($body)->send();

            return;
        }

        if ($state->operation === InstalledOperationManager::OPERATION_BULK_UPDATE) {
            $updated = (int) ($state->result['updated'] ?? 0);
            $failed = (int) ($state->result['failed'] ?? 0);

            if ($updated === 0 && $failed === 0) {
                Notification::make()
                    ->title(trans('pelican-mod-manager::strings.notifications.bulk_update_none'))
                    ->info()
                    ->send();

                return;
            }

            $notification = Notification::make()
                ->title($failed > 0
                    ? trans('pelican-mod-manager::strings.notifications.bulk_update_partial', [
                        'updated' => $updated,
                        'failed' => $failed,
                    ])
                    : trans('pelican-mod-manager::strings.notifications.bulk_update_success', ['count' => $updated]));

            if ($failed > 0) {
                $notification->warning();
            } else {
                $notification->success();
            }

            $notification->send();

            return;
        }

        // Successful scans are deliberately represented by the short-lived
        // Installed-tab status instead of a global Filament notification.
    }

    /** @param array<string, mixed> $record */
    private function versionSelectionMessage(array $record, VersionSelectionException|DownloadUnavailableException $exception, bool $dialog = false): string
    {
        if ($exception instanceof DownloadUnavailableException) {
            return $this->downloadUnavailableMessage($exception->reason());
        }

        if ($exception->getPrevious() !== null) {
            report($exception->getPrevious());
        }
        $prefix = 'pelican-mod-manager::strings.version.';
        if ($exception->reason !== VersionSelectionException::NO_MATCH) {
            return trans($prefix.$exception->reason);
        }

        /** @var Server $server */
        $server = Filament::getTenant();
        $type = static::detectProjectType($server);
        $minecraft = MinecraftVersionResolver::resolve($server);
        $loader = $type?->getLoaderSlug($server);
        $reason = $type !== null ? CatalogVersionSelection::emptyReason($record, $type, $minecraft, $loader, $dialog) : 'no_releases';

        return trans($prefix.$reason, [
            'minecraft' => $minecraft ?? trans('pelican-mod-manager::strings.page.unknown'),
            'loader' => $loader ?? trans('pelican-mod-manager::strings.page.unknown'),
            'target' => $this->catalogCompatibilityLabel(),
        ]);
    }

    private function downloadUnavailableMessage(string $reason): string
    {
        $bodyKey = match ($reason) {
            DownloadUnavailableException::PREMIUM => 'download_unavailable_premium',
            DownloadUnavailableException::UNSUPPORTED_FILE => 'download_unavailable_unsupported_file',
            DownloadUnavailableException::UPDATE_REQUESTED => 'download_unavailable_update_requested',
            DownloadUnavailableException::RATE_LIMITED => 'download_unavailable_rate_limited',
            DownloadUnavailableException::VERSION_UNAVAILABLE => 'download_unavailable_version_unavailable',
            DownloadUnavailableException::FETCH_FAILED => 'download_unavailable_fetch_failed',
            DownloadUnavailableException::INVALID => 'download_unavailable_invalid',
            DownloadUnavailableException::DISTRIBUTION => 'download_unavailable_distribution',
            default => 'download_unavailable_external',
        };

        return trans('pelican-mod-manager::strings.notifications.'.$bodyKey);
    }

    /**
     * Another managed operation owning the lease is normal duplicate
     * prevention. Show it as such, and report only genuine failures.
     */
    protected function notifyProjectOperationFailure(Exception $exception, string $notificationKey, array $record = []): void
    {
        if ($exception instanceof VersionSelectionException) {
            $notification = Notification::make()
                ->title(trans("pelican-mod-manager::strings.notifications.{$notificationKey}"))
                ->body($this->versionSelectionMessage($record, $exception))
                ->warning();
            if ($exception->reason === VersionSelectionException::NO_FILE) {
                $this->addManualDownloadActions($notification, $record);
            }
            $notification->send();

            return;
        }

        if ($exception instanceof InstalledOperationBusyException) {
            Notification::make()
                ->title(trans('pelican-mod-manager::strings.operations.already_active'))
                ->warning()
                ->send();

            return;
        }

        if ($exception instanceof CurseForgeManualFileException) {
            $this->notifyCurseForgeManualFile($exception);

            return;
        }

        if ($exception instanceof ProjectDownloadFailedException) {
            report($exception);
            $notification = Notification::make()
                ->title(trans("pelican-mod-manager::strings.notifications.{$notificationKey}"))
                ->body($this->downloadUnavailableMessage(DownloadUnavailableException::FETCH_FAILED))
                ->warning();
            $this->addManualDownloadActions($notification, $record, $exception->downloadUrl);
            $notification->send();

            return;
        }

        if ($exception instanceof DownloadUnavailableException) {
            $notification = Notification::make()
                ->title(trans('pelican-mod-manager::strings.notifications.download_unavailable'))
                ->body($this->downloadUnavailableMessage($exception->reason()))
                ->warning();
            $this->addManualDownloadActions($notification, $record, $exception->manualDownloadUrl);
            $notification->send();

            return;
        }

        report($exception);

        Notification::make()
            ->title(trans("pelican-mod-manager::strings.notifications.{$notificationKey}"))
            ->body(trans("pelican-mod-manager::strings.notifications.{$notificationKey}_body"))
            ->danger()
            ->send();
    }

    /** @param array<string, mixed> $record */
    private function addManualDownloadActions(Notification $notification, array $record, ?string $directUrl = null): void
    {
        $actions = [];
        if ($directUrl !== null) {
            $actions[] = Action::make('download_selected_file')
                ->label(trans('pelican-mod-manager::strings.notifications.download_selected_file'))
                ->url($directUrl)->openUrlInNewTab();
        }
        $projectUrl = $this->getExternalProjectUrl($record);
        if ($projectUrl !== null) {
            $actions[] = Action::make('open_download_source')
                ->label(trans('pelican-mod-manager::strings.notifications.open_download_source'))
                ->url($projectUrl)->openUrlInNewTab();
        }
        if ($actions === []) {
            return;
        }
        $tenant = Filament::getTenant();
        if ($tenant instanceof Server && static::detectProjectType($tenant)?->usesArchiveMetadata() === true) {
            $actions[] = Action::make('open_files')
                ->label(trans('pelican-mod-manager::strings.curseforge_manual.open_files'))
                ->url(ListFiles::getUrl());
        }
        $notification->persistent()->actions($actions);
    }

    private function notifyCurseForgeManualFile(CurseForgeManualFileException $exception): void
    {
        $file = $exception->dependency;
        $prefix = 'pelican-mod-manager::strings.curseforge_manual.';
        $body = trans($prefix.'release', ['project' => $file->projectId, 'file' => $file->fileId]);
        $body .= ' '.trans($prefix.'reasons.'.$exception->reason);
        $actions = [];
        if ($file->page !== null) {
            $actions[] = Action::make('curseforge_selected_file')->label(trans($prefix.'open_file'))->url($file->page)->openUrlInNewTab();
        } elseif ($file->canUpload()) {
            $search = rawurlencode($file->name ?? (string) $file->projectId);
            $actions[] = Action::make('curseforge_search')->label(trans($prefix.'find_file'))
                ->url('https://www.curseforge.com/minecraft/search?class=mc-mods&search='.$search)->openUrlInNewTab();
        }
        if ($file->canUpload()) {
            $body .= ' '.trans($prefix.'single_instructions', ['filename' => $file->filename, 'path' => $file->stagingPath()]);
            $actions[] = Action::make('curseforge_file_manager')->label(trans($prefix.'open_files'))->url(ListFiles::getUrl())->openUrlInNewTab();
        }
        Notification::make()->title(trans($prefix.'single_title'))->body($body)->actions($actions)->warning()->persistent()->send();
    }

    /**
     * @param  array{dispatched: bool, reason: ?string, state: ?InstalledOperationState}  $dispatch
     */
    protected function notifyInstalledOperationDispatched(array $dispatch): void
    {
        $state = $dispatch['state'];
        if ($state !== null) {
            $this->setInstalledOperationState($state);
        }

        if ($dispatch['dispatched']) {
            if ($state !== null && ($state->operation === InstalledOperationManager::OPERATION_SCAN
                || $this->shouldShowInstalledOperationStatus())) {
                return;
            }

            Notification::make()
                ->title(trans('pelican-mod-manager::strings.operations.dispatched'))
                ->info()
                ->send();

            return;
        }

        $reason = $dispatch['reason'];

        if ($reason === 'sync_queue') {
            $this->operationQueueWarningShown = true;
            $this->pollInstalledOperations = false;
        }

        // dispatchScan()/dispatchBulkUpdate() persist a terminal failed
        // state when their dispatcher throws. This method is already showing
        // the immediate dispatch error, so do not let the next two-second
        // poll show a second, generic operation-failed notification.
        if ($reason === 'dispatch_failed' && $state !== null) {
            $this->markInstalledOperationHandled($state);
            $this->acknowledgeTerminalInstalledOperation($state);
        }

        $title = match ($reason) {
            'already_active' => trans('pelican-mod-manager::strings.operations.already_active'),
            'sync_queue' => trans('pelican-mod-manager::strings.operations.queue_required'),
            default => trans('pelican-mod-manager::strings.operations.dispatch_failed'),
        };

        $notification = Notification::make()
            ->title($title);

        if ($reason === 'already_active') {
            $notification->warning();
        } else {
            $notification->danger();
        }

        $notification->send();
    }
}
