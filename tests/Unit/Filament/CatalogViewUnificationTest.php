<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Filament;

use App\Enums\ContainerStatus;
use App\Enums\ServerState;
use App\Models\Egg;
use App\Models\Server;
use App\Models\User;
use App\Repositories\Daemon\DaemonFileRepository;
use App\Repositories\Daemon\DaemonServerRepository;
use BladeUI\Icons\Factory as BladeIconsFactory;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\Table;
use Filament\Tables\View\TablesRenderHook;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Kazaminosuke\ModManager\Enums\ModpackProvider;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Exceptions\ProjectDownloadFailedException;
use Kazaminosuke\ModManager\Filament\Components\ModpackCatalogTable;
use Kazaminosuke\ModManager\Filament\Server\Pages\MinecraftDatapackPage;
use Kazaminosuke\ModManager\Filament\Server\Pages\MinecraftResourcePackPage;
use Kazaminosuke\ModManager\Filament\Server\Pages\ModManagerPage;
use Kazaminosuke\ModManager\Jobs\BackgroundJob;
use Kazaminosuke\ModManager\Providers\ModManagerServiceProvider;
use Kazaminosuke\ModManager\Services\InstalledArchiveTransaction;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Services\InstalledProjectService;
use Kazaminosuke\ModManager\Services\ModpackProvisioning;
use Kazaminosuke\ModManager\Services\ModpackUpdateWorkflow;
use Kazaminosuke\ModManager\Services\ResourcePackService;
use Kazaminosuke\ModManager\Services\VersionLookupCoordinator;
use Kazaminosuke\ModManager\Sources\CurseForgeSource;
use Kazaminosuke\ModManager\Sources\ModrinthSource;
use Kazaminosuke\ModManager\Support\CacheProfile;
use Kazaminosuke\ModManager\Support\CacheVersion;
use Kazaminosuke\ModManager\Support\CatalogTileColumns;
use Kazaminosuke\ModManager\Support\CurseForgeFile;
use Kazaminosuke\ModManager\Support\InstalledMetadataDocument;
use Kazaminosuke\ModManager\Support\InstalledOperationLease;
use Kazaminosuke\ModManager\Support\InstalledScanResult;
use Kazaminosuke\ModManager\Support\LatestVersionLookupResult;
use Kazaminosuke\ModManager\Support\PluginBackgroundRunner;
use Kazaminosuke\ModManager\Support\WingsRemoteFilesystem;
use Kazaminosuke\ModManager\Tests\Support\InstalledDirectoryTransport;
use Kazaminosuke\ModManager\Tests\Unit\Services\DeploymentWings;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;

#[RunTestsInSeparateProcesses]
final class CatalogViewUnificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config([
            'app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'session.driver' => 'array',
            'cache.default' => 'array',
            'queue.default' => 'sync',
            'pelican-mod-manager.curseforge_api_key' => 'test-curseforge-credential',
            'pelican-mod-manager.egg_autodetect_enabled' => true,
            'pelican-mod-manager.warm_catalog_enabled' => false,
        ]);

        $this->app->register(ModManagerServiceProvider::class);
        $root = dirname(__DIR__, 3);
        View::addNamespace('pelican-mod-manager', $root.'/resources/views');
        $this->app['translator']->addNamespace('pelican-mod-manager', $root.'/lang');

        if ($this->app->bound(BladeIconsFactory::class)) {
            $factory = $this->app->make(BladeIconsFactory::class);
            assert($factory instanceof BladeIconsFactory);
            $factory->add('mcloader', [
                'path' => $root.'/resources/icons/loaders',
                'prefix' => 'mcloader',
            ]);
        }

        $this->app->instance(PluginBackgroundRunner::class, PluginBackgroundRunner::fake());
        $this->createTestSchema();

        FilamentView::registerRenderHook(
            TablesRenderHook::TOOLBAR_SEARCH_AFTER,
            static fn () => View::file($root.'/resources/views/components/catalog-sort-select.blade.php'),
            [ModManagerPage::class, MinecraftDatapackPage::class, MinecraftResourcePackPage::class],
        );
        FilamentView::registerRenderHook(
            TablesRenderHook::TOOLBAR_SEARCH_AFTER,
            static fn () => View::file($root.'/resources/views/components/catalog-view-toggle.blade.php', ['searchFallback' => true]),
            [ModManagerPage::class, MinecraftDatapackPage::class, MinecraftResourcePackPage::class, ModpackCatalogTable::class],
        );
        FilamentView::registerRenderHook(
            TablesRenderHook::TOOLBAR_COLUMN_MANAGER_TRIGGER_BEFORE,
            static fn () => View::file($root.'/resources/views/components/catalog-view-toggle.blade.php'),
            [
                ModManagerPage::class,
                MinecraftDatapackPage::class,
                MinecraftResourcePackPage::class,
                ModpackCatalogTable::class,
            ],
        );

        Http::preventStrayRequests();
    }

    public function test_catalog_tile_columns_persists_normalizes_and_falls_back_to_cookie(): void
    {
        session()->forget(CatalogTileColumns::SESSION_KEY);
        request()->cookies->remove(CatalogTileColumns::COOKIE_KEY);

        self::assertSame(CatalogTileColumns::VIEW_LIST, $this->resolveInitialViewWithState(null, null));

        self::assertSame(CatalogTileColumns::VIEW_PANEL, CatalogTileColumns::normalizeView('panel'));
        self::assertSame(CatalogTileColumns::VIEW_LIST, CatalogTileColumns::normalizeView('list'));
        self::assertSame(CatalogTileColumns::VIEW_LIST, CatalogTileColumns::normalizeView(null));
        self::assertSame(CatalogTileColumns::VIEW_LIST, CatalogTileColumns::normalizeView(''));
        self::assertSame(CatalogTileColumns::VIEW_LIST, CatalogTileColumns::normalizeView('grid'));
        self::assertSame(CatalogTileColumns::VIEW_LIST, CatalogTileColumns::normalizeView('PANEL'));
        self::assertSame(CatalogTileColumns::VIEW_LIST, CatalogTileColumns::normalizeView(['panel']));
        self::assertSame(CatalogTileColumns::VIEW_LIST, CatalogTileColumns::normalizeView(123));

        // Persisting 'panel' updates session and queues a 365-day cookie.
        self::assertSame(CatalogTileColumns::VIEW_PANEL, CatalogTileColumns::storeView(CatalogTileColumns::VIEW_PANEL));
        self::assertSame(CatalogTileColumns::VIEW_PANEL, session()->get(CatalogTileColumns::SESSION_KEY));
        self::assertSame(CatalogTileColumns::VIEW_PANEL, CatalogTileColumns::resolveInitialView());

        $queuedPanel = Cookie::queued(CatalogTileColumns::COOKIE_KEY);
        self::assertNotNull($queuedPanel);
        self::assertSame(CatalogTileColumns::VIEW_PANEL, $queuedPanel->getValue());
        self::assertGreaterThan(time() + (CatalogTileColumns::COOKIE_MINUTES * 60) - 120, $queuedPanel->getExpiresTime());

        // Persisting an invalid value normalizes to 'list'.
        self::assertSame(CatalogTileColumns::VIEW_LIST, CatalogTileColumns::storeView('unexpected'));
        self::assertSame(CatalogTileColumns::VIEW_LIST, session()->get(CatalogTileColumns::SESSION_KEY));
        $queuedList = Cookie::queued(CatalogTileColumns::COOKIE_KEY);
        self::assertNotNull($queuedList);
        self::assertSame(CatalogTileColumns::VIEW_LIST, $queuedList->getValue());

        // Empty session falls back to cookie, session takes precedence over cookie, and invalid cookie falls back to 'list'.
        self::assertSame(CatalogTileColumns::VIEW_PANEL, $this->resolveInitialViewWithState(null, CatalogTileColumns::VIEW_PANEL));
        self::assertSame(CatalogTileColumns::VIEW_LIST, $this->resolveInitialViewWithState(CatalogTileColumns::VIEW_LIST, CatalogTileColumns::VIEW_PANEL));
        self::assertSame(CatalogTileColumns::VIEW_LIST, $this->resolveInitialViewWithState(null, 'bogus'));
    }

    public function test_clean_session_and_cookie_default_to_list_view_across_all_catalogs(): void
    {
        $this->fakeCatalogSources();
        $this->bindStubDaemonFileRepository();

        $pageCases = [
            [ModManagerPage::class, ProjectType::Mod],
            [ModManagerPage::class, ProjectType::Plugin],
            [MinecraftDatapackPage::class, ProjectType::Datapack],
            [MinecraftResourcePackPage::class, ProjectType::ResourcePack],
        ];

        foreach ($pageCases as [$pageClass, $type]) {
            session()->forget(CatalogTileColumns::SESSION_KEY);
            request()->cookies->remove(CatalogTileColumns::COOKIE_KEY);
            $this->configureServerPanelFor($type);

            $component = Livewire::test($pageClass)->call('loadTable');
            self::assertSame(CatalogTileColumns::VIEW_LIST, $component->get('catalogView'));
            $instance = $component->instance();
            assert($instance instanceof ModManagerPage);
            self::assertFalse($instance->getTable()->hasColumnsLayout());
            $html = $component->html();
            self::assertStringContainsString('fi-ta-table', $html);
            self::assertStringNotContainsString('fi-ta-content-grid', $html);
        }

        $this->configureServerPanelFor(ProjectType::Mod);
        $panelCookiePage = Livewire::withCookies([CatalogTileColumns::COOKIE_KEY => CatalogTileColumns::VIEW_PANEL])
            ->test(ModManagerPage::class)
            ->call('loadTable');
        self::assertSame(CatalogTileColumns::VIEW_PANEL, $panelCookiePage->get('catalogView'));
    }

    public function test_legacy_view_is_restored_only_until_a_server_preference_exists(): void
    {
        $this->fakeCatalogSources();
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Mod);
        session()->forget(CatalogTileColumns::SESSION_KEY);
        request()->cookies->remove(CatalogTileColumns::COOKIE_KEY);

        Livewire::test(ModManagerPage::class)
            ->assertSet('catalogView', CatalogTileColumns::VIEW_LIST)
            ->assertSeeHtml('restoreLegacyCatalogView()')
            ->call('restoreLegacyCatalogView')
            ->assertSet('catalogView', CatalogTileColumns::VIEW_PANEL)
            ->assertDontSeeHtml('restoreLegacyCatalogView()')
            ->call('toggleCatalogView')
            ->call('restoreLegacyCatalogView')
            ->assertSet('catalogView', CatalogTileColumns::VIEW_LIST);
    }

    /** @return array<string, array{class-string<ModManagerPage>, ProjectType, string}> */
    public static function modManagerCatalogCases(): array
    {
        return [
            'mod' => [ModManagerPage::class, ProjectType::Mod, 'https://modrinth.com/mod/sodium'],
            'plugin' => [ModManagerPage::class, ProjectType::Plugin, 'https://modrinth.com/plugin/sodium'],
            'datapack' => [MinecraftDatapackPage::class, ProjectType::Datapack, 'https://modrinth.com/datapack/sodium'],
            'resourcepack' => [MinecraftResourcePackPage::class, ProjectType::ResourcePack, 'https://modrinth.com/resourcepack/sodium'],
        ];
    }

    /** @param class-string<ModManagerPage> $pageClass */
    #[DataProvider('modManagerCatalogCases')]
    public function test_modrinth_tiles_and_lists_omit_author_links_and_nested_anchors_across_all_mod_manager_catalogs(
        string $pageClass,
        ProjectType $type,
        string $expectedProjectUrl,
    ): void {
        $this->fakeCatalogSources();
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor($type);

        $component = Livewire::test($pageClass)
            ->set('activeTab', 'modrinth')
            ->call('loadTable');
        $listHtml = $component->html();

        // List view: zero Modrinth author links, external project URL preserved, author cell wrapped in record link.
        self::assertStringNotContainsString('modrinth.com/user/', $listHtml);
        self::assertStringContainsString('href="'.$expectedProjectUrl.'"', $listHtml);
        self::assertStringContainsString('target="_blank"', $listHtml);
        self::assertStringContainsString('jellysquid3', $listHtml);

        $listXpath = $this->xpathFor($listHtml);
        $authorAnchors = $listXpath->query('//td[@data-mmr-swr-cell="author"]//a[@href="'.$expectedProjectUrl.'"]');
        self::assertNotFalse($authorAnchors);
        self::assertGreaterThanOrEqual(
            1,
            $authorAnchors->length,
            'List-view author cell should inherit the clickable recordUrl anchor',
        );

        // Tile view: zero Modrinth author links, zero nested <a>, single card anchor per record, external URL preserved.
        $component->call('toggleCatalogView');
        self::assertSame(CatalogTileColumns::VIEW_PANEL, $component->get('catalogView'));
        $tileHtml = $component->html();

        self::assertStringContainsString('fi-ta-content-grid', $tileHtml);
        self::assertStringContainsString('jellysquid3', $tileHtml);
        self::assertStringContainsString('href="'.$expectedProjectUrl.'"', $tileHtml);
        self::assertStringNotContainsString('modrinth.com/user/', $tileHtml);
        $this->assertNoNestedAnchors($tileHtml);

        $tileXpath = $this->xpathFor($tileHtml);
        self::assertSame(
            1,
            $tileXpath->query('//a[contains(concat(" ", normalize-space(@class), " "), " fi-ta-record-content ")]')?->length,
        );
    }

    public function test_catalog_distinguishes_an_unavailable_provider_from_a_successful_empty_search(): void
    {
        config(['pelican-mod-manager.warm_catalog_enabled' => false]);
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Mod);
        Http::fake([
            'api.modrinth.com/v2/tag/*' => Http::response([]),
            'api.modrinth.com/v2/search*' => static fn ($request) => ($request['query'] ?? null) === 'offline-fixture'
                ? Http::response(['error' => 'fixture unavailable'], 503)
                : Http::response(['hits' => [], 'total_hits' => 0]),
        ]);

        $catalog = Livewire::test(ModManagerPage::class)->set('activeTab', 'modrinth');
        $catalog->set('tableSearch', 'offline-fixture')->call('loadTable')
            ->assertSee('The project catalog could not be loaded.');
        $catalog->set('tableSearch', 'valid-empty-fixture')->call('loadTable')
            ->assertDontSee('The project catalog could not be loaded.');
    }

    public function test_selecting_one_other_catalog_version_does_not_include_the_server_version(): void
    {
        config([
            'pelican-mod-manager.latest_minecraft_version' => '26.4',
            'pelican-mod-manager.warm_catalog_enabled' => false,
        ]);
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Mod);
        DB::table('egg_variables')->where('egg_id', 1)->update(['default_value' => '1.21.4']);
        $seen = [];
        $loaderGroups = [];
        Http::fake([
            'api.modrinth.com/v2/tag/game_version' => Http::response([
                ['version' => '1.21.4', 'version_type' => 'release'],
                ['version' => '1.20.1', 'version_type' => 'release'],
            ]),
            'api.modrinth.com/v2/tag/loader' => Http::response([
                ['name' => 'fabric', 'supported_project_types' => ['mod']],
                ['name' => 'quilt', 'supported_project_types' => ['mod']],
                ['name' => 'forge', 'supported_project_types' => ['mod']],
            ]),
            'api.modrinth.com/v2/tag/*' => Http::response([]),
            'api.modrinth.com/v2/search*' => static function ($request) use (&$seen, &$loaderGroups) {
                $facets = json_decode($request['facets'], true, 512, JSON_THROW_ON_ERROR);
                $versions = array_values(array_filter(array_merge(...$facets), static fn (string $facet): bool => str_starts_with($facet, 'versions:')));
                $seen[] = $versions;
                $loaderGroups[] = array_values(array_filter($facets, static fn (array $group): bool => array_intersect($group, ['categories:fabric', 'categories:quilt', 'categories:forge']) !== []));

                return Http::response(['hits' => [[
                    'project_id' => $versions === ['versions:1.20.1'] ? 'TestOld' : 'TestServer',
                    'title' => $versions === ['versions:1.20.1'] ? 'Other version fixture' : 'Server version fixture',
                ]], 'total_hits' => 1]);
            },
        ]);

        $page = Livewire::test(ModManagerPage::class)->set('activeTab', 'modrinth')
            ->call('loadTable')->assertSee('Server version fixture');
        self::assertSame(['versions:1.21.4'], end($seen));

        // A multi-select appends a clicked option to the existing selection.
        $path = 'tableDeferredFilters.catalog_version.values';
        $selected = $page->get($path);
        $page->set($path, [...(array) $selected, '1.20.1'])
            ->call('applyTableFilters')->call('loadTable');
        self::assertSame(['versions:1.20.1'], end($seen));
        $page->assertSee('Other version fixture')->assertDontSee('Server version fixture');

        $page->set($path, ['1.20.1', '1.21.4'])->call('applyTableFilters')->call('loadTable');
        self::assertSame(['versions:1.20.1', 'versions:1.21.4'], end($seen));
        $page->set($path, ['__all__'])->call('applyTableFilters')->call('loadTable');
        self::assertSame([], end($seen));

        // Empty is Auto, not "all": the cached server-version results return.
        $page->set($path, [])->call('applyTableFilters')->call('loadTable')
            ->assertSee('Server version fixture')->assertDontSee('Other version fixture');

        $loaders = 'tableDeferredFilters.catalog_loader.values';
        $page->set($loaders, [...(array) $page->get($loaders), 'quilt'])
            ->call('applyTableFilters')->call('loadTable');
        self::assertSame([['categories:quilt']], end($loaderGroups));
        self::assertSame(['versions:1.21.4'], end($seen));

        $page->set($loaders, ['quilt', 'forge'])->call('applyTableFilters')->call('loadTable');
        self::assertSame([['categories:forge', 'categories:quilt']], end($loaderGroups));
        self::assertSame(['versions:1.21.4'], end($seen));
    }

    public function test_empty_version_dialog_explains_minecraft_mismatch_without_relaxing_mod_loader(): void
    {
        config(['pelican-mod-manager.latest_minecraft_version' => '1.21.4']);
        $this->fakeCatalogSources();
        Http::fake(['api.modrinth.com/v2/project/AANobbMI/version*' => Http::response([])]);
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Mod);

        $page = Livewire::test(ModManagerPage::class)->set('activeTab', 'modrinth')->call('loadTable');
        $page->mountTableAction('versions', '0');
        $html = $page->getMountedActionModalHtml();
        self::assertStringContainsString('No release is listed for Minecraft 1.21.4', $html);
        self::assertStringNotContainsString('install_version_', $html);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/project/AANobbMI/version')
            && (!isset($request['game_versions']) || !isset($request['loaders'])));
    }

    public function test_version_dialog_reports_api_failure_instead_of_offering_unverified_releases(): void
    {
        config(['pelican-mod-manager.latest_minecraft_version' => '1.21.4']);
        $this->fakeCatalogSources();
        Http::fake(['api.modrinth.com/v2/project/AANobbMI/version*' => Http::response(['detail' => 'private-error-detail'], 503)]);
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Plugin);

        $page = Livewire::test(ModManagerPage::class)->set('activeTab', 'modrinth')->call('loadTable');
        $page->mountTableAction('versions', '0');
        $html = $page->getMountedActionModalHtml();
        self::assertStringContainsString(trans('pelican-mod-manager::strings.version.source_error'), $html);
        self::assertStringNotContainsString('private-error-detail', $html);
        self::assertStringNotContainsString('install_version_', $html);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/project/AANobbMI/version')
            && !isset($request['game_versions']));
    }

    public function test_version_dialog_warns_before_manual_selection_of_unverified_plugin_while_latest_stays_strict(): void
    {
        config(['pelican-mod-manager.latest_minecraft_version' => '1.21.4']);
        $this->fakeCatalogSources();
        Http::fake(['api.modrinth.com/v2/project/AANobbMI/version*' => static function ($request) {
            if (isset($request['game_versions'])) {
                return Http::response([]);
            }

            return Http::response([
                [
                    'id' => 'other', 'version_number' => 'Wrong platform', 'loaders' => ['velocity'],
                    'files' => [['filename' => 'demo.jar', 'url' => 'https://example.test/demo.jar']],
                ],
                [
                    'id' => 'v1', 'version_number' => 'Paper demo', 'loaders' => ['paper'], 'game_versions' => ['1.20.6'],
                    'files' => [['filename' => 'demo.jar', 'url' => 'https://example.test/demo.jar']],
                ],
            ]);
        }]);
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Plugin);

        $page = Livewire::test(ModManagerPage::class)->set('activeTab', 'modrinth')->call('loadTable');
        $page->callTableAction('install_latest', '0');
        $page->assertNotified(Notification::make()
            ->title(trans('pelican-mod-manager::strings.notifications.install_failed'))
            ->body(trans('pelican-mod-manager::strings.version.plugin_not_listed', ['target' => '1.21.4 · Paper']))
            ->warning());
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/project/AANobbMI/version')
            && !isset($request['game_versions']));

        $page->mountTableAction('versions', '0');
        $html = $page->getMountedActionModalHtml();
        self::assertStringContainsString('compatibility is unverified', $html);
        self::assertStringContainsString('1.20.6', $html);
        self::assertStringContainsString('Paper demo', $html);
        self::assertStringNotContainsString('Wrong platform', $html);
        self::assertSame(1, preg_match('/install_version_[a-z0-9]+/', $html, $match));
        $page->call('mountAction', $match[0], [], ['recordKey' => '0', 'schemaComponent' => 'mountedActionSchema0']);
        self::assertTrue($page->instance()->getMountedAction()->isConfirmationRequired());
        self::assertStringContainsString('Install Paper demo without verified compatibility?', $page->getMountedActionModalHtml());

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/project/AANobbMI/version')
            && !isset($request['game_versions']) && $request['loaders'] === '["paper","spigot","bukkit"]');
    }

    public function test_version_dialog_warns_before_installing_a_build_listed_only_for_a_compatible_loader(): void
    {
        config(['pelican-mod-manager.latest_minecraft_version' => '1.21.4']);
        $this->fakeCatalogSources();
        Http::fake(['api.modrinth.com/v2/project/AANobbMI/version*' => Http::response([
            [
                'id' => 'native', 'version_number' => 'Paper build', 'loaders' => ['paper'], 'game_versions' => ['1.21.4'],
                'date_published' => '2026-11-01T00:00:00Z',
                'files' => [['filename' => 'demo.jar', 'url' => 'https://example.test/demo.jar']],
            ],
            [
                'id' => 'spigot', 'version_number' => 'Spigot build', 'loaders' => ['spigot'], 'game_versions' => ['1.21.4'],
                'date_published' => '2026-12-01T00:00:00Z',
                'files' => [['filename' => 'demo.jar', 'url' => 'https://example.test/demo.jar']],
            ],
        ])]);
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Plugin);

        $page = Livewire::test(ModManagerPage::class)->set('activeTab', 'modrinth')->call('loadTable');
        $page->mountTableAction('versions', '0');
        $html = $page->getMountedActionModalHtml();
        $warning = e(trans('pelican-mod-manager::strings.version.loader_unconfirmed', ['listed' => 'Spigot', 'loader' => 'Paper']));
        self::assertSame(1, substr_count($html, $warning));
        self::assertStringContainsString('Spigot build', $html);
        self::assertStringContainsString('Paper build', $html);

        preg_match_all('/install_version_[a-z0-9]+/', $html, $matches);
        $actions = array_values(array_unique($matches[0]));
        self::assertCount(2, $actions);
        $confirmed = [];
        foreach ($actions as $action) {
            $page->call('mountAction', $action, [], ['recordKey' => '0', 'schemaComponent' => 'mountedActionSchema0']);
            $confirmed[] = $page->instance()->getMountedAction()->isConfirmationRequired();
            $page->call('unmountAction');
        }
        // Only the Spigot-only build asks before it installs.
        sort($confirmed);
        self::assertSame([false, true], $confirmed);
    }

    #[TestWith([true, false, false])]
    #[TestWith([true, true, false])]
    #[TestWith([true, false, true])]
    #[TestWith([false, false, false])]
    public function test_manual_version_dialog_confirms_replacement_without_changing_first_install(
        bool $installed,
        bool $unverified,
        bool $stale,
    ): void {
        app()->setLocale('ja');
        config(['pelican-mod-manager.latest_minecraft_version' => '1.21.4']);
        $this->fakeCatalogSources();
        Http::fake(['api.modrinth.com/v2/project/AANobbMI/version*' => static function ($request) use ($unverified) {
            if ($unverified && isset($request['game_versions'])) {
                return Http::response([]);
            }

            $loaders = [$unverified ? 'paper' : 'fabric'];
            $gameVersions = [$unverified ? '1.20.6' : '1.21.4'];

            return Http::response([
                [
                    'id' => 'v1', 'version_number' => '0.6.0', 'loaders' => $loaders, 'game_versions' => $gameVersions,
                    'files' => [['filename' => 'sodium-0.6.0.jar', 'url' => 'https://example.test/current.jar']],
                ],
                [
                    'id' => 'v0', 'version_number' => '0.5.0', 'loaders' => $loaders, 'game_versions' => $gameVersions,
                    'files' => [['filename' => 'sodium-0.5.0.jar', 'url' => 'https://example.test/selected.jar']],
                ],
            ]);
        }]);
        $installedVersion = 'v1';
        $this->bindStubDaemonFileRepository(
            includeInstalledMetadata: $installed,
            transformMetadata: static function (string $metadata) use (&$installedVersion): string {
                if ($metadata === '') {
                    return json_encode(InstalledMetadataDocument::empty()->toArray(), JSON_THROW_ON_ERROR);
                }

                return str_replace('"version_id":"v1"', '"version_id":"'.$installedVersion.'"', $metadata);
            },
        );
        $this->configureServerPanelFor($unverified ? ProjectType::Plugin : ProjectType::Mod);

        $archive = $this->createMock(InstalledArchiveTransaction::class);
        $mutated = false;
        $archive->expects($stale ? self::never() : self::once())->method('installOrUpdate')
            ->willReturnCallback(static function ($server, $repo, $type, $record, $selected, $file, $current) use ($installed, &$mutated): void {
                self::assertSame('v0', $selected['id']);
                self::assertSame($installed ? 'v1' : null, $current['version_id'] ?? null);
                $mutated = true;
            });
        $this->app->instance(InstalledArchiveTransaction::class, $archive);

        $page = Livewire::test(ModManagerPage::class)->set('activeTab', 'modrinth')->call('loadTable');
        $page->mountTableAction('versions', '0');
        $html = $page->getMountedActionModalHtml();
        $label = $installed ? 'この版に変更' : trans('pelican-mod-manager::strings.actions.install');
        $buttons = $this->xpathFor($html)->query('//button[@aria-label="'.$label.'"]');
        self::assertSame($installed ? 1 : 2, $buttons?->length);
        if ($installed) {
            $installedLabel = trans('pelican-mod-manager::strings.actions.installed');
            self::assertSame(1, $this->xpathFor($html)->query('//button[@aria-label="'.$installedLabel.'" and @disabled]')?->length);
        }
        $button = $buttons?->item($installed ? 0 : 1);
        self::assertInstanceOf(DOMElement::class, $button);
        self::assertSame(1, preg_match('/install_version_[a-z0-9]+/', $button->getAttribute('wire:click'), $match));
        $page->call('mountAction', $match[0], [], ['recordKey' => '0', 'schemaComponent' => 'mountedActionSchema0']);

        if (!$installed) {
            self::assertTrue($mutated);
            self::assertSame('versions', $page->instance()->getMountedAction()?->getName());

            return;
        }

        self::assertFalse($mutated);
        self::assertTrue($page->instance()->getMountedAction()?->isConfirmationRequired());
        $confirmation = $page->instance()->getMountedAction()?->getModalDescription();
        self::assertStringContainsString('0.6.0 → 0.5.0', (string) $confirmation);
        self::assertSame($unverified, str_contains((string) $confirmation, '互換性は未確認'));
        self::assertStringContainsString('0.6.0 → 0.5.0', $page->getMountedActionModalHtml());
        if ($stale) {
            $installedVersion = 'concurrent-v2';
        }

        $page->callMountedAction();
        if ($stale) {
            $page->assertNotified(trans('pelican-mod-manager::strings.notifications.update_changed'));
            self::assertFalse($mutated);
        } else {
            $page->assertNotified(trans('pelican-mod-manager::strings.notifications.install_success'));
            self::assertTrue($mutated);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_manual_resource_pack_version_confirms_only_when_the_pack_is_active(bool $active): void
    {
        config(['pelican-mod-manager.latest_minecraft_version' => '1.21.4']);
        $this->fakeCatalogSources();
        $this->configureServerPanelFor(ProjectType::ResourcePack);
        $oldUrl = 'https://example.test/current.zip';
        $oldHash = str_repeat('a', 40);
        $selectedUrl = 'https://example.test/selected.zip';
        Http::fake(['api.modrinth.com/v2/project/AANobbMI/version*' => Http::response([[
            'id' => 'v0', 'version_number' => '0.5.0', 'game_versions' => ['1.21.4'],
            'files' => [['filename' => 'selected.zip', 'url' => $selectedUrl, 'hashes' => ['sha1' => str_repeat('b', 40)]]],
        ]])]);

        $repo = $this->createMock(DaemonFileRepository::class);
        $repo->method('setServer')->willReturnSelf();
        $reads = [];
        $readsBeforeFirstWrite = null;
        $contents = [
            'server.properties' => $active ? "resource-pack=$oldUrl\nresource-pack-sha1=$oldHash\n" : "resource-pack=\n",
            ResourcePackService::METADATA_FILENAME => json_encode([
                'schema_version' => 1, 'source' => 'modrinth', 'project_id' => 'AANobbMI', 'project_slug' => 'sodium',
                'project_title' => 'Sodium', 'version_id' => 'v1', 'version_number' => '0.6.0',
                'filename' => 'current.zip', 'url' => $oldUrl, 'sha1' => $oldHash,
                'installed_at' => '2026-07-01T00:00:00Z',
            ], JSON_THROW_ON_ERROR),
        ];
        $repo->method('getContent')->willReturnCallback(static function (string $path) use (&$contents, &$reads): string {
            $reads[] = $path;

            return $contents[$path] ?? '';
        });
        $repo->expects(self::exactly(2))->method('putContent')
            ->willReturnCallback(static function (string $path, string $body) use (&$contents, &$reads, &$readsBeforeFirstWrite): \Illuminate\Http\Client\Response {
                $readsBeforeFirstWrite ??= $reads;
                $contents[$path] = $body;

                return new \Illuminate\Http\Client\Response(new Response(200));
            });
        $this->app->instance(DaemonFileRepository::class, $repo);

        $page = Livewire::test(MinecraftResourcePackPage::class)->set('activeTab', 'modrinth')->call('loadTable')->assertSee('Sodium');
        $page->mountTableAction('versions', '0');
        $html = $page->getMountedActionModalHtml();
        self::assertSame(1, preg_match('/install_version_[a-z0-9]+/', $html, $match), trim(preg_replace('/\s+/', ' ', strip_tags($html))));
        $page->call('mountAction', $match[0], [], ['recordKey' => '0', 'schemaComponent' => 'mountedActionSchema0']);

        if ($active) {
            self::assertTrue($page->instance()->getMountedAction()?->isConfirmationRequired());
            self::assertStringNotContainsString($selectedUrl, $contents['server.properties']);
            self::assertStringContainsString('0.6.0 → 0.5.0', $page->getMountedActionModalHtml());
            $reads = [];
            $page->callMountedAction();
            self::assertSame([
                ResourcePackService::METADATA_FILENAME, 'server.properties',
                ResourcePackService::METADATA_FILENAME, 'server.properties',
            ], $readsBeforeFirstWrite);
        } else {
            self::assertSame('versions', $page->instance()->getMountedAction()?->getName());
        }

        $page->assertNotified(trans('pelican-mod-manager::strings.notifications.install_success'));
        self::assertStringContainsString($selectedUrl, $contents['server.properties']);
    }

    public function test_a_failed_catalog_install_offers_selected_direct_download_before_provider_page(): void
    {
        config(['pelican-mod-manager.latest_minecraft_version' => '1.21.4']);
        $this->fakeCatalogSources();
        $direct = 'https://example.test/selected.jar';
        Http::fake(['api.modrinth.com/v2/project/AANobbMI/version*' => Http::response([[
            'id' => 'selected', 'version_number' => '0.6.0', 'loaders' => ['fabric'], 'game_versions' => ['1.21.4'],
            'files' => [['filename' => 'sodium.jar', 'url' => $direct]],
        ]])]);
        $this->bindStubDaemonFileRepository(transformMetadata: static fn (): string => json_encode(InstalledMetadataDocument::empty()->toArray(), JSON_THROW_ON_ERROR));
        $this->configureServerPanelFor(ProjectType::Mod);

        $archive = $this->createMock(InstalledArchiveTransaction::class);
        $archive->expects(self::once())->method('installOrUpdate')->willThrowException(
            new ProjectDownloadFailedException($direct, new ConnectionException('Wings unavailable')),
        );
        $this->app->instance(InstalledArchiveTransaction::class, $archive);

        $mailbox = $this->createPartialMock(NotificationMailbox::class, ['push']);
        $mailbox->expects(self::once())->method('push')->willReturnCallback(static function (array $data) use ($direct): void {
            self::assertSame(trans('pelican-mod-manager::strings.notifications.install_failed'), $data['title']);
            self::assertSame('persistent', $data['duration']);
            $actions = array_column($data['actions'], 'url', 'name');
            self::assertSame(['download_selected_file', 'open_download_source', 'open_files'], array_keys($actions));
            self::assertSame($direct, $actions['download_selected_file']);
            self::assertSame('https://modrinth.com/mod/sodium', $actions['open_download_source']);
            self::assertStringContainsString('files', $actions['open_files']);
        });
        $this->app->instance(NotificationMailbox::class, $mailbox);

        Livewire::test(ModManagerPage::class)->set('activeTab', 'modrinth')->call('loadTable')
            ->callTableAction('install_latest', '0');
    }

    public function test_version_dialog_preserves_curseforge_distribution_restrictions_and_rejects_non_jars(): void
    {
        config(['pelican-mod-manager.latest_minecraft_version' => '1.21.4']);
        $this->fakeAllModManagerSources();
        Http::fake(['api.curseforge.com/v1/mods/225608/files*' => static fn ($request) => Http::response([
            'data' => isset($request['gameVersion']) ? [] : [
                ['id' => 1, 'fileName' => 'restricted.jar', 'gameVersions' => ['1.20.6'], 'downloadUrl' => null],
                ['id' => 2, 'fileName' => 'source.zip', 'gameVersions' => ['1.20.5'], 'downloadUrl' => 'https://example.test/source.zip'],
            ],
        ])]);
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Plugin);

        $page = Livewire::test(ModManagerPage::class)->set('activeTab', 'curseforge')->call('loadTable');
        $page->mountTableAction('versions', '0');
        $html = $page->getMountedActionModalHtml();
        self::assertStringContainsString('1.20.6', $html);
        self::assertStringContainsString(trans('pelican-mod-manager::strings.notifications.download_unavailable_distribution'), $html);
        self::assertStringContainsString(trans('pelican-mod-manager::strings.notifications.download_unavailable_unsupported_file'), $html);
        self::assertSame(2, $this->xpathFor($html)->query('//button[@aria-label="Install" and @disabled]')?->length);
        $manualLinks = $this->xpathFor($html)->query('//a[contains(@href, "curseforge.com/minecraft/bukkit-plugins/") and contains(@href, "/files/")]');
        self::assertSame(2, $manualLinks?->length);
        self::assertStringEndsWith('/files/1', $manualLinks?->item(0)?->attributes?->getNamedItem('href')?->nodeValue ?? '');
        self::assertStringEndsWith('/files/2', $manualLinks?->item(1)?->attributes?->getNamedItem('href')?->nodeValue ?? '');

        $page->unmountAction();
        $page->callTableAction('install_latest', '0');
        $page->assertNotified(Notification::make()
            ->title(trans('pelican-mod-manager::strings.notifications.install_failed'))
            ->body(trans('pelican-mod-manager::strings.version.plugin_not_listed', ['target' => '1.21.4 · Paper']))
            ->warning());
    }

    public function test_spigot_name_search_empty_version_filtered_page_keeps_other_candidate_pages_accessible(): void
    {
        config(['pelican-mod-manager.latest_minecraft_version' => '26.4']);
        Http::fake([
            'api.spiget.org/v2/search/resources/Essentials?*' => static function ($request) {
                $page = (int) $request['page'];

                return Http::response([[
                    'id' => $page === 1 ? 51 : 52,
                    'name' => $page === 1 ? 'Essentials Legacy' : 'Essentials Compatible',
                    'testedVersions' => [$page === 1 ? '26.3' : '26.4'],
                    'downloads' => 500,
                    'file' => ['type' => '.jar'],
                ]], 200, ['X-Total' => '21']);
            },
            'api.spiget.org/v2/search/resources/NoSuchPlugin?*' => Http::response(['error' => 'resource not found'], 404),
        ]);
        $this->fakeAllModManagerSources();
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Plugin);

        $heading = 'No plugins match the Minecraft version on this page.';
        $page = Livewire::test(ModManagerPage::class)
            ->set('activeTab', 'spigot')
            ->call('loadTable')
            ->set('tableSearch', 'Essentials')
            ->call('loadTable')
            ->assertSee($heading)
            ->assertSee('The pagination total counts name matches before version filtering.')
            ->assertDontSee('Essentials Legacy');
        self::assertSame(1, $this->xpathFor($page->html())->query('//button[@rel="next"]')?->length);
        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), '/search/resources/Essentials')
            && (int) $request['page'] === 2);

        $page->call('nextPage', 'page')
            ->call('loadTable')
            ->assertSee('Essentials Compatible')
            ->assertDontSee($heading)
            ->set('tableSearch', 'NoSuchPlugin')
            ->call('loadTable')
            ->assertDontSee($heading);
    }

    public function test_spigot_version_dialog_warns_once_about_project_tests_and_keeps_manual_selection(): void
    {
        config(['pelican-mod-manager.latest_minecraft_version' => '26.3']);
        Http::fake([
            'api.spiget.org/v2/resources/9089/versions*' => Http::response([
                ['id' => 3, 'name' => '3.7.2'],
                ['id' => 2, 'name' => '3.7.1'],
            ]),
            'api.spiget.org/v2/resources/9089?*' => Http::response([
                'id' => 9089, 'name' => 'EssentialsX', 'testedVersions' => ['1.21', '26.2'],
            ]),
        ]);
        $this->fakeAllModManagerSources();
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Plugin);

        $page = Livewire::test(ModManagerPage::class)->set('activeTab', 'spigot')->call('loadTable');
        $page->mountTableAction('versions', 'spigot:9089');
        $html = $page->getMountedActionModalHtml();
        self::assertSame(1, substr_count($html, trans('pelican-mod-manager::strings.version.spigot_not_tested', ['minecraft' => '26.3'])));
        self::assertStringNotContainsString('compatibility is unverified', $html);
        self::assertSame(2, $this->xpathFor($html)->query('//button[@aria-label="Install" and not(@disabled)]')?->length);
    }

    public function test_non_modrinth_mod_manager_providers_preserve_external_links_and_layout_in_tile_view(): void
    {
        $this->fakeAllModManagerSources();
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Plugin);
        session()->put(CatalogTileColumns::SESSION_KEY, CatalogTileColumns::VIEW_PANEL);

        $cases = [
            'curseforge' => ['https://www.curseforge.com/minecraft/bukkit-plugins/worldedit', 'sk89q'],
            'hangar' => ['https://hangar.papermc.io/PaperMC/ViaVersion', 'PaperMC'],
            'spigot' => ['https://www.spigotmc.org/resources/9089/', 'EssentialsX'],
        ];

        $component = Livewire::test(ModManagerPage::class);

        foreach ($cases as $tab => [$expectedUrl, $expectedAuthor]) {
            $component->set('activeTab', $tab)->call('loadTable');
            $tileHtml = $component->html();

            self::assertStringContainsString('fi-ta-content-grid', $tileHtml, "Provider {$tab} should render tile grid");
            self::assertStringContainsString('href="'.$expectedUrl.'"', $tileHtml, "Provider {$tab} missing external recordUrl");
            self::assertStringContainsString($expectedAuthor, $tileHtml, "Provider {$tab} missing author text");
            self::assertStringNotContainsString('modrinth.com/user/', $tileHtml);
            $this->assertNoNestedAnchors($tileHtml);

            $xpath = $this->xpathFor($tileHtml);
            self::assertSame(
                1,
                $xpath->query('//button[@data-mmr-view-toggle and @*[name()="wire:click"]="toggleCatalogView"]')?->length,
                "Provider {$tab} should render a working switch back to list even without filters",
            );
            self::assertSame(
                1,
                $xpath->query('//a[contains(concat(" ", normalize-space(@class), " "), " fi-ta-record-content ")]')?->length,
                "Provider {$tab} should render exactly one card anchor",
            );
        }
    }

    public function test_catalog_toggle_remains_available_when_filament_skips_the_trigger_group(): void
    {
        $this->fakeAllModManagerSources();
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Plugin);

        Table::configureUsing(
            static fn (Table $table): Table => $table->columnManager(false),
            function (): void {
                $page = Livewire::test(ModManagerPage::class)->set('activeTab', 'spigot')->call('loadTable');
                foreach ([CatalogTileColumns::VIEW_LIST, CatalogTileColumns::VIEW_PANEL] as $view) {
                    $page->assertSet('catalogView', $view);
                    $instance = $page->instance();
                    assert($instance instanceof ModManagerPage);
                    self::assertFalse($instance->getTable()->hasColumnManager());
                    self::assertFalse($instance->getTable()->isFilterable());
                    self::assertSame(1, $this->xpathFor($page->html())->query('//button[@data-mmr-view-toggle]')?->length);
                    $page->call('toggleCatalogView');
                }
            },
        );
    }

    #[TestWith([InstalledOperationManager::OPERATION_BULK_UPDATE, InstalledOperationLease::OPERATION_BULK_UPDATE])]
    #[TestWith([InstalledOperationManager::OPERATION_MODPACK, InstalledOperationLease::OPERATION_MODPACK])]
    public function test_installed_render_keeps_active_operation_ahead_of_completed_scan(string $operation, string $leaseOperation): void
    {
        $this->freezeTime();
        $this->fakeCatalogSources();
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Mod);
        $server = Filament::getTenant();
        assert($server instanceof Server);
        $service = app(InstalledProjectService::class);
        $fingerprint = $service->probeDirectory($server, app(DaemonFileRepository::class), ProjectType::Mod);
        $scan = InstalledScanResult::success([], 0, directoryFingerprint: $fingerprint);
        cache()->put($service->getHashScanCacheKey($server, ProjectType::Mod), $scan->toCachePayload(), 3600);

        $operations = app(InstalledOperationManager::class);
        $operations->complete($server, ProjectType::Mod, InstalledOperationManager::OPERATION_SCAN, ['background' => true]);
        self::assertNotNull(app(InstalledOperationLease::class)->tryAcquire($server->id, ProjectType::Mod, $leaseOperation));
        $operations->start($server, ProjectType::Mod, $operation);

        Livewire::test(ModManagerPage::class)
            ->set('activeTab', 'installed')
            ->call('loadTable')
            ->assertSet('installedOperation.operation', $operation)
            ->assertSet('pollInstalledOperations', true);
    }

    public function test_bulk_update_progress_is_not_hidden_by_queued_automatic_scan(): void
    {
        $this->freezeTime();
        $this->fakeCatalogSources();
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Mod);
        $server = Filament::getTenant();
        assert($server instanceof Server);
        $operations = app(InstalledOperationManager::class);
        $type = ProjectType::Mod;

        self::assertTrue($operations->dispatchScan($server, $type, actorUserId: 7, background: true)['dispatched']);
        // Seed a bulk lease independently so this also catches a UI-only regression.
        $bulkToken = app(InstalledOperationLease::class)->tryAcquire($server->id, $type, InstalledOperationLease::OPERATION_BULK_UPDATE);
        self::assertNotNull($bulkToken);
        $operations->start($server, $type, InstalledOperationManager::OPERATION_BULK_UPDATE);

        $page = Livewire::test(ModManagerPage::class)->set('activeTab', 'installed')->call('loadTable')
            ->assertSet('installedOperation.operation', InstalledOperationManager::OPERATION_BULK_UPDATE);
        $operations->complete($server, $type, InstalledOperationManager::OPERATION_BULK_UPDATE, leaseToken: $bulkToken);
        $page->call('pollInstalledOperation')
            ->assertSet('installedOperation.operation', InstalledOperationManager::OPERATION_SCAN);
    }

    public function test_acknowledged_initial_scan_failure_stops_the_busy_spinner_for_both_tabs(): void
    {
        $this->freezeTime();
        $this->fakeCatalogSources();
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Mod);
        $server = Filament::getTenant();
        assert($server instanceof Server);

        $page = Livewire::test(ModManagerPage::class)->set('activeTab', 'installed');
        $page->assertSet('pollInstalledOperations', true);
        $operations = app(InstalledOperationManager::class);
        $runner = app(PluginBackgroundRunner::class);
        $token = $runner->spawned[0]['payload']['dispatch_token'];
        $claim = $operations->claimQueuedScan($server->id, ProjectType::Mod, $token);
        self::assertSame('claimed', $claim['status']);
        $operation = InstalledOperationManager::OPERATION_SCAN;
        $operations->fail($server, ProjectType::Mod, $operation, 'metadata_unavailable', leaseToken: $claim['lease_token']);
        $operations->releasePendingDispatch($server->id, ProjectType::Mod, $operation, $token);

        $heading = trans('pelican-mod-manager::strings.table.empty.installed_error_heading');
        $page->call('pollInstalledOperation')
            ->assertSet('pollInstalledOperations', false)
            ->assertSee($heading);
        $secondTab = Livewire::test(ModManagerPage::class)->set('activeTab', 'installed')
            ->assertSet('pollInstalledOperations', false)
            ->assertSee($heading);

        $this->travel(InstalledOperationManager::AUTOMATIC_SCAN_INTERVAL_SECONDS + 1)->seconds();
        $secondTab->call('pollInstalledChanges')
            ->assertSet('pollInstalledOperations', true)
            ->assertDontSee($heading);
    }

    public function test_installed_search_treats_zero_as_a_nonempty_query(): void
    {
        $this->fakeCatalogSources();
        $this->bindStubDaemonFileRepository(
            includeInstalledMetadata: true,
            transformMetadata: static fn (string $json): string => str_replace('"sodium-cf"', '"lithium0"', $json),
        );
        $this->configureServerPanelFor(ProjectType::Mod);
        $server = Filament::getTenant();
        assert($server instanceof Server);
        $service = app(InstalledProjectService::class);
        $fingerprint = $service->probeDirectory($server, app(DaemonFileRepository::class), ProjectType::Mod);
        $scan = InstalledScanResult::success(['local0.jar', 'unmatched.jar'], 4, directoryFingerprint: $fingerprint);
        cache()->put($service->getHashScanCacheKey($server, ProjectType::Mod), $scan->toCachePayload(), 3600);

        Livewire::test(ModManagerPage::class)->set('activeTab', 'installed')->call('loadTable')
            ->assertSee('Sodium')->assertSee('Lithium')->assertSee('unmatched.jar')
            ->set('tableSearch', '0')->call('loadTable')
            ->assertSee('Lithium')->assertSee('local0.jar')->assertDontSee('Sodium')->assertDontSee('unmatched.jar')
            ->set('tableSearch', '')->call('loadTable')
            ->assertSee('Sodium')->assertSee('unmatched.jar');
    }

    public function test_idle_installed_poll_rechecks_versions_only_after_the_latest_cache_lifetime(): void
    {
        $this->freezeTime();
        $this->fakeCatalogSources();
        $this->bindStubDaemonFileRepository(includeInstalledMetadata: true);
        $this->configureServerPanelFor(ProjectType::Mod);
        $server = Filament::getTenant();
        assert($server instanceof Server);
        $service = app(InstalledProjectService::class);
        $fingerprint = $service->probeDirectory($server, app(DaemonFileRepository::class), ProjectType::Mod);
        $scan = InstalledScanResult::success([], 2, directoryFingerprint: $fingerprint);
        cache()->put($service->getHashScanCacheKey($server, ProjectType::Mod), $scan->toCachePayload(), 3600);

        app(ModrinthSource::class)->primeProjects(['AANobbMI' => ['title' => 'Sodium', 'slug' => 'sodium']]);
        app(CurseForgeSource::class)->primeProjects(['394468' => ['title' => 'Lithium', 'slug' => 'lithium']]);
        $versions = $this->createMock(VersionLookupCoordinator::class);
        $versions->expects(self::never())->method('lookupInstalled');
        $peeks = 0;
        $versions->method('peekInstalled')->willReturnCallback(static function () use (&$peeks) {
            $peeks++;

            return new LatestVersionLookupResult(versionsByKey: [
                'modrinth:AANobbMI' => [
                    'id' => $peeks === 1 ? 'v1' : 'new-release', 'version_number' => $peeks === 1 ? '0.6.0' : '0.7.0',
                    'files' => [['filename' => 'sodium.jar', 'url' => 'https://example.test/sodium.jar']],
                ],
            ]);
        });
        $this->app->instance(VersionLookupCoordinator::class, $versions);

        $page = Livewire::test(ModManagerPage::class)->set('activeTab', 'installed');
        $page->assertSet('pollInstalledOperations', false)->assertSet('pollEnrichment', false);
        self::assertSame(1, $peeks);
        $this->travel(CacheProfile::InstalledLatest->freshTtlSeconds() - 1)->seconds();
        $page->call('pollInstalledChanges');
        self::assertSame(1, $peeks);

        $this->travel(1)->second();
        $page->call('pollInstalledChanges');
        self::assertSame(2, $peeks);
        self::assertStringContainsString('data-mmr-swr-row-action="update"', $page->html());
        $page->assertDontSee('0.6.0 → 0.7.0');
    }

    public function test_passive_installed_poll_refreshes_metadata_when_file_observation_is_unchanged(): void
    {
        $this->freezeTime();
        $this->fakeCatalogSources();
        $this->bindStubDaemonFileRepository(includeInstalledMetadata: true);
        $this->configureServerPanelFor(ProjectType::Mod);
        $server = Filament::getTenant();
        assert($server instanceof Server);
        $service = app(InstalledProjectService::class);
        $fingerprint = $service->probeDirectory($server, app(DaemonFileRepository::class), ProjectType::Mod);
        $scan = InstalledScanResult::success([], 2, directoryFingerprint: $fingerprint);
        $scanKey = $service->getHashScanCacheKey($server, ProjectType::Mod);
        cache()->put($scanKey, $scan->toCachePayload(), 3600);

        app(ModrinthSource::class)->primeProjects(['AANobbMI' => ['title' => 'Sodium', 'slug' => 'sodium']]);
        app(CurseForgeSource::class)->primeProjects(['394468' => ['title' => 'Lithium', 'slug' => 'lithium']]);
        $versions = $this->createStub(VersionLookupCoordinator::class);
        $versions->method('peekInstalled')->willReturn(new LatestVersionLookupResult(versionsByKey: [
            'modrinth:AANobbMI' => [
                'id' => 'new-release', 'version_number' => '0.7.0',
                'files' => [['filename' => 'sodium.jar', 'url' => 'https://example.test/sodium.jar']],
            ],
        ]));
        $this->app->instance(VersionLookupCoordinator::class, $versions);

        $page = Livewire::test(ModManagerPage::class)->set('activeTab', 'installed')
            ->assertSet('pollInstalledOperations', false);
        self::assertStringContainsString('data-mmr-swr-row-action="update"', $page->html());

        $prefix = "installed_metadata_display:v2:{$server->id}:mod:";
        $metadata = cache()->get($prefix.CacheVersion::hydration($server));
        self::assertIsArray($metadata);
        $old = null;
        foreach ($metadata as &$row) {
            if ($row['project_id'] === 'AANobbMI') {
                $old = $row['version_id'];
                $row['version_id'] = 'new-release';
                $row['version_number'] = '0.7.0';
            }
        }
        unset($row);
        self::assertSame('v1', $old);
        CacheVersion::bumpHydration($server);
        cache()->put($prefix.CacheVersion::hydration($server), $metadata, 3600);

        $page->call('pollInstalledChanges')->assertSet('pollInstalledOperations', false);
        self::assertStringNotContainsString('data-mmr-swr-row-action="update"', $page->html());
        self::assertSame($scan->toCachePayload(), cache()->get($scanKey));
        self::assertNotContains(BackgroundJob::SCAN, array_column(app(PluginBackgroundRunner::class)->spawned, 'type'));
    }

    #[TestWith([null])]
    #[TestWith(['get'])]
    #[TestWith(['put'])]
    public function test_resource_pack_poll_renders_a_read_failure_and_recovery_of_the_same_pack(?string $displayCacheFailure): void
    {
        $this->freezeTime();
        $stopCacheFailure = $this->failDisplayCache('installed_metadata_display:v3:', $displayCacheFailure);

        $this->fakeCatalogSources();
        $this->configureServerPanelFor(ProjectType::ResourcePack);
        $server = Filament::getTenant();
        assert($server instanceof Server);
        $repo = $this->createStub(DaemonFileRepository::class);
        $repo->method('setServer')->willReturnSelf();
        $url = 'https://example.test/pack.zip';
        $sha1 = str_repeat('a', 40);
        $metadata = json_encode([
            'schema_version' => 1, 'source' => 'modrinth', 'project_id' => 'AANobbMI', 'project_slug' => 'sodium',
            'project_title' => 'Sodium', 'version_id' => 'v1', 'version_number' => '1',
            'filename' => 'pack.zip', 'url' => $url, 'sha1' => $sha1,
            'installed_at' => '2026-07-01T00:00:00Z',
        ], JSON_THROW_ON_ERROR);
        $unavailablePath = null;
        $propertiesMissing = false;
        $repo->method('getContent')->willReturnCallback(static function (string $path) use (&$unavailablePath, &$propertiesMissing, $metadata, $url, $sha1): string {
            if ($path === $unavailablePath) {
                throw new \RuntimeException('Fixture Wings timeout');
            }

            if ($propertiesMissing && $path === 'server.properties') {
                throw new FileNotFoundException('Fixture server.properties missing');
            }

            return match ($path) {
                ResourcePackService::METADATA_FILENAME => $metadata,
                'server.properties' => "resource-pack=$url\nresource-pack-sha1=$sha1\n",
                default => '',
            };
        });
        $this->app->instance(DaemonFileRepository::class, $repo);

        $page = Livewire::test(MinecraftResourcePackPage::class)->set('activeTab', 'installed')->call('loadTable');
        $heading = trans('pelican-mod-manager::strings.table.empty.installed_error_heading');
        $page->assertSet('installedScanDataReady', true)->assertSee('Sodium')->assertDontSee($heading);
        if ($displayCacheFailure !== null) {
            self::assertGreaterThan(0, $stopCacheFailure());
        }

        foreach ([ResourcePackService::METADATA_FILENAME, 'server.properties'] as $unavailablePath) {
            $this->travel(InstalledOperationManager::DIRECTORY_PROBE_INTERVAL_SECONDS + 1)->seconds();
            $page->call('pollInstalledChanges')->assertSet('installedScanDataReady', false)->assertSee($heading);
        }

        $unavailablePath = null;
        $propertiesMissing = true;
        $page->call('pollInstalledChanges')
            ->assertSet('installedScanDataReady', true)->assertDontSee('Sodium')->assertDontSee($heading);

        $propertiesMissing = false;
        $this->travel(InstalledOperationManager::DIRECTORY_PROBE_INTERVAL_SECONDS + 1)->seconds();
        $page->call('pollInstalledChanges')->assertSet('installedScanDataReady', true)->assertSee('Sodium')->assertDontSee($heading);
    }

    #[TestWith(['get'])]
    #[TestWith(['put'])]
    public function test_installed_archives_stay_visible_when_their_display_cache_fails(string $operation): void
    {
        $stopCacheFailure = $this->failDisplayCache('installed_metadata_display:v2:', $operation);
        $this->fakeCatalogSources();
        $this->bindStubDaemonFileRepository(includeInstalledMetadata: true);
        $this->configureServerPanelFor(ProjectType::Mod);
        $server = Filament::getTenant();
        assert($server instanceof Server);
        $service = app(InstalledProjectService::class);
        $fingerprint = $service->probeDirectory($server, app(DaemonFileRepository::class), ProjectType::Mod);
        $scan = InstalledScanResult::success([], 2, directoryFingerprint: $fingerprint);
        cache()->put($service->getHashScanCacheKey($server, ProjectType::Mod), $scan->toCachePayload(), 3600);

        Livewire::test(ModManagerPage::class)->set('activeTab', 'installed')->call('loadTable')
            ->assertSet('pollInstalledOperations', false)->assertSee('Sodium')
            ->assertDontSee(trans('pelican-mod-manager::strings.table.empty.installed_error_heading'));
        self::assertGreaterThan(0, $stopCacheFailure());
        self::assertNotContains(BackgroundJob::SCAN, array_column(app(PluginBackgroundRunner::class)->spawned, 'type'));
    }

    /** @return \Closure(): int Disable the injected failure and return its hit count. */
    private function failDisplayCache(string $prefix, ?string $operation): \Closure
    {
        $store = new class($prefix, $operation) extends ArrayStore
        {
            public function __construct(private readonly string $prefix, public ?string $failure)
            {
                parent::__construct();
            }

            public int $failures = 0;

            public function get($key)
            {
                $this->failDisplayOperation($key, 'get');

                return parent::get($key);
            }

            public function put($key, $value, $seconds)
            {
                $this->failDisplayOperation($key, 'put');

                return parent::put($key, $value, $seconds);
            }

            private function failDisplayOperation(string $key, string $operation): void
            {
                if ($this->failure === $operation && str_starts_with($key, $this->prefix)) {
                    $this->failures++;

                    throw new \RuntimeException('Fixture display cache failure');
                }
            }
        };
        Cache::extend('installed-display-fixture', static fn () => new Repository($store));
        config(['cache.stores.array.driver' => 'installed-display-fixture']);
        Cache::forgetDriver('array');

        return static function () use ($store): int {
            $store->failure = null;

            return $store->failures;
        };
    }

    #[TestWith(['another-release'])]
    #[TestWith(['new-release'])]
    public function test_installed_update_becomes_visible_while_another_provider_is_still_checking(string $changedVersionId): void
    {
        $this->fakeCatalogSources();
        $this->bindStubDaemonFileRepository(includeInstalledMetadata: true);
        $this->configureServerPanelFor(ProjectType::Mod);
        $versions = $this->createMock(VersionLookupCoordinator::class);
        $versions->expects(self::never())->method('lookupInstalled');
        $result = new LatestVersionLookupResult(pendingKeys: ['modrinth:AANobbMI', 'curseforge:394468']);
        $versions->method('peekInstalled')->willReturnCallback(static function () use (&$result) {
            return $result;
        });
        $this->app->instance(VersionLookupCoordinator::class, $versions);

        $page = Livewire::test(ModManagerPage::class)->set('activeTab', 'installed');
        $page->assertSet('pollEnrichment', true);
        $signature = $page->get('installedEnrichmentSignature');

        $result = new LatestVersionLookupResult(versionsByKey: [
            'modrinth:AANobbMI' => [
                'id' => 'new-release', 'version_number' => '0.7.0',
                'files' => [['filename' => 'sodium.jar', 'url' => 'https://example.test/sodium.jar']],
            ],
        ], pendingKeys: ['curseforge:394468']);
        $page->call('pollEnrichment');
        self::assertNotSame($signature, $page->get('installedEnrichmentSignature'));
        $page->assertSet('pollEnrichment', true);
        self::assertStringContainsString('data-mmr-swr-row-action="update"', $page->html());
        $page->assertDontSee('0.6.0 → 0.7.0');
        $page->mountTableAction('update', '0')->assertSet('mountedActions.0.name', 'update');
        self::assertNotNull($page->get('updateReview'));
        $result = new LatestVersionLookupResult(versionsByKey: [
            'modrinth:AANobbMI' => [
                'id' => $changedVersionId, 'version_number' => '0.8.0',
                'files' => [['filename' => 'other.jar', 'url' => 'https://example.test/other.jar']],
            ],
        ]);
        $page->callMountedTableAction()->assertNotified(trans('pelican-mod-manager::strings.notifications.update_changed'));

        $result = new LatestVersionLookupResult(
            unresolvedKeys: ['modrinth:AANobbMI'],
            failuresByKey: ['curseforge:394468' => 'private error detail'],
        );
        $page->call('pollEnrichment');
        self::assertStringNotContainsString('data-mmr-swr-row-action="update"', $page->html());
        $page->assertSee(trans('pelican-mod-manager::strings.badges.update_unresolved'))
            ->assertSee(trans('pelican-mod-manager::strings.badges.update_failed'))
            ->assertDontSee('private error detail');
    }

    public function test_mod_manager_page_mounted_in_panel_view_and_tab_switches_preserve_columns_without_session_poisoning(): void
    {
        $this->fakeCatalogSources();
        $this->bindStubDaemonFileRepository(includeInstalledMetadata: true);
        $this->configureServerPanelFor(ProjectType::Mod);

        // (a) Mount directly in 'panel' view -> toggle to 'list' recovers all toggleable columns.
        session()->flush();
        session()->put(CatalogTileColumns::SESSION_KEY, CatalogTileColumns::VIEW_PANEL);

        $panelPage = Livewire::test(ModManagerPage::class)->call('loadTable');
        self::assertSame(CatalogTileColumns::VIEW_PANEL, $panelPage->get('catalogView'));
        self::assertSame([], $panelPage->get('tableColumns'));
        self::assertStringContainsString('fi-ta-content-grid', $panelPage->html());

        $panelPage->call('toggleCatalogView');
        self::assertSame(CatalogTileColumns::VIEW_LIST, $panelPage->get('catalogView'));
        $panelPageInstance = $panelPage->instance();
        assert($panelPageInstance instanceof ModManagerPage);
        self::assertSame(['icon_url', 'title', 'author', 'downloads', 'date_modified'], array_keys($panelPageInstance->getTable()->getVisibleColumns()));
        $recoveredHtml = $panelPage->html();
        self::assertStringContainsString('data-mmr-swr-cell="author"', $recoveredHtml);
        self::assertStringContainsString('data-mmr-swr-cell="downloads"', $recoveredHtml);
        self::assertStringContainsString('data-mmr-swr-cell="date_modified"', $recoveredHtml);
        self::assertStringContainsString('ATMTeam', $recoveredHtml);

        // (b) Mount directly in 'panel' view -> switch Catalog -> Installed -> Catalog -> toggle 'list'.
        session()->flush();
        session()->put(CatalogTileColumns::SESSION_KEY, CatalogTileColumns::VIEW_PANEL);

        $tabSwitchPage = Livewire::test(ModManagerPage::class)->call('loadTable');
        self::assertStringContainsString('fi-ta-content-grid', $tabSwitchPage->html());

        $tabSwitchPage->set('activeTab', 'installed');
        $installedInstance = $tabSwitchPage->instance();
        assert($installedInstance instanceof ModManagerPage);
        self::assertFalse($installedInstance->getTable()->hasColumnsLayout());
        self::assertSame(['icon_url', 'title', 'source', 'author', 'downloads', 'date_modified'], array_keys($installedInstance->getTable()->getVisibleColumns()));
        self::assertNotSame([], session()->get($installedInstance->getTableColumnsSessionKey()));

        $installedHtml = $tabSwitchPage->html();
        self::assertStringContainsString('fi-ta-table', $installedHtml);
        self::assertStringNotContainsString('fi-ta-content-grid', $installedHtml);
        self::assertStringNotContainsString('fi-ta-table-loading-ctn', $installedHtml);
        self::assertStringNotContainsString('data-mmr-view-toggle', $installedHtml);
        self::assertStringContainsString('data-mmr-swr-cell="source"', $installedHtml);
        self::assertStringContainsString('data-mmr-swr-cell="author"', $installedHtml);
        self::assertStringContainsString('data-mmr-swr-cell="downloads"', $installedHtml);
        self::assertStringContainsString('data-mmr-swr-cell="date_modified"', $installedHtml);

        // Switch back to Modrinth catalog tab (still tile view) then toggle to list view.
        $tabSwitchPage->set('activeTab', 'modrinth')->call('loadTable');
        self::assertStringContainsString('fi-ta-content-grid', $tabSwitchPage->html());
        $tabSwitchPage->call('toggleCatalogView');
        $afterReturnInstance = $tabSwitchPage->instance();
        assert($afterReturnInstance instanceof ModManagerPage);
        self::assertSame(['icon_url', 'title', 'author', 'downloads', 'date_modified'], array_keys($afterReturnInstance->getTable()->getVisibleColumns()));

        // (c) Bug B2: customize list columns -> switch to panel -> apply/reset in panel -> switch to Installed & back -> toggle list preserves customization!
        session()->flush();
        $customPage = Livewire::test(ModManagerPage::class)->call('loadTable');
        $tableColumns = $customPage->get('tableColumns');
        self::assertIsArray($tableColumns);
        $customized = array_map(static function (mixed $col): mixed {
            if (is_array($col) && ($col['name'] ?? null) === 'downloads') {
                $col['isToggled'] = false;
            }

            return $col;
        }, $tableColumns);
        $customPage->call('applyTableColumnManager', $customized);

        $customPage->call('toggleCatalogView');
        self::assertSame(CatalogTileColumns::VIEW_PANEL, $customPage->get('catalogView'));
        $customPage->call('applyTableColumnManager');
        $customPage->call('resetTableColumnManager');

        $customPage->set('activeTab', 'installed')->call('loadTable');
        $customPage->set('activeTab', 'modrinth')->call('loadTable');
        $customPage->call('toggleCatalogView');

        $finalInstance = $customPage->instance();
        assert($finalInstance instanceof ModManagerPage);
        self::assertSame(['icon_url', 'title', 'author', 'date_modified'], array_keys($finalInstance->getTable()->getVisibleColumns()));
        self::assertStringNotContainsString('data-mmr-swr-cell="downloads"', $customPage->html());
    }

    public function test_tile_date_modified_suppresses_calendar_icon_on_unparseable_dates_and_preserves_tooltip_on_valid_dates(): void
    {
        $validIso = '2026-10-01T12:00:00Z';

        Http::fake([
            'api.modrinth.com/v2/tag/game_version' => Http::response([
                ['version' => '1.21.1', 'version_type' => 'release'],
            ]),
            'api.modrinth.com/v2/tag/category' => Http::response([]),
            'api.modrinth.com/v2/tag/loader' => Http::response([]),
            'api.modrinth.com/v2/search*' => static function ($request) use ($validIso) {
                $url = $request->url();
                $isBadDate = str_contains($url, 'bad-date');

                return Http::response([
                    'hits' => [[
                        'project_id' => $isBadDate ? 'badDate1' : 'goodDate1',
                        'slug' => $isBadDate ? 'bad-date-project' : 'good-date-project',
                        'title' => $isBadDate ? 'Bad Date Project' : 'Good Date Project',
                        'description' => 'Date formatting regression check.',
                        'icon_url' => null,
                        'author' => 'robotkoer',
                        'downloads' => $isBadDate ? 0 : 1234567,
                        'date_modified' => $isBadDate ? 'not-a-real-date' : $validIso,
                        'versions' => ['1.21.1'],
                        'categories' => ['fabric'],
                    ]],
                    'total_hits' => 1,
                ]);
            },
        ]);

        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Mod);
        session()->put(CatalogTileColumns::SESSION_KEY, CatalogTileColumns::VIEW_PANEL);

        $badDatePage = Livewire::test(ModManagerPage::class)
            ->set('activeTab', 'modrinth')
            ->set('tableSearch', 'bad-date')
            ->call('loadTable');
        $this->assertBottomMetadataDomStructure($badDatePage->html(), 'robotkoer', '0', expectDateIcon: false);

        $goodDatePage = Livewire::test(ModManagerPage::class)
            ->set('activeTab', 'modrinth')
            ->set('tableSearch', 'good-date')
            ->call('loadTable');
        $goodPageInstance = $goodDatePage->instance();
        assert($goodPageInstance instanceof ModManagerPage);
        $expectedPageTooltip = Carbon::parse($validIso, 'UTC')->format(
            $goodPageInstance->getTable()->getDefaultDateTimeDisplayFormat(),
        );
        self::assertStringContainsString('2026', $expectedPageTooltip);
        self::assertStringContainsString('12:00:00', $expectedPageTooltip);
        $this->assertBottomMetadataDomStructure(
            $goodDatePage->html(),
            'robotkoer',
            '1,234,567',
            expectDateIcon: true,
            expectedDateTooltip: $expectedPageTooltip,
        );
    }

    public function test_modpack_catalog_table_mounted_in_panel_view_preserves_toggleable_columns_and_custom_toggles(): void
    {
        $this->fakeModrinthAndModpackCatalogs();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        foreach ([ModpackCatalogTable::MODE_CREATE, ModpackCatalogTable::MODE_SERVER] as $mode) {
            session()->flush();
            session()->put(CatalogTileColumns::SESSION_KEY, CatalogTileColumns::VIEW_PANEL);

            $component = Livewire::test(ModpackCatalogTable::class, [
                'mode' => $mode,
                'provider' => ModpackProvider::Modrinth->value,
                'query' => 'optimized',
                'serverId' => $mode === ModpackCatalogTable::MODE_SERVER ? 10 : null,
                'targetStatePath' => 'data.mm_project',
            ]);

            self::assertSame(CatalogTileColumns::VIEW_PANEL, $component->get('catalogView'));
            self::assertSame([], $component->get('tableColumns'));
            self::assertStringContainsString('fi-ta-content-grid', $component->html());

            // Toggling from panel -> list re-initializes HasColumnManager so default-visible toggleable columns appear.
            $component->call('toggleCatalogView');
            self::assertSame(CatalogTileColumns::VIEW_LIST, $component->get('catalogView'));

            $instance = $component->instance();
            assert($instance instanceof ModpackCatalogTable);
            $visibleNames = array_keys($instance->getTable()->getVisibleColumns());
            self::assertSame(['icon_url', 'title', 'minecraft_versions', 'loaders', 'downloads'], $visibleNames);

            $listHtml = $component->html();
            self::assertStringContainsString('1.21.1, 1.20.4 (+1)', $listHtml);
            self::assertStringContainsString('Fabric', $listHtml);
            self::assertStringContainsString('1,234,567', $listHtml);

            // Default-hidden toggleable columns (author, date_modified) exist in tableColumns state and can be toggled on.
            $tableColumns = $component->get('tableColumns');
            self::assertIsArray($tableColumns);
            $byName = [];
            foreach ($tableColumns as $col) {
                if (is_array($col) && is_string($col['name'] ?? null)) {
                    $byName[$col['name']] = $col;
                }
            }
            self::assertArrayHasKey('author', $byName);
            self::assertArrayHasKey('date_modified', $byName);
            self::assertTrue((bool) ($byName['author']['isToggleable'] ?? false));
            self::assertFalse((bool) ($byName['author']['isToggled'] ?? true));
            self::assertTrue((bool) ($byName['author']['isToggledHiddenByDefault'] ?? false));

            // Customize column toggles: enable 'author', disable 'downloads'.
            $customized = array_map(static function (mixed $col): mixed {
                if (!is_array($col)) {
                    return $col;
                }
                if (($col['name'] ?? null) === 'author') {
                    $col['isToggled'] = true;
                }
                if (($col['name'] ?? null) === 'downloads') {
                    $col['isToggled'] = false;
                }

                return $col;
            }, $tableColumns);

            $component->call('applyTableColumnManager', $customized);
            $customListHtml = $component->html();
            self::assertStringContainsString('robotkoer', $customListHtml);
            self::assertStringNotContainsString('1,234,567', $customListHtml);

            // Bug B2 guard: toggling to panel and invoking apply/reset column manager in tile view MUST NOT wipe custom toggles or poison session.
            $component->call('toggleCatalogView');
            self::assertSame(CatalogTileColumns::VIEW_PANEL, $component->get('catalogView'));
            $component->call('applyTableColumnManager');
            $component->call('resetTableColumnManager');
            self::assertNotEmpty($component->get('tableColumns'));
            $sessionKey = $instance->getTableColumnsSessionKey();
            self::assertNotSame([], session()->get($sessionKey));

            // Returning to list preserves the exact customized columns (author visible, downloads hidden).
            $component->call('toggleCatalogView');
            self::assertSame(CatalogTileColumns::VIEW_LIST, $component->get('catalogView'));
            $restoredInstance = $component->instance();
            assert($restoredInstance instanceof ModpackCatalogTable);
            self::assertSame(['icon_url', 'title', 'minecraft_versions', 'loaders', 'author'], array_keys($restoredInstance->getTable()->getVisibleColumns()));
        }
    }

    public function test_modpack_catalog_tiles_omit_author_links_and_preserve_project_links_and_toolbar_toggle_across_modes_and_providers(): void
    {
        $this->fakeModrinthAndModpackCatalogs();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        session()->put(CatalogTileColumns::SESSION_KEY, CatalogTileColumns::VIEW_PANEL);

        $cases = [
            [ModpackCatalogTable::MODE_CREATE, ModpackProvider::Modrinth->value, 'optimized', 'https://modrinth.com/modpack/fabulously-optimized', 2],
            [ModpackCatalogTable::MODE_SERVER, ModpackProvider::Modrinth->value, 'optimized', 'https://modrinth.com/modpack/fabulously-optimized', 2],
            [ModpackCatalogTable::MODE_CREATE, ModpackProvider::CurseForge->value, 'All the Mods', 'https://www.curseforge.com/minecraft/modpacks/all-the-mods-10', 1],
            [ModpackCatalogTable::MODE_SERVER, ModpackProvider::CurseForge->value, 'All the Mods', 'https://www.curseforge.com/minecraft/modpacks/all-the-mods-10', 1],
            [ModpackCatalogTable::MODE_CREATE, ModpackProvider::Ftb->value, 'Direwolf', 'https://www.feed-the-beast.com/modpacks/126-ftb-direwolf20', 1],
            [ModpackCatalogTable::MODE_SERVER, ModpackProvider::Ftb->value, 'Direwolf', 'https://www.feed-the-beast.com/modpacks/126-ftb-direwolf20', 1],
            [ModpackCatalogTable::MODE_CREATE, ModpackProvider::Technic->value, 'Tekkit', 'https://www.technicpack.net/modpack/tekkit-2', 1],
            [ModpackCatalogTable::MODE_CREATE, ModpackProvider::Atlauncher->value, 'SevTech', 'https://atlauncher.com/pack/SevTechAges', 1],
        ];

        foreach ($cases as [$mode, $provider, $query, $expectedUrl, $expectedCards]) {
            $component = Livewire::test(ModpackCatalogTable::class, [
                'mode' => $mode,
                'provider' => $provider,
                'query' => $query,
                'serverId' => $mode === ModpackCatalogTable::MODE_SERVER ? 10 : null,
                'targetStatePath' => 'data.mm_project',
            ]);

            $tileHtml = $component->html();
            self::assertStringContainsString('fi-ta-content-grid', $tileHtml, "{$mode}/{$provider} should render tile grid");
            self::assertStringContainsString('data-mmr-view-toggle', $tileHtml, "{$mode}/{$provider} must keep toolbar view-toggle visible even without filters");
            self::assertStringContainsString('href="'.$expectedUrl.'"', $tileHtml, "{$mode}/{$provider} missing external recordUrl");
            self::assertStringNotContainsString('modrinth.com/user/', $tileHtml);
            $this->assertNoNestedAnchors($tileHtml);

            $xpath = $this->xpathFor($tileHtml);
            self::assertSame(
                $expectedCards,
                $xpath->query('//a[contains(concat(" ", normalize-space(@class), " "), " fi-ta-record-content ")]')?->length,
                "{$mode}/{$provider} card anchor count mismatch",
            );
        }
    }

    public function test_modpack_modal_toggle_syncs_parent_mod_manager_page_both_directions_and_preserves_installed_list(): void
    {
        $this->fakeModrinthAndModpackCatalogs();
        $this->bindStubDaemonFileRepository(includeInstalledMetadata: true);
        $this->configureServerPanelFor(ProjectType::Mod);

        // Direction 1: parent in 'list' -> modal ModpackCatalogTable toggles to 'panel' -> event syncs parent to 'panel'.
        session()->flush();
        $parent = Livewire::test(ModManagerPage::class)->call('loadTable');
        self::assertSame(CatalogTileColumns::VIEW_LIST, $parent->get('catalogView'));
        self::assertStringContainsString('fi-ta-table', $parent->html());

        $modal = Livewire::test(ModpackCatalogTable::class, [
            'mode' => ModpackCatalogTable::MODE_SERVER,
            'provider' => ModpackProvider::Modrinth->value,
            'query' => 'optimized',
            'serverId' => 10,
            'targetStatePath' => 'mountedActions.0.data.project',
        ]);
        $modal->call('toggleCatalogView')
            ->assertDispatched(CatalogTileColumns::VIEW_CHANGED_EVENT, view: CatalogTileColumns::VIEW_PANEL);
        self::assertSame(CatalogTileColumns::VIEW_PANEL, session()->get(CatalogTileColumns::SESSION_KEY));

        $parent->dispatch(CatalogTileColumns::VIEW_CHANGED_EVENT, view: CatalogTileColumns::VIEW_PANEL);
        self::assertSame(CatalogTileColumns::VIEW_PANEL, $parent->get('catalogView'));
        self::assertStringContainsString('fi-ta-content-grid', $parent->html());

        // Direction 2: parent mounted in 'panel' ($tableColumns === []) -> modal toggles to 'list' -> parent syncs AND recovers toggleable columns.
        session()->flush();
        session()->put(CatalogTileColumns::SESSION_KEY, CatalogTileColumns::VIEW_PANEL);
        $panelParent = Livewire::test(ModManagerPage::class)->call('loadTable');
        self::assertSame(CatalogTileColumns::VIEW_PANEL, $panelParent->get('catalogView'));
        self::assertSame([], $panelParent->get('tableColumns'));

        $panelModal = Livewire::test(ModpackCatalogTable::class, [
            'mode' => ModpackCatalogTable::MODE_SERVER,
            'provider' => ModpackProvider::Modrinth->value,
            'query' => 'optimized',
            'serverId' => 10,
            'targetStatePath' => 'mountedActions.0.data.project',
        ]);
        $panelModal->call('toggleCatalogView')
            ->assertDispatched(CatalogTileColumns::VIEW_CHANGED_EVENT, view: CatalogTileColumns::VIEW_LIST);

        $panelParent->dispatch(CatalogTileColumns::VIEW_CHANGED_EVENT, view: CatalogTileColumns::VIEW_LIST);
        self::assertSame(CatalogTileColumns::VIEW_LIST, $panelParent->get('catalogView'));
        $panelParentInstance = $panelParent->instance();
        assert($panelParentInstance instanceof ModManagerPage);
        self::assertSame(['icon_url', 'title', 'author', 'downloads', 'date_modified'], array_keys($panelParentInstance->getTable()->getVisibleColumns()));
        $syncedListHtml = $panelParent->html();
        self::assertStringContainsString('fi-ta-table', $syncedListHtml);
        self::assertStringNotContainsString('fi-ta-content-grid', $syncedListHtml);
        self::assertStringContainsString('data-mmr-swr-cell="author"', $syncedListHtml);
        self::assertStringContainsString('data-mmr-swr-cell="downloads"', $syncedListHtml);
        self::assertStringContainsString('data-mmr-swr-cell="date_modified"', $syncedListHtml);

        // Installed tab protection: parent on 'installed' tab stays forced list view on 'panel' sync, then uses 'panel' when switching to catalog tab.
        session()->flush();
        $installedParent = Livewire::test(ModManagerPage::class)
            ->set('activeTab', 'installed')
            ->call('loadTable');
        self::assertSame(CatalogTileColumns::VIEW_LIST, $installedParent->get('catalogView'));

        $installedParent->dispatch(CatalogTileColumns::VIEW_CHANGED_EVENT, view: CatalogTileColumns::VIEW_PANEL);
        self::assertSame(CatalogTileColumns::VIEW_PANEL, $installedParent->get('catalogView'));
        $installedParentInstance = $installedParent->instance();
        assert($installedParentInstance instanceof ModManagerPage);
        self::assertFalse($installedParentInstance->getTable()->hasColumnsLayout());
        self::assertStringContainsString('fi-ta-table', $installedParent->html());
        self::assertStringNotContainsString('fi-ta-content-grid', $installedParent->html());

        $installedParent->set('activeTab', 'modrinth')->call('loadTable');
        self::assertStringContainsString('fi-ta-content-grid', $installedParent->html());
    }

    public function test_sync_catalog_view_event_safely_normalizes_malformed_and_omitted_payloads(): void
    {
        $this->fakeModrinthAndModpackCatalogs();
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Mod);

        // From 'panel' view: null, omitted, and array payloads never throw, normalize to 'list', and recover toggleable columns.
        foreach (['null', 'omitted', 'array'] as $payloadKind) {
            session()->flush();
            session()->put(CatalogTileColumns::SESSION_KEY, CatalogTileColumns::VIEW_PANEL);

            $panelPage = Livewire::test(ModManagerPage::class)->call('loadTable');
            self::assertSame(CatalogTileColumns::VIEW_PANEL, $panelPage->get('catalogView'));
            self::assertSame([], $panelPage->get('tableColumns'));

            match ($payloadKind) {
                'null' => $panelPage->dispatch(CatalogTileColumns::VIEW_CHANGED_EVENT, view: null),
                'omitted' => $panelPage->dispatch(CatalogTileColumns::VIEW_CHANGED_EVENT),
                'array' => $panelPage->dispatch(CatalogTileColumns::VIEW_CHANGED_EVENT, view: ['panel']),
            };

            self::assertSame(CatalogTileColumns::VIEW_LIST, $panelPage->get('catalogView'), "Payload '{$payloadKind}' should normalize to list");
            $instance = $panelPage->instance();
            assert($instance instanceof ModManagerPage);
            self::assertFalse($instance->getTable()->hasColumnsLayout());
            self::assertSame(
                ['icon_url', 'title', 'author', 'downloads', 'date_modified'],
                array_keys($instance->getTable()->getVisibleColumns()),
                "Payload '{$payloadKind}' should recover all toggleable columns on panel -> list transition",
            );

            $listHtml = $panelPage->html();
            self::assertStringContainsString('fi-ta-table', $listHtml);
            self::assertStringNotContainsString('fi-ta-content-grid', $listHtml);
            self::assertStringContainsString('data-mmr-swr-cell="author"', $listHtml);
            self::assertStringContainsString('data-mmr-swr-cell="downloads"', $listHtml);
            self::assertStringContainsString('data-mmr-swr-cell="date_modified"', $listHtml);
        }

        // From 'list' view: null, omitted, and array payloads never throw and keep list view and columns intact.
        session()->flush();
        $listPage = Livewire::test(ModManagerPage::class)->call('loadTable');
        $listPage->assertSet('catalogView', CatalogTileColumns::VIEW_LIST);

        $listPage->dispatch(CatalogTileColumns::VIEW_CHANGED_EVENT, view: null)
            ->assertSet('catalogView', CatalogTileColumns::VIEW_LIST);
        $listPage->dispatch(CatalogTileColumns::VIEW_CHANGED_EVENT)
            ->assertSet('catalogView', CatalogTileColumns::VIEW_LIST);
        $listPage->dispatch(CatalogTileColumns::VIEW_CHANGED_EVENT, view: ['panel'])
            ->assertSet('catalogView', CatalogTileColumns::VIEW_LIST);

        $listInstance = $listPage->instance();
        assert($listInstance instanceof ModManagerPage);
        self::assertSame(CatalogTileColumns::VIEW_LIST, $listInstance->catalogView);
        self::assertFalse($listInstance->getTable()->hasColumnsLayout());
        self::assertSame(
            ['icon_url', 'title', 'author', 'downloads', 'date_modified'],
            array_keys($listInstance->getTable()->getVisibleColumns()),
        );
        self::assertStringContainsString('fi-ta-table', $listPage->html());
        self::assertStringNotContainsString('fi-ta-content-grid', $listPage->html());

        // Subsequent valid 'panel' event still works normally.
        $listPage->dispatch(CatalogTileColumns::VIEW_CHANGED_EVENT, view: CatalogTileColumns::VIEW_PANEL)
            ->assertSet('catalogView', CatalogTileColumns::VIEW_PANEL);
        self::assertStringContainsString('fi-ta-content-grid', $listPage->html());
    }

    public function test_modpack_picker_renders_a_delayed_parent_request_status(): void
    {
        app()->setLocale('ja');
        $this->fakeCatalogSources();
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Mod);

        $page = Livewire::test(ModManagerPage::class)->call('mountAction', 'install_modpack');
        $modal = $page->getMountedActionModalHtml();
        $status = $this->xpathFor($modal)
            ->query('//*[@role="status"]/*[@*[name()="wire:target"]="selectModpackRelease"]')?->item(0);
        self::assertInstanceOf(DOMElement::class, $status);
        self::assertTrue($status->hasAttribute('wire:loading.delay'));
        self::assertSame('display: none;', $status->getAttribute('style'));
        self::assertSame('プレビューを準備中', trim($status->textContent));
    }

    public function test_modpack_review_returns_after_an_abandoned_apply_lease_expires(): void
    {
        $this->fakeCatalogSources();
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Mod);
        $server = Filament::getTenant();
        $operations = app(InstalledOperationManager::class);
        $workflow = app(ModpackUpdateWorkflow::class);
        $lease = app(InstalledOperationLease::class)->tryAcquire(10, ProjectType::Mod, InstalledOperationLease::OPERATION_MODPACK);
        $workflow->publish($server, $lease, [
            'provider' => 'modrinth', 'pack_id' => 'abc', 'version_id' => 'v2', 'version_name' => '2', 'title' => 'Test pack',
            'minecraft_version' => '1.21.1', 'loader' => 'fabric', 'loader_version' => '0.15.0', 'java' => '21', 'egg' => 'Fabric', 'switch' => false,
        ], [], [
            'mods' => ['add' => 1, 'replace' => 0, 'delete' => 0], 'counts' => ['keep' => 0, 'preserve' => 0],
            'stage_bytes' => 10, 'unknown_sizes' => 0, 'paths' => [], 'protected' => [], 'conflicts' => [], 'blocking_conflicts' => [],
        ]);
        $token = $workflow->review($server)['token'];
        self::assertTrue($operations->dispatchModpackInstall($server, ProjectType::Mod, 'modrinth', 'abc', 'v2',
            selection: ['managed_phase' => 'apply', 'review_token' => $token])['dispatched']);

        $page = Livewire::test(ModManagerPage::class)->assertDontSee('Cancel preview');
        $this->travel(InstalledOperationLease::TTL_SECONDS + 1)->seconds();
        $page->call('$refresh')->assertSee('Cancel preview');
        $page->call('cancelModpackUpdate', $token)->assertDontSee('Cancel preview');
        self::assertNull($workflow->review($server));
    }

    public function test_an_unreachable_legacy_modpack_marker_is_not_probed_on_every_render(): void
    {
        $this->fakeCatalogSources();
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Mod);
        $wings = \Mockery::mock(WingsRemoteFilesystem::class)->makePartial();
        $wings->shouldReceive('findListedFile')
            ->with(\Mockery::any(), \Mockery::any(), '', '.mod-manager-modpack.json')
            ->once()
            ->andThrow(new \RuntimeException('Wings is offline.'));
        $this->app->instance(WingsRemoteFilesystem::class, $wings);

        Livewire::test(ModManagerPage::class)
            ->call('$refresh')
            ->call('$refresh')
            ->assertOk();
    }

    public function test_a_refused_modpack_apply_keeps_the_confirmation_choices(): void
    {
        $this->fakeCatalogSources();
        $this->bindStubDaemonFileRepository();
        $this->configureServerPanelFor(ProjectType::Mod);
        $server = Filament::getTenant();
        // Wings still reports the server as running, so Apply is refused.
        $daemon = \Mockery::mock(DaemonServerRepository::class);
        $daemon->shouldReceive('setServer')->andReturnSelf();
        $daemon->shouldReceive('getState')->andReturn(ContainerStatus::Running);
        app()->instance(DaemonServerRepository::class, $daemon);
        app()->forgetInstance(ModpackUpdateWorkflow::class);
        $workflow = app(ModpackUpdateWorkflow::class);
        $lease = app(InstalledOperationLease::class)->tryAcquire(10, ProjectType::Mod, InstalledOperationLease::OPERATION_MODPACK);
        $workflow->publish($server, $lease, [
            'provider' => 'modrinth', 'pack_id' => 'abc', 'version_id' => 'v2', 'version_name' => '2', 'title' => 'Other pack',
            'minecraft_version' => '1.21.1', 'loader' => 'fabric', 'loader_version' => '0.15.0', 'java' => '21', 'egg' => 'Fabric', 'switch' => true,
        ], [], [
            'mods' => ['add' => 1, 'replace' => 0, 'delete' => 0], 'counts' => ['keep' => 0, 'preserve' => 0],
            'stage_bytes' => 10, 'unknown_sizes' => 0, 'paths' => [], 'protected' => [], 'conflicts' => [], 'blocking_conflicts' => [],
        ]);
        app(InstalledOperationLease::class)->release(10, ProjectType::Mod, $lease);
        $token = $workflow->review($server)['token'];

        $page = Livewire::test(ModManagerPage::class)
            ->set('confirmModpackSwitch', true)
            ->call('applyModpackUpdate', $token)
            ->assertSet('confirmModpackSwitch', true);
        self::assertNotNull($workflow->review($server));
        // The confirmation uses Filament's checkbox, which follows the theme.
        self::assertStringContainsString('fi-checkbox-input', $page->html());

        $page->call('cancelModpackUpdate', $token)->assertSet('confirmModpackSwitch', false);
    }

    #[TestWith(['distribution', 'Automatic download is restricted.'])]
    #[TestWith(['download_forbidden', 'denied access to the download URL (403)'])]
    public function test_managed_curseforge_upload_is_verified_while_the_server_is_installing(string $reason, string $message): void
    {
        require_once __DIR__.'/../Services/ModpackDeploymentTest.php';

        $this->fakeCatalogSources();
        $this->bindStubDaemonFileRepository();
        (require dirname(__DIR__, 3).'/database/migrations/2026_11_25_000007_create_mod_manager_provisioning_table.php')->up();
        DB::table('servers')->where('id', 10)->update(['status' => ServerState::Installing->value, 'skip_scripts' => true]);
        DB::table('mod_manager_provisioning')->insert([
            'server_id' => 10, 'state' => ModpackProvisioning::READY, 'installer' => '', 'deadline' => now()->subMinute(),
        ]);
        $this->configureServerPanelFor(ProjectType::Mod);

        $path = tempnam(sys_get_temp_dir(), 'cur-forge');
        $jar = new \ZipArchive();
        self::assertTrue($jar->open($path, \ZipArchive::OVERWRITE));
        $jar->addFromString('mod/Main.class', 'fixture');
        $jar->close();
        $bytes = file_get_contents($path);
        unlink($path);
        $file = new CurseForgeFile(123, 456, filename: 'mod.jar', size: strlen($bytes), hashes: ['sha1' => sha1($bytes)], reason: $reason);
        $queue = app(PluginBackgroundRunner::class);
        $operations = app(InstalledOperationManager::class);
        self::assertTrue($operations->dispatchModpackInstall(10, ProjectType::Mod, 'curseforge', '789', '112', ['managed_initial' => true])['dispatched']);
        $operations->pauseCurseForgeModpack(10, $queue->spawned[0]['payload']['lease_token'], '789', '112',
            ['managed_initial' => true], [$file->details(true, $file->pendingReason())]);
        $provisioning = app(ModpackProvisioning::class);
        $leases = app(InstalledOperationLease::class);
        $provisioning->expireStale($operations, $leases);
        self::assertSame(ServerState::Installing, Server::query()->findOrFail(10)->status);
        $token = $operations->waitingCurseForgeModpack(10)['token'];
        $args = ['token' => $token, 'path' => $file->stagingPath()];
        $wings = new DeploymentWings();
        $this->app->instance(WingsRemoteFilesystem::class, $wings);

        $readOnly = view('pelican-mod-manager::components.curseforge-manual', [
            'plan' => $operations->waitingCurseForgeModpack(10),
            'managed' => true, 'canUpload' => false, 'failed' => false,
        ])->render();
        self::assertStringContainsString('Ask an administrator to upload', $readOnly);
        self::assertStringNotContainsString('Upload JAR', $readOnly);
        // A standard Filament section, with its heading, in both themes.
        self::assertStringContainsString('fi-section-header-heading', $readOnly);
        self::assertStringNotContainsString('style="padding', $readOnly);

        $page = Livewire::test(ModManagerPage::class)
            ->assertSee($message)
            ->assertSee('Upload JAR')
            ->assertDontSee('Open server Files');
        $page->callAction('uploadCurseForgeDependency', data: [
            'jar' => UploadedFile::fake()->createWithContent('mod.jar', str_repeat('x', strlen($bytes))),
        ], arguments: $args);
        self::assertArrayNotHasKey($file->stagingPath(), $wings->files);
        $page->callAction('uploadCurseForgeDependency', data: [
            'jar' => UploadedFile::fake()->createWithContent('mod.jar', $bytes),
        ], arguments: $args);
        self::assertSame($bytes, $wings->files[$file->stagingPath()] ?? null);
        self::assertSame(ServerState::Installing, Server::query()->findOrFail(10)->status);
        $page->call('resumeCurseForgeModpack', $token)->assertDontSee('Verify files and resume');
        $resumed = end($queue->spawned);
        self::assertSame($token, $resumed['payload']['selection']['manual_token']);
        $this->travel(InstalledOperationLease::TTL_SECONDS + 1)->seconds();
        $page->call('$refresh')->assertSee('Verify files and resume');

        Event::fake();
        $this->travel(8)->days();
        $provisioning->expireStale($operations, $leases);
        self::assertSame(ServerState::InstallFailed, Server::query()->findOrFail(10)->status);
    }

    private function createTestSchema(): void
    {
        Schema::create('eggs', static function ($table): void {
            $table->id();
            $table->string('uuid')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->text('startup')->nullable();
            $table->text('docker_images')->nullable();
            $table->json('features')->nullable();
            $table->json('tags')->nullable();
            $table->timestamps();
        });

        Schema::create('egg_variables', static function ($table): void {
            $table->id();
            $table->unsignedBigInteger('egg_id');
            $table->string('name');
            $table->string('env_variable');
            $table->string('default_value')->nullable();
            $table->timestamps();
        });

        Schema::create('servers', static function ($table): void {
            $table->id();
            $table->string('uuid')->nullable();
            $table->string('uuidShort')->nullable();
            $table->unsignedBigInteger('egg_id')->nullable();
            $table->string('image')->nullable();
            $table->string('startup')->nullable();
            $table->string('status')->nullable();
            $table->boolean('skip_scripts')->default(false);
            $table->timestamps();
        });

        Schema::create('subusers', static function ($table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('server_id');
            $table->json('permissions')->nullable();
            $table->timestamps();
        });

        Schema::create('server_variables', static function ($table): void {
            $table->id();
            $table->unsignedBigInteger('server_id');
            $table->unsignedBigInteger('variable_id');
            $table->string('variable_value')->nullable();
            $table->timestamps();
        });

        Schema::create('mod_manager_egg_profiles', static function ($table): void {
            $table->id();
            $table->unsignedInteger('egg_id')->unique();
            $table->string('egg_uuid')->nullable();
            $table->string('project_type')->nullable();
            $table->string('loader')->nullable();
            $table->string('plugin_loader')->nullable();
            $table->string('minecraft_version')->nullable();
            $table->boolean('supports_datapacks')->default(false);
            $table->timestamps();
        });

        Schema::create('mod_manager_server_settings', static function ($table): void {
            $table->id();
            $table->unsignedInteger('server_id')->unique();
            $table->boolean('allow_user_egg_profile_edit')->nullable();
            $table->boolean('allow_user_project_install')->nullable();
            $table->boolean('allow_user_project_update')->nullable();
            $table->boolean('allow_user_project_delete')->nullable();
            $table->timestamps();
        });

        (require dirname(__DIR__, 3).'/database/migrations/2026_11_19_000006_create_mod_manager_modpacks_table.php')->up();

        DB::table('eggs')->insert([
            [
                'id' => 1,
                'uuid' => 'fabric-egg-uuid',
                'name' => 'Fabric',
                'startup' => 'java -jar fabric-server-launch.jar',
                'docker_images' => json_encode(['Java 21' => 'ghcr.io/pelican-eggs/yolks:java_21']),
            ],
            [
                'id' => 2,
                'uuid' => 'paper-egg-uuid',
                'name' => 'Paper',
                'startup' => 'java -jar server.jar',
                'docker_images' => json_encode(['Java 21' => 'ghcr.io/pelican-eggs/yolks:java_21']),
            ],
        ]);

        // These catalog fixtures select their version through the global latest setting.
        DB::table('egg_variables')->insert([
            ['egg_id' => 1, 'name' => 'MC Version', 'env_variable' => 'MC_VERSION', 'default_value' => 'latest'],
            ['egg_id' => 2, 'name' => 'MC Version', 'env_variable' => 'MC_VERSION', 'default_value' => 'latest'],
        ]);

        DB::table('servers')->insert([
            'id' => 10,
            'uuid' => '11111111-2222-3333-4444-555555555555',
            'uuidShort' => 'abcd1234',
            'egg_id' => 1,
            'image' => 'ghcr.io/pelican-eggs/yolks:java_21',
            'startup' => 'java -jar fabric-server-launch.jar',
        ]);
    }

    private function configureServerPanelFor(ProjectType $type): void
    {
        $user = new class extends User
        {
            public function isRootAdmin(): bool
            {
                return true;
            }

            public function can($abilities, mixed $arguments = []): bool
            {
                return true;
            }
        };
        $user->forceFill([
            'id' => 1,
            'username' => 'admin',
            'email' => 'admin@example.com',
            'timezone' => 'UTC',
        ]);
        $this->actingAs($user);

        $eggId = $type === ProjectType::Plugin ? 2 : 1;
        DB::table('servers')->where('id', 10)->update(['egg_id' => $eggId]);
        $egg = Egg::query()->with('variables')->findOrFail($eggId);
        $server = Server::query()->findOrFail(10);
        $server->setRelation('egg', $egg);
        $server->setRelation('variables', collect());

        Filament::setCurrentPanel(Filament::getPanel('server'));
        Filament::setTenant($server);
        URL::defaults(['tenant' => 'abcd1234']);
    }

    private function bindStubDaemonFileRepository(bool $includeInstalledMetadata = false, ?\Closure $transformMetadata = null): void
    {
        $metadataJson = $includeInstalledMetadata
            ? json_encode((new InstalledMetadataDocument([
                [
                    'source' => 'modrinth',
                    'project_id' => 'AANobbMI',
                    'project_slug' => 'sodium',
                    'project_title' => 'Sodium',
                    'version_id' => 'v1',
                    'version_number' => '0.6.0',
                    'filename' => 'sodium-0.6.0.jar',
                    'installed_at' => '2026-10-01T12:00:00Z',
                    'author' => 'jellysquid3',
                    'downloads' => 50000000,
                    'date_modified' => '2026-10-01T12:00:00Z',
                ],
                [
                    'source' => 'curseforge',
                    'project_id' => '394468',
                    'project_slug' => 'sodium-cf',
                    'project_title' => 'Lithium',
                    'version_id' => 'v2',
                    'version_number' => '0.13.0',
                    'filename' => 'lithium-0.13.0.jar',
                    'installed_at' => '2026-10-01T12:00:00Z',
                    'author' => 'jellysquid3',
                    'downloads' => 25000000,
                    'date_modified' => '2026-10-01T12:00:00Z',
                ],
            ]))->toArray(), JSON_THROW_ON_ERROR)
            : '';

        $repo = $this->createStub(DaemonFileRepository::class);
        $repo->method('setServer')->willReturnSelf();
        $repo->method('getHttpClient')->willReturn(InstalledDirectoryTransport::fromListings($repo));
        $repo->method('getDirectory')->willReturnCallback(
            static function (string $path = '/') use ($includeInstalledMetadata, $metadataJson): array {
                if (!$includeInstalledMetadata) {
                    return [];
                }

                if ($path === '/' || $path === '') {
                    return [
                        ['name' => 'mods', 'file' => false, 'size' => 0],
                        ['name' => 'plugins', 'file' => false, 'size' => 0],
                    ];
                }

                return [
                    ['name' => '.pelican-mod-manager.json', 'file' => true, 'size' => strlen($metadataJson)],
                    ['name' => 'sodium-0.6.0.jar', 'file' => true, 'size' => 1024],
                    ['name' => 'lithium-0.13.0.jar', 'file' => true, 'size' => 1024],
                ];
            },
        );
        $repo->method('getContent')->willReturnCallback(
            static function (string $path) use ($includeInstalledMetadata, $metadataJson, $transformMetadata): string {
                if (($includeInstalledMetadata || $transformMetadata !== null) && str_ends_with($path, '.pelican-mod-manager.json')) {
                    return $transformMetadata !== null ? $transformMetadata($metadataJson) : $metadataJson;
                }

                return '';
            },
        );

        $this->app->instance(DaemonFileRepository::class, $repo);
    }

    private function fakeCatalogSources(): void
    {
        Http::fake([
            'api.modrinth.com/v2/tag/game_version' => Http::response([
                ['version' => '1.21.1', 'version_type' => 'release'],
            ]),
            'api.modrinth.com/v2/tag/category' => Http::response([]),
            'api.modrinth.com/v2/tag/loader' => Http::response([]),
            'api.modrinth.com/v2/search*' => Http::response([
                'hits' => [[
                    'project_id' => 'AANobbMI',
                    'slug' => 'sodium',
                    'title' => 'Sodium',
                    'description' => 'Modern rendering engine for Minecraft.',
                    'icon_url' => null,
                    'author' => 'jellysquid3',
                    'downloads' => 50000000,
                    'date_modified' => '2026-10-01T12:00:00Z',
                    'versions' => ['1.21.1'],
                    'categories' => ['fabric'],
                ]],
                'total_hits' => 1,
            ]),
            'api.modrinth.com/v2/projects*' => Http::response([[
                'id' => 'AANobbMI',
                'slug' => 'sodium',
                'title' => 'Sodium',
                'description' => 'Modern rendering engine for Minecraft.',
                'downloads' => 50000000,
                'updated' => '2026-10-01T12:00:00Z',
            ]]),
            'api.curseforge.com/v1/mods/search*' => Http::response([
                'data' => [[
                    'id' => 925200,
                    'slug' => 'all-the-mods-10',
                    'name' => 'All the Mods 10',
                    'summary' => 'Kitchen sink pack.',
                    'authors' => [['name' => 'ATMTeam']],
                    'downloadCount' => 500000,
                    'dateModified' => '2026-10-01T12:00:00Z',
                    'latestFilesIndexes' => [['gameVersion' => '1.21.1', 'modLoader' => 6]],
                ]],
                'pagination' => ['totalCount' => 1],
            ]),
            'api.curseforge.com/v1/mods' => Http::response(['data' => []]),
            'api.curseforge.com/v1/categories*' => Http::response(['data' => []]),
            'api.curseforge.com/v1/minecraft/version*' => Http::response(['data' => []]),
            'hangar.papermc.io/*' => Http::response(['result' => [], 'pagination' => ['count' => 0]]),
            'api.spiget.org/*' => Http::response([]),
        ]);
    }

    private function fakeModrinthAndModpackCatalogs(): void
    {
        Http::fake([
            'api.modrinth.com/v2/tag/game_version' => Http::response([
                ['version' => '1.21.1', 'version_type' => 'release'],
            ]),
            'api.modrinth.com/v2/tag/category' => Http::response([]),
            'api.modrinth.com/v2/tag/loader' => Http::response([]),
            'api.modrinth.com/v2/search*' => static function ($request) {
                $url = $request->url();
                if (str_contains($url, 'modpack')) {
                    return Http::response([
                        'hits' => [
                            [
                                'project_id' => '1KVo5zza',
                                'slug' => 'fabulously-optimized',
                                'title' => 'Fabulously Optimized',
                                'description' => 'Performance and graphics modpack.',
                                'icon_url' => null,
                                'author' => 'robotkoer',
                                'downloads' => 1234567,
                                'date_modified' => '2026-10-01T12:00:00Z',
                                'versions' => ['1.21.1', '1.20.4', '1.20.1'],
                                'categories' => ['fabric', 'optimization'],
                            ],
                            [
                                'project_id' => '2AbCdEfG',
                                'slug' => 'simply-optimized',
                                'title' => 'Simply Optimized',
                                'description' => 'Minimal performance pack.',
                                'icon_url' => null,
                                'author' => 'hypervisor',
                                'downloads' => 98765,
                                'date_modified' => '2026-09-15T08:00:00Z',
                                'versions' => [],
                                'categories' => [],
                            ],
                        ],
                        'total_hits' => 2,
                    ]);
                }

                return Http::response([
                    'hits' => [[
                        'project_id' => 'AANobbMI',
                        'slug' => 'sodium',
                        'title' => 'Sodium',
                        'description' => 'Modern rendering engine for Minecraft.',
                        'icon_url' => null,
                        'author' => 'jellysquid3',
                        'downloads' => 50000000,
                        'date_modified' => '2026-10-01T12:00:00Z',
                        'versions' => ['1.21.1'],
                        'categories' => ['fabric'],
                    ]],
                    'total_hits' => 1,
                ]);
            },
            'api.modrinth.com/v2/projects*' => Http::response([[
                'id' => 'AANobbMI',
                'slug' => 'sodium',
                'title' => 'Sodium',
                'description' => 'Modern rendering engine for Minecraft.',
                'downloads' => 50000000,
                'updated' => '2026-10-01T12:00:00Z',
            ]]),
            'api.curseforge.com/v1/mods/search*' => Http::response([
                'data' => [[
                    'id' => 925200,
                    'slug' => 'all-the-mods-10',
                    'name' => 'All the Mods 10',
                    'summary' => 'Kitchen sink pack.',
                    'authors' => [['name' => 'ATMTeam']],
                    'downloadCount' => 500000,
                    'dateModified' => '2026-10-01T12:00:00Z',
                    'latestFilesIndexes' => [['gameVersion' => '1.21.1', 'modLoader' => 6]],
                ]],
                'pagination' => ['totalCount' => 1],
            ]),
            'api.curseforge.com/v1/mods' => Http::response(['data' => []]),
            'api.curseforge.com/v1/categories*' => Http::response(['data' => []]),
            'api.curseforge.com/v1/minecraft/version*' => Http::response(['data' => []]),
            'api.feed-the-beast.com/v1/modpacks/public/modpack/search/*' => Http::response(['packs' => [126]]),
            'api.feed-the-beast.com/v1/modpacks/public/modpack/126' => Http::response([
                'id' => 126,
                'name' => 'FTB Direwolf20',
                'synopsis' => 'Official Direwolf20 pack.',
                'plays' => 42000,
                'updated' => 1700000000,
                'versions' => [[
                    'id' => 1001,
                    'name' => '1.0.0',
                    'updated' => 1700000000,
                    'targets' => [
                        ['type' => 'game', 'name' => 'minecraft', 'version' => '1.21.1'],
                        ['type' => 'modloader', 'name' => 'neoforge', 'version' => '21.1.1'],
                    ],
                ]],
            ]),
            'api.technicpack.net/search?*' => Http::response([
                'modpacks' => [['slug' => 'tekkit-2', 'name' => 'Tekkit 2']],
            ]),
            'api.atlauncher.com/v1/packs/simple' => Http::response([
                'data' => [['type' => 'public', 'name' => 'SevTech: Ages', 'safeName' => 'SevTechAges']],
            ]),
            'hangar.papermc.io/*' => Http::response(['result' => [], 'pagination' => ['count' => 0]]),
            'api.spiget.org/*' => Http::response([]),
        ]);
    }

    private function fakeAllModManagerSources(): void
    {
        Http::fake([
            'api.modrinth.com/v2/tag/game_version' => Http::response([
                ['version' => '1.21.1', 'version_type' => 'release'],
            ]),
            'api.modrinth.com/v2/tag/category' => Http::response([]),
            'api.modrinth.com/v2/tag/loader' => Http::response([]),
            'api.modrinth.com/v2/search*' => Http::response(['hits' => [], 'total_hits' => 0]),
            'api.curseforge.com/v1/categories*' => Http::response(['data' => []]),
            'api.curseforge.com/v1/minecraft/version*' => Http::response(['data' => []]),
            'api.curseforge.com/v1/mods/search*' => Http::response([
                'data' => [[
                    'id' => 225608,
                    'slug' => 'worldedit',
                    'name' => 'WorldEdit',
                    'summary' => 'In-game Minecraft map editor.',
                    'authors' => [['name' => 'sk89q']],
                    'downloadCount' => 9800000,
                    'dateModified' => '2026-10-01T12:00:00Z',
                    'latestFilesIndexes' => [['gameVersion' => '1.21.1']],
                ]],
                'pagination' => ['totalCount' => 1],
            ]),
            'hangar.papermc.io/api/v1/projects*' => Http::response([
                'result' => [[
                    'name' => 'ViaVersion',
                    'namespace' => ['owner' => 'PaperMC', 'slug' => 'ViaVersion'],
                    'description' => 'Allow newer clients to connect.',
                    'stats' => ['downloads' => 750000],
                    'lastUpdated' => '2026-10-01T12:00:00Z',
                    'avatarUrl' => null,
                ]],
                'pagination' => ['count' => 1],
            ]),
            'hangar.papermc.io/api/v1/platforms*' => Http::response([]),
            'api.spiget.org/v2/resources*' => Http::response([[
                'id' => 9089,
                'name' => 'EssentialsX',
                'tag' => 'The essential plugin suite.',
                'downloads' => 3200000,
                'updateDate' => 1700000000,
                'author' => ['id' => 111],
                'file' => ['type' => '.jar'],
            ]]),
            'api.spiget.org/v2/authors/111' => Http::response(['id' => 111, 'name' => 'EssentialsX']),
            'api.spiget.org/v2/categories*' => Http::response([]),
        ]);
    }

    private function assertNoNestedAnchors(string $html): void
    {
        $sanitized = preg_replace('/<!--.*?-->|<script\b[^>]*>.*?<\/script>|<style\b[^>]*>.*?<\/style>/is', '', $html) ?? $html;
        preg_match_all('/<(\/?)a(?:\s[^>]*)?>/i', $sanitized, $matches);
        $depth = 0;
        $maxDepth = 0;
        foreach ($matches[1] as $closing) {
            if ($closing === '/') {
                $depth = max(0, $depth - 1);
            } else {
                $depth++;
                $maxDepth = max($maxDepth, $depth);
            }
        }
        self::assertLessThanOrEqual(1, $maxDepth, 'Rendered HTML must never nest <a> tags');

        $xpath = $this->xpathFor($html);
        self::assertSame(0, $xpath->query('//a//a')?->length, 'DOM must contain zero nested <a> descendants');
    }

    private function assertBottomMetadataDomStructure(
        string $html,
        ?string $expectedAuthor,
        ?string $expectedDownloads,
        bool $expectDateIcon,
        ?string $expectedDateTooltip = null,
    ): void {
        $xpath = $this->xpathFor($html);
        $metadataStacks = $xpath->query(
            '//a[contains(concat(" ", normalize-space(@class), " "), " fi-ta-record-content ")]'
            .'//div[contains(concat(" ", normalize-space(@class), " "), " mmr-tile-stats ")]',
        );

        self::assertNotFalse($metadataStacks);
        self::assertSame(1, $metadataStacks->length);

        $stackNode = $metadataStacks->item(0);
        self::assertInstanceOf(DOMElement::class, $stackNode);

        $directDivChildren = $xpath->query('./div', $stackNode);
        self::assertNotFalse($directDivChildren);
        self::assertSame(2, $directDivChildren->length, 'Only the author and the combined download/date group may wrap onto separate rows.');

        $authorRow = $directDivChildren->item(0);
        $splitRow = $directDivChildren->item(1);
        self::assertInstanceOf(DOMElement::class, $authorRow);
        self::assertInstanceOf(DOMElement::class, $splitRow);
        self::assertStringContainsString('fi-growable', $authorRow->getAttribute('class'));
        self::assertStringContainsString('fi-growable', $splitRow->getAttribute('class'));

        if ($expectedAuthor !== null) {
            self::assertStringContainsString($expectedAuthor, $authorRow->textContent);
            self::assertSame(1, $xpath->query('.//*[local-name()="svg"]', $authorRow)?->length);
        } else {
            self::assertSame('', trim($authorRow->textContent));
            self::assertSame(0, $xpath->query('.//*[local-name()="svg"]', $authorRow)?->length, 'Null author must not render a dangling icon');
        }

        $splitDiv = $xpath->query('.//div[contains(concat(" ", normalize-space(@class), " "), " mmr-tile-stat-values ")]', $splitRow)?->item(0);
        self::assertInstanceOf(DOMElement::class, $splitDiv);

        $splitChildren = $xpath->query('./div', $splitDiv);
        self::assertNotFalse($splitChildren);
        self::assertSame(2, $splitChildren->length, 'Bottom Split must contain downloads and date_modified columns');

        $downloadsCol = $splitChildren->item(0);
        $dateCol = $splitChildren->item(1);
        self::assertInstanceOf(DOMElement::class, $downloadsCol);
        self::assertInstanceOf(DOMElement::class, $dateCol);

        self::assertStringContainsString('fi-growable', $downloadsCol->getAttribute('class'));
        self::assertStringContainsString('fi-growable', $dateCol->getAttribute('class'));
        self::assertStringNotContainsString('fi-align-end', $dateCol->getAttribute('class'));

        if ($expectedDownloads !== null) {
            self::assertStringContainsString($expectedDownloads, $downloadsCol->textContent);
            self::assertSame(1, $xpath->query('.//*[local-name()="svg"]', $downloadsCol)?->length);
        } else {
            self::assertSame('', trim($downloadsCol->textContent));
            self::assertSame(0, $xpath->query('.//*[local-name()="svg"]', $downloadsCol)?->length, 'Null downloads must not render a dangling icon');
        }

        if ($expectDateIcon) {
            self::assertNotSame('', trim($dateCol->textContent));
            self::assertSame(1, $xpath->query('.//*[local-name()="svg"]', $dateCol)?->length);
            if ($expectedDateTooltip !== null) {
                $tooltipNodes = $xpath->query('.//*[@x-tooltip]', $dateCol);
                self::assertNotFalse($tooltipNodes);
                self::assertSame(1, $tooltipNodes->length, 'Valid date_modified must render an x-tooltip attribute');
                $tooltipNode = $tooltipNodes->item(0);
                self::assertInstanceOf(DOMElement::class, $tooltipNode);
                self::assertStringContainsString($expectedDateTooltip, $tooltipNode->getAttribute('x-tooltip'));
            }
        } else {
            self::assertSame('', trim($dateCol->textContent));
            self::assertSame(0, $xpath->query('.//*[local-name()="svg"]', $dateCol)?->length, 'Missing or unparseable date_modified must not render a dangling icon');
            self::assertSame(0, $xpath->query('.//*[@x-tooltip]', $dateCol)?->length, 'Missing or unparseable date_modified must not render a tooltip');
        }
    }

    private function resolveInitialViewWithState(?string $sessionView, ?string $cookieView): string
    {
        if ($sessionView === null) {
            session()->forget(CatalogTileColumns::SESSION_KEY);
        } else {
            session()->put(CatalogTileColumns::SESSION_KEY, $sessionView);
        }

        if ($cookieView === null) {
            request()->cookies->remove(CatalogTileColumns::COOKIE_KEY);
        } else {
            request()->cookies->set(CatalogTileColumns::COOKIE_KEY, $cookieView);
        }

        return CatalogTileColumns::resolveInitialView();
    }

    private function xpathFor(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);

        return new DOMXPath($dom);
    }
}
