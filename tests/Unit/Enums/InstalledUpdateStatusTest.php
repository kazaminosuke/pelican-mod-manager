<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Enums;

use Kazaminosuke\ModManager\Enums\InstalledUpdateStatus;
use PHPUnit\Framework\TestCase;

final class InstalledUpdateStatusTest extends TestCase
{
    public function test_same_jar_with_different_loader_version_ids_is_not_an_update(): void
    {
        $hash = hash('sha512', 'shared release binary');
        $installed = $this->installed('jY013QYE', '5.13.0', strtoupper($hash));
        $candidate = $this->candidate('LXAcsvtV', '5.13.0', $hash);
        $candidate['date_published'] = '2026-12-12T00:00:00Z';

        self::assertSame(InstalledUpdateStatus::Current, InstalledUpdateStatus::compare($installed, $candidate));
    }

    public function test_different_binary_with_same_label_can_still_update(): void
    {
        $installed = $this->installed('old-id', '5.13.0', hash('sha512', 'old'));
        $candidate = $this->candidate('new-id', '5.13.0', hash('sha512', 'new'));

        self::assertSame(InstalledUpdateStatus::Available, InstalledUpdateStatus::compare($installed, $candidate));
    }

    public function test_distinct_snapshot_builds_can_update(): void
    {
        $installed = $this->installed('old-id', '5.13.1-SNAPSHOT+1159', hash('sha512', '1159'));
        $candidate = $this->candidate('new-id', '5.13.1-SNAPSHOT+1161', hash('sha512', '1161'));

        self::assertSame(InstalledUpdateStatus::Available, InstalledUpdateStatus::compare($installed, $candidate));
    }

    public function test_an_older_release_number_at_the_same_publication_time_is_not_an_update(): void
    {
        $installed = $this->installed('installed', '5.13.1', hash('sha512', 'installed'));
        $candidate = $this->candidate('older', '5.13.0', hash('sha512', 'different'));
        $candidate['date_published'] = $installed['date_published'];

        self::assertSame(InstalledUpdateStatus::Older, InstalledUpdateStatus::compare($installed, $candidate));

        $candidate['date_published'] = '2026-12-12T00:00:00Z';
        self::assertSame(InstalledUpdateStatus::Available, InstalledUpdateStatus::compare($installed, $candidate));
    }

    public function test_precise_publication_times_take_priority_over_release_labels(): void
    {
        $installed = $this->installed('installed', '5.13.1', hash('sha512', 'installed'));
        $candidate = $this->candidate('different', '5.13.0', hash('sha512', 'different'));
        $installed['date_published'] = '2026-12-11T00:00:00.123456Z';
        $candidate['date_published'] = '2026-12-11T01:00:00.123457+01:00';

        self::assertSame(InstalledUpdateStatus::Available, InstalledUpdateStatus::compare($installed, $candidate));

        $candidate['date_published'] = '2026-12-11T01:00:00.123456+01:00';
        self::assertSame(InstalledUpdateStatus::Older, InstalledUpdateStatus::compare($installed, $candidate));

        $candidate['version_number'] = $installed['version_number'];
        $candidate['date_published'] = '2026-12-11T01:00:00.123455+01:00';

        self::assertSame(InstalledUpdateStatus::Older, InstalledUpdateStatus::compare($installed, $candidate));
    }

    public function test_malformed_matching_digests_do_not_hide_updates(): void
    {
        $installed = $this->installed('old-id', '1.0', str_repeat('z', 128));
        $candidate = $this->candidate('new-id', '1.1', str_repeat('z', 128));

        self::assertSame(InstalledUpdateStatus::Available, InstalledUpdateStatus::compare($installed, $candidate));
    }

    /** @return array<string, mixed> */
    private function installed(string $id, string $version, string $hash): array
    {
        return [
            'source' => 'modrinth',
            'project_id' => 'project',
            'version_id' => $id,
            'version_number' => $version,
            'hashes' => ['sha512' => $hash],
            'date_published' => '2026-12-11T00:00:00Z',
        ];
    }

    /** @return array<string, mixed> */
    private function candidate(string $id, string $version, string $hash): array
    {
        return [
            'id' => $id,
            'project_id' => 'project',
            'version_number' => $version,
            'files' => [[
                'url' => 'https://example.test/plugin.jar',
                'filename' => 'plugin.jar',
                'hashes' => ['sha512' => $hash],
            ]],
        ];
    }
}
