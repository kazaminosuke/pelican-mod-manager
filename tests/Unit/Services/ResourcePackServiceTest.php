<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Http\Client\Response;
use Kazaminosuke\ModManager\Services\ResourcePackService;
use Mockery;
use PHPUnit\Framework\TestCase;

final class ResourcePackServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_install_writes_server_properties_and_separate_metadata(): void
    {
        $server = new Server();
        $server->forceFill(['id' => 4]);
        $repository = Mockery::mock(DaemonFileRepository::class);
        $response = new Response(new PsrResponse(200));
        $oldProperties = "motd=Example\n";

        $repository->shouldReceive('setServer')->once()->with($server)->andReturnSelf();
        $repository->shouldReceive('getContent')->once()->with('server.properties')->andReturn($oldProperties);
        $repository->shouldReceive('putContent')->twice()->withArgs(function (string $path, string $content): bool {
            if ($path === 'server.properties') {
                self::assertStringContainsString('resource-pack=https://example.test/pack.zip', $content);
                self::assertStringContainsString('resource-pack-sha1=0123456789abcdef0123456789abcdef01234567', $content);
            } else {
                self::assertSame(ResourcePackService::METADATA_FILENAME, $path);
                self::assertStringContainsString('"project_type": "resourcepack"', $content);
                self::assertStringContainsString('"source": "modrinth"', $content);
            }

            return true;
        })->andReturn($response);

        $metadata = (new ResourcePackService())->installOrUpdate(
            $server,
            $repository,
            [
                'source' => 'modrinth',
                'project_id' => 'pack-id',
                'slug' => 'pack-slug',
                'title' => 'Example Pack',
                'author' => 'Author',
            ],
            ['id' => 'version-id', 'version_number' => '1.0.0'],
            [
                'filename' => 'pack.zip',
                'url' => 'https://example.test/pack.zip',
                'hashes' => [
                    'sha1' => '0123456789abcdef0123456789abcdef01234567',
                    'sha512' => str_repeat('a', 128),
                ],
            ],
        );

        self::assertSame('pack-id', $metadata['project_id']);
        self::assertSame('1.0.0', $metadata['version_number']);
        self::assertSame(str_repeat('a', 128), $metadata['hashes']['sha512']);
    }

    public function test_get_installed_treats_missing_metadata_as_null(): void
    {
        $server = new Server();
        $server->forceFill(['id' => 4]);
        $repository = Mockery::mock(DaemonFileRepository::class);
        $repository->shouldReceive('setServer')->once()->with($server)->andReturnSelf();
        $repository->shouldReceive('getContent')
            ->once()
            ->with(ResourcePackService::METADATA_FILENAME)
            ->andThrow(new FileNotFoundException('missing'));

        self::assertNull((new ResourcePackService())->getInstalled($server, $repository));
    }

    public function test_get_installed_wraps_wings_transport_failures(): void
    {
        $server = new Server();
        $server->forceFill(['id' => 4]);
        $repository = Mockery::mock(DaemonFileRepository::class);
        $repository->shouldReceive('setServer')->once()->with($server)->andReturnSelf();
        $repository->shouldReceive('getContent')
            ->once()
            ->with(ResourcePackService::METADATA_FILENAME)
            ->andThrow(new \RuntimeException('connection refused'));

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Resource pack metadata is unavailable.');

        (new ResourcePackService())->getInstalled($server, $repository);
    }

    public function test_failed_metadata_write_restores_the_original_server_properties(): void
    {
        $server = new Server();
        $repository = Mockery::mock(DaemonFileRepository::class);
        $ok = new Response(new PsrResponse(204));
        $old = "level-name=custom-world\nmotd=Keep this\nresource-pack=https://example.test/old.zip\n";

        $repository->shouldReceive('setServer')->once()->with($server)->andReturnSelf();
        $repository->shouldReceive('getContent')->once()->with('server.properties')->andReturn($old);
        $repository->shouldReceive('putContent')->once()->ordered()->with('server.properties', Mockery::on(
            fn (string $content): bool => str_contains($content, 'https://example.test/new.zip')
                && str_contains($content, 'level-name=custom-world')
        ))->andReturn($ok);
        $repository->shouldReceive('putContent')->once()->ordered()->with(ResourcePackService::METADATA_FILENAME, Mockery::type('string'))
            ->andReturn(new Response(new PsrResponse(500)));
        $repository->shouldReceive('putContent')->once()->ordered()->with('server.properties', $old)->andReturn($ok);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage(ResourcePackService::METADATA_FILENAME);

        (new ResourcePackService())->installOrUpdate(
            $server, $repository,
            ['source' => 'modrinth', 'project_id' => 'pack-id', 'slug' => 'pack-slug', 'title' => 'Pack'],
            ['id' => 'version-id', 'version_number' => '2.0'],
            ['filename' => 'new.zip', 'url' => 'https://example.test/new.zip', 'hashes' => ['sha1' => str_repeat('a', 40)]],
        );
    }

    public function test_failed_metadata_delete_restores_the_original_server_properties(): void
    {
        $server = new Server();
        $repository = Mockery::mock(DaemonFileRepository::class);
        $ok = new Response(new PsrResponse(204));
        $old = "motd=Keep this\nresource-pack=https://example.test/old.zip\nresource-pack-sha1=".str_repeat('a', 40)."\n";

        $repository->shouldReceive('setServer')->once()->with($server)->andReturnSelf();
        $repository->shouldReceive('getContent')->once()->with('server.properties')->andReturn($old);
        $repository->shouldReceive('putContent')->once()->ordered()->with('server.properties', Mockery::on(
            fn (string $content): bool => str_contains($content, 'motd=Keep this')
                && !str_contains($content, 'https://example.test/old.zip')
        ))->andReturn($ok);
        $repository->shouldReceive('deleteFiles')->once()->ordered()->with('/', [ResourcePackService::METADATA_FILENAME])
            ->andReturn(new Response(new PsrResponse(500)));
        $repository->shouldReceive('putContent')->once()->ordered()->with('server.properties', $old)->andReturn($ok);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage(ResourcePackService::METADATA_FILENAME);

        (new ResourcePackService())->uninstall($server, $repository);
    }

    public function test_invalid_resource_pack_hash_is_rejected_before_any_wings_request(): void
    {
        $server = new Server();
        $repository = Mockery::mock(DaemonFileRepository::class);
        $repository->shouldNotReceive('setServer');

        $this->expectExceptionMessage('Resource pack provider did not return a valid SHA-1 hash.');

        (new ResourcePackService())->installOrUpdate(
            $server, $repository,
            ['source' => 'modrinth', 'project_id' => 'pack-id', 'slug' => 'pack-slug', 'title' => 'Pack'],
            ['id' => 'version-id', 'version_number' => '2.0'],
            ['filename' => 'new.zip', 'url' => 'https://example.test/new.zip', 'hashes' => ['sha1' => 'invalid']],
        );
    }
}
