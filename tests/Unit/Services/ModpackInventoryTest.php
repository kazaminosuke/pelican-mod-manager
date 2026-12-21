<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Cache;
use Kazaminosuke\ModManager\Exceptions\ModpackException;
use Kazaminosuke\ModManager\Services\ModpackInventory;
use Kazaminosuke\ModManager\Support\WingsRemoteFilesystem;
use Mockery;
use PHPUnit\Framework\TestCase;

final class ModpackInventoryTest extends TestCase
{
    private Container $previousContainer;

    private ?Container $previousFacades;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacades = Cache::getFacadeApplication();
        $app = new Container();
        Container::setInstance($app);
        Cache::clearResolvedInstance('cache');
        Cache::setFacadeApplication($app);
        $app->instance('cache', new Repository(new ArrayStore()));
    }

    protected function tearDown(): void
    {
        try {
            Mockery::close();
        } finally {
            Cache::clearResolvedInstance('cache');
            Cache::setFacadeApplication($this->previousFacades);
            Container::setInstance($this->previousContainer);
            parent::tearDown();
        }
    }

    public function test_legacy_inventory_reads_all_chunks_and_reuses_the_completed_value(): void
    {
        $expected = ['provider' => 'modrinth', 'pack_id' => 'pack', 'version_id' => 'right-version'];
        $body = json_encode($expected, JSON_THROW_ON_ERROR);
        [$server, $repo, $wings] = $this->inventoryFixture(strlen($body), 1);
        $stream = Utils::streamFor($body);
        $wings->shouldReceive('readStream')->once()->with($repo, $server, '.mod-manager-modpack.json')
            ->andReturn(FnStream::decorate($stream, ['read' => fn (int $count): string => $stream->read(min(7, $count))]));

        $inventory = new ModpackInventory();
        self::assertSame($expected, $inventory->legacy($server, $repo));
        self::assertSame($expected, $inventory->legacy($server, $repo));
    }

    public function test_legacy_inventory_does_not_cache_an_interrupted_read_as_absent(): void
    {
        $expected = ['provider' => 'modrinth', 'pack_id' => 'pack'];
        $body = json_encode($expected, JSON_THROW_ON_ERROR);
        [$server, $repo, $wings] = $this->inventoryFixture(strlen($body), 2);
        $wings->shouldReceive('readStream')->twice()->with($repo, $server, '.mod-manager-modpack.json')
            ->andReturn(Utils::streamFor(substr($body, 0, 7)), Utils::streamFor($body));

        $inventory = new ModpackInventory();
        try {
            $inventory->legacy($server, $repo);
            self::fail('An incomplete response must not be treated as an absent inventory.');
        } catch (ModpackException $exception) {
            self::assertStringContainsString('incomplete', $exception->getMessage());
        }
        self::assertSame($expected, $inventory->legacy($server, $repo));
    }

    public function test_invalid_legacy_marker_does_not_hide_the_installed_pack_after_it_is_repaired(): void
    {
        $expected = ['provider' => 'modrinth', 'pack_id' => 'pack'];
        $body = json_encode($expected, JSON_THROW_ON_ERROR);
        [$server, $repo, $wings] = $this->inventoryFixture(strlen($body), 2);
        $wings->shouldReceive('readStream')->twice()->with($repo, $server, '.mod-manager-modpack.json')
            ->andReturn(Utils::streamFor(str_pad('{"provider":"modrinth"}', strlen($body))), Utils::streamFor($body));

        $inventory = new ModpackInventory();
        try {
            $inventory->legacy($server, $repo);
            self::fail('A present but invalid marker must not be treated as absent.');
        } catch (ModpackException $exception) {
            self::assertStringContainsString('invalid', $exception->getMessage());
        }
        self::assertSame($expected, $inventory->legacy($server, $repo));
    }

    private function inventoryFixture(int $size, int $reads): array
    {
        $server = new Server();
        $server->uuid = 'legacy-test';
        $repo = Mockery::mock(DaemonFileRepository::class);
        $wings = Mockery::mock(WingsRemoteFilesystem::class)->makePartial();
        $wings->shouldReceive('findListedFile')->times($reads)->with($repo, $server, '', '.mod-manager-modpack.json')
            ->andReturn(['name' => '.mod-manager-modpack.json', 'size' => $size, 'file' => true, 'symlink' => false]);
        Container::getInstance()->instance(WingsRemoteFilesystem::class, $wings);

        return [$server, $repo, $wings];
    }
}
