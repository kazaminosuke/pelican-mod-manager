<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use App\Enums\ServerState;
use App\Models\Server;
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
}
