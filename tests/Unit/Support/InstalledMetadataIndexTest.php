<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Support;

use App\Models\Server;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Support\InstalledMetadataDocument;
use Kazaminosuke\ModManager\Support\InstalledMetadataIndex;
use Kazaminosuke\ModManager\Support\InstalledMetadataReadResult;
use Kazaminosuke\ModManager\Support\InstalledMetadataReadStatus;
use PHPUnit\Framework\TestCase;

final class InstalledMetadataIndexTest extends TestCase
{
    public function test_cold_generation_loads_once_then_reads_only_requested_identities(): void
    {
        $index = new InstalledMetadataIndex(new Repository(new ArrayStore()));
        $loads = 0;
        $load = function () use (&$loads): InstalledMetadataReadResult {
            $loads++;

            return $this->readResult([
                $this->entry('sodium'),
                $this->entry('lithium'),
                $this->entry('ferrite-core'),
            ]);
        };

        $first = $index->getMany(
            $this->server(),
            ProjectType::Mod,
            4,
            ['modrinth:sodium', 'modrinth:missing'],
            $load,
        );
        $second = $index->getMany(
            $this->server(),
            ProjectType::Mod,
            4,
            ['modrinth:lithium'],
            $load,
        );

        self::assertSame(1, $loads);
        self::assertSame(['modrinth:sodium'], array_keys($first));
        self::assertSame(['modrinth:lithium'], array_keys($second));
    }

    public function test_warm_generation_reads_marker_and_visible_entries_together(): void
    {
        $cache = new class(new ArrayStore()) extends Repository
        {
            /** @var list<list<string>|string> */
            public array $reads = [];

            public function get($key, $default = null): mixed
            {
                $this->reads[] = $key;

                return parent::get($key, $default);
            }

            public function many(array $keys)
            {
                $this->reads[] = $keys;

                return parent::many($keys);
            }
        };
        $server = $this->server();
        $index = new InstalledMetadataIndex($cache);
        $index->prime($server, ProjectType::Mod, 4, [$this->entry('sodium'), $this->entry('hidden')]);
        $cache->reads = [];

        $entries = $index->getMany(
            $server, ProjectType::Mod, 4, ['modrinth:sodium', 'modrinth:missing', 'modrinth:sodium'],
            static fn () => throw new \RuntimeException('Warm metadata must not reload Wings.'),
        );

        $prefix = 'installed_metadata_index:v1:42:mod:4';
        self::assertSame(['modrinth:sodium'], array_keys($entries));
        self::assertSame([[
            $prefix.':ready',
            $prefix.':entry:'.hash('sha256', 'modrinth:sodium'),
            $prefix.':entry:'.hash('sha256', 'modrinth:missing'),
        ]], $cache->reads);
    }

    public function test_unpublished_rows_are_ignored_and_ready_empty_generation_stays_empty(): void
    {
        $cache = new Repository(new ArrayStore());
        $index = new InstalledMetadataIndex($cache);
        $server = $this->server();
        $identity = 'modrinth:sodium';
        $cache->put('installed_metadata_index:v1:42:mod:4:entry:'.hash('sha256', $identity), $this->entry('sodium'), 60);

        $loads = 0;
        $unavailable = static function () use (&$loads): InstalledMetadataReadResult {
            $loads++;

            return new InstalledMetadataReadResult(InstalledMetadataDocument::empty(), InstalledMetadataReadStatus::Unavailable);
        };
        self::assertSame([], $index->getMany($server, ProjectType::Mod, 4, [$identity], $unavailable));
        self::assertSame(1, $loads);

        $index->prime($server, ProjectType::Mod, 5, []);
        self::assertSame([], $index->getMany($server, ProjectType::Mod, 5, [$identity], $unavailable));
        self::assertSame(1, $loads);
    }

    public function test_hydration_generation_change_reloads_the_source_document(): void
    {
        $index = new InstalledMetadataIndex(new Repository(new ArrayStore()));
        $loads = 0;
        $load = function () use (&$loads): InstalledMetadataReadResult {
            $loads++;

            return $this->readResult([$this->entry('sodium')]);
        };

        $index->getMany($this->server(), ProjectType::Mod, 1, ['modrinth:sodium'], $load);
        $index->getMany($this->server(), ProjectType::Mod, 2, ['modrinth:sodium'], $load);

        self::assertSame(2, $loads);
    }

    public function test_unavailable_document_never_marks_the_generation_ready(): void
    {
        $index = new InstalledMetadataIndex(new Repository(new ArrayStore()));
        $loads = 0;
        $load = function () use (&$loads): InstalledMetadataReadResult {
            $loads++;

            return new InstalledMetadataReadResult(
                InstalledMetadataDocument::empty(),
                InstalledMetadataReadStatus::Unavailable,
            );
        };

        $index->getMany($this->server(), ProjectType::Mod, 1, ['modrinth:sodium'], $load);
        $index->getMany($this->server(), ProjectType::Mod, 1, ['modrinth:sodium'], $load);

        self::assertSame(2, $loads);
    }

    public function test_prime_reuses_a_document_loaded_by_the_installed_tab(): void
    {
        $index = new InstalledMetadataIndex(new Repository(new ArrayStore()));
        $server = $this->server();
        $index->prime($server, ProjectType::Plugin, 7, [$this->entry('viaversion')]);

        $entries = $index->getMany(
            $server,
            ProjectType::Plugin,
            7,
            ['modrinth:viaversion'],
            static fn () => throw new \RuntimeException('The primed generation must not reload.'),
        );

        self::assertSame('viaversion', $entries['modrinth:viaversion']['project_id']);
    }

    public function test_prime_skips_redundant_writes_when_generation_is_already_ready(): void
    {
        $store = new class extends ArrayStore
        {
            public int $putManyCalls = 0;

            /** @param array<string, mixed> $values */
            public function putMany(array $values, $seconds): bool
            {
                $this->putManyCalls++;

                return parent::putMany($values, $seconds);
            }
        };
        $index = new InstalledMetadataIndex(new Repository($store));
        $server = $this->server();

        $index->prime($server, ProjectType::Plugin, 9, [$this->entry('viaversion')]);
        $index->prime($server, ProjectType::Plugin, 9, [$this->entry('viaversion')]);

        self::assertSame(1, $store->putManyCalls);
    }

    private function server(): Server
    {
        $server = new Server();
        $server->forceFill(['id' => 42]);

        return $server;
    }

    /** @param array<int, array<string, mixed>> $entries */
    private function readResult(array $entries): InstalledMetadataReadResult
    {
        return new InstalledMetadataReadResult(
            InstalledMetadataDocument::empty()->withInstalledMods($entries),
            InstalledMetadataReadStatus::Current,
        );
    }

    /** @return array<string, mixed> */
    private function entry(string $projectId): array
    {
        return [
            'source' => 'modrinth',
            'project_id' => $projectId,
            'project_slug' => $projectId,
            'project_title' => ucfirst($projectId),
            'version_id' => 'v1',
            'version_number' => '1.0.0',
            'filename' => $projectId.'.jar',
            'installed_at' => '2026-08-25T00:00:00Z',
        ];
    }
}
