<?php

namespace Kazaminosuke\ModManager\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Exception;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Kazaminosuke\ModManager\Enums\ProjectSourceKey;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Exceptions\ProjectDownloadFailedException;
use Kazaminosuke\ModManager\Sources\CalciteSource;
use Kazaminosuke\ModManager\Support\ArchiveSignature;
use Kazaminosuke\ModManager\Support\CalciteUpdateReview;
use Kazaminosuke\ModManager\Support\InstalledMetadataDocument;
use Kazaminosuke\ModManager\Support\InstalledMetadataReadStatus;
use Kazaminosuke\ModManager\Support\InstalledMetadataWriteSession;
use Kazaminosuke\ModManager\Support\LoaderCompatibility;
use Kazaminosuke\ModManager\Support\ProjectPrimaryFile;
use Kazaminosuke\ModManager\Support\WingsRemoteFilesystem;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * Single install/update file+metadata transaction.
 *
 * Order:
 * 1. foreground pull into a non-loadable temp name (Wings writes in place)
 * 2. confirm completion (HTTP 200, not 202) and size/existence
 * 3. rename/swap into the final archive name
 * 4. commit installed metadata
 * 5. delete the previous archive (and any backup) only after metadata commit
 */
class InstalledArchiveTransaction
{
    public function __construct(
        private readonly InstalledProjectService $projects,
        private readonly WingsRemoteFilesystem $wings,
    ) {}

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $versionData
     * @param  array<string, mixed>  $primaryFile
     * @param  array<string, mixed>|null  $installedMod
     * @param  (callable(): void)|null  $assertOwnership
     */
    public function installOrUpdate(
        Server $server,
        DaemonFileRepository $fileRepository,
        ProjectType $type,
        array $record,
        array $versionData,
        array $primaryFile,
        ?array $installedMod = null,
        ?InstalledMetadataWriteSession $metadataSession = null,
        ?StreamInterface $verifiedUpload = null,
        ?callable $assertOwnership = null,
        ?string $calciteApproval = null,
    ): void {
        if ($type !== ProjectType::Plugin || $type->getFileExtension($server) !== '.calcite'
            || ($record['source'] ?? $installedMod['source'] ?? null) !== ProjectSourceKey::Calcite->value || $verifiedUpload !== null) {
            $this->installArchive($server, $fileRepository, $type, $record, $versionData, $primaryFile, $installedMod,
                $metadataSession, $verifiedUpload, $assertOwnership);

            return;
        }

        $document = $metadataSession?->document() ?? $this->authoritativeDocument($server, $fileRepository, $type);
        $installed = CalciteSource::installedById($document);
        $this->matchInstalledSelection($document, ProjectSourceKey::Calcite, $this->requiredString($record, 'project_id'), $installedMod);
        $calcite = app(CalciteSource::class);
        $calcite->assertKnownInventory($server, $fileRepository, $installed);
        $plan = $calcite->dependencyPlan($server, $installed, [
            'project_id' => $record['project_id'], 'id' => $versionData['id'],
        ]);
        $review = CalciteUpdateReview::forPlan($plan, $installed);
        if (($review['token'] ?? null) !== $calciteApproval) {
            throw new Exception(trans('pelican-mod-manager::strings.version.calcite_review_required'));
        }

        $staged = [];
        $folder = $this->projects->getProjectFolder($server, $fileRepository, $type);
        try {
            if (count($plan) > 1) {
                // A later download or checksum failure must not leave the
                // installed server with only the earlier dependencies changed.
                set_time_limit(WingsRemoteFilesystem::FOREGROUND_PULL_TIMEOUT_SECONDS);
                foreach ($plan as $candidate) {
                    if ($assertOwnership !== null) {
                        $assertOwnership();
                    }
                    $file = ProjectPrimaryFile::requireFromFiles($candidate['files']);
                    $filename = $this->uniqueHiddenName('pull');
                    $staged[$candidate['project_id']] = $filename;
                    $this->wings->pullForeground($fileRepository, $server, $file['url'], $folder, $filename);
                    if (!$this->wings->matchesDigest($fileRepository, $server, $folder.'/'.$filename, 'sha256', $candidate['id'], $file['size'])) {
                        throw new Exception('The downloaded Calcite bundle does not match the signed Store index.');
                    }
                }
                $calcite->assertKnownInventory($server, $fileRepository, $installed);
            }

            foreach ($plan as $candidate) {
                $id = $candidate['project_id'];
                $current = $installed[$id] ?? null;
                $candidateRecord = $id === $record['project_id'] ? $record : [
                    'source' => ProjectSourceKey::Calcite->value, 'project_id' => $id,
                    'title' => $candidate['name'], 'slug' => $id,
                ];
                $this->installArchive($server, $fileRepository, $type, $candidateRecord, $candidate,
                    ProjectPrimaryFile::requireFromFiles($candidate['files']), $current, $metadataSession,
                    assertOwnership: $assertOwnership, calciteVerified: true, stagedFilename: $staged[$id] ?? null);
                unset($staged[$id]);
            }
        } finally {
            if ($staged !== []) {
                $this->wings->deleteManyQuietly($fileRepository, $server, $folder, array_values($staged));
            }
        }
    }

    private function installArchive(
        Server $server,
        DaemonFileRepository $fileRepository,
        ProjectType $type,
        array $record,
        array $versionData,
        array $primaryFile,
        ?array $installedMod = null,
        ?InstalledMetadataWriteSession $metadataSession = null,
        ?StreamInterface $verifiedUpload = null,
        ?callable $assertOwnership = null,
        bool $calciteVerified = false,
        ?string $stagedFilename = null,
    ): void {
        $startedAt = hrtime(true);
        if (!$type->usesArchiveMetadata()) {
            throw new Exception('Resource packs must use the dedicated direct URL and SHA-1 transaction.');
        }

        $source = ProjectSourceKey::tryFrom((string) ($record['source'] ?? ($installedMod['source'] ?? '')))
            ?? ProjectSourceKey::Modrinth;
        $projectId = $this->requiredString($record, 'project_id');
        $calcite = $type === ProjectType::Plugin && $type->getFileExtension($server) === '.calcite';
        if (($calcite || $source === ProjectSourceKey::Calcite) && !$calciteVerified) {
            throw new Exception('Calcite bundles require a Calcite server and the official Store.');
        }

        $newFilename = $this->safeFilename($this->requiredString($primaryFile, 'filename'));
        $oldFilename = is_array($installedMod)
            ? $this->safeFilename($this->requiredString($installedMod, 'filename'))
            : null;

        $expectedSize = $this->optionalPositiveInt($primaryFile['size'] ?? $primaryFile['filesize'] ?? null);
        $folder = $this->projects->getProjectFolder($server, $fileRepository, $type);
        $projectSlug = $this->firstRequiredString($record, ['slug', 'project_slug']);
        $projectTitle = $this->firstRequiredString($record, ['title', 'project_title']);
        $versionId = $this->requiredString($versionData, 'id');
        $versionNumber = $this->firstRequiredString($versionData, ['version_number', 'versionNumber']);
        $author = $this->optionalString($record['author'] ?? ($installedMod['author'] ?? null));
        $document = $metadataSession?->document()
            ?? $this->authoritativeDocument($server, $fileRepository, $type);

        $originalInstalledMod = $this->matchInstalledSelection($document, $source, $projectId, $installedMod);
        $this->assertFilenameAvailable($document, $source, $projectId, $newFilename);

        // All initial filename checks refer to the same directory snapshot.
        // The post-pull check still detects changes during the transfer.
        $listingBefore = $this->wings->listDirectory($fileRepository, $server, $folder);
        $destination = WingsRemoteFilesystem::findFileInListing($listingBefore, $newFilename);
        $destinationExists = $destination !== null;
        $backupOriginalFilename = $destinationExists
            ? $this->safeFilename($this->requiredString($destination, 'name'))
            : null;
        $this->assertDestinationNotOrphaned($destinationExists, $document, $newFilename, $source, $projectId, $oldFilename);
        // File ownership in metadata folds case, but Wings operates on the
        // precise listing name. A differently cased unrelated file is not
        // the destination we have authorization to replace.
        if ($backupOriginalFilename !== null && $backupOriginalFilename !== $newFilename && $backupOriginalFilename !== $oldFilename) {
            throw new Exception('Filename already exists on disk.');
        }
        if ($backupOriginalFilename === $newFilename && $oldFilename !== null
            && $oldFilename !== $newFilename && strcasecmp($oldFilename, $newFilename) === 0) {
            $oldListed = WingsRemoteFilesystem::findFileInListing($listingBefore, $oldFilename);
            if (($oldListed['name'] ?? null) === $oldFilename) {
                throw new Exception('Filename already exists on disk.');
            }
        }
        $previousWasBackedUp = $oldFilename !== null && $oldFilename === $backupOriginalFilename;

        // A deletion of a missing exact filename succeeds on Wings. If the
        // old JAR was renamed outside the manager, don't report a successful
        // update while both old and new JARs remain loadable.
        $previous = $oldFilename !== null && $backupOriginalFilename !== null
            && strcasecmp($oldFilename, $backupOriginalFilename) === 0 ? $destination : null;
        if ($oldFilename !== null && strcasecmp($oldFilename, $newFilename) !== 0) {
            $previous = WingsRemoteFilesystem::findFileInListing($listingBefore, $oldFilename);
            if ($previous !== null && ($previous['name'] ?? null) !== $oldFilename) {
                throw new Exception('The installed archive filename has changed. Rescan installed files before updating.');
            }
        }

        $recordedSignature = $originalInstalledMod['file_signature'] ?? null;
        if ($previous !== null && InstalledProjectService::listingConflictsWithRecordedSignature($previous, $recordedSignature)) {
            throw new Exception('The installed archive changed on disk. Rescan installed files before updating.');
        }

        set_time_limit(WingsRemoteFilesystem::FOREGROUND_PULL_TIMEOUT_SECONDS);

        // A bulk update should pay for one later reconciliation, not two
        // listings for every project just to advance the watcher baseline.
        $verifyFingerprint = $oldFilename === null || $metadataSession !== null ? null
            : $this->projects->captureManagedArchiveChange($server, $fileRepository, $type, $folder, $listingBefore);
        $tempFilename = $stagedFilename ?? $this->uniqueHiddenName('pull');
        $backupFilename = null;
        $activated = false;
        $activationUncertain = false;

        try {
            if ($assertOwnership !== null) {
                $assertOwnership();
            }
            $url = null;
            if ($stagedFilename !== null) {
                $stat = [];
            } elseif ($verifiedUpload !== null) {
                $this->wings->putStream($fileRepository, $server, $folder.'/'.$tempFilename, $verifiedUpload);
                $stat = [];
            } else {
                $url = $this->requiredString($primaryFile, 'url');
                for ($attempt = 0; ; $attempt++) {
                    try {
                        $stat = $this->wings->pullForeground($fileRepository, $server, $url, $folder, $tempFilename);
                        break;
                    } catch (ConnectionException|RequestException $error) {
                        // Keep the full second pull inside the existing operation lease.
                        if ($attempt > 0 || hrtime(true) - $startedAt > 60_000_000_000
                            || !WingsRemoteFilesystem::isTransientTransferFailure($error, foregroundPull: true)) {
                            throw new ProjectDownloadFailedException($url, $error);
                        }

                        // A lost response can leave the old pull writing in place.
                        // Never verify or activate that same path during a retry.
                        $this->wings->deleteQuietly($fileRepository, $server, $folder, $tempFilename);
                        $tempFilename = $this->uniqueHiddenName('pull');
                        if ($assertOwnership !== null) {
                            $assertOwnership();
                        }
                    }
                }
            }
            for ($attempt = 0; ; $attempt++) {
                try {
                    $listed = $this->assertCompletedPull(
                        $fileRepository, $server, $folder, $tempFilename, $stat, $expectedSize,
                        $oldFilename, $recordedSignature, is_string($previous['name'] ?? null) ? $previous['name'] : null,
                    );
                    if ($calcite && !$this->wings->matchesDigest(
                        $fileRepository, $server, $folder.'/'.$tempFilename, 'sha256', $versionData['id'], $primaryFile['size'],
                    )) {
                        throw new Exception('The downloaded Calcite bundle does not match the signed Store index.');
                    }
                    break;
                } catch (ConnectionException|RequestException $error) {
                    if ($url === null) {
                        throw $error;
                    }
                    if ($attempt > 0 || !WingsRemoteFilesystem::isTransientTransferFailure($error)) {
                        throw new ProjectDownloadFailedException($url, $error);
                    }
                    // Only repeat the read; Wings already completed the transfer.
                }
            }
            // A slow foreground request may outlive the job reservation.
            // Only the current worker can move a staged file into service.
            if ($assertOwnership !== null) {
                $assertOwnership();
            }
            if ($backupOriginalFilename !== null) {
                // Remember the intended backup before making the request:
                // Wings might complete the rename but lose its response.
                $backupFilename = $this->uniqueHiddenName('prev');
                $this->wings->move($fileRepository, $server, $folder, $backupOriginalFilename, $backupFilename);
                if (!$this->isListedExactly($fileRepository, $server, $folder, $backupFilename)) {
                    $backupFilename = null;

                    throw new Exception('Wings did not back up the installed archive.');
                }
            }

            try {
                $this->wings->move($fileRepository, $server, $folder, $tempFilename, $newFilename);
                $listedAfterMove = $this->wings->findListedFile($fileRepository, $server, $folder, $newFilename);
            } catch (Throwable $activationError) {
                $listedAfterMove = $this->verifyInterruptedActivation(
                    $fileRepository, $server, $folder, $tempFilename, $newFilename, $listed, (array) ($primaryFile['hashes'] ?? []),
                );
                if ($listedAfterMove === null) {
                    $activationUncertain = true;

                    $recovery = $backupFilename === null ? '' : " The previous archive backup is [$backupFilename].";

                    throw new Exception("Wings could not verify the result of archive activation. Inspect [$newFilename] before retrying.".$recovery, previous: $activationError);
                }
                if (!$listedAfterMove) {
                    throw $activationError;
                }
            }
            // Wings can return success for a rename with a missing source.
            // Never index the new version or delete the old JAR on that basis.
            if (($listedAfterMove['name'] ?? null) !== $newFilename) {
                throw new Exception('Wings did not activate the requested archive.');
            }
            $activated = true;
            // Rename can change the inode ctime; record the activated listing,
            // not the staging listing, to avoid rehashing our own update.
            $fileDetails = $this->fileDetails($listedAfterMove, $primaryFile);
            if (is_string($versionData['date_published'] ?? null)) {
                $fileDetails['date_published'] = $versionData['date_published'];
            }
            // Lets bulk updates tell whether a later build still names the
            // server's own loader (see LoaderCompatibility).
            $loaders = LoaderCompatibility::buildLoaders($versionData);
            if ($loaders !== null) {
                $fileDetails['loaders'] = $loaders;
            }

            $saved = $this->commitMetadataEntry(
                $server,
                $fileRepository,
                $projectId,
                $projectSlug,
                $projectTitle,
                $versionId,
                $versionNumber,
                $newFilename,
                $author,
                $type,
                $source,
                $metadataSession,
                $fileDetails,
            );

            if (!$saved) {
                $this->rollbackActivatedArchive(
                    $fileRepository,
                    $server,
                    $folder,
                    $newFilename,
                    $backupFilename,
                    $backupOriginalFilename,
                );
                $backupFilename = null;

                // A write whose confirmation failed may still have reached
                // Wings. Put the previous entry back too, so metadata never
                // names the new version while the old archive is on disk.
                $this->restoreInstalledMetadata($server, $fileRepository, $originalInstalledMod, $type, $metadataSession);

                throw new Exception('Failed to save mod metadata');
            }

            if ($oldFilename !== null && !$previousWasBackedUp && $oldFilename !== $newFilename) {
                try {
                    $this->wings->delete($fileRepository, $server, $folder, $oldFilename);
                } catch (Throwable $deleteException) {
                    // A failed delete of a file that is already gone must not
                    // remove the new archive: there is nothing to roll back to.
                    // If the previous file is still listed, remove the new one
                    // so the server does not load both copies.
                    $oldListed = $this->wings->findListedFile($fileRepository, $server, $folder, $oldFilename);
                    if (($oldListed['name'] ?? null) !== $oldFilename) {
                        if (function_exists('report') && app()->bound(ExceptionHandler::class)) {
                            report($deleteException);
                        }
                    } else {
                        $this->rollbackActivatedArchive(
                            $fileRepository,
                            $server,
                            $folder,
                            $newFilename,
                            $backupFilename,
                            $backupOriginalFilename,
                        );
                        $backupFilename = null;

                        $this->restoreInstalledMetadata($server, $fileRepository, $originalInstalledMod, $type, $metadataSession);

                        throw $deleteException;
                    }
                }
            }

            if ($backupFilename !== null) {
                $this->wings->deleteQuietly($fileRepository, $server, $folder, $backupFilename);
                $backupFilename = null;
            }

            $this->projects->applyFileChangeToScanResult(
                $server,
                $type,
                $newFilename,
                !$previousWasBackedUp && $oldFilename !== $newFilename ? $oldFilename : null,
                $destinationExists,
                $verifyFingerprint,
                $fileDetails['file_signature'] ?? null,
            );
        } catch (Throwable $exception) {
            $this->wings->deleteQuietly($fileRepository, $server, $folder, $tempFilename);

            if (!$activated && !$activationUncertain && $backupFilename !== null && $backupOriginalFilename !== null) {
                try {
                    $this->wings->move($fileRepository, $server, $folder, $backupFilename, $backupOriginalFilename);
                } catch (Throwable $restoreException) {
                    report($restoreException);
                }
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $stat
     * @return array<string, mixed> the listing item of the pulled file
     */
    private function assertCompletedPull(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $folder,
        string $tempFilename,
        array $stat,
        ?int $expectedSize,
        ?string $oldFilename,
        mixed $recordedSignature,
        ?string $previousName,
    ): array {
        if ($oldFilename !== null && is_array($recordedSignature)) {
            // A File Manager change can land during a long download.
            // Recheck the old file with the same directory listing required
            // to verify the staged replacement, without a second request.
            $items = $this->wings->listDirectory($fileRepository, $server, $folder);
            $previous = WingsRemoteFilesystem::findFileInListing($items, $oldFilename);
            if (($previous['name'] ?? null) !== $previousName
                || ($previous !== null && InstalledProjectService::listingConflictsWithRecordedSignature($previous, $recordedSignature))) {
                throw new Exception('The installed archive changed on disk. Rescan installed files before updating.');
            }
            $listed = WingsRemoteFilesystem::findFileInListing($items, $tempFilename);
        } else {
            $listed = $this->wings->findListedFile($fileRepository, $server, $folder, $tempFilename);
        }

        if ($listed === null) {
            throw new Exception('Pulled archive was not present after foreground completion.');
        }

        $size = $this->wings->listedFileSize($listed) ?? $this->wings->listedFileSize($stat);

        if ($size === null || $size <= 0) {
            throw new Exception('Pulled archive is empty.');
        }

        if ($expectedSize !== null && $size !== $expectedSize) {
            throw new Exception("Pulled archive size [{$size}] does not match expected size [{$expectedSize}].");
        }

        $header = $this->wings->readPrefix($fileRepository, $server, $folder, $tempFilename);
        if (!ArchiveSignature::isZip($header)) {
            throw new Exception('Pulled archive is not a valid ZIP or JAR.');
        }

        return $listed;
    }

    private function isListedExactly(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $folder,
        string $filename,
    ): bool {
        $listed = $this->wings->findListedFile($fileRepository, $server, $folder, $filename);

        return ($listed['name'] ?? null) === $filename;
    }

    /**
     * A transport failure is not proof that Wings did not rename the file.
     * Confirm the exact destination, disappearance of our unique staged file,
     * preserved listing signature and published content, only on this path.
     *
     * @param array<string, mixed> $staged
     * @param array<string, mixed> $publishedHashes
     * @return array<string, mixed>|false|null Verified destination, false if still staged, null if uncertain.
     */
    private function verifyInterruptedActivation(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $folder,
        string $tempFilename,
        string $newFilename,
        array $staged,
        array $publishedHashes,
    ): array|false|null {
        try {
            $destination = $this->wings->findListedFile($fileRepository, $server, $folder, $newFilename);
            $remainingStage = $this->wings->findListedFile($fileRepository, $server, $folder, $tempFilename);
            if ($destination === null && ($remainingStage['name'] ?? null) === $tempFilename) {
                return false;
            }

            $signature = InstalledProjectService::fileSignatureFromListing($staged);
            $destinationSignature = $destination === null ? null : InstalledProjectService::fileSignatureFromListing($destination);
            if ($remainingStage !== null || ($destination['name'] ?? null) !== $newFilename || $signature === null
                || ($destination['symlink'] ?? false) === true || ($destination['is_symlink'] ?? false) === true
                || ($destination['file'] ?? $destination['is_file'] ?? true) !== true
                || $signature['size'] !== ($destinationSignature['size'] ?? null)
                || $signature['modified_at'] !== ($destinationSignature['modified_at'] ?? null)) {
                return null;
            }

            foreach (['sha512' => 128, 'sha256' => 64, 'sha1' => 40] as $algorithm => $length) {
                $expected = $publishedHashes[$algorithm] ?? null;
                if (!is_string($expected) || strlen($expected) !== $length || !ctype_xdigit($expected)) {
                    continue;
                }

                return $this->wings->matchesDigest($fileRepository, $server, $folder.'/'.$newFilename, $algorithm, $expected, $signature['size'])
                    ? $destination
                    : null;
            }
        } catch (Throwable $verificationError) {
            if (function_exists('report') && app()->bound(ExceptionHandler::class)) {
                report($verificationError);
            }
        }

        return null;
    }

    private function rollbackActivatedArchive(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $folder,
        string $newFilename,
        ?string $backupFilename,
        ?string $backupOriginalFilename,
    ): void {
        $this->wings->deleteQuietly($fileRepository, $server, $folder, $newFilename);

        if ($backupFilename === null || $backupOriginalFilename === null) {
            return;
        }

        try {
            $this->wings->move($fileRepository, $server, $folder, $backupFilename, $backupOriginalFilename);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @param  array<string, mixed>|null  $installedMod
     */
    private function restoreInstalledMetadata(
        Server $server,
        DaemonFileRepository $fileRepository,
        ?array $installedMod,
        ProjectType $type,
        ?InstalledMetadataWriteSession $metadataSession,
    ): void {
        if ($installedMod === null) {
            return;
        }

        try {
            $saved = $metadataSession === null
                ? $this->projects->upsertInstalledMetadataEntry($server, $fileRepository, $installedMod, $type)
                : $metadataSession->upsert($installedMod);
            if (!$saved) {
                throw new Exception('Failed to restore old mod metadata during rollback');
            }
        } catch (Throwable $exception) {
            // The rollback's own error must not hide the failure that caused it.
            if (function_exists('report') && app()->bound(ExceptionHandler::class)) {
                report($exception);
            }
        }
    }

    /** @param  array<string, mixed>  $fileDetails */
    private function commitMetadataEntry(
        Server $server,
        DaemonFileRepository $fileRepository,
        string $projectId,
        string $projectSlug,
        string $projectTitle,
        string $versionId,
        string $versionNumber,
        string $filename,
        ?string $author,
        ProjectType $type,
        ProjectSourceKey $source,
        ?InstalledMetadataWriteSession $metadataSession,
        array $fileDetails = [],
    ): bool {
        $entry = [
            'source' => $source->value,
            'project_id' => $projectId,
            'project_slug' => $projectSlug,
            'project_title' => $projectTitle,
            'version_id' => $versionId,
            'version_number' => $versionNumber,
            'filename' => $filename,
            'installed_at' => gmdate('c'),
        ];

        if ($type === ProjectType::Mod) {
            $entry['managed_by'] = 'catalog';
        }
        if ($author !== null) {
            $entry['author'] = $author;
        }

        if ($metadataSession !== null) {
            return $metadataSession->upsert($entry + $fileDetails);
        }

        return $this->projects->saveModMetadata(
            $server,
            $fileRepository,
            $projectId,
            $projectSlug,
            $projectTitle,
            $versionId,
            $versionNumber,
            $filename,
            $author,
            $type,
            $source,
            $fileDetails,
        );
    }

    /**
     * The file signature scans compare against, plus the hashes the source
     * published for this file (Modrinth's sha512 drives its update checks).
     *
     * @param  array<string, mixed>  $listed
     * @param  array<string, mixed>  $primaryFile
     * @return array<string, mixed>
     */
    private function fileDetails(array $listed, array $primaryFile): array
    {
        $details = [];
        $signature = InstalledProjectService::fileSignatureFromListing($listed);

        if ($signature !== null) {
            $details['file_signature'] = $signature;
        }

        $hashes = [];
        foreach ((array) ($primaryFile['hashes'] ?? []) as $algorithm => $hash) {
            $algorithm = strtolower((string) $algorithm);

            if (in_array($algorithm, ['murmur2', 'sha512', 'sha256'], true) && is_scalar($hash) && (string) $hash !== '') {
                $hashes[$algorithm] = strtolower((string) $hash);
            }
        }

        if ($hashes !== []) {
            $details['hashes'] = $hashes;
        }

        return $details;
    }

    private function authoritativeDocument(
        Server $server,
        DaemonFileRepository $fileRepository,
        ProjectType $type,
    ): InstalledMetadataDocument {
        $result = $this->projects->getInstalledMetadataReadResult($server, $fileRepository, $type);

        if (!$result->isAuthoritative() && $result->status !== InstalledMetadataReadStatus::Missing) {
            throw new Exception('Installed metadata is unavailable.');
        }

        return $result->document;
    }

    /**
     * @param array<string, mixed>|null $expected
     * @return array<string, mixed>|null
     */
    private function matchInstalledSelection(
        InstalledMetadataDocument $document,
        ProjectSourceKey $source,
        string $projectId,
        ?array $expected,
    ): ?array {
        $current = null;
        foreach ($document->installedMods() as $record) {
            if (($record['source'] ?? null) === $source->value && ($record['project_id'] ?? null) === $projectId) {
                $current = $record;
                break;
            }
        }

        if ($current === null && $expected === null) {
            return null;
        }

        if ($current !== null && $expected !== null
            && ($expected['source'] ?? null) === $source->value
            && ($expected['project_id'] ?? null) === $projectId
            && ($expected['version_id'] ?? null) === ($current['version_id'] ?? null)
            && ($expected['filename'] ?? null) === ($current['filename'] ?? null)) {
            return $current;
        }

        // Another operation may have committed while this caller was waiting
        // for the server lease. Never retire a filename from a stale review.
        throw new Exception('Installed project changed. Refresh the page and try again.');
    }

    private function assertFilenameAvailable(
        InstalledMetadataDocument $document,
        ProjectSourceKey $source,
        string $projectId,
        string $newFilename,
    ): void {
        $owner = $document->installedModOwningFilename($newFilename);

        if ($owner === null) {
            return;
        }

        if (($owner['source'] ?? '') === $source->value && ($owner['project_id'] ?? '') === $projectId) {
            return;
        }

        throw new Exception('Filename is already used by another installed project.');
    }

    private function assertDestinationNotOrphaned(
        bool $destinationExists,
        InstalledMetadataDocument $document,
        string $newFilename,
        ProjectSourceKey $source,
        string $projectId,
        ?string $oldFilename,
    ): void {
        if (!$destinationExists) {
            return;
        }

        if ($oldFilename !== null && strtolower($oldFilename) === strtolower($newFilename)) {
            return;
        }

        $owner = $document->installedModOwningFilename($newFilename);

        if ($owner !== null && ($owner['source'] ?? '') === $source->value && ($owner['project_id'] ?? '') === $projectId) {
            return;
        }

        throw new Exception('Filename already exists on disk.');
    }

    private function uniqueHiddenName(string $kind): string
    {
        return '.mod-manager-'.$kind.'-'.bin2hex(random_bytes(8));
    }

    private function safeFilename(string $filename): string
    {
        if ($filename === '' || $filename === '.' || str_contains($filename, "\0") || str_contains($filename, '..') || str_contains($filename, '/') || str_contains($filename, '\\')) {
            throw new Exception('Invalid filename.');
        }

        return basename($filename);
    }

    /** @param array<string, mixed> $data */
    private function requiredString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        if (!is_string($value) || $value === '') {
            throw new Exception("Missing required value [{$key}].");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $keys
     */
    private function firstRequiredString(array $data, array $keys): string
    {
        foreach ($keys as $key) {
            $value = $data[$key] ?? null;

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        throw new Exception('Missing required value ['.$keys[0].'].');
    }

    private function optionalString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function optionalPositiveInt(mixed $value): ?int
    {
        if (!is_numeric($value)) {
            return null;
        }

        $size = (int) $value;

        return $size > 0 ? $size : null;
    }
}
