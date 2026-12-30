<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Exception;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Kazaminosuke\ModManager\Enums\ProjectSourceKey;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Exceptions\CurseForgeManualFileException;
use Kazaminosuke\ModManager\Exceptions\InstalledOperationOwnershipLostException;
use Kazaminosuke\ModManager\Exceptions\ProjectDownloadFailedException;
use Kazaminosuke\ModManager\Services\CurseForgeManualFiles;
use Kazaminosuke\ModManager\Services\InstalledArchiveTransaction;
use Kazaminosuke\ModManager\Services\InstalledProjectMutationService;
use Kazaminosuke\ModManager\Services\InstalledProjectService;
use Kazaminosuke\ModManager\Support\CurseForgeFile;
use Kazaminosuke\ModManager\Support\InstalledMetadataDocument;
use Kazaminosuke\ModManager\Support\InstalledMetadataReadResult;
use Kazaminosuke\ModManager\Support\InstalledMetadataReadStatus;
use Kazaminosuke\ModManager\Support\InstalledMetadataWriteSession;
use Kazaminosuke\ModManager\Support\InstalledOperationLease;
use Kazaminosuke\ModManager\Support\WingsRemoteFilesystem;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use ZipArchive;

class InstalledArchiveTransactionTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    #[TestWith([[4 => "PK\x03\x04"], true])]
    #[TestWith([[4 => 'P', 3 => "K\x03", 1 => "\x04"], true])]
    #[TestWith([[4 => 'PK', 2 => ''], false])]
    #[TestWith([[4 => ''], false])]
    #[TestWith([[4 => '<htm'], false])]
    public function test_pulled_archive_header_handles_short_reads_without_overreading(array $chunks, bool $valid): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $body = Mockery::mock(StreamInterface::class);
        foreach ($chunks as $maxBytes => $chunk) {
            $body->shouldReceive('read')->with($maxBytes)->once()->ordered()->andReturn($chunk);
        }
        $body->shouldReceive('close')->once()->ordered();
        $wings->prefixStream = $body;
        $transaction = new InstalledArchiveTransaction($this->projects($wings, saved: true), $wings);

        try {
            $transaction->installOrUpdate($this->server(), Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod, $this->record(), $this->version(), $this->primaryFile());
            self::assertTrue($valid);
        } catch (Exception $error) {
            self::assertFalse($valid, $error->getMessage());
            self::assertSame('Pulled archive is not a valid ZIP or JAR.', $error->getMessage());
        }
        self::assertSame($valid ? ['sodium.jar'] : [], $wings->committedFilenames);
    }

    public function test_install_pulls_in_foreground_then_renames_before_metadata_commit(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $projects = $this->projects($wings, saved: true);
        $transaction = new InstalledArchiveTransaction($projects, $wings);

        $transaction->installOrUpdate(
            $this->server(),
            Mockery::mock(DaemonFileRepository::class),
            ProjectType::Mod,
            $this->record(),
            $this->version() + ['date_published' => '2026-08-01T00:00:00Z'],
            $this->primaryFile(),
        );

        self::assertSame(['list', 'foreground_pull', 'list', 'rename', 'list', 'metadata'], $wings->events);
        self::assertTrue($wings->pulledInForeground);
        self::assertSame('sodium.jar', $wings->activatedFilename);
        self::assertSame(['sodium.jar'], $wings->committedFilenames);
        self::assertSame([], $wings->deletedFilenames);
        // The next scan trusts the file by its signature instead of
        // downloading it again, and Modrinth update checks get its sha512.
        self::assertSame([[
            'file_signature' => ['size' => 2048, 'modified_at' => '2026-09-01T00:00:00Z'],
            'hashes' => ['sha512' => 'def'],
            'date_published' => '2026-08-01T00:00:00Z',
        ]], $wings->committedFileDetails);
        self::assertSame([['added' => 'sodium.jar', 'removed' => null, 'existed' => false]], $wings->scanResultChanges);
    }

    public function test_single_curseforge_mod_uses_verified_upload_and_commits_exact_selected_version(): void
    {
        $file = tmpfile();
        $path = stream_get_meta_data($file)['uri'];
        $jar = new ZipArchive();
        $jar->open($path, ZipArchive::OVERWRITE);
        $jar->addFromString('mod/Main.class', 'example');
        $jar->close();
        $bytes = file_get_contents($path);
        fclose($file);
        $manual = new CurseForgeFile(264231, 2693547, 'iceandfire.jar', size: strlen($bytes), hashes: ['sha1' => sha1($bytes)], reason: 'distribution');
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->manualUploads[$manual->stagingPath()] = $bytes;
        $projects = $this->projects($wings, saved: true);
        $lease = new InstalledOperationLease(new Repository(new ArrayStore()));
        $service = new InstalledProjectMutationService(new InstalledArchiveTransaction($projects, $wings), $lease, manualFiles: new CurseForgeManualFiles($wings));
        $version = ['id' => '2693547', 'version_number' => '1.7.1'];
        $record = ['source' => 'curseforge', 'project_id' => '264231', 'slug' => 'ice-and-fire-dragons', 'title' => 'Ice and Fire'];
        $primary = ['filename' => 'iceandfire.jar', 'size' => strlen($bytes)];

        try {
            $service->installOrUpdate($this->server(), Mockery::mock(DaemonFileRepository::class), ProjectType::Mod, $record,
                ['id' => '2693548', 'version_number' => 'other'], primaryFile: $primary, manualFile: $manual);
            self::fail('A different file ID cannot use this upload.');
        } catch (Exception $exception) {
            self::assertStringContainsString('does not match the selected file', $exception->getMessage());
        }
        self::assertSame([], $wings->events);

        $wings->manualUploads[$manual->stagingPath()] = str_repeat('x', strlen($bytes));
        try {
            $service->installOrUpdate($this->server(), Mockery::mock(DaemonFileRepository::class), ProjectType::Mod, $record,
                $version, primaryFile: $primary, manualFile: $manual);
            self::fail('An upload with a different hash cannot be installed.');
        } catch (CurseForgeManualFileException $exception) {
            self::assertSame('hash_mismatch', $exception->reason);
        }
        self::assertSame(['list'], $wings->events);
        self::assertFalse($lease->isHeld(7, ProjectType::Mod));

        $wings->events = [];
        $wings->manualUploads[$manual->stagingPath()] = $bytes;
        $filename = $service->installOrUpdate($this->server(), Mockery::mock(DaemonFileRepository::class), ProjectType::Mod, $record,
            $version, primaryFile: $primary, manualFile: $manual);

        self::assertSame('iceandfire.jar', $filename);
        self::assertFalse($wings->pulledInForeground);
        self::assertSame($bytes, $wings->streamedUpload);
        self::assertSame([['264231', '2693547', 'iceandfire.jar']], $wings->committedReleases);
        self::assertSame(['list', 'list', 'manual_upload', 'list', 'rename', 'list', 'metadata'], $wings->events);
        self::assertFalse($lease->isHeld(7, ProjectType::Mod));
    }

    public function test_operation_session_reuses_its_authoritative_document_without_another_get(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $projects = $this->projects($wings, saved: true, expectMetadataRead: false);
        $transaction = new InstalledArchiveTransaction($projects, $wings);
        $session = new InstalledMetadataWriteSession(
            InstalledMetadataDocument::empty(),
            function (InstalledMetadataDocument $document) use ($wings): bool {
                $wings->events[] = 'metadata';
                $wings->committedFilenames[] = $document->installedMods()[0]['filename'];

                return true;
            },
        );

        $transaction->installOrUpdate(
            $this->server(),
            Mockery::mock(DaemonFileRepository::class),
            ProjectType::Mod,
            $this->record(),
            $this->version(),
            $this->primaryFile(),
            metadataSession: $session,
        );

        self::assertSame(['list', 'foreground_pull', 'list', 'rename', 'list', 'metadata'], $wings->events);
        self::assertSame('sodium', $session->document()->installedMods()[0]['project_id']);
    }

    public function test_update_deletes_old_archive_only_after_metadata_commit(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->existingFilenames = ['sodium-old.jar'];
        $projects = $this->projects($wings, saved: true, installedMods: [$this->installed('sodium-old.jar')]);
        $transaction = new InstalledArchiveTransaction($projects, $wings);

        $transaction->installOrUpdate(
            $this->server(),
            Mockery::mock(DaemonFileRepository::class),
            ProjectType::Mod,
            $this->record(),
            $this->version(),
            $this->primaryFile(),
            $this->installed('sodium-old.jar'),
        );

        self::assertSame(
            ['list', 'foreground_pull', 'list', 'rename', 'list', 'metadata', 'delete'],
            $wings->events,
        );
        self::assertSame(['sodium-old.jar'], $wings->deletedFilenames);
        self::assertSame(['sodium.jar'], $wings->committedFilenames);
        self::assertSame([['added' => 'sodium.jar', 'removed' => 'sodium-old.jar', 'existed' => false]], $wings->scanResultChanges);
    }

    #[TestWith(['sodium.jar', ['size' => 2049, 'modified' => '2026-09-01T00:00:00Z']])]
    #[TestWith(['sodium-old.jar', ['size' => 2048, 'modified' => '2026-09-01T00:00:00Z', 'created' => '2026-09-02T00:00:00Z']])]
    public function test_update_preserves_an_externally_replaced_archive_with_the_same_name(string $previousName, array $observation): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->existingFilenames = [$previousName];
        $wings->existingObservation = $observation;
        $installed = $this->installed($previousName) + ['file_signature' => [
            'size' => 2048,
            'modified_at' => '2026-09-01T00:00:00Z',
            'changed_at' => '2026-09-01T00:00:00Z',
        ]];
        $transaction = new InstalledArchiveTransaction($this->projects($wings, saved: true, installedMods: [$installed]), $wings);

        try {
            $transaction->installOrUpdate($this->server(), Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod, $this->record(), $this->version(), $this->primaryFile(), $installed);
            self::fail('An archive replaced outside the manager must remain untouched.');
        } catch (Exception $exception) {
            self::assertStringContainsString('Rescan installed files', $exception->getMessage());
        }
        self::assertSame([], $wings->pullUrls);
        self::assertSame([], $wings->renames);
        self::assertSame([], $wings->deletedFilenames);
        self::assertSame([], $wings->committedFilenames);
    }

    #[TestWith(['sodium.jar', false])]
    #[TestWith(['sodium.jar', true])]
    #[TestWith(['sodium-old.jar', false])]
    #[TestWith(['sodium-old.jar', true])]
    public function test_update_checks_the_previous_archive_again_after_the_download(string $previousName, bool $changed): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->existingFilenames = [$previousName];
        $wings->existingObservation = ['size' => 2048, 'modified' => '2026-09-01T00:00:00Z', 'created' => '2026-09-01T00:00:00Z'];
        if ($changed) {
            $wings->existingObservationAfterPull = ['created' => '2026-09-02T00:00:00Z'] + $wings->existingObservation;
        }
        $installed = $this->installed($previousName) + ['file_signature' => [
            'size' => 2048, 'modified_at' => '2026-09-01T00:00:00Z', 'changed_at' => '2026-09-01T00:00:00Z',
        ]];
        $transaction = new InstalledArchiveTransaction($this->projects($wings, saved: true, installedMods: [$installed]), $wings);

        try {
            $transaction->installOrUpdate($this->server(), Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod, $this->record(), $this->version(), $this->primaryFile(), $installed);
            self::assertFalse($changed, 'A replacement during the download must not be overwritten or removed.');
        } catch (Exception $exception) {
            self::assertTrue($changed, $exception->getMessage());
            self::assertStringContainsString('Rescan installed files', $exception->getMessage());
        }
        self::assertCount(1, $wings->pullUrls);
        self::assertSame($changed ? [] : ['sodium.jar'], $wings->committedFilenames);
        if ($changed) {
            self::assertSame([], $wings->renames);
            self::assertSame([], $wings->deletedFilenames);
            self::assertSame(array_keys($wings->pullUrls), $wings->quietlyDeletedFilenames);
        }
        // The post-download check shares the staging listing; do not add a
        // separate list request for each successfully updated project.
        self::assertSame(2 + ($changed ? 0 : ($previousName === 'sodium.jar' ? 2 : 1)),
            count(array_filter($wings->events, static fn (string $event): bool => $event === 'list')) + $wings->directoryReads);
    }

    public function test_same_name_update_swaps_via_backup_before_metadata_commit(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->existingFilenames = ['sodium.jar'];
        $projects = $this->projects($wings, saved: true, installedMods: [$this->installed('sodium.jar')]);
        $transaction = new InstalledArchiveTransaction($projects, $wings);

        $transaction->installOrUpdate(
            $this->server(),
            Mockery::mock(DaemonFileRepository::class),
            ProjectType::Mod,
            $this->record(),
            $this->version(),
            $this->primaryFile(),
            $this->installed('sodium.jar'),
        );

        self::assertSame(
            ['list', 'foreground_pull', 'list', 'rename', 'list', 'rename', 'list', 'metadata'],
            $wings->events,
        );
        self::assertCount(2, $wings->renames);
        self::assertSame('sodium.jar', $wings->renames[0]['from']);
        self::assertStringStartsWith('.mod-manager-prev-', $wings->renames[0]['to']);
        self::assertStringStartsWith('.mod-manager-pull-', $wings->renames[1]['from']);
        self::assertSame('sodium.jar', $wings->renames[1]['to']);
        self::assertSame([$wings->renames[0]['to']], $wings->quietlyDeletedFilenames);
        self::assertSame([], $wings->deletedFilenames);
        // Replacing a file in place leaves the directory's file count alone.
        self::assertSame([['added' => 'sodium.jar', 'removed' => null, 'existed' => true]], $wings->scanResultChanges);
    }

    public function test_case_only_update_uses_the_original_spelling_for_the_backup(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->existingFilenames = ['Sodium.jar'];
        $installed = $this->installed('Sodium.jar');
        $transaction = new InstalledArchiveTransaction($this->projects($wings, saved: true, installedMods: [$installed]), $wings);

        $transaction->installOrUpdate(
            $this->server(),
            Mockery::mock(DaemonFileRepository::class),
            ProjectType::Mod,
            $this->record(),
            $this->version(),
            $this->primaryFile(),
            $installed,
        );

        self::assertSame('Sodium.jar', $wings->renames[0]['from']);
        self::assertSame('sodium.jar', $wings->renames[1]['to']);
        self::assertSame([], $wings->existingFilenames);
        self::assertSame([], $wings->deletedFilenames);
        self::assertSame([['added' => 'sodium.jar', 'removed' => null, 'existed' => true]], $wings->scanResultChanges);
    }

    public function test_case_only_update_restores_the_original_spelling_if_metadata_cannot_be_saved(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->existingFilenames = ['Sodium.jar'];
        $installed = $this->installed('Sodium.jar');
        $transaction = new InstalledArchiveTransaction($this->projects($wings, saved: false, installedMods: [$installed]), $wings);

        try {
            $transaction->installOrUpdate(
                $this->server(),
                Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod,
                $this->record(),
                $this->version(),
                $this->primaryFile(),
                $installed,
            );
            self::fail('The update must fail when it cannot commit its metadata.');
        } catch (Exception $exception) {
            self::assertSame('Failed to save mod metadata', $exception->getMessage());
        }

        self::assertSame('Sodium.jar', $wings->renames[2]['to']);
        self::assertSame($wings->renames[0]['to'], $wings->renames[2]['from']);
        self::assertContains('sodium.jar', $wings->quietlyDeletedFilenames);
        self::assertSame([], $wings->scanResultChanges);
        // An unconfirmed write may have landed: the previous entry is put back
        // after the archive rollback, so metadata matches the file on disk.
        self::assertSame('Sodium.jar', $wings->committedFilenames[array_key_last($wings->committedFilenames)]);
    }

    public function test_update_refuses_to_leave_an_externally_case_renamed_archive_loaded(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->existingFilenames = ['Sodium-old.jar'];
        $installed = $this->installed('sodium-old.jar');
        $transaction = new InstalledArchiveTransaction($this->projects($wings, saved: true, installedMods: [$installed]), $wings);

        try {
            $transaction->installOrUpdate(
                $this->server(), Mockery::mock(DaemonFileRepository::class), ProjectType::Mod,
                $this->record(), $this->version(), $this->primaryFile(), $installed,
            );
            self::fail('The old archive is still loadable with a different exact name.');
        } catch (Exception $exception) {
            self::assertStringContainsString('Rescan installed files', $exception->getMessage());
        }

        self::assertFalse($wings->pulledInForeground);
        self::assertSame([], $wings->committedFilenames);
        self::assertSame(['Sodium-old.jar'], $wings->existingFilenames);
    }

    public function test_case_only_update_does_not_overwrite_a_second_matching_archive(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->existingFilenames = ['Sodium.jar', 'sodium.jar'];
        $installed = $this->installed('Sodium.jar');
        $transaction = new InstalledArchiveTransaction($this->projects($wings, saved: true, installedMods: [$installed]), $wings);

        try {
            $transaction->installOrUpdate(
                $this->server(),
                Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod,
                $this->record(),
                $this->version(),
                $this->primaryFile(),
                $installed,
            );
            self::fail('Both disk entries exist; the second one is not owned by this install.');
        } catch (Exception $exception) {
            self::assertSame('Filename already exists on disk.', $exception->getMessage());
        }

        self::assertSame(['Sodium.jar', 'sodium.jar'], $wings->existingFilenames);
        self::assertSame([], $wings->renames);
        self::assertSame([], $wings->committedFilenames);
    }

    public function test_silent_wings_rename_does_not_commit_an_absent_archive(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->silentRenameDestinationPrefix = 'sodium.jar';
        $transaction = new InstalledArchiveTransaction($this->projects($wings, saved: true), $wings);

        try {
            $transaction->installOrUpdate(
                $this->server(),
                Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod,
                $this->record(),
                $this->version(),
                $this->primaryFile(),
            );
            self::fail('Wings reported success but did not create the requested archive.');
        } catch (Exception $exception) {
            self::assertSame('Wings did not activate the requested archive.', $exception->getMessage());
        }

        self::assertSame([], $wings->committedFilenames);
        self::assertSame([], $wings->scanResultChanges);
        self::assertContains($wings->renames[0]['from'], $wings->quietlyDeletedFilenames);
    }

    public function test_activation_with_lost_response_or_listing_error_can_be_verified_and_committed(): void
    {
        foreach (['move', 'list'] as $fault) {
            $wings = new RecordingWingsRemoteFilesystem();
            $archive = "PK\x03\x04".str_repeat('a', 2044);
            $wings->activationFault = $fault;
            $wings->changedTimeAfterRename = '2026-09-02T00:00:00Z';
            $wings->manualUploads['mods/sodium.jar'] = $archive;
            $transaction = new InstalledArchiveTransaction($this->projects($wings, saved: true), $wings);
            $transaction->installOrUpdate(
                $this->server(), Mockery::mock(DaemonFileRepository::class), ProjectType::Mod, $this->record(), $this->version(),
                [...$this->primaryFile(), 'hashes' => ['sha512' => hash('sha512', $archive)]],
            );

            self::assertSame(['sodium.jar'], $wings->committedFilenames);
            self::assertSame('2026-09-02T00:00:00Z', $wings->committedFileDetails[0]['file_signature']['changed_at']);
            self::assertNotContains('sodium.jar', $wings->quietlyDeletedFilenames);
        }
    }

    public function test_ambiguous_activation_preserves_possible_external_file_and_backup(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->activationFault = 'move';
        $archive = "PK\x03\x04".str_repeat('a', 2044);
        $wings->manualUploads['mods/sodium.jar'] = "PK\x03\x04".str_repeat('b', 2044);
        $wings->existingFilenames = ['sodium.jar'];
        $installed = $this->installed('sodium.jar');
        $transaction = new InstalledArchiveTransaction($this->projects($wings, saved: true, installedMods: [$installed]), $wings);

        try {
            $transaction->installOrUpdate(
                $this->server(), Mockery::mock(DaemonFileRepository::class), ProjectType::Mod, $this->record(), $this->version(),
                [...$this->primaryFile(), 'hashes' => ['sha512' => hash('sha512', $archive)]], $installed,
            );
            self::fail('A different file cannot be verified and committed.');
        } catch (Exception $exception) {
            self::assertStringContainsString('could not verify the result of archive activation', $exception->getMessage());
        }
        self::assertSame([], $wings->committedFilenames);
        self::assertNotContains('sodium.jar', $wings->quietlyDeletedFilenames);
        self::assertCount(2, $wings->renames); // No backup restore over a possible new file.
        self::assertNotContains($wings->renames[0]['to'], $wings->quietlyDeletedFilenames);
    }

    public function test_silent_wings_backup_rename_blocks_activation_and_leaves_existing_archive(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->existingFilenames = ['Sodium.jar'];
        $wings->silentRenameDestinationPrefix = '.mod-manager-prev-';
        $installed = $this->installed('Sodium.jar');
        $transaction = new InstalledArchiveTransaction($this->projects($wings, saved: true, installedMods: [$installed]), $wings);

        try {
            $transaction->installOrUpdate(
                $this->server(),
                Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod,
                $this->record(),
                $this->version(),
                $this->primaryFile(),
                $installed,
            );
            self::fail('Wings reported success but did not back up the existing archive.');
        } catch (Exception $exception) {
            self::assertSame('Wings did not back up the installed archive.', $exception->getMessage());
        }

        self::assertSame(['Sodium.jar'], $wings->existingFilenames);
        self::assertCount(1, $wings->renames);
        self::assertSame([], $wings->committedFilenames);
        self::assertSame([], $wings->scanResultChanges);
    }

    public function test_silent_activation_failure_restores_the_confirmed_backup(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->existingFilenames = ['Sodium.jar'];
        $wings->silentRenameDestinationPrefix = 'sodium.jar';
        $installed = $this->installed('Sodium.jar');
        $transaction = new InstalledArchiveTransaction($this->projects($wings, saved: true, installedMods: [$installed]), $wings);

        try {
            $transaction->installOrUpdate(
                $this->server(),
                Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod,
                $this->record(),
                $this->version(),
                $this->primaryFile(),
                $installed,
            );
            self::fail('Wings reported success but did not activate the update.');
        } catch (Exception $exception) {
            self::assertSame('Wings did not activate the requested archive.', $exception->getMessage());
        }

        self::assertSame('Sodium.jar', $wings->renames[2]['to']);
        self::assertSame($wings->renames[0]['to'], $wings->renames[2]['from']);
        self::assertSame([], $wings->committedFilenames);
        self::assertSame([], $wings->scanResultChanges);
    }

    public function test_update_rejects_a_stale_review_after_another_update_wins_the_lease(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->existingFilenames = ['sodium-installed-by-other-request.jar'];
        $recordAtReview = $this->installed('sodium-reviewed.jar');
        $recordUnderLease = [
            ...$this->installed('sodium-installed-by-other-request.jar'),
            'version_id' => 'other-release',
        ];
        $transaction = new InstalledArchiveTransaction(
            $this->projects($wings, saved: true, installedMods: [$recordUnderLease]),
            $wings,
        );

        try {
            $transaction->installOrUpdate(
                $this->server(),
                Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod,
                $this->record(),
                $this->version(),
                $this->primaryFile(),
                $recordAtReview,
            );
            self::fail('A stale review must not replace an unrelated current release.');
        } catch (Exception $exception) {
            self::assertSame('Installed project changed. Refresh the page and try again.', $exception->getMessage());
        }

        self::assertSame([], $wings->events);
        self::assertSame(['sodium-installed-by-other-request.jar'], $wings->existingFilenames);
    }

    public function test_fresh_install_rejects_a_project_that_was_installed_while_waiting_for_the_lease(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->existingFilenames = ['sodium-installed-by-other-request.jar'];
        $transaction = new InstalledArchiveTransaction(
            $this->projects($wings, saved: true, installedMods: [$this->installed('sodium-installed-by-other-request.jar')]),
            $wings,
        );

        try {
            $transaction->installOrUpdate(
                $this->server(),
                Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod,
                $this->record(),
                $this->version(),
                $this->primaryFile(),
            );
            self::fail('The operation was authorized as an install, not as an update.');
        } catch (Exception $exception) {
            self::assertSame('Installed project changed. Refresh the page and try again.', $exception->getMessage());
        }

        self::assertSame([], $wings->events);
        self::assertSame(['sodium-installed-by-other-request.jar'], $wings->existingFilenames);
    }

    public function test_transient_download_failure_retries_the_exact_url_at_a_new_staging_path(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->pullFailures = [new ConnectionException('lost pull response')];
        $transaction = new InstalledArchiveTransaction($this->projects($wings, saved: true), $wings);
        $file = $this->primaryFile();

        $transaction->installOrUpdate($this->server(), Mockery::mock(DaemonFileRepository::class),
            ProjectType::Mod, $this->record(), $this->version(), $file);

        self::assertSame([$file['url'], $file['url']], array_values($wings->pullUrls));
        [$abandoned, $finished] = array_keys($wings->pullUrls);
        self::assertNotSame($abandoned, $finished);
        self::assertSame([$abandoned], $wings->quietlyDeletedFilenames);
        self::assertSame($finished, $wings->renames[0]['from']);
        self::assertSame(['sodium.jar'], $wings->committedFilenames);
    }

    public function test_download_failure_exposes_only_the_selected_url_without_activating_files(): void
    {
        foreach ([403 => 1, 404 => 1, 429 => 1, 503 => 2] as $status => $attempts) {
            $wings = new RecordingWingsRemoteFilesystem();
            $failure = new RequestException(new Response(new \GuzzleHttp\Psr7\Response($status)));
            $wings->pullFailures = [$failure, $failure];
            $transaction = new InstalledArchiveTransaction($this->projects($wings, saved: true), $wings);
            $file = $this->primaryFile();
            try {
                $transaction->installOrUpdate($this->server(), Mockery::mock(DaemonFileRepository::class),
                    ProjectType::Mod, $this->record(), $this->version(), $file);
                self::fail('The failed download must not proceed.');
            } catch (ProjectDownloadFailedException $error) {
                self::assertSame($file['url'], $error->downloadUrl);
                self::assertSame($failure, $error->getPrevious());
            }
            self::assertCount($attempts, $wings->pullUrls);
            self::assertSame(array_keys($wings->pullUrls), $wings->quietlyDeletedFilenames);
            self::assertSame([], $wings->renames);
            self::assertSame([], $wings->committedFilenames);
        }
    }

    public function test_wings_generic_upstream_error_retries_but_invalid_destination_does_not(): void
    {
        $cases = [
            'An error was encountered while trying to download this file. Please try again later.' => 2,
            'The URL or IP address provided could not be resolved to a valid destination.' => 1,
        ];
        foreach ($cases as $message => $attempts) {
            $wings = new RecordingWingsRemoteFilesystem();
            $wings->pullFailures = [new RequestException(new Response(new \GuzzleHttp\Psr7\Response(
                400, ['Content-Type' => 'application/json'], json_encode(['message' => $message], JSON_THROW_ON_ERROR),
            )))];
            $transaction = new InstalledArchiveTransaction($this->projects($wings, saved: true), $wings);
            try {
                $transaction->installOrUpdate($this->server(), Mockery::mock(DaemonFileRepository::class),
                    ProjectType::Mod, $this->record(), $this->version(), $this->primaryFile());
                self::assertSame(2, $attempts);
            } catch (ProjectDownloadFailedException) {
                self::assertSame(1, $attempts);
            }
            self::assertCount($attempts, $wings->pullUrls);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_verification_read_failure_never_redownloads_the_archive(bool $persistent): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $failure = new ConnectionException('verification read interrupted');
        $wings->prefixFailures = $persistent ? [$failure, $failure] : [$failure];
        $transaction = new InstalledArchiveTransaction($this->projects($wings, saved: true), $wings);
        $file = $this->primaryFile();

        try {
            $transaction->installOrUpdate($this->server(), Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod, $this->record(), $this->version(), $file);
            self::assertFalse($persistent);
        } catch (ProjectDownloadFailedException $error) {
            self::assertTrue($persistent);
            self::assertSame($file['url'], $error->downloadUrl);
        }

        self::assertSame([$file['url']], array_values($wings->pullUrls));
        self::assertSame(2, $wings->prefixReads);
        self::assertSame($persistent ? [] : ['sodium.jar'], $wings->committedFilenames);
    }

    public function test_a_worker_that_loses_ownership_during_a_pull_cannot_activate_the_staged_file(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $transaction = new InstalledArchiveTransaction($this->projects($wings, saved: true), $wings);
        $checks = 0;
        try {
            $transaction->installOrUpdate($this->server(), Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod, $this->record(), $this->version(), $this->primaryFile(),
                assertOwnership: static function () use (&$checks): void {
                    if (++$checks > 1) {
                        throw new InstalledOperationOwnershipLostException('Simulated claim expiry during the transfer.');
                    }
                });
            self::fail('The expired worker must not activate the archive.');
        } catch (InstalledOperationOwnershipLostException) {
            self::assertSame(2, $checks);
        }

        self::assertCount(1, $wings->pullUrls);
        self::assertSame(array_keys($wings->pullUrls), $wings->quietlyDeletedFilenames);
        self::assertSame([], $wings->renames);
        self::assertSame([], $wings->committedFilenames);
    }

    public function test_background_pull_does_not_commit_metadata_or_delete_old_archive(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->backgroundPull = true;
        $projects = $this->projects($wings, saved: true, installedMods: [$this->installed('sodium-old.jar')]);
        $transaction = new InstalledArchiveTransaction($projects, $wings);

        try {
            $transaction->installOrUpdate(
                $this->server(),
                Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod,
                $this->record(),
                $this->version(),
                $this->primaryFile(),
                $this->installed('sodium-old.jar'),
            );
            self::fail('Background pull must fail the transaction.');
        } catch (Exception $exception) {
            self::assertStringContainsString('background pull', $exception->getMessage());
        }

        self::assertSame([], $wings->committedFilenames);
        self::assertSame([], $wings->deletedFilenames);
        self::assertNotEmpty($wings->quietlyDeletedFilenames);
    }

    public function test_non_archive_pull_does_not_replace_an_existing_file(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->existingFilenames = ['sodium.jar'];
        $wings->pulledHeader = '<!DOCTYPE html>';
        $projects = $this->projects($wings, saved: true, installedMods: [$this->installed('sodium.jar')]);
        $transaction = new InstalledArchiveTransaction($projects, $wings);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Pulled archive is not a valid ZIP or JAR.');

        try {
            $transaction->installOrUpdate(
                $this->server(),
                Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod,
                $this->record(),
                $this->version(),
                $this->primaryFile(),
                $this->installed('sodium.jar'),
            );
        } finally {
            self::assertSame([], $wings->committedFilenames);
            self::assertSame([], $wings->renames);
            self::assertNotEmpty($wings->quietlyDeletedFilenames);
        }
    }

    public function test_empty_pull_does_not_commit_metadata(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->pulledSize = 0;
        $projects = $this->projects($wings, saved: true);
        $transaction = new InstalledArchiveTransaction($projects, $wings);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Pulled archive is empty.');

        try {
            $transaction->installOrUpdate(
                $this->server(),
                Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod,
                $this->record(),
                $this->version(),
                $this->primaryFile(),
            );
        } finally {
            self::assertSame([], $wings->committedFilenames);
        }
    }

    public function test_metadata_failure_rolls_back_activated_archive(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $projects = $this->projects($wings, saved: false);
        $transaction = new InstalledArchiveTransaction($projects, $wings);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Failed to save mod metadata');

        try {
            $transaction->installOrUpdate(
                $this->server(),
                Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod,
                $this->record(),
                $this->version(),
                $this->primaryFile(),
            );
        } finally {
            self::assertContains('sodium.jar', $wings->quietlyDeletedFilenames);
            self::assertSame([], $wings->deletedFilenames);
            self::assertSame([], $wings->scanResultChanges);
        }
    }

    public function test_old_archive_delete_failure_restores_previous_metadata_when_the_old_file_remains(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->existingFilenames = ['sodium-old.jar'];
        $wings->failDeletes = ['sodium-old.jar'];
        $projects = $this->projects($wings, saved: true, installedMods: [$this->installed('sodium-old.jar')]);
        $transaction = new InstalledArchiveTransaction($projects, $wings);

        try {
            $transaction->installOrUpdate(
                $this->server(),
                Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod,
                $this->record(),
                $this->version(),
                $this->primaryFile(),
                $this->installed('sodium-old.jar'),
            );
            self::fail('A previous archive that is still present must be restored.');
        } catch (Exception $exception) {
            self::assertSame('cannot delete old archive', $exception->getMessage());
        }

        self::assertSame(['sodium.jar', 'sodium-old.jar'], $wings->committedFilenames);
        self::assertContains('sodium.jar', $wings->quietlyDeletedFilenames);
        self::assertSame([], $wings->scanResultChanges);
    }

    public function test_bulk_update_rollback_restores_authoritative_metadata_not_the_reviewed_copy(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->existingFilenames = ['sodium-old.jar'];
        $wings->failDeletes = ['sodium-old.jar'];
        $reviewed = $this->installed('sodium-old.jar');
        $original = [...$reviewed, 'managed_by' => 'scan', 'import_note' => 'keep metadata', 'author' => 'new scan author'];
        $other = [...$this->installed('iris.jar'), 'project_id' => 'iris'];
        $document = InstalledMetadataDocument::empty()->withInstalledMods([$original, $other]);
        $session = new InstalledMetadataWriteSession($document, static fn (): bool => true);
        $projects = $this->projects($wings, saved: true, expectMetadataRead: false);
        $transaction = new InstalledArchiveTransaction($projects, $wings);

        try {
            $transaction->installOrUpdate(
                $this->server(), Mockery::mock(DaemonFileRepository::class), ProjectType::Mod,
                $this->record(), $this->version(), $this->primaryFile(), $reviewed, $session,
            );
            self::fail('The failed old archive deletion must reach the caller.');
        } catch (Exception $exception) {
            self::assertSame('cannot delete old archive', $exception->getMessage());
        }

        self::assertSame($original, $session->document()->installedModOwningFilename('sodium-old.jar'));
        self::assertSame($other, $session->document()->installedModOwningFilename('iris.jar'));
        self::assertNull($session->document()->installedModOwningFilename('sodium.jar'));
    }

    public function test_old_archive_delete_failure_keeps_the_new_archive_when_the_old_file_is_already_gone(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->failDeletes = ['sodium-old.jar'];
        $projects = $this->projects($wings, saved: true, installedMods: [$this->installed('sodium-old.jar')]);
        $transaction = new InstalledArchiveTransaction($projects, $wings);

        $transaction->installOrUpdate(
            $this->server(),
            Mockery::mock(DaemonFileRepository::class),
            ProjectType::Mod,
            $this->record(),
            $this->version(),
            $this->primaryFile(),
            $this->installed('sodium-old.jar'),
        );

        self::assertSame(['sodium.jar'], $wings->committedFilenames);
        self::assertNotContains('sodium.jar', $wings->quietlyDeletedFilenames);
        self::assertSame([['added' => 'sodium.jar', 'removed' => 'sodium-old.jar', 'existed' => false]], $wings->scanResultChanges);
    }

    public function test_other_project_filename_collision_is_rejected_before_pull(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $other = $this->installed('sodium.jar');
        $other['project_id'] = 'iris';
        $other['project_slug'] = 'iris';
        $other['project_title'] = 'Iris';
        $projects = $this->projects($wings, saved: true, installedMods: [$other]);
        $transaction = new InstalledArchiveTransaction($projects, $wings);

        try {
            $transaction->installOrUpdate(
                $this->server(),
                Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod,
                $this->record(),
                $this->version(),
                $this->primaryFile(),
            );
            self::fail('Filename collision must reject the transaction.');
        } catch (Exception $exception) {
            self::assertStringContainsString('already used by another installed project', $exception->getMessage());
        }

        self::assertSame([], $wings->events);
        self::assertSame([], $wings->committedFilenames);
    }

    public function test_orphan_destination_file_is_rejected_before_pull(): void
    {
        $wings = new RecordingWingsRemoteFilesystem();
        $wings->existingFilenames = ['sodium.jar'];
        $projects = $this->projects($wings, saved: true);
        $transaction = new InstalledArchiveTransaction($projects, $wings);

        try {
            $transaction->installOrUpdate(
                $this->server(),
                Mockery::mock(DaemonFileRepository::class),
                ProjectType::Mod,
                $this->record(),
                $this->version(),
                $this->primaryFile(),
            );
            self::fail('Orphan destination must reject the transaction.');
        } catch (Exception $exception) {
            self::assertStringContainsString('already exists on disk', $exception->getMessage());
        }

        self::assertSame(['list'], $wings->events);
        self::assertSame([], $wings->committedFilenames);
    }

    /** @return Mockery\MockInterface&InstalledProjectService */
    private function projects(
        RecordingWingsRemoteFilesystem $wings,
        bool $saved,
        array $installedMods = [],
        bool $expectMetadataRead = true,
    ): InstalledProjectService {
        $document = InstalledMetadataDocument::empty();
        $status = InstalledMetadataReadStatus::Missing;

        if ($installedMods !== []) {
            $document = InstalledMetadataDocument::fromArray([
                'schema_version' => 2,
                'installed_mods' => $installedMods,
            ]) ?? InstalledMetadataDocument::empty();
            $status = InstalledMetadataReadStatus::Current;
        }

        $projects = Mockery::mock(InstalledProjectService::class);
        $projects->shouldReceive('getProjectFolder')->andReturn('mods');
        if ($expectMetadataRead) {
            $projects->shouldReceive('getInstalledMetadataReadResult')->andReturn(
                new InstalledMetadataReadResult($document, $status),
            );
        } else {
            $projects->shouldNotReceive('getInstalledMetadataReadResult');
        }
        $projects->shouldReceive('saveModMetadata')
            ->andReturnUsing(function () use ($wings, $saved): bool {
                $wings->events[] = 'metadata';
                $wings->committedFilenames[] = func_get_arg(7);
                $wings->committedReleases[] = [func_get_arg(2), func_get_arg(5), func_get_arg(7)];
                $wings->committedFileDetails[] = func_num_args() > 11 ? func_get_arg(11) : [];

                return $saved;
            });
        $projects->shouldReceive('upsertInstalledMetadataEntry')
            ->andReturnUsing(function (Server $server, DaemonFileRepository $files, array $entry) use ($wings, $saved): bool {
                $wings->events[] = 'metadata';
                $wings->committedFilenames[] = $entry['filename'];

                return $saved;
            });
        $projects->shouldReceive('captureManagedArchiveChange')->andReturnNull();
        $projects->shouldReceive('applyFileChangeToScanResult')
            ->andReturnUsing(function (Server $server, ProjectType $type, ?string $added, ?string $removed, bool $existed) use ($wings): void {
                $wings->scanResultChanges[] = ['added' => $added, 'removed' => $removed, 'existed' => $existed];
            });

        return $projects;
    }

    private function server(): Server
    {
        $server = new Server();
        $server->forceFill([
            'id' => 7,
            'uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
        ]);

        return $server;
    }

    /** @return array<string, mixed> */
    private function record(): array
    {
        return [
            'source' => ProjectSourceKey::Modrinth->value,
            'project_id' => 'sodium',
            'slug' => 'sodium',
            'title' => 'Sodium',
            'author' => 'jelly',
        ];
    }

    /** @return array<string, mixed> */
    private function version(): array
    {
        return [
            'id' => 'v2',
            'version_number' => '2.0.0',
        ];
    }

    /** @return array<string, mixed> */
    private function primaryFile(): array
    {
        return [
            'url' => 'https://example.test/sodium.jar',
            'filename' => 'sodium.jar',
            'size' => 2048,
            'hashes' => ['sha1' => 'ABC', 'sha512' => 'DEF'],
        ];
    }

    /** @return array<string, mixed> */
    private function installed(string $filename): array
    {
        return [
            'source' => ProjectSourceKey::Modrinth->value,
            'project_id' => 'sodium',
            'project_slug' => 'sodium',
            'project_title' => 'Sodium',
            'version_id' => 'v1',
            'version_number' => '1.0.0',
            'filename' => $filename,
            'author' => 'jelly',
            'installed_at' => '2026-07-30T00:00:00Z',
        ];
    }
}

class RecordingWingsRemoteFilesystem extends WingsRemoteFilesystem
{
    /** @var array<string, string> */
    public array $manualUploads = [];

    public ?string $streamedUpload = null;

    /** @var list<array{string, string, string}> */
    public array $committedReleases = [];

    public function readStream(DaemonFileRepository $fileRepository, Server $server, string $path): StreamInterface
    {
        return $this->prefixStream ?? Utils::streamFor($this->manualUploads[$path]);
    }

    public function putStream(DaemonFileRepository $fileRepository, Server $server, string $path, StreamInterface $contents): void
    {
        $this->events[] = 'manual_upload';
        $this->streamedUpload = $contents->getContents();
        $filename = basename($path);
        $this->listed[$filename] = ['name' => $filename, 'size' => strlen($this->streamedUpload)];
    }

    /** @var array<int, string> */
    public array $events = [];

    /** @var array<int, string> */
    public array $existingFilenames = [];

    /** @var array<string, mixed> */
    public array $existingObservation = ['size' => 1024];

    /** @var array<string, mixed>|null */
    public ?array $existingObservationAfterPull = null;

    public int $directoryReads = 0;

    /** @var array<int, array{from: string, to: string}> */
    public array $renames = [];

    /** @var array<int, string> */
    public array $deletedFilenames = [];

    /** @var array<int, string> */
    public array $quietlyDeletedFilenames = [];

    /** @var array<int, string> */
    public array $committedFilenames = [];

    /** @var array<int, array<string, mixed>> */
    public array $committedFileDetails = [];

    /** @var array<int, array{added: ?string, removed: ?string, existed: bool}> */
    public array $scanResultChanges = [];

    public bool $pulledInForeground = false;

    public string $pulledHeader = "PK\x03\x04";

    /** @var list<Exception> */
    public array $prefixFailures = [];

    public ?StreamInterface $prefixStream = null;

    public int $prefixReads = 0;

    public bool $backgroundPull = false;

    public int $pulledSize = 2048;

    public ?string $activatedFilename = null;

    public ?string $silentRenameDestinationPrefix = null;

    public ?string $activationFault = null;

    public ?string $changedTimeAfterRename = null;

    private bool $pendingActivationListFault = false;

    /** @var array<int, string> */
    public array $failDeletes = [];

    /** @var array<string, array{name: string, size: int}> */
    private array $listed = [];

    /** @var list<Exception> */
    public array $pullFailures = [];

    /** @var array<string, string> */
    public array $pullUrls = [];

    public function pullForeground(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $url,
        string $directory,
        string $filename,
    ): array {
        $this->events[] = 'foreground_pull';
        $this->pulledInForeground = true;
        if ($this->existingObservationAfterPull !== null) {
            $this->existingObservation = $this->existingObservationAfterPull;
        }
        $this->pullUrls[$filename] = $url;
        if (($failure = array_shift($this->pullFailures)) !== null) {
            $this->listed[$filename] = ['name' => $filename, 'size' => 4];
            throw $failure;
        }

        if ($this->backgroundPull) {
            throw new Exception('Wings accepted a background pull; foreground completion is required.');
        }

        $this->listed[$filename] = ['name' => $filename, 'size' => $this->pulledSize, 'modified' => '2026-09-01T00:00:00Z'];

        if ($this->changedTimeAfterRename !== null) {
            $this->listed[$filename]['created'] = '2026-09-01T00:00:00Z';
        }

        return ['name' => $filename, 'size' => $this->pulledSize];
    }

    public function readPrefix(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $directory,
        string $filename,
        int $bytes = 4,
    ): string {
        $this->prefixReads++;
        if (($failure = array_shift($this->prefixFailures)) !== null) {
            throw $failure;
        }

        return $this->prefixStream === null
            ? $this->pulledHeader
            : parent::readPrefix($fileRepository, $server, $directory, $filename, $bytes);
    }

    public function move(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $directory,
        string $from,
        string $to,
    ): void {
        $this->events[] = 'rename';
        $this->renames[] = ['from' => $from, 'to' => $to];

        if ($this->silentRenameDestinationPrefix !== null && str_starts_with($to, $this->silentRenameDestinationPrefix)) {
            return;
        }

        if (!isset($this->listed[$from]) && !in_array($from, $this->existingFilenames, true)) {
            throw new Exception("missing source [{$from}]");
        }

        $stage = $this->listed[$from] ?? ['size' => 2048];
        unset($this->listed[$from]);
        $this->existingFilenames = array_values(array_filter(
            $this->existingFilenames,
            fn (string $name): bool => $name !== $from,
        ));
        $this->listed[$to] = [...$stage, 'name' => $to];
        $this->activatedFilename = $to;
        if ($this->changedTimeAfterRename !== null) {
            $this->listed[$to]['created'] = $this->changedTimeAfterRename;
        }
        if (str_starts_with($from, '.mod-manager-pull-') && $this->activationFault === 'move') {
            throw new ConnectionException('Wings response was lost.');
        }
        $this->pendingActivationListFault = str_starts_with($from, '.mod-manager-pull-') && $this->activationFault === 'list';
    }

    public function delete(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $directory,
        string $filename,
    ): void {
        $this->events[] = 'delete';

        if (in_array($filename, $this->failDeletes, true)) {
            throw new Exception('cannot delete old archive');
        }

        $this->deletedFilenames[] = $filename;
        unset($this->listed[$filename]);
    }

    public function deleteQuietly(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $directory,
        string $filename,
    ): void {
        $this->quietlyDeletedFilenames[] = $filename;
        unset($this->listed[$filename]);
    }

    public function listDirectory(DaemonFileRepository $fileRepository, Server $server, string $directory): array
    {
        $this->events[] = 'list';

        // Activation fixtures also model bytes only available after rename.
        $listedUploads = $this->activationFault === null ? $this->manualUploads : [];
        $items = array_map(static fn (string $path, string $contents): array => [
            'name' => basename($path), 'size' => strlen($contents), 'file' => true, 'symlink' => false,
        ], array_keys($listedUploads), $listedUploads);
        foreach ($this->existingFilenames as $filename) {
            if (!isset($this->listed[$filename])) {
                $items[] = ['name' => $filename, ...$this->existingObservation];
            }
        }

        return array_values([...$items, ...$this->listed]);
    }

    public function findListedFile(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $directory,
        string $filename,
    ): ?array {
        $this->events[] = 'list';

        if ($this->pendingActivationListFault) {
            $this->pendingActivationListFault = false;
            throw new ConnectionException('Wings listing response was lost.');
        }
        if (isset($this->listed[$filename])) {
            return $this->listed[$filename];
        }

        if (isset($this->manualUploads[$directory.'/'.$filename]) && $this->activationFault === null) {
            return ['name' => $filename, 'size' => strlen($this->manualUploads[$directory.'/'.$filename])];
        }

        if (in_array($filename, $this->existingFilenames, true)) {
            return ['name' => $filename, ...$this->existingObservation];
        }

        foreach ($this->existingFilenames as $existing) {
            if (strcasecmp($filename, $existing) === 0) {
                return ['name' => $existing, 'size' => 1024];
            }
        }

        return null;
    }
}
