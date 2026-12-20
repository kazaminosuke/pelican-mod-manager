<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use App\Models\Server;
use Kazaminosuke\ModManager\Contracts\BatchLatestVersionSourceInterface;
use Kazaminosuke\ModManager\Contracts\ProjectSourceInterface;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Services\VersionLookupCoordinator;
use Kazaminosuke\ModManager\Support\LatestVersionLookupRequest;
use Kazaminosuke\ModManager\Support\LatestVersionLookupResult;
use Kazaminosuke\ModManager\Support\ProjectSourceRegistry;
use Mockery;
use PHPUnit\Framework\TestCase;

class VersionLookupCoordinatorTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_requests_are_grouped_by_source_and_results_are_merged(): void
    {
        $server = $this->server();
        $modrinthRequest = new LatestVersionLookupRequest('modrinth', 'alpha');
        $curseForgeRequest = new LatestVersionLookupRequest('curseforge', '42');
        $modrinth = $this->source();
        $curseForge = $this->source();

        $modrinth->shouldReceive('isConfigured')->once()->andReturnTrue();
        $modrinth->shouldReceive('lookupLatestVersions')
            ->once()
            ->with([$modrinthRequest], $server, ProjectType::Mod)
            ->andReturn(new LatestVersionLookupResult([
                $modrinthRequest->key() => ['id' => 'new-alpha'],
            ]));

        $curseForge->shouldReceive('isConfigured')->once()->andReturnTrue();
        $curseForge->shouldReceive('lookupLatestVersions')
            ->once()
            ->with([$curseForgeRequest], $server, ProjectType::Mod)
            ->andReturn(new LatestVersionLookupResult(
                unresolvedKeys: [$curseForgeRequest->key()],
            ));

        $registry = Mockery::mock(ProjectSourceRegistry::class);
        $registry->shouldReceive('getByValue')->once()->with('modrinth')->andReturn($modrinth);
        $registry->shouldReceive('getByValue')->once()->with('curseforge')->andReturn($curseForge);

        $result = (new VersionLookupCoordinator($registry))->lookup(
            [$modrinthRequest, $curseForgeRequest],
            $server,
            ProjectType::Mod,
        );

        self::assertSame('new-alpha', $result->version($modrinthRequest->key())['id']);
        self::assertSame([$curseForgeRequest->key()], $result->unresolvedKeys());
        self::assertSame([], $result->failures());
    }

    public function test_unavailable_source_only_fails_its_own_requests(): void
    {
        $server = $this->server();
        $availableRequest = new LatestVersionLookupRequest('modrinth', 'alpha');
        $missingRequest = new LatestVersionLookupRequest('hangar', 'missing');
        $source = $this->source();
        $source->shouldReceive('isConfigured')->once()->andReturnTrue();
        $source->shouldReceive('lookupLatestVersions')->once()->andReturn(new LatestVersionLookupResult([
            $availableRequest->key() => ['id' => 'latest'],
        ]));

        $registry = Mockery::mock(ProjectSourceRegistry::class);
        $registry->shouldReceive('getByValue')->once()->with('modrinth')->andReturn($source);
        $registry->shouldReceive('getByValue')->once()->with('hangar')->andReturnNull();

        $result = (new VersionLookupCoordinator($registry))->lookup(
            [$availableRequest, $missingRequest],
            $server,
            ProjectType::Mod,
        );

        self::assertSame('latest', $result->version($availableRequest->key())['id']);
        self::assertArrayHasKey($missingRequest->key(), $result->failures());
        self::assertArrayNotHasKey($availableRequest->key(), $result->failures());
    }

    public function test_peek_delegates_to_peek_latest_versions_per_source(): void
    {
        $server = $this->server();
        $modrinthRequest = new LatestVersionLookupRequest('modrinth', 'alpha');
        $curseForgeRequest = new LatestVersionLookupRequest('curseforge', '42');
        $modrinth = $this->source();
        $curseForge = $this->source();

        $modrinth->shouldReceive('isConfigured')->once()->andReturnTrue();
        $modrinth->shouldReceive('peekLatestVersions')
            ->once()
            ->with([$modrinthRequest], $server, ProjectType::Mod)
            ->andReturn(new LatestVersionLookupResult([
                $modrinthRequest->key() => ['id' => 'cached-alpha'],
            ]));
        $modrinth->shouldNotReceive('lookupLatestVersions');

        $curseForge->shouldReceive('isConfigured')->once()->andReturnTrue();
        $curseForge->shouldReceive('peekLatestVersions')
            ->once()
            ->with([$curseForgeRequest], $server, ProjectType::Mod)
            ->andReturn(new LatestVersionLookupResult(pendingKeys: [$curseForgeRequest->key()]));

        $registry = Mockery::mock(ProjectSourceRegistry::class);
        $registry->shouldReceive('getByValue')->once()->with('modrinth')->andReturn($modrinth);
        $registry->shouldReceive('getByValue')->once()->with('curseforge')->andReturn($curseForge);

        $result = (new VersionLookupCoordinator($registry))->peek(
            [$modrinthRequest, $curseForgeRequest],
            $server,
            ProjectType::Mod,
        );

        self::assertSame('cached-alpha', $result->version($modrinthRequest->key())['id']);
        self::assertTrue($result->isPending($curseForgeRequest->key()));
    }

    public function test_peek_installed_builds_requests_from_installed_mod_metadata(): void
    {
        $server = $this->server();
        $source = $this->source();
        $source->shouldReceive('isConfigured')->once()->andReturnTrue();
        $source->shouldReceive('peekLatestVersions')
            ->once()
            ->withArgs(fn (array $requests): bool => count($requests) === 1
                && $requests[0]->key() === 'modrinth:abc')
            ->andReturn(new LatestVersionLookupResult(pendingKeys: ['modrinth:abc']));

        $registry = Mockery::mock(ProjectSourceRegistry::class);
        $registry->shouldReceive('getByValue')->once()->with('modrinth')->andReturn($source);

        $result = (new VersionLookupCoordinator($registry))->peekInstalled(
            [['source' => 'modrinth', 'project_id' => 'abc', 'version_id' => 'v1']],
            $server,
            ProjectType::Mod,
        );

        self::assertTrue($result->isPending('modrinth:abc'));
    }

    public function test_invalid_stored_hashes_do_not_stop_installed_version_lookups(): void
    {
        $server = $this->server();
        $source = $this->source();
        $source->shouldReceive('isConfigured')->once()->andReturnTrue();
        $source->shouldReceive('peekLatestVersions')
            ->once()
            ->withArgs(fn (array $requests): bool => count($requests) === 2
                && $requests[0]->key() === 'modrinth:abc' && $requests[0]->hash('sha512') === null
                && $requests[1]->key() === 'modrinth:def' && $requests[1]->hash('sha512') === 'aabb')
            ->andReturn(new LatestVersionLookupResult(pendingKeys: ['modrinth:abc', 'modrinth:def']));

        $registry = Mockery::mock(ProjectSourceRegistry::class);
        $registry->shouldReceive('getByValue')->once()->with('modrinth')->andReturn($source);
        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        }, E_WARNING);
        try {
            $result = (new VersionLookupCoordinator($registry))->peekInstalled([
                ['source' => 'modrinth', 'project_id' => 'abc', 'version_id' => 'v1', 'hashes' => 'old metadata'],
                ['source' => 'modrinth', 'project_id' => 'def', 'version_id' => 'v2', 'hashes' => ['SHA512' => 'AABB']],
            ], $server, ProjectType::Mod);
        } finally {
            restore_error_handler();
        }

        self::assertTrue($result->isPending('modrinth:abc'));
        self::assertTrue($result->isPending('modrinth:def'));
    }

    protected function source(): ProjectSourceInterface&BatchLatestVersionSourceInterface
    {
        return Mockery::mock(ProjectSourceInterface::class, BatchLatestVersionSourceInterface::class);
    }

    protected function server(): Server
    {
        $server = new Server();
        $server->forceFill(['id' => 42]);

        return $server;
    }
}
