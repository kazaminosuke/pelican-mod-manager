<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use App\Enums\ContainerStatus;
use App\Models\Backup;
use App\Models\Server;
use App\Repositories\Daemon\DaemonServerRepository;
use App\Services\Backups\InitiateBackupService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Exceptions\ModpackException;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Services\ModpackUpdateWorkflow;
use Kazaminosuke\ModManager\Support\InstalledOperationLease;
use Kazaminosuke\ModManager\Support\PluginBackgroundRunner;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ModpackUpdateWorkflowTest extends TestCase
{
    private const FULL_BACKUP = ['# Full modpack update backup'];

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_failed_backup_and_unconfirmed_switch_block_apply_and_retry_keeps_release(): void
    {
        [$workflow, $operations, $leases, $runner] = $this->setupWorkflow(ContainerStatus::Offline);
        $server = $this->server();
        $lease = $leases->tryAcquire(43, ProjectType::Mod, InstalledOperationLease::OPERATION_MODPACK);
        $release = ['provider' => 'curseforge', 'pack_id' => '50', 'version_id' => '77', 'switch' => true];
        $workflow->publish($server, $lease, $release, ['egg_id' => '8'], ['digest' => 'preview', 'mod_conflicts' => []]);
        $token = $workflow->review($server)['token'];
        self::assertNull($leases->currentOperation(43, ProjectType::Mod));
        $backup = (new Backup())->setDateFormat('Y-m-d H:i:s');
        $backup->forceFill(['id' => 9, 'created_at' => date('Y-m-d H:i:s'), 'completed_at' => date('Y-m-d H:i:s'), 'is_successful' => false, 'ignored_files' => self::FULL_BACKUP]);
        $replacement = (new Backup())->setDateFormat('Y-m-d H:i:s');
        $replacement->forceFill(['id' => 10, 'created_at' => date('Y-m-d H:i:s'), 'completed_at' => date('Y-m-d H:i:s'), 'is_successful' => true, 'ignored_files' => self::FULL_BACKUP]);
        $server->backups = [9 => $backup, 10 => $replacement];
        $panel = Mockery::mock(InitiateBackupService::class);
        $panel->shouldReceive('setIgnoredFiles')->with(self::FULL_BACKUP)->twice()->andReturnSelf();
        $panel->shouldReceive('setIsLocked')->with(false)->twice()->andReturnSelf();
        $panel->shouldReceive('handle')->with($server, 'Modpack update')->twice()->andReturn($backup, $replacement);
        $workflow->createBackup($server, $token, $panel);

        foreach ([[true, 'full Pelican backup'], [false, 'Explicit confirmation']] as $index => [$switch, $reason]) {
            if ($index === 1) {
                $workflow->createBackup($server, $token, $panel);
            }
            try {
                $workflow->approve($server, $token, $switch, null);
                self::fail('An unchecked update must not be queued.');
            } catch (ModpackException $error) {
                self::assertStringContainsString($reason, $error->getMessage());
            }
            self::assertSame([], $runner->spawned);
        }

        $workflow->approve($server, $token, true, null);
        $payload = $runner->spawned[0]['payload'];
        self::assertSame('77', $payload['version_id']);
        self::assertSame('50', $payload['project_id']);
        self::assertSame('apply', $payload['selection']['managed_phase']);
        self::assertNull($payload['selection']['start_user']);
        $operations->fail($server, ProjectType::Mod, InstalledOperationManager::OPERATION_MODPACK, 'temporary', leaseToken: $payload['lease_token']);
        $workflow->approve($server, $token, true, null);
        self::assertSame($payload['version_id'], $runner->spawned[1]['payload']['version_id']);
    }

    public function test_failed_preview_cache_write_does_not_enter_waiting_review(): void
    {
        $cache = new Repository(new class extends ArrayStore
        {
            public function put($key, $value, $seconds)
            {
                return $key === 'mod-manager:modpack-review:server-43'
                    ? false
                    : parent::put($key, $value, $seconds);
            }
        });
        [$workflow, $operations, $leases] = $this->setupWorkflow(ContainerStatus::Offline, cache: $cache);
        $server = $this->server();
        $lease = $leases->tryAcquire(43, ProjectType::Mod, InstalledOperationLease::OPERATION_MODPACK);
        try {
            $workflow->publish($server, $lease, [], [], []);
            self::fail('A preview that was not saved must not be offered for review.');
        } catch (ModpackException $error) {
            self::assertStringContainsString('could not be saved', $error->getMessage());
        }

        self::assertNull($workflow->review($server));
        self::assertNull($operations->state(43, ProjectType::Mod, InstalledOperationManager::OPERATION_MODPACK));
        self::assertTrue($leases->owns(43, ProjectType::Mod, $lease));
        $failed = $operations->fail(43, ProjectType::Mod, InstalledOperationManager::OPERATION_MODPACK,
            'modpack_rejected', leaseToken: $lease);
        self::assertSame('modpack_rejected', $failed->error);
        self::assertNull($leases->currentOperation(43, ProjectType::Mod));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_review_cancellation_requires_actual_removal(bool $removedDespiteFalse): void
    {
        $store = new class extends ArrayStore
        {
            public bool $reportFailure = true;

            public bool $removeAnyway = false;

            public function forget($key)
            {
                if ($this->reportFailure && $key === 'mod-manager:modpack-review:server-43') {
                    if ($this->removeAnyway) {
                        parent::forget($key);
                    }

                    return false;
                }

                return parent::forget($key);
            }
        };
        $store->removeAnyway = $removedDespiteFalse;
        [$workflow, $operations, $leases] = $this->setupWorkflow(ContainerStatus::Offline, cache: new Repository($store));
        $server = $this->server();
        $lease = $leases->tryAcquire(43, ProjectType::Mod, InstalledOperationLease::OPERATION_MODPACK);
        $workflow->publish($server, $lease, [], [], []);
        $review = $workflow->review($server);
        $operation = InstalledOperationManager::OPERATION_MODPACK;

        if ($removedDespiteFalse) {
            $workflow->cancel($server, $review['token']);
        } else {
            try {
                $workflow->cancel($server, $review['token']);
                self::fail('A retained review must not be reported as cancelled.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('could not be cancelled', $error->getMessage());
            }

            self::assertSame($review, $workflow->review($server));
            self::assertSame('waiting_review', $operations->state(43, ProjectType::Mod, $operation)?->status);
            self::assertNull($leases->currentOperation(43, ProjectType::Mod));

            $store->reportFailure = false;
            $workflow->cancel($server, $review['token']);
        }

        self::assertNull($workflow->review($server));
        self::assertNull($operations->state(43, ProjectType::Mod, $operation));
        self::assertNull($leases->currentOperation(43, ProjectType::Mod));
    }

    public function test_cancelled_preview_cannot_be_applied(): void
    {
        [$workflow, , $leases, $runner] = $this->setupWorkflow(ContainerStatus::Offline);
        $server = $this->server();
        $lease = $leases->tryAcquire(43, ProjectType::Mod, InstalledOperationLease::OPERATION_MODPACK);
        $workflow->publish($server, $lease, [], [], []);
        $token = $workflow->review($server)['token'];
        $workflow->cancel($server, $token);
        self::assertNull($workflow->review($server));
        self::assertSame([], $runner->spawned);
        $this->expectExceptionMessage('preview expired');
        $workflow->approve($server, $token, false, null);
    }

    public function test_successful_backup_using_wings_default_exclusions_is_not_accepted(): void
    {
        [$workflow, , $leases, $runner] = $this->setupWorkflow(ContainerStatus::Offline);
        $server = $this->server();
        $lease = $leases->tryAcquire(43, ProjectType::Mod, InstalledOperationLease::OPERATION_MODPACK);
        $workflow->publish($server, $lease, ['switch' => false], [], ['mod_conflicts' => []]);
        $token = $workflow->review($server)['token'];
        $backup = (new Backup())->setDateFormat('Y-m-d H:i:s');
        $backup->forceFill(['id' => 9, 'created_at' => date('Y-m-d H:i:s'), 'completed_at' => date('Y-m-d H:i:s'), 'is_successful' => true, 'ignored_files' => self::FULL_BACKUP]);
        $server->backups = [9 => $backup];
        $panel = Mockery::mock(InitiateBackupService::class);
        $panel->shouldReceive('setIgnoredFiles')->with(self::FULL_BACKUP)->once()->andReturnSelf();
        $panel->shouldReceive('setIsLocked')->with(false)->once()->andReturnSelf();
        $panel->shouldReceive('handle')->with($server, 'Modpack update')->once()->andReturn($backup);
        $workflow->createBackup($server, $token, $panel);
        $backup->ignored_files = [];

        try {
            $workflow->approve($server, $token, false, null);
            self::fail('A backup that can inherit Wings exclusions must not be used.');
        } catch (ModpackException $error) {
            self::assertStringContainsString('full Pelican backup', $error->getMessage());
        }
        self::assertSame([], $runner->spawned);
    }

    public function test_running_server_cannot_begin_a_backup(): void
    {
        [$workflow, , $leases] = $this->setupWorkflow(ContainerStatus::Starting);
        $server = $this->server();
        $lease = $leases->tryAcquire(43, ProjectType::Mod, InstalledOperationLease::OPERATION_MODPACK);
        $workflow->publish($server, $lease, [], [], []);
        $panel = Mockery::mock(InitiateBackupService::class);
        $panel->shouldNotReceive('handle');
        $this->expectExceptionMessage('wait for Wings to confirm');
        $workflow->createBackup($server, $workflow->review($server)['token'], $panel);
    }

    public function test_extend_ttl_keeps_approved_review_alive_through_seven_day_manual_wait(): void
    {
        Carbon::setTestNow('2026-11-20 00:00:00');
        try {
            [$workflow, , $leases] = $this->setupWorkflow(ContainerStatus::Offline);
            $server = $this->server();
            $lease = $leases->tryAcquire(43, ProjectType::Mod, InstalledOperationLease::OPERATION_MODPACK);
            $workflow->publish($server, $lease, [], [], []);
            $token = $workflow->review($server)['token'];

            $workflow->extendTtl($server, $token, 7 * 86400);
            Carbon::setTestNow('2026-11-23 00:00:00');

            $review = $workflow->review($server);
            self::assertIsArray($review);
            self::assertSame($token, $review['token']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_existing_backup_does_not_recheck_wings_on_duplicate_request(): void
    {
        [$workflow, , $leases] = $this->setupWorkflow(ContainerStatus::Offline, 1);
        $server = $this->server();
        $lease = $leases->tryAcquire(43, ProjectType::Mod, InstalledOperationLease::OPERATION_MODPACK);
        $workflow->publish($server, $lease, [], [], ['mod_conflicts' => []]);
        $token = $workflow->review($server)['token'];
        $backup = new Backup();
        $backup->forceFill(['id' => 9, 'ignored_files' => self::FULL_BACKUP]);
        $server->backups = [9 => $backup];
        $panel = Mockery::mock(InitiateBackupService::class);
        $panel->shouldReceive('setIgnoredFiles')->with(self::FULL_BACKUP)->once()->andReturnSelf();
        $panel->shouldReceive('setIsLocked')->with(false)->once()->andReturnSelf();
        $panel->shouldReceive('handle')->with($server, 'Modpack update')->once()->andReturn($backup);

        $workflow->createBackup($server, $token, $panel);
        $workflow->createBackup($server, $token, $panel);

        self::assertSame(9, $workflow->review($server)['backup_id']);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_backup_link_retries_the_cache_write_without_creating_another_backup(int $failures): void
    {
        $store = new class extends ArrayStore
        {
            public int $remainingFailures = 0;

            public function put($key, $value, $seconds)
            {
                if ($key === 'mod-manager:modpack-review:server-43' && isset($value['backup_id']) && $this->remainingFailures > 0) {
                    $this->remainingFailures--;

                    return false;
                }

                return parent::put($key, $value, $seconds);
            }
        };
        [$workflow, , $leases, $runner] = $this->setupWorkflow(ContainerStatus::Offline, 1, new Repository($store));
        $server = $this->server();
        $lease = $leases->tryAcquire(43, ProjectType::Mod, InstalledOperationLease::OPERATION_MODPACK);
        $workflow->publish($server, $lease, [], [], ['mod_conflicts' => []]);
        $token = $workflow->review($server)['token'];
        $backup = new Backup();
        $backup->forceFill(['id' => 9, 'ignored_files' => self::FULL_BACKUP]);
        $server->backups = [9 => $backup];
        $panel = Mockery::mock(InitiateBackupService::class);
        $panel->shouldReceive('setIgnoredFiles')->with(self::FULL_BACKUP)->once()->andReturnSelf();
        $panel->shouldReceive('setIsLocked')->with(false)->once()->andReturnSelf();
        $panel->shouldReceive('handle')->with($server, 'Modpack update')->once()->andReturn($backup);
        $store->remainingFailures = $failures;

        $error = null;
        try {
            $workflow->createBackup($server, $token, $panel);
        } catch (\RuntimeException $exception) {
            $error = $exception;
        }
        if ($failures === 1) {
            self::assertNull($error);
            self::assertSame(9, $workflow->review($server)['backup_id']);
        } else {
            self::assertInstanceOf(\RuntimeException::class, $error);
            self::assertNull($workflow->review($server)['backup_id']);
        }
        self::assertSame($backup, $server->backups[9]);
        self::assertNull($leases->currentOperation(43, ProjectType::Mod));
        self::assertSame([], $runner->spawned);
    }

    private function setupWorkflow(ContainerStatus $status, ?int $calls = null, ?Repository $cache = null): array
    {
        $cache ??= new Repository(new ArrayStore());
        $leases = new InstalledOperationLease($cache);
        $runner = PluginBackgroundRunner::fake();
        $operations = new InstalledOperationManager($cache, Mockery::mock(ConfigRepository::class), $leases, $runner);
        $daemon = Mockery::mock(DaemonServerRepository::class);
        $daemon->shouldReceive('setServer')->andReturnSelf();
        $state = $daemon->shouldReceive('getState')->with(5)->andReturn($status);
        if ($calls !== null) {
            $state->times($calls);
        }

        return [new ModpackUpdateWorkflow($cache, $daemon, $operations, $leases), $operations, $leases, $runner];
    }

    private function server(): Server
    {
        return (new class extends Server
        {
            public array $backups = [];

            public function fresh($with = [])
            {
                return $this;
            }

            public function backups(): HasMany
            {
                $relation = Mockery::mock(HasMany::class);
                $relation->shouldReceive('find')->andReturnUsing(fn (int $id): ?Backup => $this->backups[$id] ?? null);

                return $relation;
            }
        })->forceFill(['id' => 43, 'uuid' => 'server-43', 'status' => null]);
    }
}
