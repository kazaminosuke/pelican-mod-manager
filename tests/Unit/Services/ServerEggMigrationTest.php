<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use App\Enums\ServerState;
use App\Models\Server;
use App\Repositories\Daemon\DaemonServerRepository;
use App\Services\Eggs\EggChangerService;
use App\Services\Servers\ReinstallServerService;
use Illuminate\Container\Container;
use Kazaminosuke\ModManager\Exceptions\ModpackException;
use Kazaminosuke\ModManager\Services\ServerEggMigration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ServerEggMigrationTest extends TestCase
{
    /** @return array<string, array{ServerState}> */
    public static function blockedStates(): array
    {
        return [
            'installing' => [ServerState::Installing],
            'suspended' => [ServerState::Suspended],
            'restoring backup' => [ServerState::RestoringBackup],
        ];
    }

    #[DataProvider('blockedStates')]
    public function test_an_egg_change_stops_immediately_when_the_server_is_busy(ServerState $state): void
    {
        $server = new Server();
        $server->status = $state;

        $this->expectException(ModpackException::class);
        $this->expectExceptionMessage('This server cannot change eggs while its status is '.$state->value.'.');

        (new ServerEggMigration())->apply($server, 2, []);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function unconfirmedStates(): array
    {
        return [
            'node unreachable or server missing' => [['state' => 'missing']],
            'empty state' => [[]],
            'unrecognized state' => [['state' => 'unknown']],
        ];
    }

    #[DataProvider('unconfirmedStates')]
    public function test_an_egg_change_does_not_proceed_without_a_confirmed_container_state(array $details): void
    {
        $server = new Server();
        $server->status = null;
        $repository = $this->createMock(DaemonServerRepository::class);
        $repository->expects(self::once())->method('setServer')->with($server)->willReturnSelf();
        $repository->expects(self::once())->method('getDetails')->willReturn($details);
        $repository->expects(self::never())->method('power');
        $repository->expects(self::never())->method('sync');

        $previousContainer = Container::getInstance();
        $container = new Container();
        $container->instance(DaemonServerRepository::class, $repository);
        Container::setInstance($container);

        try {
            $this->expectException(ModpackException::class);
            $this->expectExceptionMessage('Wings could not confirm the server state');

            (new ServerEggMigration())->apply($server, 2, []);
        } finally {
            Container::setInstance($previousContainer);
        }
    }

    public static function stoppableStates(): array
    {
        return [
            'already offline' => [['offline'], false],
            'running then offline' => [['running', 'offline'], true],
            'already stopping then offline' => [['stopping', 'offline'], false],
        ];
    }

    #[DataProvider('stoppableStates')]
    public function test_server_is_stopped_before_egg_change_and_synced_before_reinstall(array $states, bool $powerStop): void
    {
        $events = [];
        $server = $this->getMockBuilder(Server::class)->onlyMethods(['loadMissing', 'load', 'refresh'])->getMock();
        $server->egg_id = 1;
        $server->status = null;
        $server->setRelation('serverVariables', collect());
        $server->expects(self::once())->method('loadMissing')->with('serverVariables')->willReturnSelf();
        $server->method('load')->willReturnSelf();
        $server->method('refresh')->willReturnSelf();

        $repository = $this->createMock(DaemonServerRepository::class);
        $repository->method('setServer')->with($server)->willReturnSelf();
        $details = array_map(static fn (string $state): array => ['state' => $state], $states);
        $repository->expects(self::exactly(count($details)))->method('getDetails')->willReturn(...$details);
        $repository->expects($powerStop ? self::once() : self::never())->method('power')->with('stop');
        $repository->expects(self::once())->method('sync')->willReturnCallback(function () use (&$events): void {
            $events[] = 'sync';
        });

        $change = $this->createMock(EggChangerService::class);
        $change->expects(self::once())->method('handle')->with($server, 2, true)->willReturnCallback(function () use (&$events, $server): void {
            $events[] = 'change';
            $server->egg_id = 2;
        });

        $reinstall = $this->createMock(ReinstallServerService::class);
        $reinstall->expects(self::once())->method('handle')->with($server)->willReturnCallback(function () use (&$events, $server): Server {
            $events[] = 'reinstall';

            return $server;
        });

        $previousContainer = Container::getInstance();
        $container = new Container();
        $container->instance(DaemonServerRepository::class, $repository);
        $container->instance(EggChangerService::class, $change);
        $container->instance(ReinstallServerService::class, $reinstall);
        Container::setInstance($container);

        try {
            (new ServerEggMigration())->apply($server, 2, [], reinstall: true);

            self::assertSame(2, $server->egg_id);
            self::assertSame(['change', 'sync', 'reinstall'], $events);
        } finally {
            Container::setInstance($previousContainer);
        }
    }
}
