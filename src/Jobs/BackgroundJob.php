<?php

namespace Kazaminosuke\ModManager\Jobs;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Closure;
use Illuminate\Container\Container;
use InvalidArgumentException;
use Kazaminosuke\ModManager\Services\ServerJarDetector;
use Kazaminosuke\ModManager\Support\CacheProfile;
use Kazaminosuke\ModManager\Support\SourceFetchSpec;
use RuntimeException;
use Throwable;

/**
 * Runs one background operation inside Pelican's short-lived
 * `schedule:run` process.
 *
 * Payloads are JSON (see PluginBackgroundRunner), never PHP-serialized
 * Plugin class instances. Laravel's queue worker therefore never has to
 * unserialize Kazaminosuke\ModManager\Jobs\* and cannot keep a stale copy
 * of those classes in memory across Plugin updates.
 */
final class BackgroundJob
{
    public const SCAN = 'scan';

    public const BULK_UPDATE = 'bulk_update';

    public const MODPACK = 'modpack_install';

    public const RESET_METADATA = 'reset_metadata';

    public const WARM_SEARCH = 'warm_search';

    public const WARM_PROJECT_METADATA = 'warm_project_metadata';

    public const REVALIDATE = 'revalidate';

    public const IDENTIFY_SERVER_JAR = 'identify_server_jar';

    /**
     * Run one job. A non-null return value asks the queue to start the same
     * job again after that many seconds without counting a failed attempt.
     *
     * Jobs that own an installed-file operation lease (scan, bulk update,
     * metadata reset) are terminal on an exception: failed() records the
     * outcome and releases the lease, so a queue-level retry could never do
     * any work. Idempotent cache jobs still rethrow and use queue retries.
     *
     * @param  array<string, mixed>  $payload
     * @param  (Closure(): bool)|null  $heartbeat
     */
    public static function execute(string $type, array $payload, ?int $claimEpoch = null, ?Closure $heartbeat = null): ?int
    {
        unset($payload['_unique_key']);

        if ($type === self::SCAN) {
            return self::executeScan($payload, $claimEpoch, $heartbeat);
        }

        if ($type === self::MODPACK) {
            return self::executeModpack($payload, $claimEpoch, $heartbeat);
        }

        match ($type) {
            self::BULK_UPDATE => self::executeBulkUpdate($payload, $claimEpoch, $heartbeat),
            self::RESET_METADATA => self::executeResetMetadata($payload, $claimEpoch, $heartbeat),
            self::WARM_SEARCH => self::executeWarmSearch($payload),
            self::WARM_PROJECT_METADATA => self::executeWarmProjectMetadata($payload),
            self::REVALIDATE => self::executeRevalidate($payload),
            self::IDENTIFY_SERVER_JAR => self::executeIdentifyServerJar($payload),
            default => throw new InvalidArgumentException("Unknown Mod Manager background job [{$type}]."),
        };

        return null;
    }

    /**
     * Give up on a job whose earlier attempts never finished, such as a
     * worker process that was killed or ran out of memory mid-job.
     *
     * Jobs that hold an installed-file operation lease record a terminal
     * failure and release it, so the server is not left showing a running
     * operation that blocks every later install, update or scan. Cache jobs
     * have nothing to clean up.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function abandon(string $type, array $payload, int $claimEpoch): void
    {
        unset($payload['_unique_key']);
        $reason = new RuntimeException("Mod Manager background job [{$type}] stopped without finishing.");

        try {
            $job = match ($type) {
                self::SCAN => self::scanJob($payload, $claimEpoch, null),
                self::BULK_UPDATE => self::bulkUpdateJob($payload, $claimEpoch, null),
                self::MODPACK => self::modpackJob($payload, $claimEpoch, null),
                self::RESET_METADATA => self::resetMetadataJob($payload, $claimEpoch, null),
                default => null,
            };

            $job?->failed($reason);
        } catch (Throwable $exception) {
            self::reportQuietly($exception);
        }
    }

    /** @param  array<string, mixed>  $payload */
    private static function scanJob(array $payload, ?int $claimEpoch, ?Closure $heartbeat): ScanInstalledProjects
    {
        $dispatchToken = self::optionalString($payload, 'dispatch_token');
        $leaseToken = self::optionalString($payload, 'lease_token');

        if ($dispatchToken === null && $leaseToken === null) {
            throw new InvalidArgumentException('Background job payload missing [dispatch_token].');
        }

        return new ScanInstalledProjects(
            serverId: self::int($payload, 'server_id'),
            projectType: self::string($payload, 'project_type'),
            leaseToken: $leaseToken,
            force: (bool) ($payload['force'] ?? false),
            actorUserId: isset($payload['actor_user_id']) ? (int) $payload['actor_user_id'] : null,
            dispatchToken: $dispatchToken,
            claimEpoch: $claimEpoch,
            heartbeat: $heartbeat,
        );
    }

    /** @param  array<string, mixed>  $payload */
    private static function bulkUpdateJob(array $payload, ?int $claimEpoch, ?Closure $heartbeat): BulkUpdateInstalledProjects
    {
        return new BulkUpdateInstalledProjects(
            serverId: self::int($payload, 'server_id'),
            projectType: self::string($payload, 'project_type'),
            leaseToken: self::string($payload, 'lease_token'),
            claimEpoch: $claimEpoch,
            heartbeat: $heartbeat,
            calciteApprovals: (array) ($payload['calcite_approvals'] ?? []),
        );
    }

    /** @param  array<string, mixed>  $payload */
    private static function modpackJob(array $payload, ?int $claimEpoch, ?Closure $heartbeat): InstallModpack
    {
        return new InstallModpack(
            serverId: self::int($payload, 'server_id'),
            projectType: self::string($payload, 'project_type'),
            source: self::string($payload, 'source'),
            projectId: self::string($payload, 'project_id'),
            leaseToken: self::string($payload, 'lease_token'),
            versionId: self::optionalString($payload, 'version_id') ?? '',
            legacyCreation: (($payload['requires_preparation'] ?? false) === true
                || (int) ($payload['defer_until'] ?? 0) > 0) && !isset($payload['selection']['manual_token']),
            selection: is_array($payload['selection'] ?? null) ? $payload['selection'] : null,
            claimEpoch: $claimEpoch,
            heartbeat: $heartbeat,
        );
    }

    /** @param  array<string, mixed>  $payload */
    private static function resetMetadataJob(array $payload, ?int $claimEpoch, ?Closure $heartbeat): ResetInstalledMetadata
    {
        $projectTypes = $payload['project_types'] ?? [];
        $leaseTokens = $payload['lease_tokens'] ?? [];

        if (!is_array($projectTypes) || !is_array($leaseTokens)) {
            throw new InvalidArgumentException('Reset metadata payload is invalid.');
        }

        return new ResetInstalledMetadata(
            serverId: self::int($payload, 'server_id'),
            projectTypes: array_values(array_map(strval(...), $projectTypes)),
            leaseTokens: array_map(strval(...), $leaseTokens),
            actorUserId: self::int($payload, 'actor_user_id'),
            claimEpoch: $claimEpoch,
            heartbeat: $heartbeat,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  (Closure(): bool)|null  $heartbeat
     */
    private static function executeScan(array $payload, ?int $claimEpoch = null, ?Closure $heartbeat = null): ?int
    {
        $job = self::scanJob($payload, $claimEpoch, $heartbeat);

        try {
            Container::getInstance()->call([$job, 'handle']);
        } catch (Throwable $exception) {
            self::reportQuietly($exception);
            $job->failed($exception);

            return null;
        }

        return $job->releaseAfterSeconds();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  (Closure(): bool)|null  $heartbeat
     */
    private static function executeBulkUpdate(array $payload, ?int $claimEpoch = null, ?Closure $heartbeat = null): void
    {
        $job = self::bulkUpdateJob($payload, $claimEpoch, $heartbeat);

        try {
            Container::getInstance()->call([$job, 'handle']);
        } catch (Throwable $exception) {
            self::reportQuietly($exception);
            $job->failed($exception);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  (Closure(): bool)|null  $heartbeat
     */
    private static function executeModpack(array $payload, ?int $claimEpoch = null, ?Closure $heartbeat = null): ?int
    {
        $job = self::modpackJob($payload, $claimEpoch, $heartbeat);

        try {
            return Container::getInstance()->call([$job, 'handle']);
        } catch (Throwable $exception) {
            self::reportQuietly($exception);
            $job->failed($exception);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function executeResetMetadata(array $payload, ?int $claimEpoch = null, ?Closure $heartbeat = null): void
    {
        $job = self::resetMetadataJob($payload, $claimEpoch, $heartbeat);

        try {
            Container::getInstance()->call([$job, 'handle']);
        } catch (Throwable $exception) {
            self::reportQuietly($exception);
            $job->failed($exception);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function executeWarmSearch(array $payload): void
    {
        $job = new WarmCatalogSearch(
            serverId: self::int($payload, 'server_id'),
            sourceKey: self::string($payload, 'source_key'),
            projectType: self::string($payload, 'project_type'),
            page: self::int($payload, 'page'),
            loader: self::string($payload, 'loader'),
            mcVersion: self::string($payload, 'mc_version'),
            sort: isset($payload['sort']) ? (string) $payload['sort'] : 'downloads',
            usesCompatibilityOverride: (bool) ($payload['uses_compatibility_override'] ?? false),
        );

        Container::getInstance()->call([$job, 'handle']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    /** @param array<string, mixed> $payload */
    private static function executeIdentifyServerJar(array $payload): void
    {
        $server = Server::query()->find(self::int($payload, 'server_id'));
        if ($server === null) {
            return;
        }

        $container = Container::getInstance();
        $container->make(ServerJarDetector::class)->refresh($server, $container->make(DaemonFileRepository::class));
    }

    private static function executeWarmProjectMetadata(array $payload): void
    {
        $projectIds = $payload['project_ids'] ?? [];

        if (!is_array($projectIds)) {
            throw new InvalidArgumentException('Warm project metadata payload is invalid.');
        }

        $job = new WarmProjectMetadata(
            self::string($payload, 'source_key'),
            array_values(array_map(strval(...), $projectIds)),
        );

        Container::getInstance()->call([$job, 'handle']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function executeRevalidate(array $payload): void
    {
        $arguments = $payload['arguments'] ?? [];

        if (!is_array($arguments)) {
            throw new InvalidArgumentException('Revalidate payload is invalid.');
        }

        $profile = CacheProfile::tryFrom(self::string($payload, 'profile'));

        if ($profile === null) {
            throw new InvalidArgumentException('Revalidate payload has an unknown cache profile.');
        }

        $job = new RevalidateSourceCache(
            new SourceFetchSpec(
                self::string($payload, 'source_key'),
                self::string($payload, 'operation'),
                $arguments,
            ),
            $profile,
        );

        Container::getInstance()->call([$job, 'handle']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function optionalString(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function reportQuietly(Throwable $exception): void
    {
        try {
            report($exception);
        } catch (Throwable) {
            // Unit tests and a missing log binding must not hide the outcome.
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function string(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;

        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException("Background job payload missing [{$key}].");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function int(array $payload, string $key): int
    {
        $value = $payload[$key] ?? null;

        if (!is_int($value) && !is_numeric($value)) {
            throw new InvalidArgumentException("Background job payload missing [{$key}].");
        }

        return (int) $value;
    }
}
