<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Kazaminosuke\ModManager\Enums\ProjectSourceKey;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Exceptions\InstalledOperationOwnershipLostException;
use Kazaminosuke\ModManager\Services\InstalledArchiveTransaction;
use Kazaminosuke\ModManager\Services\InstalledProjectService;
use Kazaminosuke\ModManager\Services\InstalledProjectUpdateService;
use Kazaminosuke\ModManager\Services\VersionLookupCoordinator;
use Kazaminosuke\ModManager\Support\CatalogCompatibilityOverride;
use Kazaminosuke\ModManager\Support\InstalledMetadataDocument;
use Kazaminosuke\ModManager\Support\InstalledMetadataReadResult;
use Kazaminosuke\ModManager\Support\InstalledMetadataReadStatus;
use Kazaminosuke\ModManager\Support\InstalledMetadataWriteSession;
use Kazaminosuke\ModManager\Support\LatestVersionLookupResult;
use Mockery;
use PHPUnit\Framework\TestCase;

class InstalledProjectUpdateServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_bulk_update_skips_older_compatible_builds_and_manual_uploads(): void
    {
        $installed = [
            'source' => 'modrinth',
            'project_id' => 'alpha',
            'project_slug' => 'alpha',
            'project_title' => 'Alpha',
            'version_id' => 'opaque',
            'version_number' => 'special-build',
            'filename' => 'alpha.jar',
            'installed_at' => '2026-12-01T00:00:00Z',
        ];
        $document = InstalledMetadataDocument::empty()->withInstalledMods([
            $installed + ['date_published' => '2026-11-01T00:00:00Z'],
            ['project_id' => 'beta', 'version_number' => 'v2.1.0', 'filename' => 'beta.jar'] + $installed,
            ['project_id' => '42', 'source' => 'curseforge', 'filename' => 'manual.jar'] + $installed,
        ]);
        $file = ['files' => [['filename' => 'previous.jar', 'url' => 'https://example.test/previous.jar']]];
        $versions = Mockery::mock(VersionLookupCoordinator::class);
        $versions->shouldReceive('lookupInstalled')->once()->andReturn(new LatestVersionLookupResult([
            'modrinth:alpha' => [
                'id' => 'zzzz', 'version_number' => 'other-build', 'date_published' => '2026-09-01T00:00:00Z',
            ] + $file,
            'modrinth:beta' => ['id' => 'yyyy', 'version_number' => '2.0.0'] + $file,
            'curseforge:42' => ['id' => '123', 'version_number' => '3.0', 'files' => [], 'manual_update' => true],
        ]));
        $projects = Mockery::mock(InstalledProjectService::class);
        $projects->shouldReceive('getInstalledMetadataReadResult')->once()->andReturn(
            new InstalledMetadataReadResult($document, InstalledMetadataReadStatus::Current),
        );
        $archives = Mockery::mock(InstalledArchiveTransaction::class);
        $archives->shouldNotReceive('installOrUpdate');

        $result = (new InstalledProjectUpdateService($projects, $archives, $versions))
            ->updateAll(new Server(), Mockery::mock(DaemonFileRepository::class), ProjectType::Mod);
        self::assertSame(['total' => 3, 'updated' => 0, 'failed' => 0, 'skipped' => 3], $result);
    }

    public function test_bulk_update_keeps_a_build_that_names_the_server_loader_over_a_compatible_only_one(): void
    {
        $installed = [
            'source' => 'modrinth', 'project_id' => 'alpha', 'project_slug' => 'alpha', 'project_title' => 'Alpha',
            'version_id' => 'v1', 'version_number' => '1.0', 'filename' => 'alpha.jar',
            'installed_at' => '2026-12-01T00:00:00Z', 'loaders' => ['quilt', 'fabric'],
        ];
        $document = InstalledMetadataDocument::empty()->withInstalledMods([$installed]);
        $projects = Mockery::mock(InstalledProjectService::class);
        $projects->shouldReceive('getInstalledMetadataReadResult')->once()->andReturn(
            new InstalledMetadataReadResult($document, InstalledMetadataReadStatus::Current),
        );
        $versions = Mockery::mock(VersionLookupCoordinator::class);
        $versions->shouldReceive('lookupInstalled')->once()->andReturn(new LatestVersionLookupResult([
            'modrinth:alpha' => [
                'id' => 'v2', 'version_number' => '2.0', 'loaders' => ['fabric'],
                'files' => [['filename' => 'alpha-2.jar', 'url' => 'https://example.test/alpha-2.jar']],
            ],
        ]));
        $archives = Mockery::mock(InstalledArchiveTransaction::class);
        $archives->shouldNotReceive('installOrUpdate');
        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.1', 'quilt');

        try {
            $result = (new InstalledProjectUpdateService($projects, $archives, $versions))
                ->updateAll($server, Mockery::mock(DaemonFileRepository::class), ProjectType::Mod);
        } finally {
            CatalogCompatibilityOverride::clear();
        }

        self::assertSame(['total' => 1, 'updated' => 0, 'failed' => 0, 'skipped' => 1], $result);
    }

    public function test_bulk_update_aborts_instead_of_continuing_after_ownership_is_lost(): void
    {
        $first = [
            'source' => 'modrinth',
            'project_id' => 'one',
            'project_slug' => 'one',
            'project_title' => 'First',
            'version_id' => 'v1',
            'version_number' => '1.0',
            'filename' => 'one.jar',
            'installed_at' => '2026-12-01T00:00:00Z',
        ];
        $second = ['project_id' => 'two', 'filename' => 'two.jar'] + $first;
        $document = InstalledMetadataDocument::empty()->withInstalledMods([$first, $second]);
        $projects = Mockery::mock(InstalledProjectService::class);
        $projects->shouldReceive('getInstalledMetadataReadResult')->once()->andReturn(
            new InstalledMetadataReadResult($document, InstalledMetadataReadStatus::Current),
        );
        $versions = Mockery::mock(VersionLookupCoordinator::class);
        $latest = ['id' => 'v2', 'version_number' => '2.0', 'files' => [['filename' => 'new.jar', 'url' => 'https://example.test/selected.jar']]];
        $versions->shouldReceive('lookupInstalled')->once()->andReturn(new LatestVersionLookupResult([
            'modrinth:one' => $latest, 'modrinth:two' => $latest,
        ]));
        $archives = Mockery::mock(InstalledArchiveTransaction::class);
        $archives->shouldReceive('installOrUpdate')->once()->andThrow(new InstalledOperationOwnershipLostException('Superseded.'));

        $this->expectException(InstalledOperationOwnershipLostException::class);
        (new InstalledProjectUpdateService($projects, $archives, $versions))
            ->updateAll(new Server(), Mockery::mock(DaemonFileRepository::class), ProjectType::Mod, static function (): void {
                self::fail('A superseded worker must not publish progress.');
            });
    }

    public function test_bulk_update_commits_metadata_from_memory_without_rereading(): void
    {
        $installed = [
            'source' => ProjectSourceKey::Modrinth->value,
            'project_id' => 'sodium',
            'project_slug' => 'sodium',
            'project_title' => 'Sodium',
            'version_id' => 'v1',
            'version_number' => '1.0.0',
            'filename' => 'sodium.jar',
            'installed_at' => '2026-07-30T00:00:00Z',
        ];
        $document = InstalledMetadataDocument::empty()->withInstalledMods([$installed]);
        $projects = Mockery::mock(InstalledProjectService::class);
        $projects->shouldReceive('getInstalledMetadataReadResult')->once()->andReturn(
            new InstalledMetadataReadResult($document, InstalledMetadataReadStatus::Current),
        );
        $projects->shouldReceive('saveModMetadata')->never();
        $projects->shouldReceive('saveInstalledMetadataDocument')
            ->once()
            ->andReturnTrue();

        $archives = Mockery::mock(InstalledArchiveTransaction::class);
        $archives->shouldReceive('installOrUpdate')
            ->once()
            ->andReturnUsing(function () {
                $session = func_get_arg(7);
                self::assertInstanceOf(InstalledMetadataWriteSession::class, $session);

                return $session->upsert([
                    'source' => ProjectSourceKey::Modrinth->value,
                    'project_id' => 'sodium',
                    'project_slug' => 'sodium',
                    'project_title' => 'Sodium',
                    'version_id' => 'v2',
                    'version_number' => '2.0.0',
                    'filename' => 'sodium.jar',
                    'installed_at' => '2026-08-24T00:00:00Z',
                ]);
            });

        $versions = Mockery::mock(VersionLookupCoordinator::class);
        $versions->shouldReceive('lookupInstalled')->once()->andReturn(new LatestVersionLookupResult(
            versionsByKey: [
                'modrinth:sodium' => [
                    'id' => 'v2',
                    'version_number' => '2.0.0',
                    'files' => [[
                        'primary' => true,
                        'filename' => 'sodium.jar',
                        'url' => 'https://example.test/sodium.jar',
                    ]],
                ],
            ],
        ));

        $server = new Server();
        $server->forceFill(['id' => 4]);
        $result = (new InstalledProjectUpdateService($projects, $archives, $versions))
            ->updateAll($server, Mockery::mock(DaemonFileRepository::class), ProjectType::Mod);

        self::assertSame(1, $result['updated']);
        self::assertSame(0, $result['failed']);
        self::assertSame(0, $result['skipped']);
    }
}
