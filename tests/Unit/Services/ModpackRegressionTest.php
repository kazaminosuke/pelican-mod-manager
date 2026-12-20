<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Filament\FilamentManager;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Exceptions\ModpackException;
use Kazaminosuke\ModManager\Filament\Server\Pages\ModManagerPage;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Services\ModpackDeployment;
use Kazaminosuke\ModManager\Services\ModpackInstaller;
use Kazaminosuke\ModManager\Services\ModpackRuntime;
use Kazaminosuke\ModManager\Sources\CurseForgeSource;
use Kazaminosuke\ModManager\Support\InstalledOperationState;
use Kazaminosuke\ModManager\Support\Modpacks\ModpackArchive;
use Kazaminosuke\ModManager\Support\Modpacks\ModpackDelta;
use Kazaminosuke\ModManager\Support\PluginBackgroundRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

require_once __DIR__.'/ModpackDeploymentTest.php';

final class ModpackRegressionTest extends TestCase
{
    public function test_missing_tracked_required_jar_can_be_reinstalled(): void
    {
        $path = 'mods/required.jar';
        $old = [$path => ['identity' => 'original', 'sha256' => hash('sha256', 'old')]];
        $new = [$path => ['identity' => 'new', 'sha256' => hash('sha256', 'new'), 'size' => 3]];
        $plan = ModpackDelta::plan($old, $new, static fn () => null);

        self::assertSame('add', $plan[$path]['action'], 'The absent path can be safely filled. No live file would be replaced.');
    }

    public function test_switch_does_not_silently_retain_old_executable_scripts(): void
    {
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $deployment = new ModpackDeployment($wings, $store);
        $guard = static fn () => null;
        $old = ['provider' => 'modrinth', 'pack_id' => 'pack-a', 'version_id' => '1'];
        $new = ['provider' => 'modrinth', 'pack_id' => 'pack-b', 'version_id' => '2', 'switch' => true];
        $oldScript = 'kubejs/server_scripts/recipes.js';
        $newScript = 'kubejs/server_scripts/new.js';
        $deployment->run($server, $repo, $old, [$oldScript => $this->file('old script')], null, false, null, $guard);
        $preview = $deployment->run($server, $repo, $new, [$newScript => $this->file('new script')], null, true, null, $guard);

        $deployment->run($server, $repo, $new, [$newScript => $this->file('new script')], $preview['digest'], false, 'backup', $guard);

        self::assertSame('pack-b', $store->data['inventory']['pack_id']);
        self::assertArrayHasKey($newScript, $wings->files);
        self::assertArrayNotHasKey($oldScript, $wings->files,
            'A pack-owned executable requires an explicit retention decision or removal on a switch.');
    }

    public function test_update_blocks_edited_obsolete_scripts_and_preserves_operator_config(): void
    {
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $deployment = new ModpackDeployment($wings, $store);
        $guard = static fn () => null;
        $first = ['provider' => 'modrinth', 'pack_id' => 'pack-a', 'version_id' => '1'];
        $next = ['provider' => 'modrinth', 'pack_id' => 'pack-a', 'version_id' => '2'];
        $script = 'kubejs/server_scripts/removed.js';
        $config = 'config/example.toml';
        $deployment->run($server, $repo, $first, [$script => $this->file('default script'), $config => $this->file('default config')], null, false, null, $guard);
        $wings->files[$script] = 'edited script';
        $wings->files[$config] = 'edited config';

        $preview = $deployment->run($server, $repo, $next, [], null, true, null, $guard);

        self::assertSame([$script], $preview['blocking_conflicts']);
        self::assertSame('preserve', $preview['paths'][$config]);
        try {
            $deployment->run($server, $repo, $next, [], $preview['digest'], false, 'backup', $guard);
            self::fail('An edited executable removed by the new release must be resolved before apply.');
        } catch (ModpackException $error) {
            self::assertStringContainsString('Conflicting active files', $error->getMessage());
        }
        self::assertSame('1', $store->data['inventory']['version_id']);
        self::assertSame('edited script', $wings->files[$script]);
        self::assertSame('edited config', $wings->files[$config]);
    }

    public function test_oversize_server_override_does_not_fall_back_to_shared_client_config(): void
    {
        $json = ['formatVersion' => 1, 'game' => 'minecraft', 'files' => []];
        $zip = $this->zip([
            'modrinth.index.json' => json_encode($json, JSON_THROW_ON_ERROR),
            'server-overrides/config/sides.toml' => str_repeat('s', 2_000_001),
            'overrides/config/sides.toml' => 'mode = "client"',
        ]);
        try {
            $this->expectException(ModpackException::class);
            $this->expectExceptionMessage('Server override [config/sides.toml] exceeds');
            ModpackArchive::read($zip, strict: true);
        } finally {
            unlink($zip);
        }
    }

    public function test_required_unmanaged_download_stops_archive_installation(): void
    {
        $old = Container::getInstance();
        $container = new Container();
        Container::setInstance($container);
        $wings = new DeploymentWings();
        $inventory = new DeploymentInventory();
        $container->instance(ModpackDeployment::class, new ModpackDeployment($wings, $inventory));
        $zip = $this->zip(['modrinth.index.json' => json_encode([
            'formatVersion' => 1, 'game' => 'minecraft',
            'dependencies' => ['minecraft' => '1.20.1', 'fabric-loader' => '0.15.0'],
            'files' => [['path' => 'libraries/required.bin', 'env' => ['server' => 'required'],
                'downloads' => ['https://cdn.modrinth.com/required.bin']]],
        ], JSON_THROW_ON_ERROR)]);
        try {
            $installer = new ModpackInstaller($wings, $this->createStub(CurseForgeSource::class));
            $this->expectException(ModpackException::class);
            $installer->deploy(new Server(), $this->createStub(DaemonFileRepository::class), $zip,
                ['provider' => 'modrinth', 'pack_id' => 'pack', 'version_id' => '1', 'server_pack' => false],
                'fabric', '1.20.1', false, null, null, static fn () => null);
        } finally {
            Container::setInstance($old);
            unlink($zip);
        }
    }

    public function test_dedicated_server_zip_requires_its_own_declared_loader_build(): void
    {
        $old = Container::getInstance();
        $container = new Container();
        Container::setInstance($container);
        $wings = new DeploymentWings();
        $container->instance(ModpackDeployment::class, new ModpackDeployment($wings, new DeploymentInventory()));
        $zip = $this->zip([
            'variables.txt' => "MINECRAFT_VERSION=1.20.1\nMODLOADER=Fabric\nMODLOADER_VERSION=0.16.1\n",
            'config/server.toml' => 'fixture',
        ]);
        try {
            $installer = new ModpackInstaller($wings, $this->createStub(CurseForgeSource::class));
            $this->expectException(ModpackException::class);
            $installer->deploy(new Server(), $this->createStub(DaemonFileRepository::class), $zip,
                ['provider' => 'curseforge', 'pack_id' => '123', 'version_id' => '2', 'server_pack' => true,
                    'loader' => 'fabric', 'minecraft_version' => '1.20.1', 'loader_version' => '0.15.0'],
                'fabric', '1.20.1', true, null, null, static fn () => null, ['LOADER_VERSION' => '0.15.0']);
        } finally {
            Container::setInstance($old);
            unlink($zip);
        }
    }

    public function test_waiting_for_modpack_approval_does_not_hide_an_active_installed_scan(): void
    {
        $oldContainer = Container::getInstance();
        $oldFacade = Facade::getFacadeApplication();
        $container = new Container();
        $server = new Server();
        $server->forceFill(['id' => 42]);
        $filament = new FilamentManager();
        $filament->setTenant($server, true);
        $container->instance('filament', $filament);
        $operations = new InstalledOperationManager(new Repository(new ArrayStore()), new Config(), runner: PluginBackgroundRunner::fake());
        $container->instance(InstalledOperationManager::class, $operations);
        $page = new class extends ModManagerPage
        {
            protected static function detectProjectType(Server $server): ?ProjectType
            {
                return ProjectType::Mod;
            }

            public function observe(InstalledOperationState $scan, InstalledOperationState $waiting): ?InstalledOperationState
            {
                $this->preloadedModpackOperationState = $waiting;

                return $this->refreshInstalledOperationState($scan, preloaded: true);
            }
        };
        $page->activeTab = 'installed';
        $scan = InstalledOperationState::queued(InstalledOperationManager::OPERATION_SCAN, 42, ProjectType::Mod)->running();
        $waiting = InstalledOperationState::queued(InstalledOperationManager::OPERATION_MODPACK, 42, ProjectType::Mod)
            ->waitingForFiles(InstalledOperationState::STATUS_WAITING_REVIEW);
        try {
            Container::setInstance($container);
            Facade::setFacadeApplication($container);
            Facade::clearResolvedInstances();
            $selected = $page->observe($scan, $waiting);
            self::assertTrue($page->pollInstalledOperations, 'The active scan still needs its polling cycle. Actual selected state: '.$selected?->status);
        } finally {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($oldFacade);
            Container::setInstance($oldContainer);
        }
    }

    public function test_modern_loader_must_match_arguments_and_library_after_pelican_completes_installation(): void
    {
        $server = (new Server())->forceFill(['startup' => 'java @unix_args.txt']);
        $repo = $this->createStub(DaemonFileRepository::class);
        $wings = new DeploymentWings();
        $jar = 'libraries/net/neoforged/neoforge/21.1.266/neoforge-21.1.266-universal.jar';
        $wings->files = ['unix_args.txt' => "-cp $jar\n--fml.mcVersion 1.21.1\n", $jar => "PK\x03\x04"];
        $runtime = new ModpackRuntime($wings);

        $runtime->assertInstalled($server, $repo, 'neoforge', '1.21.1', '21.1.266', []);
        $this->expectException(ModpackException::class);
        $this->expectExceptionMessage('startup arguments do not match');
        $runtime->assertInstalled($server, $repo, 'neoforge', '1.21.1', '21.1.267', ['NEOFORGE_VERSION' => '21.1.267']);
    }

    public static function officialForgeArguments(): array
    {
        return [
            'Forge' => ['forge', '1.20.1', '47.3.0', 'forgeVersion', 'minecraftforge/forge/1.20.1-47.3.0/forge-1.20.1-47.3.0-server.jar'],
            'Forge current-directory path' => ['forge', '1.20.1', '47.3.0', 'forgeVersion', 'minecraftforge/forge/1.20.1-47.3.0/forge-1.20.1-47.3.0-server.jar', true],
            'early NeoForge' => ['neoforge', '1.20.1', '47.1.106', 'forgeVersion', 'neoforged/forge/1.20.1-47.1.106/forge-1.20.1-47.1.106-server.jar'],
            'NeoForge' => ['neoforge', '1.21.1', '21.1.266', 'neoForgeVersion', 'neoforged/neoforge/21.1.266/neoforge-21.1.266-server.jar'],
            'NeoForge current-directory path' => ['neoforge', '1.21.1', '21.1.266', 'neoForgeVersion', 'neoforged/neoforge/21.1.266/neoforge-21.1.266-server.jar', true],
            'last NeoForge server classifier' => ['neoforge', '1.21.10', '21.10.36-beta', 'neoForgeVersion', 'neoforged/neoforge/21.10.36-beta/neoforge-21.10.36-beta-server.jar'],
        ];
    }

    #[DataProvider('officialForgeArguments')]
    public function test_official_forge_and_neoforge_arguments_use_the_patched_server_jar(
        string $loader, string $minecraft, string $build, string $flag, string $jar, bool $explicitCurrentDirectory = false,
    ): void {
        $wings = new DeploymentWings();
        $library = 'libraries/net/'.$jar;
        $args = dirname($library).'/unix_args.txt';
        $wings->files = [$args => "--launchTarget forgeserver\n--fml.$flag $build\n--fml.mcVersion $minecraft\n", $library => "PK\x03\x04"];
        $argument = $explicitCurrentDirectory ? '"@./'.$args.'"' : '@'.$args;
        $server = (new Server())->forceFill(['startup' => 'java '.$argument.' nogui']);
        $repo = $this->createStub(DaemonFileRepository::class);
        $runtime = new ModpackRuntime($wings);

        $runtime->assertInstalled($server, $repo, $loader, $minecraft, $build, []);
        $wings->files[$args] = str_replace("--fml.mcVersion $minecraft", '--fml.mcVersion 1.19.4', $wings->files[$args]);
        $this->expectException(ModpackException::class);
        $this->expectExceptionMessage('startup arguments do not match');
        $runtime->assertInstalled($server, $repo, $loader, $minecraft, $build, []);
    }

    public static function splitNeoForgeProfiles(): array
    {
        return [
            'first split profile' => ['1.21.10', '21.10.37-beta', true],
            'unobfuscated release' => ['26.3', '26.3.0.119', false],
        ];
    }

    #[DataProvider('splitNeoForgeProfiles')]
    public function test_split_neoforge_requires_both_matching_runtime_jars(string $minecraft, string $build, bool $nested): void
    {
        $wings = new DeploymentWings();
        $runtime = new ModpackRuntime($wings);
        $repo = $this->createStub(DaemonFileRepository::class);
        $base = "libraries/net/neoforged/neoforge/$build";
        $args = $nested ? "$base/unix_args.txt" : 'unix_args.txt';
        $server = (new Server())->forceFill(['startup' => 'java @'.$args.' nogui']);
        $patched = "libraries/net/neoforged/minecraft-server-patched/$build/minecraft-server-patched-$build.jar";
        $universal = "$base/neoforge-$build-universal.jar";
        $wings->files = [
            $args => "net.neoforged.fml.startup.Server\n--fml.neoForgeVersion $build\n--fml.mcVersion $minecraft\n",
            $patched => "PK\x03\x04", $universal => "PK\x03\x04",
        ];
        $runtime->assertInstalled($server, $repo, 'neoforge', $minecraft, $build, []);

        // A legacy classifier or a JAR left by a different build does not
        // prove that the selected install finished.
        $wings->files["$base/neoforge-$build-server.jar"] = "PK\x03\x04";
        $wings->files['libraries/net/neoforged/minecraft-server-patched/26.3.0.118/minecraft-server-patched-26.3.0.118.jar'] = "PK\x03\x04";
        foreach ([$patched, $universal] as $missing) {
            unset($wings->files[$missing]);
            try {
                $runtime->assertInstalled($server, $repo, 'neoforge', $minecraft, $build, []);
                self::fail("The incomplete runtime without $missing must not be accepted.");
            } catch (ModpackException $error) {
                self::assertStringContainsString($missing, $error->getMessage());
            }
            $wings->files[$missing] = "PK\x03\x04";
        }

        foreach (["-cp $universal", "--fml.neoForgeVersion $build", "--fml.neoForgeVersion 26.3.0.118\n--fml.mcVersion $minecraft"] as $invalid) {
            $wings->files[$args] = $invalid;
            try {
                $runtime->assertInstalled($server, $repo, 'neoforge', $minecraft, $build, []);
                self::fail('Partial or mismatched startup arguments must not verify a split NeoForge installation.');
            } catch (ModpackException $error) {
                self::assertStringContainsString('startup arguments do not match', $error->getMessage());
            }
        }
    }

    public function test_forge_shim_requires_the_pinned_launcher_and_both_runtime_artifacts(): void
    {
        $wings = new DeploymentWings();
        $runtime = new ModpackRuntime($wings);
        $repo = $this->createStub(DaemonFileRepository::class);
        $coordinate = '26.3-66.1.11';
        $base = "net/minecraftforge/forge/$coordinate";
        $shim = "forge-$coordinate-shim.jar";
        $files = ['unix_args.txt' => "-XX:+UseCompactObjectHeaders -jar $shim\n"];
        $list = '';
        foreach (['server', 'universal'] as $type) {
            $path = "$base/forge-$coordinate-$type.jar";
            $files["libraries/$path"] = "PK\x03\x04$type";
            $list .= hash('sha256', $files["libraries/$path"])."\tnet.minecraftforge:forge:$coordinate:$type\t$path\n";
        }
        $main = 'net.minecraftforge.bootstrap.shim.Main';
        $files[$shim] = $this->forgeShim($main, $list);
        $wings->files = $files;
        $server = (new Server())->forceFill(['startup' => 'java @unix_args.txt nogui']);
        $runtime->assertInstalled($server, $repo, 'forge', '26.3', $coordinate, []);
        $nested = "libraries/$base/unix_args.txt";
        $wings->files[$nested] = $files['unix_args.txt'];
        $runtime->assertInstalled((new Server())->forceFill(['startup' => "java @$nested"]), $repo, 'forge', '26.3', '66.1.11', []);

        foreach ([$shim, "libraries/$base/forge-$coordinate-server.jar", "libraries/$base/forge-$coordinate-universal.jar"] as $missing) {
            $wings->files = $files;
            unset($wings->files[$missing]);
            try {
                $runtime->assertInstalled($server, $repo, 'forge', '26.3', $coordinate, []);
                self::fail("The incomplete installation without $missing must not be accepted.");
            } catch (ModpackException $error) {
                self::assertStringContainsString($missing, $error->getMessage());
            }
        }
        foreach ([
            $this->forgeShim('net.minecraftforge.bootstrap.Main', $list),
            $this->forgeShim($main, str_replace("$coordinate:server", '26.3-66.1.10:server', $list)),
            $this->forgeShim($main, str_replace('universal.jar', 'server.jar', $list)),
        ] as $invalid) {
            $wings->files = [$shim => $invalid] + $files;
            try {
                $runtime->assertInstalled($server, $repo, 'forge', '26.3', $coordinate, []);
                self::fail('A different launcher or mismatched library list must not verify a Forge installation.');
            } catch (ModpackException $error) {
                self::assertStringContainsString('Forge bootstrap shim', $error->getMessage());
            }
        }
        $wings->files = $files;
        $this->expectException(ModpackException::class);
        $this->expectExceptionMessage('startup arguments do not match');
        $runtime->assertInstalled($server, $repo, 'forge', '26.3', '66.1.10', []);
    }

    public function test_fabric_launcher_requires_intermediary_only_for_obfuscated_minecraft(): void
    {
        $wings = new DeploymentWings();
        $loader = 'libraries/net/fabricmc/fabric-loader/0.18.4/fabric-loader-0.18.4.jar';
        $launcher = $this->zip([
            'META-INF/MANIFEST.MF' => "Main-Class: net.fabricmc.loader.impl.launch.server.FabricServerLauncher\r\n"
                ."Class-Path: $loader\r\n",
        ]);
        try {
            $wings->files = ['server.jar' => (string) file_get_contents($launcher), $loader => "PK\x03\x04", 'minecraft-server.jar' => "PK\x03\x04"];
        } finally {
            unlink($launcher);
        }

        $server = (new Server())->forceFill(['startup' => 'java -jar {{SERVER_JARFILE}}']);
        $repo = $this->createStub(DaemonFileRepository::class);
        $runtime = new ModpackRuntime($wings);
        $runtime->assertInstalled($server, $repo, 'fabric', '26.1', '0.18.4', []);
        $this->expectException(ModpackException::class);
        $this->expectExceptionMessage('does not reference this Minecraft');
        $runtime->assertInstalled($server, $repo, 'fabric', '1.21.11', '0.18.4', []);
    }

    #[DataProvider('startupJarCommands')]
    public function test_runtime_checks_the_actual_startup_jar_argument(string $startup, bool $matches): void
    {
        $wings = new DeploymentWings();
        $library = 'libraries/net/fabricmc/fabric-loader/0.18.4/fabric-loader-0.18.4.jar';
        $launcher = $this->zip(['META-INF/MANIFEST.MF' => "Main-Class: net.fabricmc.loader.impl.launch.server.FabricServerLauncher\r\nClass-Path: $library\r\n",
        ]);
        try {
            $wings->files = ['server.jar' => (string) file_get_contents($launcher),
                $library => "PK\x03\x04", 'minecraft-server.jar' => "PK\x03\x04"];
        } finally {
            unlink($launcher);
        }

        $server = (new Server())->forceFill(['startup' => $startup]);
        if (!$matches) {
            $this->expectException(ModpackException::class);
            $this->expectExceptionMessage('does not expose a verifiable startup JAR');
        }

        (new ModpackRuntime($wings))->assertInstalled(
            $server, $this->createStub(DaemonFileRepository::class), 'fabric', '26.1', '0.18.4', [],
        );
        self::assertTrue($matches);
    }

    public static function startupJarCommands(): array
    {
        return [
            ['java -jar server.jar nogui', true],
            ['java -Xmx2G -jar "server.jar" nogui', true],
            ["java -jar './server.jar' nogui", true],
            ['java -jar "./{{SERVER_JARFILE}}" nogui', true],
            ['java -jar server.jar.backup nogui', false],
            ['java -jar other.jar --log={{SERVER_JARFILE}}', false],
        ];
    }

    public function test_quilt_launcher_mappings_must_match_minecraft(): void
    {
        $wings = new DeploymentWings();
        $loader = 'libraries/org/quiltmc/quilt-loader/0.26.4/quilt-loader-0.26.4.jar';
        $mappings = 'libraries/net/fabricmc/intermediary/1.20.1/intermediary-1.20.1.jar';
        $launcher = $this->zip([
            'META-INF/MANIFEST.MF' => "Main-Class: org.quiltmc.loader.impl.launch.server.QuiltServerLauncher\r\n"
                ."Class-Path: $loader $mappings\r\n",
        ]);
        try {
            $wings->files = ['server.jar' => (string) file_get_contents($launcher), $loader => "PK\x03\x04", $mappings => "PK\x03\x04"];
        } finally {
            unlink($launcher);
        }

        $server = (new Server())->forceFill(['startup' => 'java -jar {{SERVER_JARFILE}}']);
        $repo = $this->createStub(DaemonFileRepository::class);
        $runtime = new ModpackRuntime($wings);
        $runtime->assertInstalled($server, $repo, 'quilt', '1.20.1', '0.26.4', []);
        $this->expectException(ModpackException::class);
        $this->expectExceptionMessage('does not reference this Minecraft');
        $runtime->assertInstalled($server, $repo, 'quilt', '1.20.2', '0.26.4', []);
    }

    public function test_legacy_forge_jar_manifests_and_1201_neoforge_unix_args_are_verified(): void
    {
        $repo = $this->createStub(DaemonFileRepository::class);
        $wings = new DeploymentWings();
        $runtime = new ModpackRuntime($wings);

        // 1.7.10 Forge universal JAR uses cpw.mods.fml.relauncher.ServerLaunchWrapper and version.json.
        $forge1710 = $this->zip([
            'META-INF/MANIFEST.MF' => "Manifest-Version: 1.0\r\nTweakClass: cpw.mods.fml.common.launcher.FMLTweaker\r\nMain-Class: cpw.mods.fml.relauncher.ServerLaunchWrapper\r\n",
            'version.json' => json_encode(['id' => '1.7.10-Forge10.13.4.1614-1.7.10'], JSON_THROW_ON_ERROR),
        ]);
        try {
            $wings->files = ['server.jar' => (string) file_get_contents($forge1710)];
        } finally {
            unlink($forge1710);
        }
        $runtime->assertInstalled((new Server())->forceFill(['startup' => 'java -jar {{SERVER_JARFILE}}']), $repo, 'forge', '1.7.10', '10.13.4.1614', []);

        // 1.16.5 Forge launcher JAR has multiple Implementation-Version sections plus ServerLaunchArgs.
        $digestPadding = str_repeat("Name: filler/Class.class\r\nSHA-256-Digest: AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA\r\n\r\n", 900);
        $forge1165 = $this->zip([
            'META-INF/MANIFEST.MF' => "Manifest-Version: 1.0\r\nMain-Class: net.minecraftforge.server.ServerMain\r\n"
                ."ServerLaunchArgs: --gameDir . --launchTarget fmlserver --fml.forgeVersion 36.2.42 --fml.mcVersion 1.16.5\r\n\r\n"
                ."Name: net/minecraftforge/fml/mclanguageprovider/\r\nImplementation-Version: 1\r\n\r\n"
                .$digestPadding
                ."Name: net/minecraftforge/versions/forge/\r\nImplementation-Version: 36.2.42\r\n\r\n",
        ]);
        try {
            $wings->files = ['server.jar' => (string) file_get_contents($forge1165)];
        } finally {
            unlink($forge1165);
        }
        $runtime->assertInstalled((new Server())->forceFill(['startup' => 'java -jar {{SERVER_JARFILE}}']), $repo, 'forge', '1.16.5', '36.2.42', []);

        // 1.20.1 NeoForge uses libraries/net/neoforged/forge/1.20.1-<build> while release targets store <build>.
        $neoJar = 'libraries/net/neoforged/forge/1.20.1-47.1.84/forge-1.20.1-47.1.84-universal.jar';
        $wings->files = ['unix_args.txt' => "-cp $neoJar\n--fml.mcVersion 1.20.1\n", $neoJar => "PK\x03\x04"];
        $runtime->assertInstalled((new Server())->forceFill(['startup' => 'java @unix_args.txt']), $repo, 'neoforge', '1.20.1', '47.1.84', []);

        $this->expectException(ModpackException::class);
        $runtime->assertInstalled((new Server())->forceFill(['startup' => 'java @unix_args.txt']), $repo, 'neoforge', '1.20.1', '47.1.99', []);
    }

    public function test_wrapped_server_zip_can_declare_its_runtime_in_its_own_manifest(): void
    {
        $path = $this->zip([
            'server/config/example.toml' => 'fixture',
            'server/manifest.json' => json_encode([
                'manifestType' => 'minecraftModpack',
                'minecraft' => ['version' => '1.21.1', 'modLoaders' => [['id' => 'neoforge-21.1.266', 'primary' => true]]],
            ], JSON_THROW_ON_ERROR),
        ]);
        $archive = new ZipArchive();
        $archive->open($path, ZipArchive::RDONLY);
        try {
            $files = ModpackArchive::serverFiles($archive);
            self::assertSame(['minecraft' => '1.21.1', 'loader' => 'neoforge', 'build' => '21.1.266'], ModpackArchive::serverPackRuntime($archive, $files[0]));
        } finally {
            $archive->close();
            unlink($path);
        }
    }

    private function file(string $bytes): array
    {
        $hash = hash('sha256', $bytes);

        return ['identity' => $hash, 'sha256' => $hash, 'size' => strlen($bytes), 'hashes' => [],
            'file_id' => null, 'project_id' => null, 'open' => static fn () => Utils::streamFor($bytes), 'url' => null];
    }

    private function forgeShim(string $main, string $list): string
    {
        $zip = $this->zip([
            'META-INF/MANIFEST.MF' => "Main-Class: $main\r\n",
            'bootstrap-shim.list' => $list,
        ]);
        try {
            return (string) file_get_contents($zip);
        } finally {
            unlink($zip);
        }
    }

    private function zip(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'independent-review-');
        $archive = new ZipArchive();
        $archive->open($path, ZipArchive::OVERWRITE);
        foreach ($entries as $name => $body) {
            $archive->addFromString($name, $body);
        }
        $archive->close();

        return $path;
    }
}
