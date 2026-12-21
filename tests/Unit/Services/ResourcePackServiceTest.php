<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Kazaminosuke\ModManager\Services\ResourcePackService;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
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

        $repository->shouldReceive('setServer')->twice()->with($server)->andReturnSelf();
        $repository->shouldReceive('getContent')->once()->with(ResourcePackService::METADATA_FILENAME)
            ->andThrow(new FileNotFoundException('missing'));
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
            null,
        );

        self::assertSame('pack-id', $metadata['project_id']);
        self::assertSame('1.0.0', $metadata['version_number']);
        self::assertSame(str_repeat('a', 128), $metadata['hashes']['sha512']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_lost_properties_write_acknowledgement_requires_exact_readback(bool $saved): void
    {
        $server = new Server();
        $repository = Mockery::mock(DaemonFileRepository::class);
        $properties = "motd=Example\n";
        $repository->shouldReceive('setServer')->twice()->with($server)->andReturnSelf();
        $repository->shouldReceive('getContent')->once()->with(ResourcePackService::METADATA_FILENAME)
            ->andThrow(new FileNotFoundException('missing'));
        $repository->shouldReceive('getContent')->twice()->with('server.properties')
            ->andReturnUsing(function () use (&$properties): string {
                return $properties;
            });
        $repository->shouldReceive('putContent')->once()->with('server.properties', Mockery::type('string'))
            ->andReturnUsing(function (string $path, string $content) use ($saved, &$properties): never {
                if ($saved) {
                    $properties = $content;
                }
                throw new ConnectionException('simulated lost Wings acknowledgement');
            });
        if ($saved) {
            $repository->shouldReceive('putContent')->once()->with(ResourcePackService::METADATA_FILENAME, Mockery::type('string'))
                ->andReturn(new Response(new PsrResponse(204)));
        } else {
            $repository->shouldNotReceive('putContent')->with(ResourcePackService::METADATA_FILENAME, Mockery::any());
            $this->expectException(ConnectionException::class);
        }

        $metadata = (new ResourcePackService())->installOrUpdate(
            $server, $repository,
            ['source' => 'modrinth', 'project_id' => 'pack-id', 'slug' => 'pack-slug', 'title' => 'Pack'],
            ['id' => 'version-id', 'version_number' => '2.0'],
            ['filename' => 'new.zip', 'url' => 'https://example.test/new.zip', 'hashes' => ['sha1' => str_repeat('a', 40)]],
            null,
        );
        self::assertSame('pack-id', $metadata['project_id']);
    }

    public function test_lost_metadata_write_acknowledgement_does_not_undo_a_completed_install(): void
    {
        $server = new Server();
        $repository = Mockery::mock(DaemonFileRepository::class);
        $ok = new Response(new PsrResponse(204));
        $metadataBytes = null;
        $repository->shouldReceive('setServer')->twice()->with($server)->andReturnSelf();
        $repository->shouldReceive('getContent')->twice()->with(ResourcePackService::METADATA_FILENAME)
            ->andReturnUsing(static function () use (&$metadataBytes): string {
                return $metadataBytes ?? throw new FileNotFoundException('missing');
            });
        $repository->shouldReceive('getContent')->once()->with('server.properties')->andReturn('motd=Example
');
        $repository->shouldReceive('putContent')->once()->with('server.properties', Mockery::type('string'))->andReturn($ok);
        $repository->shouldReceive('putContent')->once()->with(ResourcePackService::METADATA_FILENAME, Mockery::type('string'))
            ->andReturnUsing(static function (string $path, string $content) use (&$metadataBytes): never {
                $metadataBytes = $content;
                throw new ConnectionException('lost metadata write acknowledgement');
            });

        $installed = (new ResourcePackService())->installOrUpdate(
            $server, $repository,
            ['source' => 'modrinth', 'project_id' => 'pack-id', 'slug' => 'pack', 'title' => 'Pack'],
            ['id' => 'selected', 'version_number' => '2.0'],
            ['filename' => 'pack.zip', 'url' => 'https://example.test/pack.zip', 'hashes' => ['sha1' => str_repeat('a', 40)]],
            null,
        );

        self::assertSame('selected', $installed['version_id']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_lost_delete_acknowledgement_does_not_reenable_a_removed_resource_pack(bool $removed): void
    {
        $server = new Server();
        $repository = Mockery::mock(DaemonFileRepository::class);
        $ok = new Response(new PsrResponse(204));
        $sha1 = str_repeat('a', 40);
        $old = "motd=Keep
resource-pack=https://example.test/pack.zip
resource-pack-sha1=$sha1
";
        $metadataBytes = json_encode([
            'schema_version' => 1, 'source' => 'modrinth', 'project_id' => 'id', 'project_slug' => 'pack',
            'project_title' => 'Test', 'version_id' => 'v1', 'version_number' => '1',
            'filename' => 'pack.zip', 'url' => 'https://example.test/pack.zip', 'sha1' => $sha1,
            'installed_at' => '2026-07-01T00:00:00Z',
        ], JSON_THROW_ON_ERROR);
        $repository->shouldReceive('setServer')->twice()->with($server)->andReturnSelf();
        $repository->shouldReceive('getContent')->twice()->with(ResourcePackService::METADATA_FILENAME)
            ->andReturnUsing(static function () use (&$metadataBytes): string {
                return $metadataBytes ?? throw new FileNotFoundException('missing');
            });
        $current = $old;
        $repository->shouldReceive('getContent')->times($removed ? 1 : 2)->with('server.properties')
            ->andReturnUsing(static function () use (&$current): string {
                return $current;
            });
        $repository->shouldReceive('putContent')->once()->ordered()->with('server.properties', Mockery::on(
            static fn (string $content): bool => str_contains($content, 'motd=Keep') && !str_contains($content, 'example.test'),
        ))->andReturnUsing(static function (string $path, string $content) use (&$current, $ok): Response {
            $current = $content;

            return $ok;
        });
        $repository->shouldReceive('deleteFiles')->once()->ordered()->with('/', [ResourcePackService::METADATA_FILENAME])
            ->andReturnUsing(static function () use ($removed, &$metadataBytes): never {
                if ($removed) {
                    $metadataBytes = null;
                }
                throw new ConnectionException('lost delete acknowledgement');
            });
        if (!$removed) {
            $repository->shouldReceive('putContent')->once()->ordered()->with('server.properties', $old)->andReturn($ok);
            $this->expectException(ConnectionException::class);
        }

        (new ResourcePackService())->uninstall($server, $repository, 'modrinth', 'id');
        self::assertNull($metadataBytes);
    }

    public function test_active_pack_tracks_external_server_properties_changes_without_fetching_a_url(): void
    {
        $server = new Server();
        $repository = Mockery::mock(DaemonFileRepository::class);
        $repository->shouldReceive('setServer')->with($server)->andReturnSelf();
        $sha1 = str_repeat('a', 40);
        $repository->shouldReceive('getContent')->with(ResourcePackService::METADATA_FILENAME)->andReturn(json_encode([
            'schema_version' => 1, 'source' => 'modrinth', 'project_id' => 'id', 'project_slug' => 'pack',
            'project_title' => 'Test', 'version_id' => 'v1', 'version_number' => '1',
            'filename' => 'pack.zip', 'url' => 'https://example.test/pack.zip', 'sha1' => $sha1,
            'installed_at' => '2026-07-01T00:00:00Z',
        ], JSON_THROW_ON_ERROR));
        $repository->shouldReceive('getContent')->with('server.properties')->times(11)->andReturn(
            "resource-pack=https\\://example.test/pack.zip\r\nresource-pack-sha1={$sha1}\r\n",
            "resource-pack = https://example.test/pack.zip \nresource-pack-sha1={$sha1}\n",
            "resource-pack=https://example.test/pack.zip\nresource-pack-sha1={$sha1}\t\n",
            "resource-pack=https://example.test/different.zip\nresource-pack-sha1={$sha1}\n",
            "resource-pack=https://example.test/pack.zip\nresource-pack-sha1=".str_repeat('b', 40),
            "resource-pack=\nresource-pack-sha1=\n",
            "resource-pack https://example.test/pack.zip\nresource-pack-sha1\t{$sha1}\n",
            "resource-pack=https://example.test/\
 pack.zip
resource-pack-sha1={$sha1}
",
            "resource-pack=https\\u003a//example.test/pack.zip\nresource-pack-sha1={$sha1}\n",
            "resource-pack=https://example.test/pack.zip\nresource-pack=https\\u00zz//example.test/pack.zip\nresource-pack-sha1={$sha1}\n",
            "resource\\u002dpack=https://example.test/pack.zip\nresource\\-pack-sha1={$sha1}\n",
        );
        $packs = new ResourcePackService();

        self::assertSame('id', $packs->getActive($server, $repository)['project_id']);
        self::assertNull($packs->getActive($server, $repository));
        self::assertNull($packs->getActive($server, $repository));
        self::assertNull($packs->getActive($server, $repository));
        self::assertNull($packs->getActive($server, $repository));
        self::assertNull($packs->getActive($server, $repository));
        self::assertSame('id', $packs->getActive($server, $repository)['project_id']);
        self::assertSame('id', $packs->getActive($server, $repository)['project_id']);
        self::assertSame('id', $packs->getActive($server, $repository)['project_id'] ?? null);
        self::assertNull($packs->getActive($server, $repository));
        self::assertSame('id', $packs->getActive($server, $repository)['project_id'] ?? null);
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

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_failed_metadata_write_restores_the_original_server_properties(bool $edited): void
    {
        $server = new Server();
        $repository = Mockery::mock(DaemonFileRepository::class);
        $ok = new Response(new PsrResponse(204));
        $old = "level-name=custom-world\nmotd=Keep this\nresource-pack=https://example.test/old.zip\n";

        $current = $old;
        $external = null;
        $repository->shouldReceive('setServer')->twice()->with($server)->andReturnSelf();
        $repository->shouldReceive('getContent')->once()->with(ResourcePackService::METADATA_FILENAME)
            ->andThrow(new FileNotFoundException('missing'));
        $repository->shouldReceive('getContent')->with('server.properties')->andReturnUsing(static function () use (&$current): string {
            return $current;
        });
        $repository->shouldReceive('putContent')->once()->ordered()->with('server.properties', Mockery::on(
            fn (string $content): bool => str_contains($content, 'https://example.test/new.zip')
                && str_contains($content, 'level-name=custom-world')
        ))->andReturnUsing(static function (string $path, string $content) use (&$current, $ok): Response {
            $current = $content;

            return $ok;
        });
        $repository->shouldReceive('putContent')->once()->ordered()->with(ResourcePackService::METADATA_FILENAME, Mockery::type('string'))
            ->andReturnUsing(static function () use (&$current, &$external, $edited): Response {
                if ($edited) {
                    $current = $external = str_replace('motd=Keep this', 'motd=Admin changed this', $current);
                }

                return new Response(new PsrResponse(500));
            });
        $repository->shouldReceive('putContent')->zeroOrMoreTimes()->ordered()->with('server.properties', $old)
            ->andReturnUsing(static function () use (&$current, $old, $ok): Response {
                $current = $old;

                return $ok;
            });

        try {
            (new ResourcePackService())->installOrUpdate(
                $server, $repository,
                ['source' => 'modrinth', 'project_id' => 'pack-id', 'slug' => 'pack-slug', 'title' => 'Pack'],
                ['id' => 'version-id', 'version_number' => '2.0'],
                ['filename' => 'new.zip', 'url' => 'https://example.test/new.zip', 'hashes' => ['sha1' => str_repeat('a', 40)]],
                null,
            );
            self::fail('Expected the metadata operation to fail.');
        } catch (\Exception $error) {
            self::assertStringContainsString(ResourcePackService::METADATA_FILENAME, $error->getMessage());
        }
        if ($edited) {
            self::assertStringContainsString('motd=Admin changed this', (string) $external);
        }
        self::assertSame($edited ? $external : $old, $current);
    }

    public function test_install_refuses_to_overwrite_a_resource_pack_added_while_waiting_for_the_lease(): void
    {
        $server = new Server();
        $repository = Mockery::mock(DaemonFileRepository::class);
        $repository->shouldReceive('setServer')->once()->with($server)->andReturnSelf();
        $repository->shouldReceive('getContent')->once()->with(ResourcePackService::METADATA_FILENAME)->andReturn(json_encode([
            'schema_version' => 1, 'source' => 'modrinth', 'project_id' => 'other-pack', 'project_slug' => 'other-pack',
            'project_title' => 'Other Pack', 'version_id' => 'v1', 'version_number' => '1',
            'filename' => 'other.zip', 'url' => 'https://example.test/other.zip', 'sha1' => str_repeat('b', 40),
            'installed_at' => '2026-07-01T00:00:00Z',
        ], JSON_THROW_ON_ERROR));
        $repository->shouldNotReceive('putContent');
        $this->expectExceptionMessage('The installed resource pack has changed.');

        (new ResourcePackService())->installOrUpdate(
            $server, $repository,
            ['source' => 'modrinth', 'project_id' => 'pack-id', 'slug' => 'pack-slug', 'title' => 'Pack'],
            ['id' => 'version-id', 'version_number' => '2.0'],
            ['filename' => 'new.zip', 'url' => 'https://example.test/new.zip', 'hashes' => ['sha1' => str_repeat('a', 40)]],
            null,
        );
    }

    public function test_resource_pack_removal_keeps_externally_changed_settings(): void
    {
        $server = new Server();
        $repository = Mockery::mock(DaemonFileRepository::class);
        $repository->shouldReceive('setServer')->with($server)->andReturnSelf();
        $repository->shouldReceive('getContent')->with(ResourcePackService::METADATA_FILENAME)->andReturn($this->installedPack());
        $repository->shouldReceive('getContent')->with('server.properties')->once()
            ->andReturn("resource-pack=https://example.test/other.zip\nresource-pack-sha1=".str_repeat('a', 40)."\n");
        $repository->shouldNotReceive('putContent', 'deleteFiles');

        $this->expectExceptionMessage('The active resource pack has changed.');
        (new ResourcePackService())->uninstall($server, $repository, 'modrinth', 'pack-id');
    }

    private function installedPack(): string
    {
        return json_encode([
            'schema_version' => 1, 'source' => 'modrinth', 'project_id' => 'pack-id', 'project_slug' => 'pack',
            'project_title' => 'Pack', 'version_id' => 'v1', 'version_number' => '1',
            'filename' => 'old.zip', 'url' => 'https://example.test/old.zip', 'sha1' => str_repeat('a', 40),
            'installed_at' => '2026-07-01T00:00:00Z',
        ], JSON_THROW_ON_ERROR);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_failed_metadata_delete_restores_the_original_server_properties(bool $edited): void
    {
        $server = new Server();
        $repository = Mockery::mock(DaemonFileRepository::class);
        $ok = new Response(new PsrResponse(204));
        $old = "motd=Keep this\nresource-pack=https://example.test/old.zip\nresource-pack-sha1=".str_repeat('a', 40)."\n";

        $current = $old;
        $external = null;
        $repository->shouldReceive('setServer')->twice()->with($server)->andReturnSelf();
        $repository->shouldReceive('getContent')->once()->with(ResourcePackService::METADATA_FILENAME)->andReturn($this->installedPack());
        $repository->shouldReceive('getContent')->with('server.properties')->andReturnUsing(static function () use (&$current): string {
            return $current;
        });
        $repository->shouldReceive('putContent')->once()->ordered()->with('server.properties', Mockery::on(
            fn (string $content): bool => str_contains($content, 'motd=Keep this')
                && !str_contains($content, 'https://example.test/old.zip')
        ))->andReturnUsing(static function (string $path, string $content) use (&$current, $ok): Response {
            $current = $content;

            return $ok;
        });
        $repository->shouldReceive('deleteFiles')->once()->ordered()->with('/', [ResourcePackService::METADATA_FILENAME])
            ->andReturnUsing(static function () use (&$current, &$external, $edited): Response {
                if ($edited) {
                    $current = $external = str_replace('motd=Keep this', 'motd=Admin changed this', $current);
                }

                return new Response(new PsrResponse(500));
            });
        $repository->shouldReceive('putContent')->zeroOrMoreTimes()->ordered()->with('server.properties', $old)
            ->andReturnUsing(static function () use (&$current, $old, $ok): Response {
                $current = $old;

                return $ok;
            });

        try {
            (new ResourcePackService())->uninstall($server, $repository, 'modrinth', 'pack-id');
            self::fail('Expected the metadata operation to fail.');
        } catch (\Exception $error) {
            self::assertStringContainsString(ResourcePackService::METADATA_FILENAME, $error->getMessage());
        }
        if ($edited) {
            self::assertStringContainsString('motd=Admin changed this', (string) $external);
        }
        self::assertSame($edited ? $external : $old, $current);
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
            null,
        );
    }
}
