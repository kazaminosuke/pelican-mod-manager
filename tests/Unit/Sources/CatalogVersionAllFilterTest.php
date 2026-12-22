<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Sources;

use App\Models\Egg;
use App\Models\Server;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Providers\ModManagerServiceProvider;
use Kazaminosuke\ModManager\Sources\CurseForgeSource;
use Kazaminosuke\ModManager\Sources\HangarSource;
use Kazaminosuke\ModManager\Sources\ModrinthSource;
use Kazaminosuke\ModManager\Sources\SpigotSource;
use Kazaminosuke\ModManager\Support\CatalogFields;
use Kazaminosuke\ModManager\Support\MinecraftVersionResolver;
use Kazaminosuke\ModManager\Tests\Support\ManualEggProfiles;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;

#[RunTestsInSeparateProcesses]
final class CatalogVersionAllFilterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'pelican-mod-manager.curseforge_api_key' => 'test-curseforge-credential',
        ]);
        DB::purge('sqlite');
        $this->app->register(ModManagerServiceProvider::class);
        Http::preventStrayRequests();

        Schema::create('egg_variables', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('egg_id');
            $table->string('env_variable');
            $table->string('default_value')->default('');
        });
        Schema::create('server_variables', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            $table->unsignedInteger('variable_id');
            $table->string('variable_value')->default('');
        });
        ManualEggProfiles::ensureTable();
    }

    #[TestWith([503])]
    #[TestWith([200])]
    public function test_modrinth_catalog_metadata_retries_after_a_short_endpoint_specific_backoff(int $status): void
    {
        $this->freezeTime();
        Http::fake([
            'api.modrinth.com/v2/tag/loader' => Http::sequence()->push('{}', $status, ['Content-Type' => 'application/json'])->push([
                ['name' => 'paper', 'supported_project_types' => ['mod']],
                ['name' => 'velocity', 'supported_project_types' => ['mod']],
            ]),
            'api.modrinth.com/v2/tag/game_version' => Http::response([
                ['version' => '26.4', 'version_type' => 'release'],
            ]),
        ]);
        $source = app(ModrinthSource::class);
        self::assertSame([], $source->catalogLoaderOptions(ProjectType::Plugin));
        self::assertSame([], $source->catalogLoaderOptions(ProjectType::Plugin, platforms: true));
        self::assertSame([], $source->catalogLoaderOptions(ProjectType::Plugin));
        self::assertSame(['26.4' => '26.4'], $source->catalogVersionOptions());
        Http::assertSentCount(2);
        $this->travel(11)->seconds();
        self::assertSame(['paper' => 'Paper'], $source->catalogLoaderOptions(ProjectType::Plugin));
        self::assertSame(['velocity' => 'Velocity'], $source->catalogLoaderOptions(ProjectType::Plugin, platforms: true));
        Http::assertSentCount(3);
    }

    public function test_explicit_all_disables_version_filtering_on_modrinth(): void
    {
        $server = $this->fakeServer('fabric', '1.21.1');
        self::assertSame('1.21.1', MinecraftVersionResolver::resolve($server));
        Http::fake([
            'api.modrinth.com/v2/search*' => Http::response(['hits' => [], 'total_hits' => 0]),
        ]);

        app(ModrinthSource::class)->search($server, ProjectType::Mod, 1, null, [
            'versions' => [CatalogFields::VERSION_ALL],
        ]);

        Http::assertSent(static function ($request): bool {
            $facets = $request['facets'] ?? '';

            return str_contains($request->url(), 'api.modrinth.com/v2/search')
                && is_string($facets)
                && !str_contains($facets, 'versions:');
        });
    }

    public function test_reordered_modrinth_catalog_filters_reuse_the_same_public_search_page(): void
    {
        Http::fake([
            'api.modrinth.com/v2/search*' => Http::response([
                'total_hits' => 21,
                'hits' => [['project_id' => 'Abc123', 'title' => 'Known result', 'slug' => 'known-result']],
            ]),
        ]);

        $source = app(ModrinthSource::class);
        $server = $this->fakeServer('fabric', '1.21.1');
        $filters = [
            'versions' => ['1.21.4', '1.20.6'],
            'loaders' => ['quilt', 'fabric'],
            'categories' => ['technology', 'library'],
            'exclude_disclosures' => ['telemetry', 'advertisements'],
        ];
        $oppositeOrder = array_map('array_reverse', $filters);

        $result = $source->search($server, ProjectType::Mod, 2, 'known', $filters);
        self::assertSame('Abc123', $result['hits'][0]['project_id'] ?? null);
        self::assertSame(21, $result['total_hits']);
        self::assertTrue($source->hasFreshCachedSearch($server, ProjectType::Mod, 2, 'known', $oppositeOrder));
        self::assertSame($result, $source->search($server, ProjectType::Mod, 2, 'known', $oppositeOrder));
        Http::assertSentCount(1);

        Http::assertSent(function ($request): bool {
            self::assertSame(20, (int) $request['offset']);
            $facets = json_decode($request['facets'], true, 512, JSON_THROW_ON_ERROR);
            foreach ($facets as &$group) {
                sort($group);
            }
            unset($group);
            self::assertContains(['versions:1.20.6', 'versions:1.21.4'], $facets);
            self::assertContains(['categories:fabric', 'categories:quilt'], $facets);
            self::assertContains(['categories:library', 'categories:technology'], $facets);
            self::assertContains(['disclosure_types!=advertisements'], $facets);
            self::assertContains(['disclosure_types!=telemetry'], $facets);

            return true;
        });
    }

    public function test_explicit_all_disables_version_filtering_on_curseforge(): void
    {
        $server = $this->fakeServer('fabric', '1.21.1');
        self::assertSame('1.21.1', MinecraftVersionResolver::resolve($server));
        Http::fake([
            'api.curseforge.com/v1/mods/search*' => Http::response(['data' => [], 'pagination' => ['totalCount' => 0]]),
        ]);

        app(CurseForgeSource::class)->search($server, ProjectType::Mod, 1, null, [
            'versions' => [CatalogFields::VERSION_ALL],
        ]);

        Http::assertSent(static function ($request): bool {
            return str_contains($request->url(), 'api.curseforge.com/v1/mods/search')
                && !isset($request['gameVersion'])
                && !isset($request['gameVersions']);
        });
    }

    public function test_explicit_all_disables_version_filtering_on_hangar(): void
    {
        $server = $this->fakeServer('paper', '1.21.1');
        self::assertSame('1.21.1', MinecraftVersionResolver::resolve($server));
        Http::fake([
            'hangar.papermc.io/api/v1/projects*' => Http::response(['result' => [], 'pagination' => ['count' => 0]]),
        ]);

        app(HangarSource::class)->search($server, ProjectType::Plugin, 1, null, [
            'versions' => [CatalogFields::VERSION_ALL],
        ]);

        Http::assertSent(static function ($request): bool {
            return str_contains($request->url(), 'hangar.papermc.io/api/v1/projects')
                && !isset($request['version']);
        });
    }

    public function test_explicit_all_disables_version_filtering_on_spigot(): void
    {
        $server = $this->fakeServer('paper', '1.21.1');
        self::assertSame('1.21.1', MinecraftVersionResolver::resolve($server));
        Http::fake([
            'api.spiget.org/v2/resources*' => Http::response([]),
        ]);

        app(SpigotSource::class)->search($server, ProjectType::Plugin, 1, null, [
            'versions' => [CatalogFields::VERSION_ALL],
        ]);

        Http::assertSent(static function ($request): bool {
            return str_contains($request->url(), 'api.spiget.org/v2/resources')
                && !str_contains($request->url(), '/for/1.21.1');
        });
    }

    private function fakeServer(string $loader, string $minecraftVersion): Server
    {
        $varId = DB::table('egg_variables')->insertGetId([
            'egg_id' => 1,
            'env_variable' => 'MINECRAFT_VERSION',
            'default_value' => $minecraftVersion,
        ]);
        DB::table('server_variables')->insert([
            'server_id' => 1,
            'variable_id' => $varId,
            'variable_value' => $minecraftVersion,
        ]);

        $egg = (new Egg())->forceFill([
            'id' => 1,
            'name' => ucfirst($loader),
            'tags' => ['minecraft', $loader],
            'features' => [],
        ]);
        $egg->setRelation('variables', collect());
        $server = (new Server())->forceFill([
            'id' => 1,
            'egg_id' => 1,
        ]);
        $server->setRelation('egg', $egg);

        return $server;
    }
}
