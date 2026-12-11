<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use App\Repositories\Daemon\DaemonFileRepository;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Jobs\BackgroundJob;
use Kazaminosuke\ModManager\Jobs\InstallModpack;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Services\ModpackCatalog;
use Kazaminosuke\ModManager\Services\ModpackInstaller;
use Kazaminosuke\ModManager\Sources\AtlauncherModpackSource;
use Kazaminosuke\ModManager\Sources\CurseForgeSource;
use Kazaminosuke\ModManager\Sources\FtbModpackSource;
use Kazaminosuke\ModManager\Sources\ModrinthSource;
use Kazaminosuke\ModManager\Sources\TechnicModpackSource;
use Kazaminosuke\ModManager\Support\InstalledOperationLease;
use Kazaminosuke\ModManager\Support\PluginBackgroundRunner;
use Kazaminosuke\ModManager\Support\WingsRemoteFilesystem;
use Mockery;
use PHPUnit\Framework\TestCase;

final class ModpackDispatchTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_modpack_install_is_queued_only_for_a_mod_server(): void
    {
        $cache = new Repository(new ArrayStore());
        $runner = PluginBackgroundRunner::fake();
        $manager = new InstalledOperationManager(
            $cache,
            Mockery::mock(ConfigRepository::class),
            new InstalledOperationLease($cache),
            $runner,
        );

        $plugin = $manager->dispatchModpackInstall(42, ProjectType::Plugin, 'modrinth', 'abc');
        self::assertFalse($plugin['dispatched']);
        self::assertSame('unsupported_type', $plugin['reason']);
        self::assertSame([], $runner->spawned);

        $mod = $manager->dispatchModpackInstall(42, ProjectType::Mod, 'modrinth', 'abc');

        self::assertTrue($mod['dispatched']);
        self::assertSame(BackgroundJob::MODPACK, $runner->spawned[0]['type']);
        self::assertSame('modrinth', $runner->spawned[0]['payload']['source']);
        self::assertSame('abc', $runner->spawned[0]['payload']['project_id']);
        self::assertSame(InstalledOperationLease::OPERATION_MODPACK, (new InstalledOperationLease($cache))->currentOperation(42, ProjectType::Mod));
    }

    public function test_duplicate_modpack_dispatch_keeps_the_first_exact_version_and_lease(): void
    {
        $cache = new Repository(new ArrayStore());
        $runner = PluginBackgroundRunner::fake();
        $lease = new InstalledOperationLease($cache);
        $manager = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), $lease, $runner);
        $before = time();

        $first = $manager->dispatchModpackInstall(42, ProjectType::Mod, 'curseforge', '123', '456', 60);
        $duplicate = $manager->dispatchModpackInstall(42, ProjectType::Mod, 'curseforge', '123', '789');

        self::assertTrue($first['dispatched']);
        self::assertFalse($duplicate['dispatched']);
        self::assertSame('already_active', $duplicate['reason']);
        self::assertCount(1, $runner->spawned);
        $payload = $runner->spawned[0]['payload'];
        self::assertSame('456', $payload['version_id']);
        self::assertGreaterThanOrEqual($before + 60, $payload['defer_until']);
        self::assertLessThanOrEqual(time() + 60, $payload['defer_until']);
        self::assertTrue($lease->owns(42, ProjectType::Mod, $payload['lease_token']));
    }

    public function test_unavailable_background_queue_does_not_claim_a_modpack_lease(): void
    {
        $cache = new Repository(new ArrayStore());
        $lease = new InstalledOperationLease($cache);
        $manager = new InstalledOperationManager(
            $cache,
            Mockery::mock(ConfigRepository::class),
            $lease,
            PluginBackgroundRunner::disabled(),
        );

        $result = $manager->dispatchModpackInstall(42, ProjectType::Mod, 'modrinth', 'abc123');

        self::assertFalse($result['dispatched']);
        self::assertSame('sync_queue', $result['reason']);
        self::assertNull($result['state']);
        self::assertNull($lease->currentOperation(42, ProjectType::Mod));
    }

    public function test_failed_queue_write_never_starts_egg_preparation(): void
    {
        $cache = new Repository(new ArrayStore());
        $lease = new InstalledOperationLease($cache);
        $manager = new InstalledOperationManager(
            $cache,
            Mockery::mock(ConfigRepository::class),
            $lease,
            new PluginBackgroundRunner(true, spawner: static fn (): bool => false),
        );

        $previous = Container::getInstance();
        $container = new Container();
        $container->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Container::setInstance($container);

        try {
            $result = $manager->dispatchModpackInstall(42, ProjectType::Mod, 'modrinth', 'abc123', prepare: static function (): void {
                self::fail('Egg preparation must not run after an unsuccessful queue write.');
            });

            self::assertFalse($result['dispatched']);
            self::assertSame('dispatch_failed', $result['reason']);
            self::assertNull($lease->currentOperation(42, ProjectType::Mod));
        } finally {
            Container::setInstance($previous);
        }
    }

    public function test_worker_that_claims_early_waits_and_preparation_is_released_only_after_success(): void
    {
        $cache = new Repository(new ArrayStore());
        $lease = new InstalledOperationLease($cache);
        $runner = PluginBackgroundRunner::fake();
        $manager = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), $lease, $runner);

        $result = $manager->dispatchModpackInstall(42, ProjectType::Mod, 'modrinth', 'abc123', prepare: function () use ($runner, $manager, $lease): void {
            $payload = $runner->spawned[0]['payload'];
            self::assertTrue($payload['requires_preparation']);
            self::assertFalse($manager->modpackPreparationIsReady($payload['lease_token']));
            $job = $this->preparedJob($payload['lease_token'], $payload['defer_until']);
            // A fully local worker claims the persisted payload while
            // preparation is in progress. It cannot query or touch a server.
            self::assertSame(30, $this->runPreparedJob($job, $manager, $lease));
        });

        self::assertTrue($result['dispatched']);
        self::assertTrue($manager->modpackPreparationIsReady($runner->spawned[0]['payload']['lease_token']));
    }

    public function test_failed_egg_preparation_invalidates_the_queued_worker(): void
    {
        $cache = new Repository(new ArrayStore());
        $lease = new InstalledOperationLease($cache);
        $runner = PluginBackgroundRunner::fake();
        $manager = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), $lease, $runner);

        try {
            $manager->dispatchModpackInstall(42, ProjectType::Mod, 'modrinth', 'abc123', prepare: static function (): void {
                throw new \RuntimeException('Migration could not be completed.');
            });
            self::fail('The migration failure must be returned to the caller.');
        } catch (\RuntimeException $failure) {
            self::assertSame('Migration could not be completed.', $failure->getMessage());
        }

        $payload = $runner->spawned[0]['payload'];
        self::assertFalse($manager->modpackPreparationIsReady($payload['lease_token']));
        self::assertFalse($lease->owns(42, ProjectType::Mod, $payload['lease_token']));
        self::assertNull($this->runPreparedJob($this->preparedJob($payload['lease_token'], $payload['defer_until']), $manager, $lease));
    }

    public function test_unconfirmed_worker_fails_after_preparation_deadline_without_a_server_lookup(): void
    {
        $cache = new Repository(new ArrayStore());
        $lease = new InstalledOperationLease($cache);
        $manager = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), $lease, PluginBackgroundRunner::fake());
        $token = $lease->tryAcquire(42, ProjectType::Mod, InstalledOperationLease::OPERATION_MODPACK);
        self::assertNotNull($token);

        self::assertNull($this->runPreparedJob($this->preparedJob($token, time() - 1), $manager, $lease));
        self::assertFalse($lease->owns(42, ProjectType::Mod, $token));
        self::assertSame('modpack_preparation_unconfirmed', $manager->state(42, ProjectType::Mod, InstalledOperationManager::OPERATION_MODPACK)?->error);
    }

    private function preparedJob(string $token, int $deadline): InstallModpack
    {
        return new InstallModpack(42, 'mod', 'modrinth', 'abc123', $token, '', $deadline, true);
    }

    private function runPreparedJob(InstallModpack $job, InstalledOperationManager $manager, InstalledOperationLease $lease): ?int
    {
        $curseForge = $this->createStub(CurseForgeSource::class);

        return $job->handle(
            $this->createStub(DaemonFileRepository::class),
            new ModpackCatalog(
                $this->createStub(ModrinthSource::class),
                $curseForge,
                new FtbModpackSource(),
                new TechnicModpackSource(),
                new AtlauncherModpackSource(),
            ),
            new ModpackInstaller(new WingsRemoteFilesystem(), $curseForge),
            $manager,
            $lease,
        );
    }
}
