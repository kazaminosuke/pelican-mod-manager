<?php

namespace Kazaminosuke\ModManager\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Exception;
use Kazaminosuke\ModManager\Enums\InstalledUpdateStatus;
use Kazaminosuke\ModManager\Enums\ProjectSourceKey;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Exceptions\InstalledOperationOwnershipLostException;
use Kazaminosuke\ModManager\Sources\CalciteSource;
use Kazaminosuke\ModManager\Support\CalciteUpdateReview;
use Kazaminosuke\ModManager\Support\InstalledMetadataDocument;
use Kazaminosuke\ModManager\Support\InstalledMetadataWriteSession;
use Kazaminosuke\ModManager\Support\LatestVersionLookupResult;
use Kazaminosuke\ModManager\Support\LoaderCompatibility;
use Kazaminosuke\ModManager\Support\ProjectPrimaryFile;
use RuntimeException;
use Throwable;

final class InstalledProjectUpdateService
{
    public function __construct(
        private readonly InstalledProjectService $minecraft,
        private readonly InstalledArchiveTransaction $archives,
        private readonly VersionLookupCoordinator $versions,
    ) {}

    public function reviewBulkUpdate(Server $server, DaemonFileRepository $files, ProjectType $type): array
    {
        $document = $this->installedDocument($server, $files, $type);
        $installed = $document->installedMods();
        $versions = $this->versions->lookupInstalled($installed, $server, $type);
        $reviews = [];
        foreach ($installed as $entry) {
            $candidate = $this->latestVersionFor($entry, $versions);
            if ($candidate === null || InstalledUpdateStatus::compare($entry, $candidate) !== InstalledUpdateStatus::Available) {
                continue;
            }
            try {
                $review = self::calciteReview($server, $document, $entry, $candidate);
                if ($review !== null) {
                    $reviews[] = $review;
                }
            } catch (RuntimeException $error) {
                if (($entry['source'] ?? null) !== ProjectSourceKey::Calcite->value) {
                    throw $error;
                }
                $reviews[] = [
                    'project_id' => $entry['project_id'],
                    'title' => $entry['project_title'],
                    'current' => $entry['version_number'],
                    'target' => $candidate['version_number'],
                    'error' => $error->getMessage(),
                ];
            }
        }

        return $reviews;
    }

    /**
     * @param array<string, string> $calciteApprovals
     * @param callable(int, int): void|null $progress
     * @param (callable(): void)|null $assertOwnership
     * @return array{total: int, updated: int, failed: int, skipped: int}
     */
    public function updateAll(
        Server $server,
        DaemonFileRepository $fileRepository,
        ProjectType $type,
        ?callable $progress = null,
        ?callable $assertOwnership = null,
        array $calciteApprovals = [],
    ): array {
        if (!$type->usesArchiveMetadata()) {
            throw new Exception('Resource packs must use the dedicated direct URL and SHA-1 transaction.');
        }

        $document = $this->installedDocument($server, $fileRepository, $type);
        $installedMods = $document->installedMods();
        $total = count($installedMods);
        // Resolved once, and only if a candidate lists its loaders.
        $resolvedLoader = [];
        $loader = static function () use ($server, $type, &$resolvedLoader): ?string {
            if ($resolvedLoader === []) {
                $resolvedLoader = [$type->getLoaderSlug($server)];
            }

            return $resolvedLoader[0];
        };
        $result = $this->versions->lookupInstalled($installedMods, $server, $type);
        $updated = 0;
        $failed = 0;
        $skipped = 0;
        $metadataSession = new InstalledMetadataWriteSession(
            $document,
            fn ($document): bool => $this->minecraft->saveInstalledMetadataDocument(
                $server,
                $fileRepository,
                $document,
                $type,
            ),
        );

        foreach ($installedMods as $index => $installedMod) {
            $ownershipLost = false;
            try {
                $latestVersion = $this->latestVersionFor($installedMod, $result);

                $status = InstalledUpdateStatus::compare($installedMod, $latestVersion);
                if ($status === InstalledUpdateStatus::Failed) {
                    throw new Exception('Invalid latest version data.');
                }

                $review = $status !== InstalledUpdateStatus::Available || $latestVersion === null ? null
                    : self::calciteReview($server, $metadataSession->document(), $installedMod, $latestVersion);
                $approval = ($installedMod['source'] ?? null) === ProjectSourceKey::Calcite->value
                    ? ($calciteApprovals[$installedMod['project_id']] ?? null)
                    : null;
                if ($latestVersion === null || $status !== InstalledUpdateStatus::Available
                    || ($review['token'] ?? null) !== $approval
                    // Never trade a build that names this server's loader for
                    // one that only lists a compatible loader without review.
                    || LoaderCompatibility::lowersConfirmation($type, $loader, $installedMod, $latestVersion)) {
                    $skipped++;
                } else {
                    $this->installVersion($server, $fileRepository, $type, $installedMod, $latestVersion, $metadataSession, $assertOwnership, $approval);
                    $updated++;
                }
            } catch (InstalledOperationOwnershipLostException $exception) {
                $ownershipLost = true;
                throw $exception;
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
            } finally {
                if ($progress !== null && !$ownershipLost) {
                    $progress($index + 1, $total);
                }
            }
        }

        // Each archive transaction has already applied its file change to
        // the cached scan result, so a bulk update needs no folder rescan.
        return [
            'total' => $total,
            'updated' => $updated,
            'failed' => $failed,
            'skipped' => $skipped,
        ];
    }

    public static function calciteReview(Server $server, InstalledMetadataDocument $document, ?array $installed, array $candidate): ?array
    {
        if (!array_key_exists('calcite_dependencies', $candidate)) {
            return CalciteUpdateReview::forVersion($installed, $candidate);
        }
        $byId = CalciteSource::installedById($document);

        return CalciteUpdateReview::forPlan(app(CalciteSource::class)->dependencyPlan($server, $byId, $candidate), $byId);
    }

    private function installedDocument(Server $server, DaemonFileRepository $files, ProjectType $type): InstalledMetadataDocument
    {
        $metadata = $this->minecraft->getInstalledMetadataReadResult($server, $files, $type);
        if (!$metadata->isAuthoritative()) {
            throw new Exception('Installed metadata is unavailable.');
        }

        return $metadata->document;
    }

    /**
     * @param array<string, mixed> $installedMod
     * @return array<string, mixed>|null
     */
    private function latestVersionFor(array $installedMod, LatestVersionLookupResult $result): ?array
    {
        $projectId = $installedMod['project_id'] ?? null;
        $source = $installedMod['source'] ?? ProjectSourceKey::Modrinth->value;

        if (!is_string($projectId) || $projectId === '' || !is_string($source)) {
            throw new Exception('Installed metadata is missing its project identity.');
        }

        $key = "{$source}:{$projectId}";

        if (isset($result->failures()[$key])) {
            throw new Exception("Latest version lookup failed for [{$key}].");
        }

        return $result->version($key);
    }

    /**
     * @param array<string, mixed> $installedMod
     * @param array<string, mixed> $version
     * @param (callable(): void)|null $assertOwnership
     */
    private function installVersion(
        Server $server,
        DaemonFileRepository $fileRepository,
        ProjectType $type,
        array $installedMod,
        array $version,
        InstalledMetadataWriteSession $metadataSession,
        ?callable $assertOwnership,
        ?string $calciteApproval,
    ): void {
        $primaryFile = ProjectPrimaryFile::requireFromFiles($version['files'] ?? null);

        $this->archives->installOrUpdate(
            $server,
            $fileRepository,
            $type,
            $installedMod,
            $version,
            $primaryFile,
            $installedMod,
            $metadataSession,
            assertOwnership: $assertOwnership,
            calciteApproval: $calciteApproval,
        );
    }
}
