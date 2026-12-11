<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use App\Enums\ServerState;
use App\Models\Server;
use App\Repositories\Daemon\DaemonServerRepository;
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
}
