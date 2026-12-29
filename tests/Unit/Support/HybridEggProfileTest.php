<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Support;

use App\Models\Egg;
use App\Models\Server;
use Illuminate\Config\Repository as LaravelConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Kazaminosuke\ModManager\Enums\MinecraftLoader;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Models\ModManagerEggProfile;
use Kazaminosuke\ModManager\Support\EggProfileRegistry;
use Kazaminosuke\ModManager\Support\EggProfileResolver;
use Kazaminosuke\ModManager\Tests\Support\ManualEggProfiles;
use PHPUnit\Framework\TestCase;

/** Hybrid and variable-driven eggs from the shipped profile database. */
class HybridEggProfileTest extends TestCase
{
    private const MOHIST = '4f2bddcc-90ce-4cac-8ad7-fafa0d91381b';

    private const SPONGE = 'f0d2f88f-1ff3-42a0-b03f-ac44c5571e6d';

    private const PAPER = '5da37ef6-58da-4169-90a6-e683e1721247';

    private ?Container $previousContainer = null;

    private static ?Capsule $capsule = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $container = new Container();
        $container->instance('config', new LaravelConfigRepository(['pelican-mod-manager' => ['egg_autodetect_enabled' => true]]));
        Container::setInstance($container);

        if (self::$capsule === null) {
            self::$capsule = new Capsule();
            self::$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
            self::$capsule->setAsGlobal();
            self::$capsule->bootEloquent();
        }
        $schema = Capsule::schema();
        $schema->dropIfExists('egg_variables');
        $schema->dropIfExists('server_variables');
        $schema->create('egg_variables', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('egg_id');
            $table->string('env_variable');
            $table->string('default_value')->default('');
        });
        $schema->create('server_variables', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            $table->unsignedInteger('variable_id');
            $table->string('variable_value')->nullable();
        });
        ManualEggProfiles::ensureTable();

        $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/resources/egg-profiles.json'), true);
        EggProfileRegistry::seed($decoded['profiles']);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);
        EggProfileRegistry::clear();
        EggProfileResolver::clear();

        parent::tearDown();
    }

    public function test_mohist_egg_manages_forge_mods_and_spigot_plugins(): void
    {
        $server = $this->server(1, self::MOHIST, ['PROJECT' => ['mohist', null]]);

        self::assertSame(ProjectType::Mod, ProjectType::fromServer($server));
        self::assertSame(MinecraftLoader::Forge, MinecraftLoader::fromServer($server));
        self::assertSame('spigot', ProjectType::Plugin->getLoaderSlug($server));
        self::assertSame('forge', ProjectType::Mod->getLoaderSlug($server));
        self::assertTrue(ProjectType::supportsHybridPlugins($server));
    }

    public function test_mohist_egg_set_to_banner_runs_fabric(): void
    {
        $server = $this->server(2, self::MOHIST, ['PROJECT' => ['mohist', 'banner']]);

        self::assertSame(MinecraftLoader::Fabric, MinecraftLoader::fromServer($server));
        self::assertSame('spigot', ProjectType::Plugin->getLoaderSlug($server));
    }

    public function test_sponge_egg_set_to_spongeforge_becomes_a_forge_mod_server(): void
    {
        $vanilla = $this->server(3, self::SPONGE, ['SPONGE_TYPE' => ['spongevanilla', null]]);
        self::assertSame(ProjectType::Plugin, ProjectType::fromServer($vanilla));
        self::assertSame(MinecraftLoader::Sponge, MinecraftLoader::fromServer($vanilla));

        $forge = $this->server(4, self::SPONGE, ['SPONGE_TYPE' => ['spongevanilla', 'spongeforge']]);
        self::assertSame(ProjectType::Mod, ProjectType::fromServer($forge));
        self::assertSame(MinecraftLoader::Forge, MinecraftLoader::fromServer($forge));
        // Sponge plugins share mods/ with the mods, so there is no plugin page.
        self::assertFalse(ProjectType::supportsHybridPlugins($forge));
    }

    public function test_a_plain_paper_egg_is_not_a_hybrid(): void
    {
        $server = $this->server(5, self::PAPER, []);

        self::assertSame(ProjectType::Plugin, ProjectType::fromServer($server));
        self::assertFalse(ProjectType::supportsHybridPlugins($server));
        self::assertSame('paper', ProjectType::Plugin->getLoaderSlug($server));
    }

    public function test_official_calcite_egg_uses_its_own_plugin_bundles(): void
    {
        $server = $this->server(6, 'e102ee2d-b587-461a-9ca0-735ac93b59c8', []);

        self::assertSame(ProjectType::Plugin, ProjectType::fromServer($server));
        self::assertSame(MinecraftLoader::Calcite, MinecraftLoader::fromServer($server));
        self::assertSame('.calcite', ProjectType::Plugin->getFileExtension($server));
    }

    public function test_a_manual_hybrid_profile_adds_the_plugins_page(): void
    {
        $server = $this->server(7, 'homebrew-hybrid-uuid', []);
        ModManagerEggProfile::query()->create([
            'egg_id' => 7,
            'project_type' => 'mod',
            'loader' => 'neoforge',
            'plugin_loader' => 'paper',
            'supports_datapacks' => false,
        ]);

        self::assertSame(ProjectType::Mod, ProjectType::fromServer($server));
        self::assertSame('neoforge', ProjectType::Mod->getLoaderSlug($server));
        self::assertSame('paper', ProjectType::Plugin->getLoaderSlug($server));
        self::assertTrue(ProjectType::supportsHybridPlugins($server));
    }

    public function test_a_manual_mod_profile_without_a_plugin_loader_stays_mods_only(): void
    {
        $server = $this->server(8, 'homebrew-forge-uuid', []);
        ModManagerEggProfile::query()->create([
            'egg_id' => 8,
            'project_type' => 'mod',
            'loader' => 'forge',
            'supports_datapacks' => false,
        ]);

        self::assertFalse(ProjectType::supportsHybridPlugins($server));
    }

    public function test_a_manual_profile_lets_a_shipped_hybrid_become_mods_only(): void
    {
        $server = $this->server(9, self::MOHIST, ['PROJECT' => ['mohist', null]]);
        ModManagerEggProfile::query()->create([
            'egg_id' => 9,
            'project_type' => 'mod',
            'loader' => 'forge',
            'supports_datapacks' => false,
        ]);

        self::assertFalse(ProjectType::supportsHybridPlugins($server));
    }

    /** @param array<string, array{string, string|null}> $variables name => [egg default, server value] */
    private function server(int $id, string $uuid, array $variables): Server
    {
        foreach ($variables as $name => [$default, $value]) {
            $variableId = Capsule::table('egg_variables')->insertGetId(['egg_id' => $id, 'env_variable' => $name, 'default_value' => $default]);
            if ($value !== null) {
                Capsule::table('server_variables')->insert(['server_id' => $id, 'variable_id' => $variableId, 'variable_value' => $value]);
            }
        }

        $egg = new Egg();
        $egg->forceFill(['id' => $id, 'uuid' => $uuid, 'name' => 'Egg', 'features' => [], 'tags' => ['minecraft']]);
        $egg->setRelation('variables', collect());
        $server = new Server();
        $server->forceFill(['id' => $id, 'egg_id' => $id]);
        $server->setRelation('egg', $egg);

        return $server;
    }
}
