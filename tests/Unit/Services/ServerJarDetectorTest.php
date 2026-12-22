<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use App\Models\Egg;
use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Kazaminosuke\ModManager\Services\ServerJarDetector;
use Kazaminosuke\ModManager\Support\EggProfileRegistry;
use Kazaminosuke\ModManager\Support\EggProfileResolver;
use Kazaminosuke\ModManager\Support\WingsRemoteFilesystem;
use Kazaminosuke\ModManager\Tests\Support\ManualEggProfiles;
use Mockery;
use PHPUnit\Framework\TestCase;

class ServerJarDetectorTest extends TestCase
{
    private const JAR = 'fake paper server jar bytes';

    private Container $previousContainer;

    private mixed $previousFacadeApplication;

    private Repository $cache;

    private int $reads = 0;

    private int $size;

    private static ?Capsule $capsule = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $container = new Container();
        $container->instance('config', new Config(['pelican-mod-manager' => [
            'mcjars_detection_enabled' => true,
            'mcjars_api_url' => 'https://mcjars.test',
            'egg_autodetect_enabled' => true,
        ]]));
        $factory = new Factory();
        $container->instance(Factory::class, $factory);
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        Http::swap($factory);
        Http::preventStrayRequests();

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
        Capsule::table('mod_manager_egg_profiles')->delete();

        $this->cache = new Repository(new ArrayStore());
        $container->instance(ServerJarDetector::class, $this->detector());
        $this->size = strlen(self::JAR);
        ServerJarDetector::clearRequestState();
    }

    protected function tearDown(): void
    {
        ServerJarDetector::clearRequestState();
        EggProfileRegistry::clear();
        EggProfileResolver::clear();
        Container::setInstance($this->previousContainer);
        Facade::setFacadeApplication($this->previousFacadeApplication);
        Mockery::close();

        parent::tearDown();
    }

    public function test_a_changed_jar_is_hashed_once_and_looked_up_once(): void
    {
        Http::fake(['https://mcjars.test/api/v3/builds/*' => Http::response(['build' => [
            'type' => 'PURPUR', 'version_id' => '1.21.4', 'name' => '2416',
        ]])]);
        $server = $this->server(1);

        $this->detector()->refresh($server, $this->repository());
        $match = $this->detector()->storedMatch($server);

        self::assertSame('plugin', $match['project_type'] ?? null);
        self::assertSame('purpur', $match['loader'] ?? null);
        self::assertSame('1.21.4', $match['minecraft'] ?? null);
        self::assertSame(1, $this->reads);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://mcjars.test/api/v3/builds/'.hash('sha256', self::JAR));

        // Same size and time: no file transfer and no lookup, even when forced.
        $this->detector()->refresh($server, $this->repository(), force: true);
        self::assertSame(1, $this->reads);
        Http::assertSentCount(1);

        // A replaced JAR is hashed again; its hash is new, so MCJars is asked.
        $this->size++;
        $this->detector()->refresh($server, $this->repository(), force: true);
        self::assertSame(2, $this->reads);
    }

    public function test_an_mcjars_outage_keeps_everything_working_and_is_retried_later(): void
    {
        Http::fake(['https://mcjars.test/*' => Http::response('', 503)]);
        $server = $this->server(2);

        $this->detector()->refresh($server, $this->repository());

        self::assertNull($this->detector()->storedMatch($server));
        self::assertSame(ServerJarDetector::STATUS_UNAVAILABLE, $this->detector()->stored($server)['status'] ?? null);
    }

    public function test_an_unknown_hash_is_remembered(): void
    {
        Http::fake(['https://mcjars.test/*' => Http::response(['errors' => ['build not found']], 404)]);
        $server = $this->server(3);

        $this->detector()->refresh($server, $this->repository());
        ServerJarDetector::clearRequestState();
        $this->cache->forget('mod-manager:server-jar:v1:srv-3');
        $this->detector()->refresh($server, $this->repository());

        self::assertSame(ServerJarDetector::STATUS_UNKNOWN, $this->detector()->stored($server)['status'] ?? null);
        Http::assertSentCount(1);
    }

    public function test_a_disabled_check_reads_nothing(): void
    {
        Container::getInstance()->make('config')->set('pelican-mod-manager.mcjars_detection_enabled', false);
        Http::fake();

        $this->detector()->refresh($this->server(4), $this->repository(listed: false));

        self::assertSame(0, $this->reads);
        Http::assertNothingSent();
    }

    public function test_a_match_fills_in_only_for_an_egg_that_was_not_identified_exactly(): void
    {
        EggProfileRegistry::seed([[
            'id' => 'paper',
            'match' => ['uuid' => ['paper-uuid'], 'name_aliases' => ['paper'], 'variable_signatures' => []],
            'status' => 'resolved', 'project_type' => 'plugin', 'loader' => 'paper', 'is_proxy' => false,
            'minecraft_version_variables' => ['MINECRAFT_VERSION'],
        ]]);
        $this->cache->forever('mod-manager:server-jar:v1:srv-5', ['status' => 'match', 'type' => 'MOHIST', 'minecraft' => '1.20.1']);
        $this->cache->forever('mod-manager:server-jar:v1:srv-6', ['status' => 'match', 'type' => 'PURPUR', 'minecraft' => '1.21.4']);

        $unknownEgg = EggProfileResolver::resolve($this->server(5, uuid: 'custom-uuid', name: 'My custom egg'));
        self::assertSame('server_jar', $unknownEgg->source);
        self::assertSame('forge', $unknownEgg->loader);
        self::assertSame('spigot', $unknownEgg->pluginLoader);
        self::assertSame('1.20.1', $unknownEgg->minecraftVersionOverride);

        // The Paper egg matched by UUID stays Paper; diagnostics show the clash.
        $paper = EggProfileResolver::resolve($this->server(6, uuid: 'paper-uuid', name: 'Paper'));
        self::assertSame('uuid', $paper->source);
        self::assertSame('paper', $paper->loader);
    }

    private function detector(): ServerJarDetector
    {
        return new ServerJarDetector($this->cache, $this->files());
    }

    private function files(): WingsRemoteFilesystem
    {
        $files = Mockery::mock(WingsRemoteFilesystem::class)->makePartial();
        $files->shouldReceive('findListedFile')->andReturnUsing(fn (): ?array => $this->listed
            ? ['name' => 'server.jar', 'size' => $this->size, 'modified' => '2026-12-20T00:00:00Z', 'file' => true]
            : null);
        $files->shouldReceive('readStream')->andReturnUsing(function () {
            $this->reads++;

            return Utils::streamFor(self::JAR.str_repeat('x', $this->size - strlen(self::JAR)));
        });

        return $files;
    }

    private bool $listed = true;

    private function repository(bool $listed = true): DaemonFileRepository
    {
        $this->listed = $listed;

        return Mockery::mock(DaemonFileRepository::class);
    }

    private function server(int $id, string $uuid = 'egg-uuid', string $name = 'Paper'): Server
    {
        $egg = new Egg();
        $egg->forceFill(['id' => $id, 'uuid' => $uuid, 'name' => $name, 'tags' => ['minecraft'], 'features' => []]);
        $egg->setRelation('variables', collect());
        $server = new Server();
        $server->forceFill(['id' => $id, 'egg_id' => $id, 'uuid' => 'srv-'.$id]);
        $server->setRelation('egg', $egg);

        return $server;
    }
}
