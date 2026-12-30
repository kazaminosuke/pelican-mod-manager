<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Filament;

use App\Models\Server;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\View\TablesRenderHook;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Kazaminosuke\ModManager\Enums\ModpackProvider;
use Kazaminosuke\ModManager\Exceptions\VersionSelectionException;
use Kazaminosuke\ModManager\Filament\Components\ModpackCatalogTable;
use Kazaminosuke\ModManager\Providers\ModManagerServiceProvider;
use Kazaminosuke\ModManager\Services\ModpackCatalog;
use Kazaminosuke\ModManager\Support\CatalogFields;
use Kazaminosuke\ModManager\Support\CatalogTileColumns;
use Kazaminosuke\ModManager\Support\PluginBackgroundRunner;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
final class ModpackCatalogTableTest extends TestCase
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
            'pelican-mod-manager.curseforge_api_key' => 'test-curseforge-credential',
            'queue.default' => 'database',
        ]);
        $this->app->register(ModManagerServiceProvider::class);
        View::addNamespace('pelican-mod-manager', dirname(__DIR__, 3).'/resources/views');
        $this->app['translator']->addNamespace('pelican-mod-manager', dirname(__DIR__, 3).'/lang');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        FilamentView::registerRenderHook(
            TablesRenderHook::TOOLBAR_SEARCH_AFTER,
            fn () => view('pelican-mod-manager::components.modpack-provider-select'),
            [ModpackCatalogTable::class],
        );
        FilamentView::registerRenderHook(
            TablesRenderHook::TOOLBAR_COLUMN_MANAGER_TRIGGER_BEFORE,
            fn () => view('pelican-mod-manager::components.catalog-view-toggle'),
            [ModpackCatalogTable::class],
        );
        Http::preventStrayRequests();
    }

    public function test_modpack_version_list_reuses_recent_successes_without_caching_empty_lists_or_failures(): void
    {
        $modrinth = 'https://api.modrinth.com/v2/project/OnePack/version';
        $curseForge = 'https://api.curseforge.com/v1/mods/42/files';
        Http::fake([
            $modrinth.'?*' => Http::sequence()
                ->push(['error' => 'unavailable'], 503)
                ->push(['error' => 'disguised failure'])
                ->push([])
                ->push([['id' => 'MRv1', 'version_number' => 'one']])
                ->push([['id' => 'MRv2', 'version_number' => 'two']])
                ->push(['error' => 'new outage'], 503)
                ->push([])
                ->push([['id' => 'MRv3', 'version_number' => 'three']]),
            $curseForge.'?*' => Http::sequence()
                ->push(['data' => (object) []])
                ->push(['data' => [['id' => 7, 'fileName' => 'forge.zip']]]),
            'https://api.modrinth.com/v2/version/MRv1' => Http::response([
                'id' => 'MRv1', 'project_id' => 'DifferentPack',
            ]),
        ]);
        $catalog = app(ModpackCatalog::class);
        foreach (['modrinth:OnePack', 'modrinth:OnePack', 'curseforge:42'] as $selection) {
            try {
                $catalog->versionList($selection);
                self::fail('The provider failure must not look like an empty version list.');
            } catch (VersionSelectionException $exception) {
                self::assertSame(VersionSelectionException::UNAVAILABLE, $exception->reason);
            }
        }
        self::assertSame([], $catalog->versionList('modrinth:OnePack'));
        self::assertSame(['MRv1'], array_column($catalog->versionList('modrinth:OnePack'), 'id'));
        self::assertSame(['7'], array_column($catalog->versionList('curseforge:42'), 'id'));
        Http::assertSentCount(6);

        $this->app->forgetInstance(ModpackCatalog::class);
        $catalog = app(ModpackCatalog::class);
        self::assertSame(['MRv1'], array_column($catalog->versionList('modrinth:OnePack'), 'id'));
        self::assertSame(['7'], array_column($catalog->versionList('curseforge:42'), 'id'));
        Http::assertSentCount(6);

        // A cached row cannot authorize an exact build that no longer
        // belongs to the selected project. Do not substitute a newer build.
        self::assertNull($catalog->file(new Server(), 'modrinth', 'OnePack', 'MRv1'));
        Http::assertSent(static fn ($request): bool => $request->url() === 'https://api.modrinth.com/v2/version/MRv1');
        Http::assertSentCount(7);

        $this->travel(61)->seconds();
        self::assertSame(['MRv2'], array_column($catalog->versionList('modrinth:OnePack'), 'id'));
        Http::assertSentCount(8);

        try {
            $catalog->versionList('modrinth:OnePack', refresh: true);
            self::fail('Installing latest must not fall back to a cached preview.');
        } catch (VersionSelectionException $exception) {
            self::assertSame(VersionSelectionException::UNAVAILABLE, $exception->reason);
        }
        self::assertSame(['MRv2'], array_column($catalog->versionList('modrinth:OnePack'), 'id'));
        Http::assertSentCount(9);

        self::assertSame([], $catalog->versionList('modrinth:OnePack', refresh: true));
        self::assertSame(['MRv3'], array_column($catalog->versionList('modrinth:OnePack'), 'id'));
        Http::assertSentCount(11);
    }

    public function test_malformed_modrinth_modpack_rows_do_not_clear_a_healthy_version_preview(): void
    {
        Http::fake([
            'https://api.modrinth.com/v2/project/OnePack/version?*' => Http::sequence()
                ->push([['id' => 'MRv1', 'version_number' => 'one']])
                ->push([['error' => 'missing version data'], null])
                ->push([
                    ['id' => ['bad'], 'version_number' => 'broken'],
                    ['id' => 'MRbad', 'version_number' => ['broken']],
                    ['id' => 'MRv2', 'version_number' => 'two', 'game_versions' => ['legacy' => '1.20.1'], 'loaders' => ['legacy' => 'fabric']],
                    ['id' => 'MRv3', 'version_number' => 'three', 'game_versions' => ['1.21.1'], 'loaders' => ['fabric']],
                ]),
        ]);
        $catalog = app(ModpackCatalog::class);
        $selection = 'modrinth:OnePack';

        self::assertSame(['MRv1'], array_column($catalog->versionList($selection), 'id'));
        try {
            $catalog->versionList($selection, refresh: true);
            self::fail('An entirely malformed version list must not masquerade as an empty release list.');
        } catch (VersionSelectionException $exception) {
            self::assertSame(VersionSelectionException::UNAVAILABLE, $exception->reason);
        }

        self::assertSame(['MRv1'], array_column($catalog->versionList($selection), 'id'));
        $mixed = $catalog->versionList($selection, refresh: true);
        self::assertSame(['MRv2', 'MRv3'], array_column($mixed, 'id'));
        self::assertSame([null, '1.21.1'], array_column($mixed, 'minecraft'));
        self::assertSame([null, 'fabric'], array_column($mixed, 'loader'));
        Http::assertSentCount(3);
    }

    public function test_install_latest_opens_the_newest_release_that_fits_the_active_filters(): void
    {
        Http::fake([
            'api.modrinth.com/v2/tag/game_version' => Http::response([
                ['version' => '1.21.1', 'version_type' => 'release'],
                ['version' => '1.20.1', 'version_type' => 'release'],
            ]),
            'api.modrinth.com/v2/search*' => Http::response([
                'hits' => [['project_id' => 'OnePack', 'title' => 'Multi version pack']],
                'total_hits' => 1,
            ]),
            'https://api.modrinth.com/v2/project/OnePack/version?*' => Http::response([
                ['id' => 'MRnew', 'version_number' => 'new', 'game_versions' => ['1.21.1'], 'loaders' => ['neoforge']],
                ['id' => 'MRfab', 'version_number' => 'fabric', 'game_versions' => ['1.20.1'], 'loaders' => ['fabric']],
            ]),
        ]);
        $table = Livewire::test(ModpackCatalogTable::class, [
            'provider' => ModpackProvider::Modrinth->value,
            'targetStatePath' => 'data.mm_project',
        ])
            ->set('tableDeferredFilters.catalog_version.value', '1.20.1')
            ->set('tableDeferredFilters.catalog_loader.value', 'fabric')
            ->call('applyTableFilters');

        $table->callTableAction('install_latest', 'modrinth:OnePack');

        self::assertSame('reviewModpackPlan', $table->instance()->getMountedAction()?->getName());
        self::assertSame('MRfab', $table->instance()->getMountedAction()?->getArguments()['version_id'] ?? null);
    }

    public function test_modpack_versions_modal_distinguishes_outage_from_no_releases(): void
    {
        $providerAvailable = false;
        Http::fake([
            'api.modrinth.com/v2/search?*' => Http::response([
                'hits' => [['project_id' => 'OnePack', 'slug' => 'one-pack', 'title' => 'One Pack']],
                'total_hits' => 1,
            ]),
            'api.modrinth.com/v2/tag/game_version*' => Http::response([]),
            'api.modrinth.com/v2/project/OnePack/version?*' => static function () use (&$providerAvailable) {
                return $providerAvailable ? Http::response([]) : Http::response(['error' => 'private-detail'], 503);
            },
        ]);
        $page = Livewire::test(ModpackCatalogTable::class, [
            'mode' => ModpackCatalogTable::MODE_CREATE,
            'provider' => ModpackProvider::Modrinth->value,
        ]);
        $page->mountTableAction('versions', 'modrinth:OnePack');
        $first = $page->getMountedActionModalHtml();
        self::assertStringContainsString(trans('pelican-mod-manager::strings.version.source_error'), $first);
        self::assertStringNotContainsString('private-detail', $first);
        $page->unmountAction();
        $providerAvailable = true;

        $page->mountTableAction('versions', 'modrinth:OnePack');
        $second = $page->getMountedActionModalHtml();
        self::assertStringContainsString(trans('pelican-mod-manager::strings.modpacks.no_releases'), $second);
        self::assertStringNotContainsString(trans('pelican-mod-manager::strings.version.source_error'), $second);
    }

    /** @return array<string, array{ModpackProvider, string, ?string, ?string, ?string}> */
    public static function externalUrlCases(): array
    {
        return [
            'modrinth with slug' => [ModpackProvider::Modrinth, '1KVo5zza', 'fabulously-optimized', 'Fabulously Optimized', 'https://modrinth.com/modpack/fabulously-optimized'],
            'modrinth fallback to project id' => [ModpackProvider::Modrinth, '1KVo5zza', '', 'Fabulously Optimized', 'https://modrinth.com/modpack/1KVo5zza'],
            'modrinth rejects traversal slug' => [ModpackProvider::Modrinth, 'bad/id', '../evil', 'Bad', null],
            'curseforge with slug' => [ModpackProvider::CurseForge, '925200', 'all-the-mods-10', 'All the Mods 10', 'https://www.curseforge.com/minecraft/modpacks/all-the-mods-10'],
            'curseforge without slug returns null' => [ModpackProvider::CurseForge, '925200', '', 'All the Mods 10', null],
            'ftb with title' => [ModpackProvider::Ftb, '126', null, 'FTB Presents Direwolf20 1.21', 'https://www.feed-the-beast.com/modpacks/126-ftb-presents-direwolf20-121'],
            'ftb without title' => [ModpackProvider::Ftb, '126', null, '', 'https://www.feed-the-beast.com/modpacks/126'],
            'ftb rejects non-numeric id' => [ModpackProvider::Ftb, 'abc', null, 'Invalid', null],
            'technic with slug' => [ModpackProvider::Technic, 'tekkit-2', null, 'Tekkit 2', 'https://www.technicpack.net/modpack/tekkit-2'],
            'technic rejects traversal' => [ModpackProvider::Technic, '../tekkit', null, 'Bad', null],
            'atlauncher with safe name' => [ModpackProvider::Atlauncher, 'SevTechAges', null, 'SevTech: Ages', 'https://atlauncher.com/pack/SevTechAges'],
            'atlauncher rejects invalid characters' => [ModpackProvider::Atlauncher, 'SevTech/Ages', null, 'Bad', null],
        ];
    }

    #[DataProvider('externalUrlCases')]
    public function test_external_project_urls_resolve_safely_for_all_providers(
        ModpackProvider $provider,
        string $projectId,
        ?string $slug,
        ?string $title,
        ?string $expectedUrl,
    ): void {
        self::assertSame($expectedUrl, ModpackCatalog::externalProjectUrl($provider, $projectId, $slug, $title));
    }

    public function test_renders_unified_table_with_provider_dropdown_view_toggle_column_manager_and_right_aligned_tile_actions(): void
    {
        Http::fake([
            'api.modrinth.com/v2/tag/game_version' => Http::response([
                ['version' => '1.21.1', 'version_type' => 'release'],
            ]),
            'api.modrinth.com/v2/search*' => Http::response([
                'hits' => [
                    [
                        'project_id' => '1KVo5zza',
                        'slug' => 'fabulously-optimized',
                        'title' => 'Fabulously Optimized',
                        'description' => 'A simple Minecraft modpack focusing on performance and graphics enhancements.',
                        'icon_url' => 'https://cdn.modrinth.com/data/1KVo5zza/icon.png',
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
            ]),
        ]);

        $component = Livewire::test(ModpackCatalogTable::class, [
            'provider' => ModpackProvider::Modrinth->value,
            'query' => 'optimized',
            'selectedKey' => 'modrinth:1KVo5zza',
            'targetStatePath' => 'data.mm_project',
            'titleStatePath' => 'data.mm_project_title',
            'versionStatePath' => 'data.mm_version',
        ]);

        $html = $component->html();

        // Shared scroll container, provider dropdown (not tabs), view toggle, column manager, Filament table, no source column.
        self::assertSame(CatalogTileColumns::VIEW_LIST, $component->get('catalogView'));
        self::assertStringContainsString('mmr-table-scroll-ctn', $html);
        self::assertStringNotContainsString('fi-tabs', $html);
        self::assertStringContainsString('wire:model.live="provider"', $html);
        self::assertStringContainsString('data-mmr-view-toggle', $html);
        self::assertStringContainsString('fi-ta-col-manager', $html);
        self::assertStringContainsString('fi-ta-table', $html);
        self::assertStringNotContainsString('>Source<', $html);

        // External project page links open in a new tab via Filament's recordUrl; author links are abolished.
        self::assertStringContainsString('href="https://modrinth.com/modpack/fabulously-optimized"', $html);
        self::assertStringContainsString('href="https://modrinth.com/modpack/simply-optimized"', $html);
        self::assertStringContainsString('target="_blank"', $html);
        self::assertStringNotContainsString('modrinth.com/user/', $html);

        // Minecraft versions and loaders render as plain text without badges/borders.
        self::assertStringContainsString('1.21.1, 1.20.4 (+1)', $html);
        self::assertStringContainsString('Fabric', $html);
        self::assertStringNotContainsString('fi-ta-text-has-badges', $html);

        // Existing Mod catalog compact row actions (versions + install_latest download button).
        self::assertStringContainsString('data-mmr-swr-row-action="versions"', $html);
        self::assertStringContainsString('data-mmr-swr-row-action="install_latest"', $html);

        // Switching to tile view uses Filament's contentGrid, keeps view toggle & column manager visible,
        // right-aligns row actions, groups downloads and date_modified, omits MC version/loader,
        // preserves external project links, and avoids nested <a> tags.
        $component->call('toggleCatalogView')
            ->assertDispatched(CatalogTileColumns::VIEW_CHANGED_EVENT, view: CatalogTileColumns::VIEW_PANEL);
        self::assertSame(CatalogTileColumns::VIEW_PANEL, $component->get('catalogView'));
        $tileHtml = $component->html();
        self::assertStringContainsString('fi-ta-content-grid', $tileHtml);
        self::assertStringContainsString('fi-ta-split', $tileHtml);
        self::assertStringContainsString('fi-ta-stack', $tileHtml);
        self::assertStringContainsString('mmr-tile-stat-values', $tileHtml);
        self::assertStringNotContainsString('fi-ta-col fi-align-end', $tileHtml);
        self::assertStringContainsString('data-mmr-view-toggle', $tileHtml);
        self::assertStringContainsString('fi-ta-col-manager', $tileHtml);
        self::assertStringContainsString('Fabulously Optimized', $tileHtml);
        self::assertStringContainsString('robotkoer', $tileHtml);
        self::assertStringContainsString('href="https://modrinth.com/modpack/fabulously-optimized"', $tileHtml);
        self::assertStringContainsString('href="https://modrinth.com/modpack/simply-optimized"', $tileHtml);
        self::assertStringNotContainsString('modrinth.com/user/', $tileHtml);
        self::assertStringNotContainsString('1.21.1, 1.20.4 (+1)', $tileHtml);

        $sanitizedTileHtml = preg_replace('/<!--.*?-->|<script\b[^>]*>.*?<\/script>|<style\b[^>]*>.*?<\/style>/is', '', $tileHtml) ?? $tileHtml;
        preg_match_all('/<(\/?)a(?:\s[^>]*)?>/i', $sanitizedTileHtml, $anchorMatches);
        $anchorDepth = 0;
        $maxAnchorDepth = 0;
        foreach ($anchorMatches[1] as $closing) {
            $anchorDepth = $closing === '/' ? max(0, $anchorDepth - 1) : $anchorDepth + 1;
            $maxAnchorDepth = max($maxAnchorDepth, $anchorDepth);
        }
        self::assertLessThanOrEqual(1, $maxAnchorDepth);

        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$tileHtml);
        $xpath = new DOMXPath($dom);
        self::assertSame(0, $xpath->query('//a//a')?->length);
        self::assertSame(2, $xpath->query('//a[contains(concat(" ", normalize-space(@class), " "), " fi-ta-record-content ")]')?->length);

        // Switching back to table view restores the standard Filament table and keeps toggleable columns visible.
        $component->call('toggleCatalogView')
            ->assertDispatched(CatalogTileColumns::VIEW_CHANGED_EVENT, view: CatalogTileColumns::VIEW_LIST);
        self::assertSame(CatalogTileColumns::VIEW_LIST, $component->get('catalogView'));
        $returnedListHtml = $component->html();
        self::assertStringContainsString('fi-ta-table', $returnedListHtml);
        self::assertStringNotContainsString('fi-ta-content-grid', $returnedListHtml);
        self::assertStringContainsString('1.21.1, 1.20.4 (+1)', $returnedListHtml);
        self::assertStringContainsString('Fabric', $returnedListHtml);
        self::assertStringContainsString('1,234,567', $returnedListHtml);
        self::assertStringNotContainsString('modrinth.com/user/', $returnedListHtml);
    }

    public function test_download_action_opens_filament_plan_modal_and_submitting_advances_to_next_step(): void
    {
        $this->app->instance(PluginBackgroundRunner::class, PluginBackgroundRunner::fake());
        Schema::create('eggs', function ($table): void {
            $table->id();
            $table->string('uuid')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->text('startup')->nullable();
            $table->text('docker_images')->nullable();
            $table->timestamps();
        });
        Schema::create('egg_variables', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('egg_id');
            $table->string('name');
            $table->string('env_variable');
            $table->string('default_value')->nullable();
            $table->timestamps();
        });
        DB::table('eggs')->insert([
            'id' => 7,
            'uuid' => 'neoforge-egg-uuid',
            'name' => 'NeoForge Server',
            'startup' => 'java -jar server.jar',
            'docker_images' => json_encode(['Java 21' => 'ghcr.io/pelican-eggs/yolks:java_21']),
        ]);
        DB::table('egg_variables')->insert([
            ['egg_id' => 7, 'name' => 'MC Version', 'env_variable' => 'MC_VERSION', 'default_value' => 'latest'],
            ['egg_id' => 7, 'name' => 'NeoForge Version', 'env_variable' => 'NEOFORGE_VERSION', 'default_value' => 'latest'],
        ]);

        $latestPublished = false;
        Http::fake([
            'api.modrinth.com/v2/tag/game_version' => Http::response([
                ['version' => '1.21.1', 'version_type' => 'release'],
            ]),
            'api.curseforge.com/v1/mods/search*' => Http::response([
                'data' => [[
                    'id' => 925200,
                    'slug' => 'all-the-mods-10',
                    'name' => 'All the Mods 10',
                    'summary' => 'Kitchen sink pack.',
                    'downloadCount' => 500000,
                    'latestFilesIndexes' => [['gameVersion' => '1.21.1', 'modLoader' => 6]],
                ]],
                'pagination' => ['totalCount' => 1],
            ]),
            'api.curseforge.com/v1/mods/925200' => Http::response([
                'data' => [
                    'id' => 925200,
                    'slug' => 'all-the-mods-10',
                    'name' => 'All the Mods 10',
                    'summary' => 'Kitchen sink pack.',
                ],
            ]),
            'api.curseforge.com/v1/mods/925200/files?*' => static function () use (&$latestPublished) {
                $filename = $latestPublished ? 'ATM10-8.6.zip' : 'ATM10-8.5.zip';

                return Http::response([
                    'data' => [[
                        'id' => $latestPublished ? 9620701 : 9620600,
                        'fileName' => $filename,
                        'displayName' => $filename,
                        'releaseType' => 1,
                        'downloadCount' => 12345,
                        'fileDate' => '2026-10-01T12:00:00Z',
                        'gameVersions' => ['1.21.1', 'NeoForge'],
                        'downloadUrl' => 'https://edge.forgecdn.net/'.$filename,
                    ]],
                ]);
            },
            'api.curseforge.com/v1/mods/925200/files/9620701' => Http::response([
                'data' => [
                    'id' => 9620701,
                    'fileName' => 'ATM10-8.6.zip',
                    'displayName' => 'ATM10-8.6.zip',
                    'releaseType' => 1,
                    'gameVersions' => ['1.21.1', 'NeoForge'],
                    'downloadUrl' => 'https://edge.forgecdn.net/files/9620/701/ATM10-8.6.zip',
                ],
            ]),
            'edge.forgecdn.net/*' => Http::response('', 404),
        ]);

        // Create mode: clicking install_latest opens the Filament reviewModpackPlan modal instead of appending below catalog.
        $create = Livewire::test(ModpackCatalogTable::class, [
            'mode' => ModpackCatalogTable::MODE_CREATE,
            'provider' => ModpackProvider::CurseForge->value,
            'query' => 'All the Mods',
            'targetStatePath' => 'data.mm_project',
            'titleStatePath' => 'data.mm_project_title',
            'versionStatePath' => 'data.mm_version',
            'eggStatePath' => 'data.mm_egg',
            'confirmStatePath' => 'data.mm_confirm_compatibility',
        ]);

        // Versions modal lists releases like the Mod catalog.
        $create->mountTableAction('versions', 'curseforge:925200');
        $modalHtml = $create->getMountedActionModalHtml();
        self::assertStringContainsString('ATM10-8.5.zip', $modalHtml);
        self::assertStringContainsString('install_version_0', $modalHtml);
        $create->unmountAction();

        // A new release appears while the previous modal list is still warm.
        $latestPublished = true;
        self::assertSame('9620600', app(ModpackCatalog::class)->versionList('curseforge:925200')[0]['id']);

        // Installing latest must refresh rather than choose the previewed row.
        $create->callTableAction('install_latest', 'curseforge:925200');
        Http::assertSent(static fn ($request): bool => $request->url() === 'https://api.curseforge.com/v1/mods/925200/files/9620701');
        Http::assertNotSent(static fn ($request): bool => $request->url() === 'https://api.curseforge.com/v1/mods/925200/files/9620600');
        self::assertSame('reviewModpackPlan', $create->instance()->getMountedAction()?->getName());
        $planHtml = $create->getMountedActionModalHtml();
        self::assertStringContainsString('All the Mods 10', $planHtml);
        self::assertStringContainsString('1.21.1', $planHtml);
        self::assertStringContainsString('NeoForge', $planHtml);
        self::assertStringContainsString('Java 21', $planHtml);
        // Filament 5.12+ loads closure options through getOptionsForJs() instead of rendering them inline.
        $eggSelect = $create->instance()->getSchemaComponent('mountedActionSchema0.egg_id');
        self::assertInstanceOf(Select::class, $eggSelect);
        self::assertStringContainsString('NeoForge Server', implode("\n", $eggSelect->getOptions()));
        self::assertStringContainsString('Server compatibility could not be verified for this release.', $planHtml);
        self::assertStringContainsString('I want to try installing this release.', $planHtml);

        // Submitting the plan modal with Egg selection & confirmation sets parent fields and advances Filament Wizard step.
        $create->set('mountedActions.0.data.egg_id', '7')
            ->set('mountedActions.0.data.confirm_compatibility', true)
            ->callMountedAction()
            ->assertHasNoErrors();
        self::assertNull($create->instance()->getMountedAction());
        $jsCalls = $create->effects['xjs'] ?? [];
        $joinedJs = implode("\n", array_map(static fn (mixed $item): string => is_array($item) ? (string) ($item['expression'] ?? '') : (string) $item, $jsCalls));
        self::assertStringContainsString('curseforge:925200', $joinedJs);
        self::assertStringContainsString('9620701', $joinedJs);
        self::assertStringContainsString('data.mm_egg', $joinedJs);
        self::assertStringContainsString('data.mm_confirm_compatibility', $joinedJs);
        self::assertStringContainsString('requestNextStep', $joinedJs);

        // Server mode: install_latest opens reviewModpackPlan modal and submitting calls ModManagerPage::selectModpackRelease().
        Schema::create('servers', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('egg_id')->nullable();
            $table->string('image')->nullable();
            $table->string('startup')->nullable();
            $table->timestamps();
        });
        Schema::create('server_variables', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('server_id');
            $table->unsignedBigInteger('variable_id');
            $table->string('variable_value')->nullable();
            $table->timestamps();
        });
        DB::table('servers')->insert([
            ['id' => 10, 'egg_id' => 7, 'image' => 'ghcr.io/pelican-eggs/yolks:java_21', 'startup' => 'java -jar server.jar'],
            ['id' => 11, 'egg_id' => 7, 'image' => 'ghcr.io/pelican-eggs/yolks:java_21', 'startup' => 'java -jar server.jar'],
        ]);
        // Server 10 pins the pack's Minecraft version; server 11 keeps "latest".
        DB::table('server_variables')->insert([
            'server_id' => 10,
            'variable_id' => DB::table('egg_variables')->where('env_variable', 'MC_VERSION')->value('id'),
            'variable_value' => '1.21.1',
        ]);

        // The modal refuses what the in-place request would refuse, instead of
        // offering Install and failing after submit.
        $unpinned = Livewire::test(ModpackCatalogTable::class, [
            'mode' => ModpackCatalogTable::MODE_SERVER,
            'provider' => ModpackProvider::CurseForge->value,
            'query' => 'All the Mods',
            'serverId' => 11,
            'targetStatePath' => 'mountedActions.0.data.project',
            'titleStatePath' => 'mountedActions.0.data.project_title',
            'versionStatePath' => 'mountedActions.0.data.version',
        ]);
        $unpinned->callTableAction('install_latest', 'curseforge:925200');
        self::assertStringContainsString(
            'The server must use the same fixed Minecraft version as the selected modpack release (1.21.1).',
            $unpinned->getMountedActionModalHtml(),
        );
        $unpinned->set('mountedActions.0.data.confirm_compatibility', true)->callMountedAction();
        self::assertStringNotContainsString('selectModpackRelease', implode("\n", array_map(
            static fn (mixed $item): string => is_array($item) ? (string) ($item['expression'] ?? '') : (string) $item,
            $unpinned->effects['xjs'] ?? [],
        )));

        $server = Livewire::test(ModpackCatalogTable::class, [
            'mode' => ModpackCatalogTable::MODE_SERVER,
            'provider' => ModpackProvider::CurseForge->value,
            'query' => 'All the Mods',
            'serverId' => 10,
            'targetStatePath' => 'mountedActions.0.data.project',
            'titleStatePath' => 'mountedActions.0.data.project_title',
            'versionStatePath' => 'mountedActions.0.data.version',
        ]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $server->callTableAction('install_latest', 'curseforge:925200');
            // The plan modal evaluates the plan from many closures; the
            // server row is looked up once for the whole render.
            self::assertCount(1, array_filter(
                DB::getQueryLog(),
                static fn (array $row): bool => preg_match('/from "servers" where "servers"."id" = \\? limit 1/', $row['query']) === 1,
            ));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        self::assertSame('reviewModpackPlan', $server->instance()->getMountedAction()?->getName());
        $serverPlanHtml = $server->getMountedActionModalHtml();
        self::assertStringContainsString('All the Mods 10', $serverPlanHtml);
        self::assertStringContainsString('NeoForge Server', $serverPlanHtml);
        self::assertStringContainsString('No dedicated server ZIP was listed.', $serverPlanHtml);
        $server->set('mountedActions.0.data.confirm_compatibility', true)
            ->callMountedAction()
            ->assertHasNoErrors();
        $serverJsCalls = $server->effects['xjs'] ?? [];
        $serverJoinedJs = implode("\n", array_map(static fn (mixed $item): string => is_array($item) ? (string) ($item['expression'] ?? '') : (string) $item, $serverJsCalls));
        self::assertStringContainsString('selectModpackRelease', $serverJoinedJs);
        self::assertStringContainsString('9620701', $serverJoinedJs);
        self::assertStringContainsString('true', $serverJoinedJs);

        // The server scope and parent state paths come from the embedding page only.
        foreach (['mode' => ModpackCatalogTable::MODE_CREATE, 'serverId' => 11, 'targetStatePath' => 'data.egg_id'] as $property => $value) {
            try {
                $server->set($property, $value);
                self::fail("[$property] accepted a browser update.");
            } catch (CannotUpdateLockedPropertyException) {
            }
        }
        self::assertSame(10, $server->get('serverId'));
    }

    public function test_single_version_filter_resets_page_and_keeps_compatible_results_visible(): void
    {
        Http::fake([
            'api.modrinth.com/v2/tag/game_version' => Http::response([
                ['version' => '1.21.4', 'version_type' => 'release'],
            ]),
            'api.modrinth.com/v2/search*' => static function ($request) {
                $facets = json_decode($request['facets'], true, 512, JSON_THROW_ON_ERROR);
                $filtered = in_array(['versions:1.21.4'], $facets, true);

                return Http::response([
                    'hits' => $filtered && (int) $request['offset'] !== 0 ? [] : [[
                        'project_id' => $filtered ? 'FilteredPack' : 'AllPack',
                        'title' => $filtered ? 'Compatible version fixture' : 'Unfiltered pack fixture',
                    ]],
                    'total_hits' => $filtered ? 1 : 43,
                ]);
            },
        ]);
        $table = Livewire::test(ModpackCatalogTable::class, [
            'provider' => ModpackProvider::Modrinth->value,
            'targetStatePath' => 'data.mm_project',
        ]);
        $pageName = $table->instance()->getTablePaginationPageName();

        $table->call('setPage', 2, $pageName)
            ->set('tableDeferredFilters.catalog_version.value', '1.21.4')
            ->call('applyTableFilters')
            ->assertSee('Compatible version fixture')
            ->assertSet('paginators.'.$pageName, 1);

        // A back/forward or direct page request can still exceed the filtered
        // range. Clamp it here, not just when Apply resets the page.
        $table->call('setPage', 2, $pageName)
            ->assertSee('Compatible version fixture')
            ->assertSet('paginators.'.$pageName, 1);
        Http::assertSent(static fn ($request): bool => str_contains($request->url(), '/search')
            && (int) $request['offset'] === 0
            && str_contains($request['facets'], 'versions:1.21.4'));
    }

    public function test_server_catalog_reuses_server_lookup_when_a_page_is_corrected(): void
    {
        Schema::create('servers', fn ($table) => $table->id());
        DB::table('servers')->insert(['id' => 10]);
        Http::fake([
            'api.modrinth.com/v2/tag/game_version' => Http::response([]),
            'api.modrinth.com/v2/search*' => static fn ($request) => Http::response([
                'hits' => (int) $request['offset'] === 0 ? [['project_id' => 'OnePack', 'title' => 'Remaining pack']] : [],
                'total_hits' => 1,
            ]),
        ]);
        $table = Livewire::test(ModpackCatalogTable::class, [
            'mode' => ModpackCatalogTable::MODE_SERVER,
            'serverId' => 10,
            'provider' => ModpackProvider::Modrinth->value,
            'targetStatePath' => 'data.mm_project',
        ]);
        $pageName = $table->instance()->getTablePaginationPageName();

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $table->call('setPage', 2, $pageName)
                ->assertSee('Remaining pack')
                ->assertSet('paginators.'.$pageName, 1);

            self::assertCount(1, array_filter(DB::getQueryLog(), static fn (array $row): bool => str_contains($row['query'], 'from "servers"')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        Http::assertSent(static fn ($request): bool => str_contains($request->url(), '/search') && (int) $request['offset'] === ModpackCatalog::PAGE_SIZE);
    }

    public function test_modpack_catalog_distinguishes_cold_provider_failure_from_zero_matches(): void
    {
        Http::fake([
            'api.modrinth.com/v2/tag/game_version' => Http::response([]),
            'api.modrinth.com/v2/search*' => static fn ($request) => ($request['query'] ?? null) === 'fails-now'
                ? Http::response(['error' => 'upstream temporarily unavailable'], 503)
                : Http::response(['hits' => [], 'total_hits' => 0]),
        ]);

        $options = ['provider' => ModpackProvider::Modrinth->value, 'targetStatePath' => 'data.mm_project'];
        Livewire::test(ModpackCatalogTable::class, $options + ['query' => 'fails-now'])
            ->assertSee(trans('pelican-mod-manager::strings.modpacks.catalog_unavailable'))
            ->assertDontSee(trans('pelican-mod-manager::strings.modpacks.catalog_empty'));
        // Reopening while the failure marker is live should not misreport a
        // transient provider outage as a definitive zero or refetch it.
        Livewire::test(ModpackCatalogTable::class, $options + ['query' => 'fails-now'])
            ->assertSee(trans('pelican-mod-manager::strings.modpacks.catalog_unavailable'));
        $requests = Http::recorded(static fn ($request): bool => ($request['query'] ?? null) === 'fails-now');
        self::assertCount(1, $requests);
        Livewire::test(ModpackCatalogTable::class, $options + ['query' => 'empty-but-healthy'])
            ->assertSee(trans('pelican-mod-manager::strings.modpacks.catalog_empty'))
            ->assertDontSee(trans('pelican-mod-manager::strings.modpacks.catalog_unavailable'));
    }

    public function test_explicit_all_version_filter_omits_minecraft_version_constraint(): void
    {
        Http::fake([
            'api.modrinth.com/v2/tag/game_version' => Http::response([
                ['version' => '1.21.1', 'version_type' => 'release'],
            ]),
            'api.modrinth.com/v2/search*' => Http::response([
                'hits' => [],
                'total_hits' => 0,
            ]),
        ]);

        Livewire::test(ModpackCatalogTable::class, [
            'provider' => ModpackProvider::Modrinth->value,
            'minecraft' => CatalogFields::VERSION_ALL,
            'targetStatePath' => 'data.mm_project',
        ]);

        Http::assertSent(static function ($request): bool {
            if (!str_contains($request->url(), 'api.modrinth.com/v2/search')) {
                return false;
            }

            return !str_contains($request->url(), 'versions%3A')
                && !str_contains($request->url(), 'versions:');
        });
    }

    public function test_renders_external_links_for_curseforge_ftb_technic_and_atlauncher(): void
    {
        Http::fake([
            'api.modrinth.com/v2/tag/game_version' => Http::response([]),
            'api.curseforge.com/v1/mods/search*' => Http::response([
                'data' => [[
                    'id' => 925200,
                    'slug' => 'all-the-mods-10',
                    'name' => 'All the Mods 10',
                    'summary' => 'Kitchen sink pack.',
                    'downloadCount' => 500000,
                    'latestFilesIndexes' => [['gameVersion' => '1.21.1', 'modLoader' => 6]],
                ]],
                'pagination' => ['totalCount' => 1],
            ]),
            'api.feed-the-beast.com/v1/modpacks/public/modpack/search/*' => Http::response(['packs' => [126]]),
            'api.feed-the-beast.com/v1/modpacks/public/modpack/126' => Http::response([
                'id' => 126,
                'name' => 'FTB Direwolf20',
                'synopsis' => 'Official Direwolf20 pack.',
                'plays' => 42000,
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
        ]);

        $cases = [
            [ModpackProvider::CurseForge->value, 'All the Mods', 'https://www.curseforge.com/minecraft/modpacks/all-the-mods-10'],
            [ModpackProvider::Ftb->value, 'Direwolf', 'https://www.feed-the-beast.com/modpacks/126-ftb-direwolf20'],
            [ModpackProvider::Technic->value, 'Tekkit', 'https://www.technicpack.net/modpack/tekkit-2'],
            [ModpackProvider::Atlauncher->value, 'SevTech', 'https://atlauncher.com/pack/SevTechAges'],
        ];

        foreach ($cases as [$provider, $query, $expectedUrl]) {
            $html = Livewire::test(ModpackCatalogTable::class, [
                'provider' => $provider,
                'query' => $query,
                'targetStatePath' => 'data.mm_project',
            ])->html();

            self::assertStringContainsString('href="'.$expectedUrl.'"', $html, "Missing external link for provider {$provider}");
            self::assertStringContainsString('target="_blank"', $html, "Missing new-tab target for provider {$provider}");
        }
    }

    public function test_renders_appropriate_empty_state_messages(): void
    {
        Http::fake([
            'api.modrinth.com/v2/tag/game_version' => Http::response([]),
            'api.modrinth.com/v2/search*' => Http::response(['hits' => [], 'total_hits' => 0]),
            'api.feed-the-beast.com/v1/modpacks/public/modpack/search/*' => Http::response([], 503),
        ]);

        // Search prompt when a search-only provider has no query yet.
        Livewire::test(ModpackCatalogTable::class, [
            'provider' => ModpackProvider::Ftb->value,
            'query' => '',
            'targetStatePath' => 'data.mm_project',
        ])->assertSee(trans('pelican-mod-manager::strings.modpacks.catalog_search_prompt'));

        // Empty state when a search returns no hits.
        Livewire::test(ModpackCatalogTable::class, [
            'provider' => ModpackProvider::Modrinth->value,
            'query' => 'nonexistent',
            'targetStatePath' => 'data.mm_project',
        ])->assertSee(trans('pelican-mod-manager::strings.modpacks.catalog_empty'));

        // Unavailable message on upstream HTTP failure.
        Livewire::test(ModpackCatalogTable::class, [
            'provider' => ModpackProvider::Ftb->value,
            'query' => 'direwolf',
            'targetStatePath' => 'data.mm_project',
        ])->assertSee(trans('pelican-mod-manager::strings.modpacks.catalog_unavailable'));
    }
}
