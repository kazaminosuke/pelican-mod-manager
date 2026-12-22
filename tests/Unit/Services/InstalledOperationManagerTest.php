<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use DateTimeImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as LaravelConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Jobs\BackgroundJob;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Support\InstalledOperationLease;
use Kazaminosuke\ModManager\Support\InstalledOperationState;
use Kazaminosuke\ModManager\Support\InstalledScanResult;
use Kazaminosuke\ModManager\Support\PluginBackgroundRunner;
use Mockery;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3).'/src/Enums/ProjectType.php';
require_once dirname(__DIR__, 3).'/src/Support/InstalledOperationState.php';
require_once dirname(__DIR__, 3).'/src/Support/InstalledOperationLease.php';
require_once dirname(__DIR__, 3).'/src/Jobs/BulkUpdateInstalledProjects.php';
require_once dirname(__DIR__, 3).'/src/Jobs/ResetInstalledMetadata.php';
require_once dirname(__DIR__, 3).'/src/Jobs/ScanInstalledProjects.php';
require_once dirname(__DIR__, 3).'/src/Services/InstalledOperationManager.php';

class InstalledOperationManagerTest extends TestCase
{
    private ?Container $previousContainer = null;

    private mixed $previousFacadeApplication = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);
        Facade::setFacadeApplication($this->previousFacadeApplication);
        Mockery::close();

        parent::tearDown();
    }

    public function test_sync_queue_is_reported_without_dispatching_or_overwriting_state(): void
    {
        $cache = Mockery::mock(CacheRepository::class);
        $cache->shouldReceive('get')->twice()->andReturnNull();
        $config = Mockery::mock(ConfigRepository::class);
        $result = (new InstalledOperationManager($cache, $config))
            ->dispatchScan(42, ProjectType::Mod, actorUserId: 7);

        self::assertFalse($result['dispatched']);
        self::assertSame('sync_queue', $result['reason']);
        self::assertNull($result['state']);
    }

    public function test_missing_scan_actor_is_reported_without_dispatching(): void
    {
        $cache = Mockery::mock(CacheRepository::class);
        $cache->shouldReceive('get')->twice()->andReturnNull();
        $config = Mockery::mock(ConfigRepository::class);
        $config->shouldNotReceive('get');
        $result = (new InstalledOperationManager($cache, $config))
            ->dispatchScan(42, ProjectType::Mod);

        self::assertFalse($result['dispatched']);
        self::assertSame('missing_actor', $result['reason']);
        self::assertNull($result['state']);
    }

    public function test_resource_pack_never_dispatches_an_installed_archive_scan(): void
    {
        $cache = Mockery::mock(CacheRepository::class);
        $cache->shouldNotReceive('get', 'add', 'put');
        $config = Mockery::mock(ConfigRepository::class);
        $config->shouldNotReceive('get');

        $result = (new InstalledOperationManager($cache, $config))->dispatchScan(
            42,
            ProjectType::ResourcePack,
            actorUserId: 7,
        );

        self::assertFalse($result['dispatched']);
        self::assertSame('unsupported_type', $result['reason']);
        self::assertNull($result['state']);
    }

    public function test_async_runner_persists_queued_state_and_starts_a_scan_process(): void
    {
        $dispatchToken = null;
        $cache = Mockery::mock(CacheRepository::class);
        $cache->shouldReceive('get')->twice()->andReturnNull();
        $cache->shouldReceive('add')
            ->once()
            ->withArgs(function (string $key, string $token, int $ttl) use (&$dispatchToken): bool {
                $dispatchToken = $token;

                return $key === 'mod_manager_operation:v1:42:mod:scan:pending'
                    && $ttl === InstalledOperationLease::TTL_SECONDS;
            })
            ->andReturnTrue();
        $cache->shouldReceive('put')
            ->once()
            ->withArgs(fn (string $key, array $payload): bool => $key === 'mod_manager_operation:v1:42:mod:scan'
                && $payload['status'] === InstalledOperationState::STATUS_QUEUED
                && $payload['result']['force'] === true
                && $payload['result']['actor_user_id'] === 7
                && $payload['result']['background'] === false)
            ->andReturnTrue();
        $config = Mockery::mock(ConfigRepository::class);
        $runner = PluginBackgroundRunner::fake();

        $result = (new InstalledOperationManager($cache, $config, runner: $runner))
            ->dispatchScan(42, ProjectType::Mod, force: true, actorUserId: 7);

        self::assertTrue($result['dispatched']);
        self::assertNull($result['reason']);
        self::assertSame(InstalledOperationState::STATUS_QUEUED, $result['state']->status);
        self::assertCount(1, $runner->spawned);
        self::assertSame(BackgroundJob::SCAN, $runner->spawned[0]['type']);
        self::assertSame(42, $runner->spawned[0]['payload']['server_id']);
        self::assertSame(ProjectType::Mod->value, $runner->spawned[0]['payload']['project_type']);
        self::assertSame($dispatchToken, $runner->spawned[0]['payload']['dispatch_token']);
        self::assertArrayNotHasKey('lease_token', $runner->spawned[0]['payload']);
        self::assertTrue($runner->spawned[0]['payload']['force']);
        self::assertSame(7, $runner->spawned[0]['payload']['actor_user_id']);
        self::assertStringStartsNotWith('O:', PluginBackgroundRunner::encodePayload($runner->spawned[0]['payload']));
    }

    /**
     * Regression: a scan waiting for `schedule:run` used to hold the
     * installed-file lease, so installing a second project right after the
     * first one (which queues a scan) failed with "A managed file operation
     * is already running." until the scheduler picked the scan up.
     */
    public function test_queued_scan_does_not_block_foreground_operations(): void
    {
        $cache = new Repository(new ArrayStore());
        $leases = new InstalledOperationLease($cache);
        $manager = new InstalledOperationManager(
            $cache,
            Mockery::mock(ConfigRepository::class),
            $leases,
            PluginBackgroundRunner::fake(),
        );

        self::assertTrue($manager->dispatchScan(42, ProjectType::Mod, actorUserId: 7)['dispatched']);
        self::assertFalse($leases->isHeld(42, ProjectType::Mod));

        $installed = $leases->run(
            42,
            ProjectType::Mod,
            InstalledOperationLease::OPERATION_INSTALL,
            fn (): string => 'installed',
        );

        self::assertSame('installed', $installed);
    }

    public function test_queued_scan_is_coalesced_until_its_job_finishes(): void
    {
        $cache = new Repository(new ArrayStore());
        $leases = new InstalledOperationLease($cache);
        $runner = PluginBackgroundRunner::fake();
        $manager = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), $leases, $runner);

        self::assertTrue($manager->dispatchScan(42, ProjectType::Mod, actorUserId: 7)['dispatched']);
        $second = $manager->dispatchScan(42, ProjectType::Mod, actorUserId: 7);
        $bulk = $manager->dispatchBulkUpdate(42, ProjectType::Mod);

        self::assertFalse($second['dispatched']);
        self::assertSame('already_active', $second['reason']);
        self::assertFalse($bulk['dispatched']);
        self::assertSame('already_active', $bulk['reason']);
        self::assertCount(1, $runner->spawned);

        $token = $runner->spawned[0]['payload']['dispatch_token'];
        $claim = $manager->claimQueuedScan(42, ProjectType::Mod, $token);
        self::assertSame('claimed', $claim['status']);
        $manager->complete(42, ProjectType::Mod, InstalledOperationManager::OPERATION_SCAN, leaseToken: $claim['lease_token']);
        $manager->releasePendingDispatch(42, ProjectType::Mod, InstalledOperationManager::OPERATION_SCAN, $token);

        self::assertFalse($leases->isHeld(42, ProjectType::Mod));
        self::assertTrue($manager->dispatchScan(42, ProjectType::Mod, actorUserId: 7)['dispatched']);
        self::assertCount(2, $runner->spawned);
    }

    public function test_claiming_a_queued_scan_waits_for_a_busy_lease_and_rejects_stale_dispatches(): void
    {
        $cache = new Repository(new ArrayStore());
        $leases = new InstalledOperationLease($cache);
        $runner = PluginBackgroundRunner::fake();
        $manager = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), $leases, $runner);
        $manager->dispatchScan(42, ProjectType::Mod, actorUserId: 7);
        $token = $runner->spawned[0]['payload']['dispatch_token'];
        $installToken = $leases->tryAcquire(42, ProjectType::Mod, InstalledOperationLease::OPERATION_INSTALL);
        self::assertNotNull($installToken);

        self::assertSame('busy', $manager->claimQueuedScan(42, ProjectType::Mod, $token)['status']);
        self::assertSame('stale', $manager->claimQueuedScan(42, ProjectType::Mod, 'another-dispatch')['status']);
        // The queued scan stays current while it waits for the install.
        self::assertTrue($manager->state(42, ProjectType::Mod, InstalledOperationManager::OPERATION_SCAN)?->isActive());
        self::assertSame('already_active', $manager->dispatchScan(42, ProjectType::Mod, actorUserId: 7)['reason']);

        $leases->release(42, ProjectType::Mod, $installToken);
        $claim = $manager->claimQueuedScan(42, ProjectType::Mod, $token);

        self::assertSame('claimed', $claim['status']);
        self::assertSame(InstalledOperationLease::OPERATION_SCAN, $leases->currentOperation(42, ProjectType::Mod));
    }

    public function test_running_claim_cannot_report_an_unhonored_manual_rescan(): void
    {
        $cache = new Repository(new ArrayStore());
        $leases = new InstalledOperationLease($cache);
        $runner = PluginBackgroundRunner::fake();
        $manager = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), $leases, $runner);
        $manager->dispatchScan(42, ProjectType::Mod, actorUserId: 7, background: true);
        $token = $runner->spawned[0]['payload']['dispatch_token'];

        // The worker now has its force setting, but has not begun database/I/O work.
        $claim = $manager->claimQueuedScan(42, ProjectType::Mod, $token);
        self::assertSame('claimed', $claim['status']);
        self::assertSame(InstalledOperationState::STATUS_QUEUED, $claim['state']->status);
        self::assertFalse($claim['state']->result['force']);

        $request = $manager->dispatchScan(42, ProjectType::Mod, force: true, actorUserId: 7);
        self::assertFalse($request['dispatched']);
        self::assertSame('already_active', $request['reason']);
        self::assertFalse($request['state']->result['force']);
        self::assertTrue($request['state']->isBackground());
        self::assertCount(1, $runner->spawned);
    }

    public function test_lost_queued_scan_is_not_reported_as_active(): void
    {
        $cache = new Repository(new ArrayStore());
        $manager = new InstalledOperationManager(
            $cache,
            Mockery::mock(ConfigRepository::class),
            new InstalledOperationLease($cache),
            PluginBackgroundRunner::fake(),
        );
        $manager->queue(42, ProjectType::Mod, InstalledOperationManager::OPERATION_SCAN);

        // No pending dispatch and no lease: the job that owned this state is gone.
        $snapshot = $manager->installedTabCacheSnapshot(42, ProjectType::Mod, 'scan-result');

        self::assertNull($snapshot['scan']);
        self::assertTrue($manager->dispatchScan(42, ProjectType::Mod, actorUserId: 7)['dispatched']);
    }

    public function test_explicit_scan_surfaces_a_queued_background_scan(): void
    {
        $cache = new Repository(new ArrayStore());
        $runner = PluginBackgroundRunner::fake();
        $manager = new InstalledOperationManager(
            $cache,
            Mockery::mock(ConfigRepository::class),
            new InstalledOperationLease($cache),
            $runner,
        );

        $background = $manager->dispatchScan(42, ProjectType::Mod, actorUserId: 7, background: true);
        self::assertTrue($background['state']?->isBackground());

        $explicit = $manager->dispatchScan(42, ProjectType::Mod, force: true, actorUserId: 7);

        self::assertTrue($explicit['dispatched']);
        self::assertFalse($explicit['state']?->isBackground());
        self::assertTrue($explicit['state']?->result['force']);
        self::assertCount(1, $runner->spawned);

        $claim = $manager->claimQueuedScan(42, ProjectType::Mod, $runner->spawned[0]['payload']['dispatch_token']);
        self::assertSame('claimed', $claim['status']);
        self::assertTrue($claim['state']->result['force']);
    }

    public function test_rejected_scan_promotion_does_not_claim_a_manual_scan_was_queued(): void
    {
        $cache = new Repository(new class extends ArrayStore
        {
            public function put($key, $value, $seconds)
            {
                if ($key === 'mod_manager_operation:v1:42:mod:scan'
                    && ($value['result']['force'] ?? false) === true) {
                    return false;
                }

                return parent::put($key, $value, $seconds);
            }
        });
        $runner = PluginBackgroundRunner::fake();
        $manager = new InstalledOperationManager(
            $cache,
            Mockery::mock(ConfigRepository::class),
            new InstalledOperationLease($cache),
            $runner,
        );

        self::assertTrue($manager->dispatchScan(42, ProjectType::Mod, actorUserId: 7, background: true)['dispatched']);
        $explicit = $manager->dispatchScan(42, ProjectType::Mod, force: true, actorUserId: 7);
        self::assertFalse($explicit['dispatched']);
        self::assertSame('promotion_failed', $explicit['reason']);
        self::assertTrue($explicit['state']?->isBackground());
        self::assertFalse($explicit['state']?->result['force']);
        self::assertCount(1, $runner->spawned);

        $claim = $manager->claimQueuedScan(42, ProjectType::Mod, $runner->spawned[0]['payload']['dispatch_token']);
        self::assertSame('claimed', $claim['status']);
        self::assertTrue($claim['state']?->isBackground());
        self::assertFalse($claim['state']?->result['force']);
    }

    public function test_acknowledging_old_completion_cannot_erase_new_promoted_scan(): void
    {
        $cache = new Repository(new ArrayStore());
        $runner = PluginBackgroundRunner::fake();
        $oldTab = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), new InstalledOperationLease($cache), $runner);
        $newTab = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), new InstalledOperationLease($cache), $runner);
        $finished = $oldTab->complete(42, ProjectType::Mod, InstalledOperationManager::OPERATION_SCAN);

        self::assertTrue($newTab->dispatchScan(42, ProjectType::Mod, actorUserId: 7, background: true)['dispatched']);
        self::assertTrue($newTab->dispatchScan(42, ProjectType::Mod, force: true, actorUserId: 7)['dispatched']);
        self::assertCount(1, $runner->spawned);
        self::assertFalse($runner->spawned[0]['payload']['force']);

        self::assertTrue($oldTab->acknowledgeTerminal($finished));
        self::assertFalse($newTab->acknowledgeTerminal($finished));
        self::assertSame([null], $newTab->withoutAcknowledgedTerminals([$finished]));

        $claim = $newTab->claimQueuedScan(42, ProjectType::Mod, $runner->spawned[0]['payload']['dispatch_token']);
        self::assertSame('claimed', $claim['status']);
        self::assertTrue($claim['state']?->result['force']);
        self::assertFalse($claim['state']?->isBackground());
    }

    public function test_completions_in_same_second_have_independent_receipts(): void
    {
        $cache = new Repository(new ArrayStore());
        $manager = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), new InstalledOperationLease($cache), PluginBackgroundRunner::fake());
        $now = new DateTimeImmutable('2026-12-20T02:00:00+00:00');
        $queued = InstalledOperationState::queued(InstalledOperationManager::OPERATION_SCAN, 42, ProjectType::Mod, now: $now);
        $first = $queued->completed(now: $now);
        $second = $queued->completed(now: $now);
        $restored = InstalledOperationState::fromCachePayload($first->toCachePayload());

        self::assertSame($first->finishedAt, $second->finishedAt);
        self::assertNotSame($first->terminalReceipt(), $second->terminalReceipt());
        self::assertNotNull($restored);
        self::assertTrue($manager->acknowledgeTerminal($first));
        self::assertFalse($manager->acknowledgeTerminal($restored));
        self::assertSame([null, $second, $queued], $manager->withoutAcknowledgedTerminals([$restored, $second, $queued]));
        self::assertTrue($manager->acknowledgeTerminal($second));
        self::assertFalse($manager->acknowledgeTerminal($queued));
    }

    public function test_fresh_scan_result_queues_nothing(): void
    {
        $cache = new Repository(new ArrayStore());
        $runner = PluginBackgroundRunner::fake();
        $manager = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), new InstalledOperationLease($cache), $runner);

        self::assertNull($manager->dispatchScanIfDue(42, ProjectType::Mod, InstalledScanResult::success([], 3), 7));
        self::assertSame([], $runner->spawned);
    }

    public function test_directory_checks_are_coalesced_and_only_changes_bypass_the_scan_cooldown(): void
    {
        $cache = new Repository(new ArrayStore());
        $runner = PluginBackgroundRunner::fake();
        $leases = new InstalledOperationLease($cache);
        $manager = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), $leases, $runner);
        $cached = InstalledScanResult::success([], 3, directoryFingerprint: 'old');
        $unexpected = static fn () => self::fail('This request must not even read Wings.');

        self::assertNull($manager->watchInstalledDirectory(42, ProjectType::Plugin, $cached, 7, static fn () => 'old'));
        self::assertNull($manager->watchInstalledDirectory(42, ProjectType::Plugin, $cached, 7, $unexpected));
        self::assertNull($manager->watchInstalledDirectory(43, ProjectType::Plugin, $cached, 7, static fn () => null));
        self::assertNull($manager->watchInstalledDirectory(44, ProjectType::ResourcePack, $cached, 7, $unexpected));
        self::assertNull($manager->watchInstalledDirectory(44, ProjectType::Plugin, $cached, 0, $unexpected));
        $leases->run(44, ProjectType::Plugin, InstalledOperationLease::OPERATION_UPDATE, static function () use ($manager, $cached, $unexpected): void {
            self::assertNull($manager->watchInstalledDirectory(44, ProjectType::Plugin, $cached, 7, $unexpected));
        });
        self::assertCount(0, $runner->spawned);

        $cache->put('mod_manager_operation:v1:44:plugin:scan:auto', true, 300);
        $state = $manager->watchInstalledDirectory(44, ProjectType::Plugin, $cached->asStale(), 7, static fn () => 'new');
        self::assertTrue($state?->isBackground());
        self::assertFalse($leases->isHeld(44, ProjectType::Plugin));
        self::assertNull($manager->watchInstalledDirectory(44, ProjectType::Plugin, $cached, 7, $unexpected));
        self::assertCount(1, $runner->spawned);
    }

    public function test_directory_change_is_not_queued_if_a_mutation_started_during_the_probe(): void
    {
        $cache = new Repository(new ArrayStore());
        $runner = PluginBackgroundRunner::fake();
        $leases = new InstalledOperationLease($cache);
        $manager = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), $leases, $runner);
        $cached = InstalledScanResult::success([], 1, directoryFingerprint: 'old');

        $state = $manager->watchInstalledDirectory(42, ProjectType::Mod, $cached, 7, static function () use ($leases): string {
            $leases->tryAcquire(42, ProjectType::Mod, InstalledOperationLease::OPERATION_UNINSTALL);

            return 'new';
        });

        self::assertNull($state);
        self::assertCount(0, $runner->spawned);
    }

    public function test_missing_result_queues_a_visible_scan_and_stale_result_a_background_one(): void
    {
        $cache = new Repository(new ArrayStore());
        $runner = PluginBackgroundRunner::fake();
        $manager = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), new InstalledOperationLease($cache), $runner);

        $missing = $manager->dispatchScanIfDue(42, ProjectType::Mod, null, 7);
        $stale = $manager->dispatchScanIfDue(43, ProjectType::Mod, InstalledScanResult::success([], 3)->asStale(), 7);

        self::assertTrue($missing['dispatched'] ?? false);
        self::assertFalse($missing['state']?->isBackground());
        self::assertTrue($stale['dispatched'] ?? false);
        self::assertTrue($stale['state']?->isBackground());
        self::assertCount(2, $runner->spawned);
    }

    /**
     * Regression: a failed scan result was never cached and its terminal
     * state was forgotten after the notification, so the next render queued
     * the same failing scan again, indefinitely.
     */
    public function test_automatic_scans_are_throttled_after_a_failure(): void
    {
        $cache = new Repository(new ArrayStore());
        $leases = new InstalledOperationLease($cache);
        $runner = PluginBackgroundRunner::fake();
        $manager = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), $leases, $runner);

        $manager->dispatchScanIfDue(42, ProjectType::Mod, null, 7);
        $token = $runner->spawned[0]['payload']['dispatch_token'];
        $claim = $manager->claimQueuedScan(42, ProjectType::Mod, $token);
        $manager->fail(42, ProjectType::Mod, InstalledOperationManager::OPERATION_SCAN, 'wings_directory_unavailable', leaseToken: $claim['lease_token']);
        $manager->releasePendingDispatch(42, ProjectType::Mod, InstalledOperationManager::OPERATION_SCAN, $token);
        $manager->forget(42, ProjectType::Mod, InstalledOperationManager::OPERATION_SCAN);

        self::assertNull($manager->dispatchScanIfDue(42, ProjectType::Mod, null, 7));
        self::assertCount(1, $runner->spawned);

        // An explicit rescan is never throttled.
        self::assertTrue($manager->dispatchScan(42, ProjectType::Mod, force: true, actorUserId: 7)['dispatched']);
    }

    public function test_dispatch_failure_throttles_automatic_retries_but_not_manual_rescan(): void
    {
        $container = new Container();
        $container->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Container::setInstance($container);
        $cache = new Repository(new ArrayStore());
        $attempts = 0;
        $runner = new PluginBackgroundRunner(true, $cache, spawner: static function () use (&$attempts): bool {
            return ++$attempts >= 2;
        });
        $manager = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), runner: $runner);
        $type = ProjectType::Mod;

        self::assertSame('dispatch_failed', $manager->dispatchScanIfDue(42, $type, null, 7)['reason'] ?? null);
        self::assertNull($manager->dispatchScanIfDue(42, $type, null, 7));
        self::assertSame(1, $attempts);
        self::assertTrue($manager->dispatchScan(42, $type, force: true, actorUserId: 7)['dispatched']);
        self::assertSame(2, $attempts);
    }

    public function test_rejected_initial_scan_state_is_not_dispatched_and_keeps_background_backoff(): void
    {
        $container = new Container();
        $container->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Container::setInstance($container);
        $store = new class extends ArrayStore
        {
            public bool $rejectScanQueue = true;

            public function put($key, $value, $seconds)
            {
                if ($this->rejectScanQueue && $key === 'mod_manager_operation:v1:42:mod:scan'
                    && ($value['status'] ?? null) === InstalledOperationState::STATUS_QUEUED) {
                    return false;
                }

                return parent::put($key, $value, $seconds);
            }
        };
        $cache = new Repository($store);
        $runner = PluginBackgroundRunner::fake();
        $manager = new InstalledOperationManager($cache, new LaravelConfigRepository(), runner: $runner);
        $type = ProjectType::Mod;
        $stale = InstalledScanResult::success([], 3, checkedAt: time() - 86400);

        $failed = $manager->dispatchScanIfDue(42, $type, $stale, 7);
        self::assertFalse($failed['dispatched']);
        self::assertSame('dispatch_failed', $failed['reason']);
        self::assertTrue($failed['state']->isBackground());
        self::assertSame(InstalledOperationState::STATUS_FAILED, $failed['state']->status);
        self::assertSame([], $runner->spawned);
        self::assertFalse($cache->has('mod_manager_operation:v1:42:mod:scan:pending'));
        self::assertNull($manager->dispatchScanIfDue(42, $type, $stale, 7));

        $store->rejectScanQueue = false;
        self::assertTrue($manager->dispatchScan(42, $type, force: true, actorUserId: 7)['dispatched']);
        self::assertCount(1, $runner->spawned);
        $claimed = $manager->claimQueuedScan(42, $type, $runner->spawned[0]['payload']['dispatch_token']);
        self::assertSame('claimed', $claimed['status']);
        self::assertTrue($claimed['state']->result['force']);
        self::assertFalse($claimed['state']->isBackground());
    }

    public function test_same_directory_observation_is_not_redispatched_while_queue_is_unavailable(): void
    {
        $container = new Container();
        $container->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Container::setInstance($container);
        $cache = new Repository(new ArrayStore());
        $attempts = 0;
        $runner = new PluginBackgroundRunner(true, $cache, spawner: static function () use (&$attempts): bool {
            $attempts++;

            return false;
        });
        $manager = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), runner: $runner);
        $cached = InstalledScanResult::success([], 3, directoryFingerprint: 'old');
        $type = ProjectType::Mod;
        $now = Carbon::now();
        Carbon::setTestNow($now);
        try {
            $first = $manager->watchInstalledDirectory(42, $type, $cached, 7, static fn () => 'new');
            self::assertSame(InstalledOperationState::STATUS_FAILED, $first?->status);

            Carbon::setTestNow($now->copy()->addSeconds(InstalledOperationManager::DIRECTORY_PROBE_INTERVAL_SECONDS + 1));
            self::assertNull($manager->watchInstalledDirectory(42, $type, $cached, 7, static fn () => 'new'));
            self::assertSame(1, $attempts);
            Carbon::setTestNow($now->copy()->addSeconds(2 * InstalledOperationManager::DIRECTORY_PROBE_INTERVAL_SECONDS + 2));
            self::assertSame(InstalledOperationState::STATUS_FAILED,
                $manager->watchInstalledDirectory(42, $type, $cached, 7, static fn () => 'newer')?->status);
            self::assertSame(2, $attempts);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_automatic_scan_that_could_not_be_queued_does_not_hold_the_throttle(): void
    {
        $cache = new Repository(new ArrayStore());
        $runner = PluginBackgroundRunner::fake();
        $manager = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), new InstalledOperationLease($cache), $runner);

        self::assertSame('missing_actor', $manager->dispatchScanIfDue(42, ProjectType::Mod, null, null)['reason'] ?? null);
        self::assertTrue($manager->dispatchScanIfDue(42, ProjectType::Mod, null, 7)['dispatched'] ?? false);
    }

    public function test_terminal_state_keeps_the_background_flag(): void
    {
        $cache = new Repository(new ArrayStore());
        $runner = PluginBackgroundRunner::fake();
        $manager = new InstalledOperationManager(
            $cache,
            Mockery::mock(ConfigRepository::class),
            new InstalledOperationLease($cache),
            $runner,
        );
        $manager->dispatchScan(42, ProjectType::Mod, actorUserId: 7, background: true);
        $claim = $manager->claimQueuedScan(42, ProjectType::Mod, $runner->spawned[0]['payload']['dispatch_token']);

        $state = $manager->fail(
            42,
            ProjectType::Mod,
            InstalledOperationManager::OPERATION_SCAN,
            'hash_lookup_partial_failure',
            ['disk_file_count' => 3],
            $claim['lease_token'],
        );

        self::assertTrue($state->isBackground());
        self::assertSame(3, $state->result['disk_file_count']);
    }

    public function test_async_bulk_update_persists_queued_state_and_starts_a_process(): void
    {
        $leaseToken = null;
        $cache = Mockery::mock(CacheRepository::class);
        $cache->shouldReceive('get')->twice()->andReturnNull();
        $cache->shouldReceive('add')
            ->once()
            ->withArgs(function (string $key, array $payload, int $ttl) use (&$leaseToken): bool {
                $leaseToken = $payload['token'] ?? null;

                return $key === 'mod_manager_op_lease:v1:42:mod'
                    && $payload['operation'] === 'bulk_update'
                    && is_string($leaseToken)
                    && $ttl === 1200;
            })
            ->andReturnTrue();
        $cache->shouldReceive('put')
            ->once()
            ->withArgs(fn (string $key, array $payload): bool => $key === 'mod_manager_operation:v1:42:mod:bulk_update'
                && $payload['operation'] === InstalledOperationManager::OPERATION_BULK_UPDATE
                && $payload['status'] === InstalledOperationState::STATUS_QUEUED);
        $config = Mockery::mock(ConfigRepository::class);
        $runner = PluginBackgroundRunner::fake();

        $result = (new InstalledOperationManager($cache, $config, runner: $runner))
            ->dispatchBulkUpdate(42, ProjectType::Mod);

        self::assertTrue($result['dispatched']);
        self::assertNull($result['reason']);
        self::assertSame(InstalledOperationManager::OPERATION_BULK_UPDATE, $result['state']->operation);
        self::assertSame(InstalledOperationState::STATUS_QUEUED, $result['state']->status);
        self::assertSame(BackgroundJob::BULK_UPDATE, $runner->spawned[0]['type']);
        self::assertSame($leaseToken, $runner->spawned[0]['payload']['lease_token']);
    }

    public function test_active_bulk_update_is_not_dispatched_twice(): void
    {
        $cache = new Repository(new ArrayStore());
        $leases = new InstalledOperationLease($cache);
        self::assertNotNull($leases->tryAcquire(
            42,
            ProjectType::Mod,
            InstalledOperationLease::OPERATION_BULK_UPDATE,
        ));
        $config = Mockery::mock(ConfigRepository::class);
        $config->shouldNotReceive('get');
        $manager = new InstalledOperationManager($cache, $config, $leases);
        $manager->queue(42, ProjectType::Mod, InstalledOperationManager::OPERATION_BULK_UPDATE);
        $result = $manager->dispatchBulkUpdate(42, ProjectType::Mod);

        self::assertFalse($result['dispatched']);
        self::assertSame('already_active', $result['reason']);
        self::assertSame(InstalledOperationManager::OPERATION_BULK_UPDATE, $result['state']->operation);
        self::assertTrue($result['state']->isActive());
    }

    public function test_queued_automatic_scan_does_not_block_explicit_bulk_update(): void
    {
        $cache = new Repository(new ArrayStore());
        $leases = new InstalledOperationLease($cache);
        $runner = PluginBackgroundRunner::fake();
        $manager = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), $leases, $runner);
        $type = ProjectType::Mod;

        self::assertTrue($manager->dispatchScan(42, $type, actorUserId: 7, background: true)['dispatched']);
        self::assertFalse($leases->isHeld(42, $type));
        $token = $runner->spawned[0]['payload']['dispatch_token'];
        self::assertTrue($manager->dispatchBulkUpdate(42, $type)['dispatched']);
        self::assertSame('busy', $manager->claimQueuedScan(42, $type, $token)['status']);
        self::assertFalse($manager->dispatchBulkUpdate(42, $type)['dispatched']);

        $manager->complete(42, $type, InstalledOperationManager::OPERATION_BULK_UPDATE, leaseToken: $runner->spawned[1]['payload']['lease_token']);
        self::assertSame('claimed', $manager->claimQueuedScan(42, $type, $token)['status']);
        self::assertFalse($manager->dispatchBulkUpdate(42, $type)['dispatched']);
        self::assertCount(2, $runner->spawned);
    }

    public function test_active_scan_prevents_a_bulk_update_from_being_dispatched(): void
    {
        $cache = new Repository(new ArrayStore());
        $leases = new InstalledOperationLease($cache);
        self::assertNotNull($leases->tryAcquire(
            42,
            ProjectType::Mod,
            InstalledOperationLease::OPERATION_SCAN,
        ));
        $config = Mockery::mock(ConfigRepository::class);
        $config->shouldNotReceive('get');
        $manager = new InstalledOperationManager($cache, $config, $leases);
        $manager->queue(42, ProjectType::Mod, InstalledOperationManager::OPERATION_SCAN);
        $result = $manager->dispatchBulkUpdate(42, ProjectType::Mod);

        self::assertFalse($result['dispatched']);
        self::assertSame('already_active', $result['reason']);
        self::assertSame(InstalledOperationManager::OPERATION_SCAN, $result['state']->operation);
        self::assertTrue($result['state']->isActive());
    }

    public function test_held_operation_lease_blocks_dispatch_without_active_state(): void
    {
        $store = new ArrayStore();
        $cache = new Repository($store);
        $config = Mockery::mock(ConfigRepository::class);
        $config->shouldNotReceive('get');
        $leases = new InstalledOperationLease($cache);
        self::assertNotNull($leases->tryAcquire(42, ProjectType::Mod, InstalledOperationLease::OPERATION_INSTALL));

        $result = (new InstalledOperationManager($cache, $config, $leases, PluginBackgroundRunner::fake()))
            ->dispatchBulkUpdate(42, ProjectType::Mod);

        self::assertFalse($result['dispatched']);
        self::assertSame('already_active', $result['reason']);
        self::assertTrue($leases->isHeld(42, ProjectType::Mod));
    }

    public function test_completed_operation_releases_the_lease(): void
    {
        $store = new ArrayStore();
        $cache = new Repository($store);
        $config = Mockery::mock(ConfigRepository::class);
        $leases = new InstalledOperationLease($cache);
        $leaseToken = $leases->tryAcquire(42, ProjectType::Mod, InstalledOperationLease::OPERATION_SCAN);
        self::assertNotNull($leaseToken);

        (new InstalledOperationManager($cache, $config, $leases))
            ->complete(
                42,
                ProjectType::Mod,
                InstalledOperationManager::OPERATION_SCAN,
                leaseToken: $leaseToken,
            );

        self::assertFalse($leases->isHeld(42, ProjectType::Mod));
    }

    public function test_stale_completion_cannot_release_a_replacement_owner_lease(): void
    {
        $cache = new Repository(new ArrayStore());
        $config = Mockery::mock(ConfigRepository::class);
        $leases = new InstalledOperationLease($cache);
        $staleToken = $leases->tryAcquire(42, ProjectType::Mod, InstalledOperationLease::OPERATION_SCAN);
        self::assertNotNull($staleToken);
        $cache->forget(InstalledOperationLease::key(42, ProjectType::Mod));
        $replacementToken = $leases->tryAcquire(42, ProjectType::Mod, InstalledOperationLease::OPERATION_UPDATE);
        self::assertNotNull($replacementToken);

        $manager = new InstalledOperationManager($cache, $config, $leases);
        $manager->complete(
            42,
            ProjectType::Mod,
            InstalledOperationManager::OPERATION_SCAN,
            leaseToken: $staleToken,
        );

        self::assertTrue($leases->owns(42, ProjectType::Mod, $replacementToken));
        self::assertSame(InstalledOperationLease::OPERATION_UPDATE, $leases->currentOperation(42, ProjectType::Mod));
        self::assertNull($manager->state(42, ProjectType::Mod, InstalledOperationManager::OPERATION_SCAN));
    }

    public function test_terminal_state_cache_failure_still_releases_the_exact_owner_lease(): void
    {
        $store = new class extends ArrayStore
        {
            public bool $rejectPuts = false;

            public function put($key, $value, $seconds)
            {
                if ($this->rejectPuts) {
                    throw new \RuntimeException('cache unavailable');
                }

                return parent::put($key, $value, $seconds);
            }
        };
        $cache = new Repository($store);
        $leases = new InstalledOperationLease($cache);
        $token = $leases->tryAcquire(42, ProjectType::Mod, InstalledOperationLease::OPERATION_SCAN);
        self::assertNotNull($token);
        $store->rejectPuts = true;

        try {
            (new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), $leases))->complete(
                42,
                ProjectType::Mod,
                InstalledOperationManager::OPERATION_SCAN,
                leaseToken: $token,
            );
            self::fail('The state cache failure must propagate.');
        } catch (\RuntimeException $exception) {
            self::assertSame('cache unavailable', $exception->getMessage());
        }

        self::assertFalse($leases->isHeld(42, ProjectType::Mod));
    }

    public function test_metadata_reset_acquires_all_type_leases_or_rolls_back_every_new_claim(): void
    {
        $cache = new Repository(new ArrayStore());
        $config = new LaravelConfigRepository();
        $leases = new InstalledOperationLease($cache);
        $existingModToken = $leases->tryAcquire(42, ProjectType::Mod, InstalledOperationLease::OPERATION_INSTALL);
        self::assertNotNull($existingModToken);

        $result = (new InstalledOperationManager($cache, $config, $leases, PluginBackgroundRunner::fake()))->dispatchMetadataReset(
            42,
            [ProjectType::Mod, ProjectType::Datapack],
            actorUserId: 7,
        );

        self::assertFalse($result['dispatched']);
        self::assertSame('already_active', $result['reason']);
        self::assertSame([], $result['states']);
        self::assertFalse($leases->isHeld(42, ProjectType::Datapack));
        self::assertTrue($leases->owns(42, ProjectType::Mod, $existingModToken));
    }

    public function test_metadata_reset_does_not_start_when_one_queued_state_is_rejected(): void
    {
        $container = new Container();
        $container->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Container::setInstance($container);
        $store = new class extends ArrayStore
        {
            public bool $rejectModQueue = true;

            public function put($key, $value, $seconds)
            {
                if ($this->rejectModQueue && $key === 'mod_manager_operation:v1:42:mod:scan'
                    && ($value['status'] ?? null) === InstalledOperationState::STATUS_QUEUED) {
                    return false;
                }

                return parent::put($key, $value, $seconds);
            }
        };
        $cache = new Repository($store);
        $leases = new InstalledOperationLease($cache);
        $runner = PluginBackgroundRunner::fake();
        $manager = new InstalledOperationManager($cache, new LaravelConfigRepository(), $leases, $runner);
        $types = [ProjectType::Mod, ProjectType::Datapack];

        $rejected = $manager->dispatchMetadataReset(42, $types, actorUserId: 7);
        self::assertFalse($rejected['dispatched']);
        self::assertSame('dispatch_failed', $rejected['reason']);
        self::assertSame([], $runner->spawned);
        foreach ($types as $type) {
            self::assertFalse($leases->isHeld(42, $type));
            self::assertSame(InstalledOperationState::STATUS_FAILED,
                $manager->state(42, $type, InstalledOperationManager::OPERATION_SCAN)?->status);
        }

        $store->rejectModQueue = false;
        self::assertTrue($manager->dispatchMetadataReset(42, $types, actorUserId: 7)['dispatched']);
        self::assertCount(1, $runner->spawned);
    }

    public function test_metadata_reset_starts_one_process_with_every_exact_lease_token(): void
    {
        $cache = new Repository(new ArrayStore());
        $config = new LaravelConfigRepository();
        $leases = new InstalledOperationLease($cache);
        $runner = PluginBackgroundRunner::fake();

        $result = (new InstalledOperationManager($cache, $config, $leases, $runner))->dispatchMetadataReset(
            42,
            [ProjectType::Mod, ProjectType::Datapack],
            actorUserId: 7,
        );

        self::assertTrue($result['dispatched']);
        self::assertNull($result['reason']);
        self::assertSame(['datapack', 'mod'], array_keys($result['states']));
        self::assertCount(1, $runner->spawned);
        self::assertSame(BackgroundJob::RESET_METADATA, $runner->spawned[0]['type']);
        self::assertSame(42, $runner->spawned[0]['payload']['server_id']);
        self::assertSame(['datapack', 'mod'], $runner->spawned[0]['payload']['project_types']);
        self::assertSame(7, $runner->spawned[0]['payload']['actor_user_id']);
        self::assertTrue($leases->owns(
            42,
            ProjectType::Datapack,
            $runner->spawned[0]['payload']['lease_tokens']['datapack'],
        ));
        self::assertTrue($leases->owns(
            42,
            ProjectType::Mod,
            $runner->spawned[0]['payload']['lease_tokens']['mod'],
        ));
    }

    public function test_progress_persists_the_running_state_in_one_cache_write(): void
    {
        $queued = InstalledOperationState::queued(
            InstalledOperationManager::OPERATION_BULK_UPDATE,
            42,
            ProjectType::Mod,
        );
        $cache = Mockery::mock(CacheRepository::class);
        $cache->shouldReceive('get')
            ->once()
            ->with('mod_manager_operation:v1:42:mod:bulk_update')
            ->andReturn($queued->toCachePayload());
        $cache->shouldReceive('put')
            ->once()
            ->withArgs(function (string $key, array $payload): bool {
                self::assertSame('mod_manager_operation:v1:42:mod:bulk_update', $key);
                self::assertSame(InstalledOperationState::STATUS_RUNNING, $payload['status']);
                self::assertSame(3, $payload['progress']);
                self::assertSame(10, $payload['total']);
                self::assertNotNull($payload['started_at']);

                return true;
            });
        $config = Mockery::mock(ConfigRepository::class);

        $state = (new InstalledOperationManager($cache, $config))->progress(
            42,
            ProjectType::Mod,
            InstalledOperationManager::OPERATION_BULK_UPDATE,
            3,
            10,
        );

        self::assertSame(InstalledOperationState::STATUS_RUNNING, $state->status);
        self::assertSame(3, $state->progress);
        self::assertSame(10, $state->total);
    }

    public function test_repeated_progress_coalesces_cache_writes_and_flushes_the_final_state(): void
    {
        $store = new class extends ArrayStore
        {
            public int $getCalls = 0;

            public int $putCalls = 0;

            public function get($key)
            {
                $this->getCalls++;

                return parent::get($key);
            }

            public function put($key, $value, $seconds)
            {
                $this->putCalls++;

                return parent::put($key, $value, $seconds);
            }
        };
        $cache = new Repository($store);
        $config = Mockery::mock(ConfigRepository::class);
        $manager = new InstalledOperationManager($cache, $config);

        for ($progress = 1; $progress <= 500; $progress++) {
            $manager->progress(42, ProjectType::Mod, InstalledOperationManager::OPERATION_BULK_UPDATE, $progress, 500);
        }

        $completed = $manager->complete(42, ProjectType::Mod, InstalledOperationManager::OPERATION_BULK_UPDATE, [
            'updated' => 500,
        ]);

        self::assertSame(1, $store->getCalls);
        self::assertSame(2, $store->putCalls);
        self::assertSame(InstalledOperationState::STATUS_COMPLETED, $completed->status);
        self::assertSame(500, $completed->progress);
        self::assertSame(500, $completed->total);
        self::assertSame(['updated' => 500], $completed->result);
    }

    public function test_fail_uses_buffered_progress_without_an_extra_cache_read(): void
    {
        $store = new class extends ArrayStore
        {
            public int $getCalls = 0;

            public int $putCalls = 0;

            public function get($key)
            {
                $this->getCalls++;

                return parent::get($key);
            }

            public function put($key, $value, $seconds)
            {
                $this->putCalls++;

                return parent::put($key, $value, $seconds);
            }
        };
        $cache = new Repository($store);
        $config = Mockery::mock(ConfigRepository::class);
        $manager = new InstalledOperationManager($cache, $config);

        $manager->progress(42, ProjectType::Mod, InstalledOperationManager::OPERATION_BULK_UPDATE, 17, 100);
        $manager->progress(42, ProjectType::Mod, InstalledOperationManager::OPERATION_BULK_UPDATE, 18, 100);
        $failed = $manager->fail(
            42,
            ProjectType::Mod,
            InstalledOperationManager::OPERATION_BULK_UPDATE,
            'bulk_update_exception',
        );

        self::assertSame(1, $store->getCalls);
        self::assertSame(2, $store->putCalls);
        self::assertSame(InstalledOperationState::STATUS_FAILED, $failed->status);
        self::assertSame(18, $failed->progress);
        self::assertSame('bulk_update_exception', $failed->error);
    }

    public function test_installed_tab_snapshot_reads_scan_and_operation_keys_together(): void
    {
        $store = new class extends ArrayStore
        {
            public int $manyCalls = 0;

            public function many(array $keys)
            {
                $this->manyCalls++;

                return parent::many($keys);
            }
        };
        $cache = new Repository($store);
        $config = Mockery::mock(ConfigRepository::class);
        $leases = new InstalledOperationLease($cache);
        self::assertNotNull($leases->tryAcquire(
            42,
            ProjectType::Mod,
            InstalledOperationLease::OPERATION_SCAN,
        ));
        $scanState = InstalledOperationState::queued(
            InstalledOperationManager::OPERATION_SCAN,
            42,
            ProjectType::Mod,
        );
        $cache->put('mod_manager_operation:v1:42:mod:scan', $scanState->toCachePayload(), 60);
        $cache->put('mod_manager_hash_scan:42:mod', ['successful' => true], 60);

        $snapshot = (new InstalledOperationManager($cache, $config, $leases))->installedTabCacheSnapshot(
            42,
            ProjectType::Mod,
            'mod_manager_hash_scan:42:mod',
        );

        self::assertSame(1, $store->manyCalls);
        self::assertSame(['successful' => true], $snapshot['scan_result']);
        self::assertSame(InstalledOperationManager::OPERATION_SCAN, $snapshot['scan']?->operation);
        self::assertNull($snapshot['bulk']);
    }

    public function test_snapshot_does_not_display_an_orphan_scan_during_a_bulk_lease(): void
    {
        $cache = new Repository(new ArrayStore());
        $leases = new InstalledOperationLease($cache);
        $scanState = InstalledOperationState::queued(
            InstalledOperationManager::OPERATION_SCAN,
            42,
            ProjectType::Mod,
        );
        $bulkState = InstalledOperationState::queued(
            InstalledOperationManager::OPERATION_BULK_UPDATE,
            42,
            ProjectType::Mod,
        );
        $cache->put('mod_manager_operation:v1:42:mod:scan', $scanState->toCachePayload(), 60);
        $cache->put('mod_manager_operation:v1:42:mod:bulk_update', $bulkState->toCachePayload(), 60);
        self::assertNotNull($leases->tryAcquire(
            42,
            ProjectType::Mod,
            InstalledOperationLease::OPERATION_BULK_UPDATE,
        ));

        $snapshot = (new InstalledOperationManager(
            $cache,
            Mockery::mock(ConfigRepository::class),
            $leases,
        ))->installedTabCacheSnapshot(42, ProjectType::Mod, 'scan-result');

        self::assertNull($snapshot['scan']);
        self::assertSame(InstalledOperationManager::OPERATION_BULK_UPDATE, $snapshot['bulk']?->operation);
    }
}
