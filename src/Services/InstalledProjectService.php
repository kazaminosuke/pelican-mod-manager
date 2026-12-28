<?php

namespace Kazaminosuke\ModManager\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Closure;
use Exception;
use GuzzleHttp\Promise\Utils as PromiseUtils;
use GuzzleHttp\Utils as HttpUtils;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Http\Client\Promises\LazyPromise;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response as HttpClientResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Kazaminosuke\ModManager\Contracts\ArchiveMetadataIdentificationInterface;
use Kazaminosuke\ModManager\Contracts\ProjectSourceInterface;
use Kazaminosuke\ModManager\Contracts\SourceFetchAuthoritativeInterface;
use Kazaminosuke\ModManager\Enums\MinecraftLoader;
use Kazaminosuke\ModManager\Enums\ProjectSourceKey;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Exceptions\PartialSourceFetchException;
use Kazaminosuke\ModManager\Repositories\InstalledMetadataRepository;
use Kazaminosuke\ModManager\Sources\ModrinthSource;
use Kazaminosuke\ModManager\Sources\SpigotSource;
use Kazaminosuke\ModManager\Support\BukkitPluginDescriptor;
use Kazaminosuke\ModManager\Support\CurseForgeFingerprint;
use Kazaminosuke\ModManager\Support\InstalledMetadataDocument;
use Kazaminosuke\ModManager\Support\InstalledMetadataReadResult;
use Kazaminosuke\ModManager\Support\InstalledMetadataReadStatus;
use Kazaminosuke\ModManager\Support\InstalledScanResult;
use Kazaminosuke\ModManager\Support\LoaderCompatibility;
use Kazaminosuke\ModManager\Support\MinecraftVersionResolver;
use Kazaminosuke\ModManager\Support\ProjectSourceRegistry;
use Kazaminosuke\ModManager\Support\ServerProperties;
use Kazaminosuke\ModManager\Support\WingsRemoteFilesystem;
use ReflectionMethod;
use Throwable;

class InstalledProjectService
{
    /**
     * Retention of the last scan result. Freshness is tracked separately by
     * InstalledScanResult::FRESH_SECONDS; an older result stays displayable
     * while a background scan revalidates it.
     */
    private const HASH_SCAN_CACHE_DAYS = 7;

    /** Recheck an unchanged unknown file against upstream sources this often. */
    private const UNRESOLVED_RECHECK_SECONDS = 86400;

    /** Failures after which the saved metadata still matches the directory. */
    private const PARTIAL_SCAN_FAILURES = [
        'hash_computation_partial_failure',
        'hash_lookup_partial_failure',
    ];

    private const HASH_SCAN_LOCK_SECONDS = 180;

    private const ARCHIVE_IDENTIFICATION_MAX_FILES = 20;

    /** Bound concurrent Wings file downloads during cold-cache hashing. */
    private const WINGS_DOWNLOAD_CONCURRENCY = 4;

    /** Minimum seconds between periodic scan heartbeats. */
    private const HEARTBEAT_INTERVAL_SECONDS = 5.0;

    public function __construct(
        protected ProjectSourceRegistry $sourceRegistry,
        protected InstalledMetadataRepository $metadataRepository,
    ) {}

    /** @var array<int, array<string, string>|null> */
    protected array $serverPropertiesCache = [];

    protected int $hashScanWingsGetCount = 0;

    protected bool $debugTimingEnabled = false;

    /** @param array<string, mixed> $context */
    protected function logModManagerTiming(string $stage, float $startedAt, array $context = []): void
    {
        if (!$this->debugTimingEnabled) {
            return;
        }

        $requestId = request()->attributes->get('mmr_timing_request_id');
        $requestStartedAt = request()->attributes->get('mmr_timing_started_at');

        if (!is_string($requestId) || !is_float($requestStartedAt)) {
            return;
        }

        $finishedAt = microtime(true);

        Log::info('Mod manager timing', array_merge($context, [
            'stage' => $stage,
            'request_id' => $requestId,
            'started_after_ms' => (int) round(($startedAt - $requestStartedAt) * 1000),
            'finished_after_ms' => (int) round(($finishedAt - $requestStartedAt) * 1000),
            'duration_ms' => (int) round(($finishedAt - $startedAt) * 1000),
        ]));
    }

    public function clearRuntimeCaches(): void
    {
        $this->serverPropertiesCache = [];
        $this->hashScanWingsGetCount = 0;
        $this->debugTimingEnabled = false;
    }

    public function getMinecraftVersion(Server $server): ?string
    {
        return MinecraftVersionResolver::resolve($server);
    }

    /**
     * Return the cached scan while it is fresh, otherwise reconcile the
     * directory with the metadata document. Reconciling is incremental: a
     * file whose size and modification time match its recorded signature is
     * neither downloaded nor looked up again, so an unchanged folder costs one
     * Wings directory listing and one metadata read.
     *
     * `$force` (an explicit rescan) ignores a fresh cache and re-identifies
     * unknown files that were checked recently. A queued directory change
     * uses only $revalidate: bypass freshness, but keep unknown-file cooldowns.
     *
     * @param  (Closure(int, int): void)|null  $onProgress
     * @param  (Closure(): bool)|null  $heartbeat
     */
    public function scanAndImportModsResult(
        Server $server,
        DaemonFileRepository $fileRepository,
        ?ProjectType $type = null,
        bool $force = false,
        ?Closure $onProgress = null,
        ?Closure $heartbeat = null,
        bool $revalidate = false,
    ): InstalledScanResult {
        set_time_limit(240);

        $this->debugTimingEnabled = (bool) config('pelican-mod-manager.debug_timing', false);
        $startedAt = $this->debugTimingEnabled ? microtime(true) : 0.0;
        $resolvedType = $type ?? ProjectType::fromServer($server);

        if ($resolvedType === null) {
            return InstalledScanResult::failed('unsupported_project_type');
        }

        $this->assertArchiveMetadataType($resolvedType);
        $cacheKey = $this->getHashScanCacheKey($server, $resolvedType);
        $mayReuseResult = !$force && !$revalidate;
        $cachedResult = $mayReuseResult ? InstalledScanResult::fromCache(Cache::get($cacheKey)) : null;
        $scanExecuted = false;
        $this->hashScanWingsGetCount = 0;

        if ($cachedResult?->isFresh()) {
            $result = $cachedResult;
        } else {
            $lock = Cache::lock($cacheKey.':lock', self::HASH_SCAN_LOCK_SECONDS);

            if (!$lock->get()) {
                $result = InstalledScanResult::failed('scan_in_progress');
            } else {
                try {
                    $cachedAfterLock = $mayReuseResult ? InstalledScanResult::fromCache(Cache::get($cacheKey)) : null;

                    if ($cachedAfterLock?->isFresh()) {
                        $result = $cachedAfterLock;
                    } else {
                        $scanExecuted = true;
                        $result = $this->performScan(
                            $server,
                            $fileRepository,
                            $resolvedType,
                            $force,
                            $onProgress,
                            $heartbeat,
                        );
                        // The job checks ownership before publishing its
                        // terminal state, but this result is a separate
                        // cache write. A slow metadata read/write can lose
                        // the reservation after the scan's last heartbeat.
                        if ($result->failure !== 'scan_ownership_lost' && $heartbeat !== null && !$heartbeat()) {
                            $result = InstalledScanResult::failed('scan_ownership_lost');
                        }
                        $this->rememberScanResult($cacheKey, $result);
                    }
                } finally {
                    $lock->release();
                }
            }
        }

        if ($this->debugTimingEnabled) {
            $this->logModManagerTiming('installed_scan', $startedAt, [
                'cache_key' => $cacheKey,
                'cache_hit' => $result->cacheHit,
                'scan_executed' => $scanExecuted,
                'successful' => $result->successful,
                'failure' => $result->failure,
                'wings_get_count' => $this->hashScanWingsGetCount,
                'disk_file_count' => $result->diskFileCount,
                'unknown_files_count' => count($result->unknownFiles),
            ]);
        }

        return $result;
    }

    /**
     * A normal empty folder is a successful, authoritative result. A scan
     * that saved metadata but could not identify every file (an upstream
     * outage) still describes the directory correctly, so it is kept as a
     * stale result: the page keeps showing it and retries in the background
     * instead of queueing a visible scan on every render. Transport errors
     * and malformed Wings responses never replace the cached result.
     */
    protected function rememberScanResult(string $cacheKey, InstalledScanResult $result): void
    {
        $cacheable = match (true) {
            $result->successful => $result,
            in_array($result->failure, self::PARTIAL_SCAN_FAILURES, true) => InstalledScanResult::success(
                $result->unknownFiles,
                $result->diskFileCount,
                directoryFingerprint: $result->directoryFingerprint,
            )->asStale(),
            default => null,
        };

        if ($cacheable !== null) {
            Cache::put($cacheKey, $cacheable->toCachePayload(), now()->addDays(self::HASH_SCAN_CACHE_DAYS));
        }
    }

    /**
     * Capture the pre-mutation listing only when a fresh, already reconciled
     * disk baseline exists. The returned verifier may advance that baseline
     * only after the transaction commits the file and its metadata.
     *
     * @param  array<array-key, mixed>|null  $listingBefore
     * @return (Closure(InstalledScanResult, ?string, ?string, array{size: int, modified_at: string, changed_at?: string}|null): ?string)|null
     */
    public function captureManagedArchiveChange(
        Server $server,
        DaemonFileRepository $files,
        ProjectType $type,
        string $folder,
        ?array $listingBefore = null,
    ): ?Closure {
        try {
            $cached = InstalledScanResult::fromCache(Cache::get($this->getHashScanCacheKey($server, $type)));
            if ($cached?->directoryFingerprint === null || !$cached->isFresh()) {
                return null;
            }

            $before = $this->archiveListing($listingBefore ?? $files->setServer($server)->getDirectory($folder), $type, $server);
            if ($before === null || count($before) !== $cached->diskFileCount
                || $cached->directoryFingerprint !== $this->directoryFingerprint($folder, $before)) {
                return null;
            }

            return function (InstalledScanResult $current, ?string $added, ?string $removed, ?array $signature) use ($server, $files, $type, $folder, $cached, $before): ?string {
                if (!$current->isFresh() || $current->directoryFingerprint !== $cached->directoryFingerprint
                    || $current->checkedAt !== $cached->checkedAt) {
                    return null;
                }

                $after = $this->archiveListing($files->setServer($server)->getDirectory($folder), $type, $server);
                $addedKey = $added === null ? null : strtolower($added);
                $removedKey = $removed === null ? null : strtolower($removed);
                if ($after === null || ($addedKey === null && $removedKey === null)
                    || ($addedKey !== null && ($signature === null || ($after[$addedKey]['filename'] ?? null) !== $added
                        || ($after[$addedKey]['file_signature'] ?? null) !== $signature))
                    || ($removedKey !== null && (($before[$removedKey]['filename'] ?? null) !== $removed
                        || $before[$removedKey]['file_signature'] === null || isset($after[$removedKey])))) {
                    return null;
                }

                $touched = [];
                if ($addedKey !== null) {
                    $touched[$addedKey] = true;
                }
                if ($removedKey !== null) {
                    $touched[$removedKey] = true;
                }
                $untouchedBefore = array_diff_key($before, $touched);
                $untouchedAfter = array_diff_key($after, $touched);
                foreach ($untouchedBefore as $unchanged) {
                    // A listing without a full signature does not prove an
                    // untouched archive was unchanged.
                    if ($unchanged['file_signature'] === null) {
                        return null;
                    }
                }

                return $this->directoryFingerprint($folder, $untouchedBefore) === $this->directoryFingerprint($folder, $untouchedAfter)
                    ? $this->directoryFingerprint($folder, $after)
                    : null;
            };
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * Reflect one managed install, update, or removal in the cached scan
     * result instead of discarding it and rescanning the whole folder.
     * Callers hold the installed-file operation lease, so no scan can write
     * a result concurrently. Without a cached result there is nothing to
     * patch; the next page load queues a scan as usual.
     *
     * @param (Closure(InstalledScanResult, ?string, ?string, array{size: int, modified_at: string, changed_at?: string}|null): ?string)|null $verifyFingerprint
     * @param array{size: int, modified_at: string, changed_at?: string}|null $committedSignature
     */
    public function applyFileChangeToScanResult(
        Server $server,
        ProjectType $type,
        ?string $addedFilename,
        ?string $removedFilename,
        bool $addedExisted = false,
        ?Closure $verifyFingerprint = null,
        ?array $committedSignature = null,
    ): void {
        $cacheKey = $this->getHashScanCacheKey($server, $type);
        try {
            $cached = InstalledScanResult::fromCache(Cache::get($cacheKey));
            if ($cached === null) {
                return;
            }

            $verifiedFingerprint = null;
            if ($verifyFingerprint !== null) {
                try {
                    $verifiedFingerprint = $verifyFingerprint($cached, $addedFilename, $removedFilename, $committedSignature);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }

            if (Cache::put(
                $cacheKey,
                $cached->withFileChange($addedFilename, $removedFilename, $addedExisted, $verifiedFingerprint)->toCachePayload(),
                now()->addDays(self::HASH_SCAN_CACHE_DAYS),
            )) {
                return;
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        // A scan snapshot is expendable. Do not report the completed Wings
        // mutation as failed, and invalidate the stale entry if possible.
        try {
            Cache::forget($cacheKey);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The `{size, modified_at}` signature scans compare with, from one Wings
     * directory-listing item.
     *
     * @param  array<string, mixed>  $item
     * @return array{size: int, modified_at: string, changed_at?: string}|null
     */
    public static function fileSignatureFromListing(array $item): ?array
    {
        $observed = self::listingObservation($item);

        return $observed['size'] !== null && $observed['modified_at'] !== null
            ? $observed
            : null;
    }

    /**
     * A known conflicting field proves a replacement; a missing timestamp
     * from older Wings alone does not prove a change.
     *
     * @param array<string, mixed> $item
     */
    public static function listingConflictsWithRecordedSignature(array $item, mixed $recorded): bool
    {
        if (!is_array($recorded)) {
            return false;
        }

        foreach (self::listingObservation($item) as $field => $observed) {
            if ($observed !== null && isset($recorded[$field]) && $recorded[$field] !== $observed) {
                return true;
            }
        }

        return false;
    }

    /**
     * A partial observation is insufficient to reuse hashes, but sufficient
     * to notice a change to the one field the listing actually supplied.
     *
     * @param  array<string, mixed>  $item
     * @return array{size: int|null, modified_at: string|null, changed_at?: string}
     */
    private static function listingObservation(array $item): array
    {
        $size = $item['size'] ?? null;
        $modified = $item['modified'] ?? $item['modified_at'] ?? null;
        // Wings/Linux calls inode change time "created" in its listing JSON.
        $changed = $item['created'] ?? $item['created_at'] ?? null;

        return [
            'size' => is_numeric($size) && (int) $size >= 0 ? (int) $size : null,
            'modified_at' => (is_string($modified) || is_numeric($modified)) && $modified !== '' ? (string) $modified : null,
            ...((is_string($changed) || is_numeric($changed)) && $changed !== '' ? ['changed_at' => (string) $changed] : []),
        ];
    }

    public function getHashScanCacheKey(Server $server, ?ProjectType $type = null): string
    {
        $resolvedType = $type ?? ProjectType::fromServer($server);

        if ($resolvedType !== null) {
            $this->assertArchiveMetadataType($resolvedType);
        }

        $typeKey = $resolvedType instanceof ProjectType ? $resolvedType->value : 'unknown';

        return "installed_scan:v2:{$server->id}:{$typeKey}";
    }

    /**
     * Deletes this server's current installed-mods metadata file and clears
     * the caches that would otherwise keep serving stale results
     * afterwards: the hydration display cache and the
     * scanAndImportModsResult() cache. Without clearing the latter, the next
     * "Installed" tab load would silently reuse a cached pre-deletion scan
     * result instead of noticing every file is now unknown again, which is
     * exactly what was observed when this file was deleted by hand.
     *
     * Deleting the metadata file does not, by itself, cause anything to be
     * re-scanned. The settings reset workflow owns the long operation lease
     * and queues a fresh scan when that behavior is requested.
     *
     * @throws Exception
     */
    public function clearInstalledModsMetadata(Server $server, DaemonFileRepository $fileRepository, ?ProjectType $type = null): void
    {
        $type ??= ProjectType::fromServer($server);
        $folder = $this->resolveMetadataFolder($server, $fileRepository, $type);

        if (!$this->metadataRepository->delete($server, $fileRepository, $folder)) {
            throw new Exception('Failed to delete installed metadata.');
        }

        cache()->forget($this->getHashScanCacheKey($server, $type));
    }

    public function getProjectFolder(Server $server, DaemonFileRepository $fileRepository, ?ProjectType $type = null): string
    {
        $resolvedType = $type ?? ProjectType::fromServer($server);

        // Sponge loads its plugins from mods/, on SpongeVanilla as well.
        if ($resolvedType === ProjectType::Plugin && $resolvedType->getLoaderSlug($server) === MinecraftLoader::Sponge->value) {
            return 'mods';
        }

        if ($resolvedType !== ProjectType::Datapack) {
            return $resolvedType?->getFolder() ?? 'mods';
        }

        return $this->getDatapackWorldName($server, $fileRepository).'/datapacks';
    }

    public function getDatapackWorldName(Server $server, DaemonFileRepository $fileRepository): string
    {
        $worldName = (string) $this->getServerPropertiesValue($server, $fileRepository, 'level-name');

        // Check the decoded name, since Java can store escaped characters.
        if (preg_match('/[\x00-\x1F\x7F]/', $worldName) === 1) {
            throw new Exception('Invalid datapack world name.');
        }

        if ($worldName === '') {
            return 'world';
        }

        if ($worldName === '.'
            || $worldName === '..'
            || strpbrk($worldName, '/\\') !== false) {
            throw new Exception('Invalid datapack world name.');
        }

        return $worldName;
    }

    protected function getServerPropertiesValue(Server $server, DaemonFileRepository $fileRepository, string $key): ?string
    {
        $cacheKey = $server->getKey() ?? 'server:'.spl_object_id($server);
        if (!array_key_exists($cacheKey, $this->serverPropertiesCache)) {
            $this->serverPropertiesCache[$cacheKey] = $this->getServerProperties($server, $fileRepository);
        }

        $properties = $this->serverPropertiesCache[$cacheKey];

        return $properties ? ($properties[$key] ?? null) : null;
    }

    /** @return array<string, string>|null */
    protected function getServerProperties(Server $server, DaemonFileRepository $fileRepository): ?array
    {
        try {
            $content = $fileRepository->setServer($server)->getContent('server.properties');
        } catch (FileNotFoundException) {
            return null;
        } catch (Exception $exception) {
            throw new Exception('Unable to read the datapack world from server.properties.', previous: $exception);
        }

        if (empty($content)) {
            return null;
        }

        $properties = [];
        foreach (ServerProperties::unfoldedLines($content) as $line) {
            // Use Java Properties' plain-key separators. Reading an ordinary
            // colon/whitespace form as missing would select the wrong world.
            if (preg_match('/^[ \t\f]*(?![#!])([^\\\\=:\t\f ]+)(?:(?:[ \t\f]*[=:][ \t\f]*|[ \t\f]+)(.*))?$/D', $line, $matches) === 1) {
                $properties[$matches[1]] = $matches[2] ?? '';
            }
        }

        if (isset($properties['level-name'])) {
            $properties['level-name'] = ServerProperties::decodeValue($properties['level-name']);
        }

        return $properties;
    }

    /**
     * A read-only probe for the page. Never hash/download archives, read
     * metadata or hold a mutation lease here. The worker lists again under
     * its lease so a probe racing a write cannot commit an obsolete listing.
     */
    public function probeDirectory(Server $server, DaemonFileRepository $fileRepository, ProjectType $type): ?string
    {
        $this->assertArchiveMetadataType($type);

        try {
            $folder = $this->getProjectFolder($server, $fileRepository, $type);
            $listing = $this->readInstalledDirectory($server, $fileRepository, $folder);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        $files = $listing === null ? null : $this->archiveListing($listing, $type, $server);

        return $files === null ? null : $this->directoryFingerprint($folder, $files);
    }

    /** @return list<mixed>|null */
    private function readInstalledDirectory(Server $server, DaemonFileRepository $files, string $folder): ?array
    {
        try {
            $response = $files->setServer($server)->getHttpClient()
                ->get("/api/servers/{$server->uuid}/files/list-directory", ['directory' => $folder]);
            $response->throw();
        } catch (RequestException $error) {
            if (WingsRemoteFilesystem::isMissingDirectory($folder, $error->response)) {
                return [];
            }

            throw $error;
        }
        if ($response->status() !== 200) {
            throw new Exception('Unable to read the installed directory.');
        }

        // Panel's getDirectory() decodes both [] and {} into a PHP array.
        // Only a genuine JSON array proves the directory contents.
        $body = $response->body();
        if (!str_starts_with(ltrim($body), '[')) {
            return null;
        }

        $rows = json_decode($body, true);

        return is_array($rows) && array_is_list($rows) ? $rows : null;
    }

    /**
     * @param  array<array-key, mixed>  $directoryContents
     * @return array<string, array{filename: string, file_signature: array{size: int, modified_at: string, changed_at?: string}|null, partial_observation?: array{size: int|null, modified_at: string|null, changed_at?: string}}>|null
     */
    private function archiveListing(array $directoryContents, ProjectType $type, Server $server): ?array
    {
        if (!array_is_list($directoryContents)) {
            return null;
        }

        $extension = $type->getFileExtension($server);
        $diskFiles = [];

        foreach ($directoryContents as $item) {
            if (!is_array($item) || !is_string($item['name'] ?? null) || $item['name'] === '') {
                return null;
            }

            if (!str_ends_with(strtolower($item['name']), $extension)
                || ($item['directory'] ?? $item['is_directory'] ?? false) === true
                || ($item['symlink'] ?? $item['is_symlink'] ?? false) === true
                || ($item['file'] ?? $item['is_file'] ?? true) !== true
                || strpbrk($item['name'], "/\\\0") !== false) {
                continue;
            }

            $filename = $item['name'];
            $key = strtolower($filename);
            $signature = $this->normalizeFileSignature($item);

            // A case-insensitive filename collision is not safe to identify by
            // the persisted index. Keep the first display name, but force a
            // fresh hash by discarding its reusable signature.
            if (isset($diskFiles[$key])) {
                $diskFiles[$key]['file_signature'] = null;

                continue;
            }

            $diskFiles[$key] = [
                'filename' => $filename,
                'file_signature' => $signature,
                ...($signature === null ? ['partial_observation' => self::listingObservation($item)] : []),
            ];
        }

        return $diskFiles;
    }

    /**
     * Exclude unrelated files (especially the metadata we write ourselves)
     * and listing order. Include the actual world folder, spelling and mtime
     * so same-count replacements and case-only renames are visible.
     *
     * @param  array<string, array{filename: string, file_signature: array{size: int, modified_at: string, changed_at?: string}|null, partial_observation?: array{size: int|null, modified_at: string|null, changed_at?: string}}>  $files
     */
    private function directoryFingerprint(string $folder, array $files): string
    {
        ksort($files, SORT_STRING);

        return hash('sha256', serialize([$folder, $files]));
    }

    /**
     * @param  (Closure(int, int): void)|null  $onProgress
     * @param  (Closure(): bool)|null  $heartbeat
     */
    protected function performScan(
        Server $server,
        DaemonFileRepository $fileRepository,
        ?ProjectType $type = null,
        bool $force = false,
        ?Closure $onProgress = null,
        ?Closure $heartbeat = null,
    ): InstalledScanResult {
        set_time_limit(240);

        $type ??= ProjectType::fromServer($server);

        if (!$type) {
            return InstalledScanResult::failed('unsupported_project_type');
        }

        $this->assertArchiveMetadataType($type);

        $lastHeartbeatAt = microtime(true);
        $ownsScan = true;
        $pulseHeartbeat = static function (bool $forcePulse = false) use ($heartbeat, &$lastHeartbeatAt, &$ownsScan): bool {
            if ($heartbeat === null) {
                return true;
            }

            if (!$ownsScan) {
                return false;
            }

            $now = microtime(true);
            if (!$forcePulse && ($now - $lastHeartbeatAt) < self::HEARTBEAT_INTERVAL_SECONDS) {
                return true;
            }

            $lastHeartbeatAt = $now;

            return $ownsScan = $heartbeat();
        };

        $reportProgress = static function (int $completed, int $total) use ($onProgress): void {
            if ($onProgress !== null) {
                $onProgress(max(0, min($completed, $total)), max(0, $total));
            }
        };

        try {
            $folder = $this->getProjectFolder($server, $fileRepository, $type);
            $directoryContents = $this->readInstalledDirectory($server, $fileRepository, $folder);
        } catch (Exception $exception) {
            report($exception);

            return InstalledScanResult::failed('wings_directory_unavailable');
        }

        $diskFiles = $directoryContents === null ? null : $this->archiveListing($directoryContents, $type, $server);
        if ($diskFiles === null) {
            return InstalledScanResult::failed('wings_directory_invalid');
        }

        $directoryFingerprint = $this->directoryFingerprint($folder, $diskFiles);
        $totalDiskFiles = count($diskFiles);
        $reportProgress(0, $totalDiskFiles);

        if (!$pulseHeartbeat()) {
            return InstalledScanResult::failed('scan_ownership_lost');
        }

        $metadataResult = $this->metadataRepository->read($server, $fileRepository, $folder);

        if (in_array($metadataResult->status, [InstalledMetadataReadStatus::Invalid, InstalledMetadataReadStatus::Unavailable], true)) {
            return InstalledScanResult::failed('metadata_unavailable');
        }

        $originalDocument = $metadataResult->document;
        $installedByFilename = [];
        foreach ($originalDocument->installedMods() as $entry) {
            $filename = $entry['filename'] ?? null;

            if (is_string($filename) && $filename !== '') {
                $installedByFilename[strtolower($filename)] = $entry;
            }
        }

        $unresolvedByFilename = [];
        foreach ($originalDocument->unresolvedFiles() as $entry) {
            $filename = $entry['filename'] ?? null;

            if (is_string($filename) && $filename !== '') {
                $unresolvedByFilename[strtolower($filename)] = $entry;
            }
        }

        $scannedInstalled = [];
        $keptUnresolved = [];
        $keptUnknownFilenames = [];
        $filesToResolve = [];
        $hashesByFilename = [];
        $hashSources = $this->getHashLookupSourcesInPriorityOrder($server, $type);
        $requiredAlgorithms = ['sha512', 'sha256'];
        $computeMurmur2 = false;
        foreach ($hashSources as $hashSource) {
            if (!$hashSource->isConfigured()) {
                continue;
            }
            $algorithm = $hashSource->getHashAlgorithm();
            if ($algorithm === 'murmur2') {
                $computeMurmur2 = true;
            }
            if ($algorithm !== null && !in_array($algorithm, $requiredAlgorithms, true)) {
                $requiredAlgorithms[] = $algorithm;
            }
        }

        $reusedHashCount = 0;
        /** @var array<string, BukkitPluginDescriptor|null> $preextractedDescriptors */
        $preextractedDescriptors = [];

        foreach ($diskFiles as $key => $diskFile) {
            $existingInstalled = $installedByFilename[$key] ?? null;
            $indexed = $existingInstalled ?? ($unresolvedByFilename[$key] ?? null);
            $reusableHashes = is_array($indexed)
                ? $this->reusableHashes($indexed, $diskFile['file_signature'], $requiredAlgorithms)
                : null;

            // A tracked file whose size and mtime still match the signature
            // recorded by its install or last hash is unchanged. An install
            // records only the hashes its source publishes, so a complete
            // hash set is not required to trust the entry.
            if ($existingInstalled !== null
                && $diskFile['file_signature'] !== null
                && self::sameScanSignature($existingInstalled['file_signature'] ?? null, $diskFile['file_signature'])) {
                $existingInstalled['filename'] = $diskFile['filename'];
                $existingInstalled['file_signature'] = $diskFile['file_signature'] + $existingInstalled['file_signature'];
                $scannedInstalled[] = $existingInstalled;

                continue;
            }

            // An unchanged unknown file that every source already missed
            // recently would only repeat the same upstream lookups (and, for
            // Plugins, re-download the JAR to read plugin.yml).
            if (!$force
                && $existingInstalled === null
                && $reusableHashes !== null
                && $this->wasCheckedRecently($indexed)) {
                $indexed['filename'] = $diskFile['filename'];
                $indexed['file_signature'] = $diskFile['file_signature'] + $indexed['file_signature'];
                $keptUnresolved[] = $indexed;
                $keptUnknownFilenames[] = $diskFile['filename'];

                continue;
            }

            $filename = $diskFile['filename'];
            $filesToResolve[$filename] = $diskFile;

            if ($reusableHashes !== null) {
                $pending = $indexed['pending_plugin_descriptor'] ?? null;
                if ($type === ProjectType::Plugin && is_array($pending) && $pending !== []) {
                    $preextractedDescriptors[$filename] = BukkitPluginDescriptor::fromArray([...$pending, 'filename' => $filename]);
                }
                $hashesByFilename[$filename] = $reusableHashes;
                $reusedHashCount++;
            }
        }

        $completedProgress = count($scannedInstalled) + count($keptUnresolved);
        if ($completedProgress > 0) {
            $reportProgress($completedProgress, $totalDiskFiles);
        }

        $hashResolutionStartedAt = $this->debugTimingEnabled ? microtime(true) : 0.0;
        $hashComputationStartedAt = $hashResolutionStartedAt;
        $hashFailures = [];
        $shouldExtractDescriptors = $type === ProjectType::Plugin && $this->canIdentifyFromArchiveMetadata($server, $type);

        $filesNeedingHash = [];
        foreach ($filesToResolve as $filename => $diskFile) {
            if (!isset($hashesByFilename[$filename])) {
                $filesNeedingHash[] = $filename;
            }
        }

        if ($filesNeedingHash !== []) {
            $hashedCount = 0;
            $onFileHashed = static function () use (&$hashedCount, $completedProgress, $totalDiskFiles, $reportProgress): void {
                $hashedCount++;
                // Cap pre-persistence progress at total - 1 so the UI stays visibly
                // active while upstream lookups and metadata commit finish.
                $displayProgress = min(max(0, $totalDiskFiles - 1), $completedProgress + $hashedCount);
                $reportProgress($displayProgress, $totalDiskFiles);
            };

            $expectedSizes = [];
            foreach ($filesNeedingHash as $filename) {
                $expectedSizes[$filename] = $filesToResolve[$filename]['file_signature']['size'] ?? null;
            }

            $this->computeScanHashesBatch(
                $fileRepository,
                $server,
                $folder,
                $filesNeedingHash,
                $expectedSizes,
                $shouldExtractDescriptors,
                $computeMurmur2,
                $hashesByFilename,
                $preextractedDescriptors,
                $hashFailures,
                $onFileHashed,
                $pulseHeartbeat,
            );
        }

        if (!$pulseHeartbeat()) {
            return InstalledScanResult::failed('scan_ownership_lost');
        }

        if ($this->debugTimingEnabled) {
            $this->logModManagerTiming('hash_computation', $hashComputationStartedAt, [
                'source' => 'shared',
                'algorithms' => $requiredAlgorithms,
                'files_count' => count($filesToResolve),
                'hashed_files_count' => count($hashesByFilename) - $reusedHashCount,
                'reused_hashes_count' => $reusedHashCount,
                'wings_get_count' => $this->hashScanWingsGetCount,
                'failed_files_count' => count($hashFailures),
            ]);
        }

        $remainingFilenames = array_keys($filesToResolve);
        $matchedEntries = [];
        $lookupFailures = [];

        foreach ($hashSources as $hashSource) {
            if ($remainingFilenames === []) {
                break;
            }

            if (!$pulseHeartbeat()) {
                return InstalledScanResult::failed('scan_ownership_lost');
            }

            if (!$hashSource->isConfigured() || !$hashSource->supportsHashLookup()) {
                continue;
            }

            $algorithm = $hashSource->getHashAlgorithm();

            if ($algorithm === null) {
                continue;
            }

            $hashMap = [];
            foreach ($remainingFilenames as $filename) {
                $hash = $hashesByFilename[$filename][$algorithm] ?? null;

                if (is_string($hash) && $hash !== '') {
                    $hashMap[$filename] = $hash;
                }
            }

            if ($hashMap === []) {
                continue;
            }

            $hashLookupStartedAt = $this->debugTimingEnabled ? microtime(true) : 0.0;
            try {
                $versionsByHash = $hashSource instanceof SourceFetchAuthoritativeInterface
                    ? $hashSource->findVersionsByHashAuthoritatively($hashMap)
                    : $hashSource->findVersionsByHash($hashMap);
            } catch (PartialSourceFetchException $exception) {
                report($exception);
                $lookupFailures[] = $hashSource->getKey()->value;
                $fallback = $exception->fallback();
                $versionsByHash = is_array($fallback) ? $fallback : [];
            } catch (Exception $exception) {
                report($exception);
                $lookupFailures[] = $hashSource->getKey()->value;
                $versionsByHash = [];
            }

            if ($this->debugTimingEnabled) {
                $this->logModManagerTiming('hash_lookup', $hashLookupStartedAt, [
                    'source' => $hashSource->getKey()->value,
                    'hashes_count' => count($hashMap),
                    'matches_count' => count($versionsByHash),
                ]);
            }

            if ($versionsByHash === []) {
                continue;
            }

            $hashToFilenames = [];
            foreach ($hashMap as $filename => $hash) {
                $hashToFilenames[$hash][] = $filename;
            }

            $matchedVersions = [];
            $projectIds = [];
            foreach ($versionsByHash as $hash => $versionData) {
                if (!isset($hashToFilenames[$hash]) || !is_array($versionData) || !isset($versionData['project_id'])) {
                    continue;
                }

                foreach ($hashToFilenames[$hash] as $filename) {
                    $matchedVersions[$filename] = $versionData;
                }

                $projectIds[] = (string) $versionData['project_id'];
            }

            if ($matchedVersions === []) {
                continue;
            }

            $projectLookupStartedAt = $this->debugTimingEnabled ? microtime(true) : 0.0;
            try {
                $uniqueProjectIds = array_values(array_unique($projectIds));
                $projectsMap = $hashSource instanceof SourceFetchAuthoritativeInterface
                    ? $hashSource->getProjectsByIdsAuthoritatively($uniqueProjectIds)
                    : $hashSource->getProjectsByIds($uniqueProjectIds);
            } catch (Exception $exception) {
                report($exception);
                $projectsMap = [];
            }

            if ($this->debugTimingEnabled) {
                $this->logModManagerTiming('hash_project_lookup', $projectLookupStartedAt, [
                    'source' => $hashSource->getKey()->value,
                    'project_ids_count' => count(array_unique($projectIds)),
                    'projects_count' => count($projectsMap),
                ]);
            }

            if ($hashSource instanceof ModrinthSource) {
                $authorIds = [];
                foreach ($matchedVersions as $versionData) {
                    $pid = (string) ($versionData['project_id'] ?? '');
                    $project = $projectsMap[$pid] ?? null;
                    if (is_string($project['author'] ?? null) && $project['author'] !== '') {
                        continue;
                    }
                    if (is_string($project['team'] ?? null) && $project['team'] !== '') {
                        continue;
                    }
                    if (is_string($versionData['author_id'] ?? null) && $versionData['author_id'] !== '') {
                        $authorIds[] = $versionData['author_id'];
                    }
                }
                if (count(array_unique($authorIds)) >= 2) {
                    $hashSource->primeAuthorsByUserIds($authorIds);
                }
            }

            $projectsToPrime = [];

            foreach ($matchedVersions as $filename => $versionData) {
                if (!isset($versionData['project_id'], $versionData['id'], $versionData['version_number'])) {
                    continue;
                }

                $projectId = (string) $versionData['project_id'];
                $project = $projectsMap[$projectId] ?? null;
                $entry = [
                    'source' => $hashSource->getKey()->value,
                    'project_id' => $projectId,
                    'project_slug' => $project['slug'] ?? $projectId,
                    'project_title' => $project['title'] ?? $projectId,
                    'version_id' => (string) $versionData['id'],
                    'version_number' => (string) $versionData['version_number'],
                    'filename' => $filename,
                    'installed_at' => now()->toIso8601String(),
                    'file_signature' => $filesToResolve[$filename]['file_signature'],
                    'hashes' => $hashesByFilename[$filename],
                ];
                if (is_string($versionData['date_published'] ?? null)) {
                    $entry['date_published'] = $versionData['date_published'];
                }
                if (($loaders = LoaderCompatibility::buildLoaders($versionData)) !== null) {
                    $entry['loaders'] = $loaders;
                }
                $previous = $installedByFilename[strtolower($filename)] ?? [];
                // An external replacement at the same path may be another project.
                if (($previous['managed_by'] ?? null) === 'catalog'
                    && ($previous['source'] ?? null) === $entry['source']
                    && ($previous['project_id'] ?? null) === $projectId) {
                    $entry['managed_by'] = 'catalog';
                }

                $author = $this->resolveMatchAuthor($hashSource, $project, $versionData);

                if ($author !== null) {
                    $entry['author'] = $author;
                }

                if (is_array($project)) {
                    $primedProject = $project;
                    if (($primedProject['author'] ?? null) === null || $primedProject['author'] === '') {
                        if ($author !== null) {
                            $primedProject['author'] = $author;
                        }
                    }
                    $projectsToPrime[$projectId] = $primedProject;
                }

                $matchedEntries[$filename] = $entry;
            }

            if ($projectsToPrime !== []) {
                try {
                    $hashSource->primeProjects($projectsToPrime);
                } catch (Exception $exception) {
                    report($exception);
                }
            }

            $remainingFilenames = array_values(array_diff($remainingFilenames, array_keys($matchedEntries)));
        }

        $deferredDescriptors = [];
        $descriptorFailures = [];
        if ($type === ProjectType::Plugin && $remainingFilenames !== []) {
            if (!$pulseHeartbeat()) {
                return InstalledScanResult::failed('scan_ownership_lost');
            }

            // A manual rescan also revisits previous misses. Give the files
            // that have not had a turn yet first access to the lookup budget.
            $pending = array_filter($remainingFilenames, static fn (string $filename): bool => isset($unresolvedByFilename[strtolower($filename)]['pending_plugin_descriptor']));
            $remainingFilenames = [...$pending, ...array_diff($remainingFilenames, $pending)];
            $archiveStartedAt = $this->debugTimingEnabled ? microtime(true) : 0.0;
            $archiveHadFailure = false;
            try {
                $archiveMatches = $this->identifyRemainingFromArchiveMetadata(
                    $server,
                    $fileRepository,
                    $folder,
                    $type,
                    $remainingFilenames,
                    $filesToResolve,
                    $hashesByFilename,
                    $installedByFilename,
                    $preextractedDescriptors,
                    $archiveHadFailure,
                    $pulseHeartbeat,
                    $deferredDescriptors,
                    $descriptorFailures,
                );
            } catch (Exception $exception) {
                report($exception);
                $archiveHadFailure = true;
                $archiveMatches = [];
            }

            if ($archiveHadFailure) {
                $lookupFailures[] = ProjectSourceKey::Spigot->value;
            }

            foreach ($archiveMatches as $filename => $entry) {
                $matchedEntries[$filename] = $entry;
            }
            $remainingFilenames = array_values(array_diff($remainingFilenames, array_keys($matchedEntries)));

            if ($this->debugTimingEnabled) {
                $this->logModManagerTiming('archive_metadata_lookup', $archiveStartedAt, [
                    'source' => ProjectSourceKey::Spigot->value,
                    'remaining_files_count' => count($remainingFilenames) + count($archiveMatches),
                    'matches_count' => count($archiveMatches),
                ]);
            }
        }

        if (!$pulseHeartbeat(forcePulse: true)) {
            return InstalledScanResult::failed('scan_ownership_lost');
        }

        $spigotEntries = array_values(array_filter(
            [...array_values($matchedEntries), ...array_values($scannedInstalled)],
            static fn (mixed $entry): bool => is_array($entry) && ($entry['source'] ?? null) === ProjectSourceKey::Spigot->value,
        ));
        if ($spigotEntries !== []) {
            $spigot = $this->sourceRegistry->get(ProjectSourceKey::Spigot);
            if ($spigot instanceof SpigotSource) {
                // One read for every entry; only new or changed rows are written.
                $spigot->preloadInstalledEntries($spigotEntries);
            }
        }
        foreach ($matchedEntries as $entry) {
            $this->rememberSpigotIndex($entry);
        }
        foreach ($scannedInstalled as $entry) {
            $this->rememberSpigotIndex($entry);
        }

        $scannedInstalled = $this->upsertInstalledEntries($scannedInstalled, array_values($matchedEntries));

        $resolvedUnmatched = $this->resolveUnmatchedScanFiles(
            $remainingFilenames,
            [...$hashFailures, ...array_keys($descriptorFailures)],
            $lookupFailures,
            $filesToResolve,
            $hashesByFilename,
            $installedByFilename,
            $unresolvedByFilename,
            $deferredDescriptors,
            $descriptorFailures,
        );
        $scannedInstalled = array_merge($scannedInstalled, $resolvedUnmatched['installed']);
        $scannedUnresolved = [...$resolvedUnmatched['unresolved'], ...$keptUnresolved];
        $unknownLookup = array_fill_keys(
            array_map('strtolower', [...$remainingFilenames, ...$keptUnknownFilenames]),
            true,
        );
        $unknownFilenames = [];

        foreach ($diskFiles as $key => $diskFile) {
            if (isset($unknownLookup[$key])) {
                $unknownFilenames[] = $diskFile['filename'];
            }
        }

        $metadataPersistenceStartedAt = $this->debugTimingEnabled ? microtime(true) : 0.0;
        $saved = $this->metadataRepository->mutate(
            $server,
            $fileRepository,
            $folder,
            fn (InstalledMetadataDocument $latest): InstalledMetadataDocument => $this->rebaseScanDocument(
                $originalDocument,
                $latest,
                $scannedInstalled,
                $scannedUnresolved,
            ),
        );

        if ($this->debugTimingEnabled) {
            $this->logModManagerTiming('hash_metadata_persistence', $metadataPersistenceStartedAt, [
                'source' => 'all',
                'matched_files_count' => count($matchedEntries),
                'saved_files_count' => $saved ? count($matchedEntries) : 0,
                'writes_count' => $saved ? 1 : 0,
            ]);
        }

        $failure = !$saved
            ? 'metadata_write_failed'
            : ($hashFailures !== []
                ? 'hash_computation_partial_failure'
                : ($lookupFailures !== [] || $descriptorFailures !== [] ? 'hash_lookup_partial_failure' : null));

        if ($this->debugTimingEnabled) {
            $this->logModManagerTiming('hash_resolution', $hashResolutionStartedAt, [
                'unknown_files_count' => count($filesToResolve),
                'matched_files_count' => count($matchedEntries),
                'remaining_files_count' => count($remainingFilenames),
                'wings_get_count' => $this->hashScanWingsGetCount,
                'failure' => $failure,
            ]);
        }

        $reportProgress($totalDiskFiles, $totalDiskFiles);

        if ($failure !== null) {
            return InstalledScanResult::failed($failure, $unknownFilenames, $totalDiskFiles, $directoryFingerprint);
        }

        return InstalledScanResult::success($unknownFilenames, $totalDiskFiles, directoryFingerprint: $directoryFingerprint);
    }

    /**
     * @param array<string, mixed> $item
     * @return array{size: int, modified_at: string, changed_at?: string}|null
     */
    protected function normalizeFileSignature(array $item): ?array
    {
        return self::fileSignatureFromListing($item);
    }

    private static function sameScanSignature(mixed $previous, ?array $current): bool
    {
        if (!is_array($previous) || $current === null
            || ($previous['size'] ?? null) !== $current['size']
            || ($previous['modified_at'] ?? null) !== $current['modified_at']) {
            return false;
        }

        // Seed the new field without redownloading every existing archive.
        // A temporarily absent field on an older Wings must not erase it.
        return !isset($previous['changed_at'], $current['changed_at'])
            || $previous['changed_at'] === $current['changed_at'];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array{size: int, modified_at: string, changed_at?: string}|null  $signature
     * @param  array<int, string>  $requiredAlgorithms
     * @return array{murmur2?: string, sha512?: string, sha256?: string}|null
     */
    protected function reusableHashes(
        array $entry,
        ?array $signature,
        array $requiredAlgorithms = ['murmur2', 'sha512', 'sha256'],
    ): ?array {
        if ($signature === null || !self::sameScanSignature($entry['file_signature'] ?? null, $signature) || !is_array($entry['hashes'] ?? null)) {
            return null;
        }

        foreach ($requiredAlgorithms as $algorithm) {
            $hash = $entry['hashes'][$algorithm] ?? null;

            if (!is_string($hash) || $hash === '') {
                return null;
            }
        }

        $hashes = [];
        foreach (['murmur2', 'sha512', 'sha256'] as $algorithm) {
            $hash = $entry['hashes'][$algorithm] ?? null;

            if (is_string($hash) && $hash !== '') {
                $hashes[$algorithm] = $hash;
            }
        }

        return $hashes;
    }

    /**
     * Keep known installed entries when this scan could not authoritatively
     * identify a file. Hash/API transport failures are not the same as every
     * source confirming that the file is unknown.
     *
     * @param  array<int, string>  $remainingFilenames
     * @param  array<int, string>  $hashFailures
     * @param  array<int, string>  $lookupFailures
     * @param  array<string, array<string, mixed>>  $filesToResolve
     * @param  array<string, array{murmur2?: string, sha512?: string, sha256?: string}>  $hashesByFilename
     * @param  array<string, array<string, mixed>>  $installedByFilename
     * @param  array<string, array<string, mixed>>  $unresolvedByFilename
     * @param  array<string, array<string, mixed>>  $deferredDescriptors
     * @param  array<string, bool>  $descriptorFailures
     * @return array{installed: array<int, array<string, mixed>>, unresolved: array<int, array<string, mixed>>}
     */
    protected function resolveUnmatchedScanFiles(
        array $remainingFilenames,
        array $hashFailures,
        array $lookupFailures,
        array $filesToResolve,
        array $hashesByFilename,
        array $installedByFilename,
        array $unresolvedByFilename,
        array $deferredDescriptors = [],
        array $descriptorFailures = [],
    ): array {
        $installed = [];
        $unresolved = [];
        $providerFailed = $lookupFailures !== [];
        $hashFailureByFilename = $providerFailed ? [] : array_fill_keys($hashFailures, true);

        foreach ($remainingFilenames as $filename) {
            $key = strtolower($filename);
            $transient = $providerFailed || isset($hashFailureByFilename[$filename]);
            $existingInstalled = $installedByFilename[$key] ?? null;

            if ($transient && is_array($existingInstalled)) {
                // Never attach a replacement's signature to the old identity:
                // the next retry would incorrectly treat it as unchanged.
                $installed[] = $existingInstalled;

                continue;
            }

            $existingUnresolved = $unresolvedByFilename[$key] ?? null;

            if ($transient && is_array($existingUnresolved)) {
                if ($descriptorFailures[$filename] ?? false) {
                    // The cached hashes and freshly read descriptor described different bytes.
                    unset($existingUnresolved['hashes'], $existingUnresolved['last_checked_at'], $existingUnresolved['pending_plugin_descriptor']);
                }
                $unresolved[] = $existingUnresolved;

                continue;
            }

            $entry = [
                'filename' => $filename,
                'file_signature' => $filesToResolve[$filename]['file_signature'],
            ];

            if (isset($hashesByFilename[$filename])) {
                $entry['hashes'] = $hashesByFilename[$filename];
            }

            // Only a completed identification attempt counts as a check. A
            // file that could not be hashed or looked up is retried next scan.
            if (isset($deferredDescriptors[$filename])) {
                $entry['pending_plugin_descriptor'] = $deferredDescriptors[$filename];
            } elseif (!$transient) {
                $entry['last_checked_at'] = $this->unresolvedLastCheckedAt($existingUnresolved, $entry);
            }

            $unresolved[] = $entry;
        }

        return [
            'installed' => $installed,
            'unresolved' => $unresolved,
        ];
    }

    /**
     * Reuse last_checked_at while an unchanged unresolved file is still
     * within its recheck window, so a forced scan does not force a no-op
     * Wings PUT. A due recheck records a new timestamp; otherwise the file
     * would be looked up again on every later scan.
     *
     * @param  array<string, mixed>|null  $existing
     * @param  array<string, mixed>  $entry
     */
    protected function unresolvedLastCheckedAt(?array $existing, array $entry): string
    {
        if (is_array($existing)
            && ($existing['file_signature'] ?? null) === ($entry['file_signature'] ?? null)
            && ($existing['hashes'] ?? null) === ($entry['hashes'] ?? null)
            && $this->wasCheckedRecently($existing)) {
            return $existing['last_checked_at'];
        }

        return now()->toIso8601String();
    }

    /**
     * @param  array<string, mixed>|null  $entry
     *
     * @phpstan-assert-if-true array{last_checked_at: string} $entry
     */
    protected function wasCheckedRecently(?array $entry): bool
    {
        $checkedAt = $entry['last_checked_at'] ?? null;

        if (!is_string($checkedAt) || $checkedAt === '') {
            return false;
        }

        $timestamp = strtotime($checkedAt);

        return $timestamp !== false && time() - $timestamp < self::UNRESOLVED_RECHECK_SECONDS;
    }

    /**
     * Rebase the scan onto metadata changes made while hashing. New installs,
     * updates, and removals win over the older directory snapshot.
     *
     * @param array<int, array<string, mixed>> $scannedInstalled
     * @param array<int, array<string, mixed>> $scannedUnresolved
     */
    protected function rebaseScanDocument(
        InstalledMetadataDocument $original,
        InstalledMetadataDocument $latest,
        array $scannedInstalled,
        array $scannedUnresolved,
    ): InstalledMetadataDocument {
        $originalInstalled = $this->indexInstalledEntries($original->installedMods());
        $latestInstalled = $this->indexInstalledEntries($latest->installedMods());
        $removedInstalledIdentities = [];
        $changedInstalledEntries = [];

        foreach ($originalInstalled as $identity => $entry) {
            if (!isset($latestInstalled[$identity])) {
                $removedInstalledIdentities[$identity] = true;
            } elseif ($latestInstalled[$identity] != $entry) {
                $changedInstalledEntries[] = $latestInstalled[$identity];
            }
        }

        foreach ($latestInstalled as $identity => $entry) {
            if (!isset($originalInstalled[$identity])) {
                $changedInstalledEntries[] = $entry;
            }
        }

        if ($removedInstalledIdentities !== []) {
            $scannedInstalled = array_values(array_filter(
                $scannedInstalled,
                fn (array $candidate): bool => !isset($removedInstalledIdentities[$this->installedEntryIdentity($candidate)]),
            ));
        }

        // Apply every concurrent add/update in one linear pass. Repeated
        // upsertInstalledEntry() calls rebuilt the complete scan array for
        // each changed entry, turning the rebase into O(K x N).
        $scannedInstalled = $this->upsertInstalledEntries($scannedInstalled, $changedInstalledEntries);

        $originalUnresolved = $this->indexEntriesByFilename($original->unresolvedFiles());
        $latestUnresolved = $this->indexEntriesByFilename($latest->unresolvedFiles());
        $scannedUnresolved = $this->indexEntriesByFilename($scannedUnresolved);

        foreach ($originalUnresolved as $filename => $entry) {
            if (!isset($latestUnresolved[$filename])) {
                unset($scannedUnresolved[$filename]);
            } elseif ($latestUnresolved[$filename] != $entry) {
                $scannedUnresolved[$filename] = $latestUnresolved[$filename];
            }
        }

        foreach ($latestUnresolved as $filename => $entry) {
            if (!isset($originalUnresolved[$filename])) {
                $scannedUnresolved[$filename] = $entry;
            }
        }

        return $latest
            ->withInstalledMods(array_values($scannedInstalled))
            ->withUnresolvedFiles(array_values($scannedUnresolved));
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     * @return array<string, array<string, mixed>>
     */
    protected function indexInstalledEntries(array $entries): array
    {
        $indexed = [];

        foreach ($entries as $entry) {
            $indexed[$this->installedEntryIdentity($entry)] = $entry;
        }

        return $indexed;
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     * @return array<string, array<string, mixed>>
     */
    protected function indexEntriesByFilename(array $entries): array
    {
        $indexed = [];

        foreach ($entries as $entry) {
            $filename = strtolower((string) ($entry['filename'] ?? ''));

            if ($filename !== '') {
                $indexed[$filename] = $entry;
            }
        }

        return $indexed;
    }

    /** @param array<string, mixed> $entry */
    protected function installedEntryIdentity(array $entry): string
    {
        return ($entry['source'] ?? ProjectSourceKey::Modrinth->value).':'.($entry['project_id'] ?? '').':'.strtolower((string) ($entry['filename'] ?? ''));
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     * @param array<string, mixed> $entry
     * @return array<int, array<string, mixed>>
     */
    protected function upsertInstalledEntry(array $entries, array $entry): array
    {
        $identity = $this->installedEntryIdentity($entry);
        $filename = strtolower((string) ($entry['filename'] ?? ''));
        $entries = array_values(array_filter(
            $entries,
            fn (array $candidate): bool => $this->installedEntryIdentity($candidate) !== $identity
                && strtolower((string) ($candidate['filename'] ?? '')) !== $filename,
        ));
        $entries[] = $entry;

        return $entries;
    }

    /**
     * Add a scan batch while preserving upsertInstalledEntry()'s semantics:
     * every incoming entry removes a pre-existing identity/filename, and a
     * later incoming filename wins over an earlier one. Doing that in one
     * filter avoids repeatedly walking all prior scan results for every file.
     *
     * @param array<int, array<string, mixed>> $entries
     * @param array<int, array<string, mixed>> $incoming
     * @return array<int, array<string, mixed>>
     */
    protected function upsertInstalledEntries(array $entries, array $incoming): array
    {
        if ($incoming === []) {
            return $entries;
        }

        $removedIdentities = [];
        $removedFilenames = [];
        $winners = [];
        $winnerByIdentity = [];
        $winnerByFilename = [];

        foreach ($incoming as $position => $entry) {
            $identity = $this->installedEntryIdentity($entry);
            $filename = strtolower((string) ($entry['filename'] ?? ''));
            $removedIdentities[$identity] = true;
            $removedFilenames[$filename] = true;

            foreach ([$winnerByIdentity[$identity] ?? null, $winnerByFilename[$filename] ?? null] as $winnerPosition) {
                if ($winnerPosition === null || !isset($winners[$winnerPosition])) {
                    continue;
                }

                $winner = $winners[$winnerPosition];
                unset($winners[$winnerPosition]);

                if (($winnerByIdentity[$winner['identity']] ?? null) === $winnerPosition) {
                    unset($winnerByIdentity[$winner['identity']]);
                }
                if (($winnerByFilename[$winner['filename']] ?? null) === $winnerPosition) {
                    unset($winnerByFilename[$winner['filename']]);
                }
            }

            $winners[$position] = [
                'entry' => $entry,
                'identity' => $identity,
                'filename' => $filename,
            ];
            $winnerByIdentity[$identity] = $position;
            $winnerByFilename[$filename] = $position;
        }

        $entries = array_values(array_filter(
            $entries,
            fn (array $candidate): bool => !isset($removedIdentities[$this->installedEntryIdentity($candidate)])
                && !isset($removedFilenames[strtolower((string) ($candidate['filename'] ?? ''))]),
        ));

        foreach ($winners as $winner) {
            $entries[] = $winner['entry'];
        }

        return $entries;
    }

    /**
     * Sources to try, in priority order, when identifying unknown files by hash.
     * The registry applies the same per-server source enablement and project-type
     * rules used by catalog tabs, then this method removes sources without hash
     * lookup support. This avoids querying a disabled CurseForge source or the
     * Plugin-only Hangar source for Mod/Datapack scans.
     *
     * @return array<int, ProjectSourceInterface>
     */
    protected function getHashLookupSourcesInPriorityOrder(Server $server, ProjectType $type): array
    {
        return array_values(array_filter(
            $this->sourceRegistry->availableFor($server, $type),
            static fn (ProjectSourceInterface $source): bool => $source->supportsHashLookup(),
        ));
    }

    protected function canIdentifyFromArchiveMetadata(Server $server, ProjectType $type): bool
    {
        if ($type !== ProjectType::Plugin) {
            return false;
        }

        $source = $this->sourceRegistry->get(ProjectSourceKey::Spigot);

        return $source instanceof ArchiveMetadataIdentificationInterface
            && $source->isConfigured()
            && $source->supportsProjectType($type)
            && in_array($source, $this->sourceRegistry->availableFor($server, $type), true);
    }

    /**
     * Download and hash files needing resolution. For Plugin JARs when archive
     * metadata identification is enabled, extract plugin.yml / paper-plugin.yml
     * during the same single download so unmatched JARs are never downloaded a
     * second time from Wings.
     *
     * @param  array<int, string>  $filenames
     * @param  array<string, int|null>  $expectedSizes
     * @param  array<string, array{murmur2?: string, sha512?: string, sha256?: string}>  $hashesByFilename
     * @param  array<string, BukkitPluginDescriptor|null>  $preextractedDescriptors
     * @param  array<int, string>  $hashFailures
     * @param  Closure(): void  $onFileHashed
     * @param  Closure(bool=): bool  $pulseHeartbeat
     */
    protected function computeScanHashesBatch(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $folder,
        array $filenames,
        array $expectedSizes,
        bool $extractPluginDescriptors,
        bool $computeMurmur2,
        array &$hashesByFilename,
        array &$preextractedDescriptors,
        array &$hashFailures,
        Closure $onFileHashed,
        Closure $pulseHeartbeat,
    ): void {
        if ($this->canUseParallelWingsDownload($filenames)) {
            $this->computeScanHashesParallel(
                $fileRepository,
                $server,
                $folder,
                $filenames,
                $expectedSizes,
                $extractPluginDescriptors,
                $computeMurmur2,
                $hashesByFilename,
                $preextractedDescriptors,
                $hashFailures,
                $onFileHashed,
                $pulseHeartbeat,
            );

            return;
        }

        foreach ($filenames as $filename) {
            if (!$pulseHeartbeat()) {
                return;
            }

            $path = "{$folder}/{$filename}";
            $extractDescriptor = $extractPluginDescriptors && str_ends_with(strtolower($filename), '.jar');

            try {
                $byteCount = null;
                $descriptor = null;
                if ($this->hasCustomHashComputationOverride()) {
                    $hashes = $this->computeDaemonFileHashes($fileRepository, $server, $path);
                } elseif ($extractDescriptor) {
                    [$hashes, $descriptor] = $this->computeDaemonFileHashesAndDescriptor(
                        $fileRepository,
                        $server,
                        $path,
                        $filename,
                        $computeMurmur2,
                        $byteCount,
                    );
                } elseif (!$computeMurmur2) {
                    $hashes = $this->computeDaemonFileCryptoHashes($fileRepository, $server, $path, $byteCount);
                } else {
                    $hashes = $this->computeDaemonFileHashesWithSize($fileRepository, $server, $path, $byteCount);
                }

                $expectedSize = $expectedSizes[$filename] ?? null;
                if ($expectedSize !== null && $byteCount !== null && $byteCount !== $expectedSize) {
                    $preextractedDescriptors[$filename] = null;
                    throw new Exception("Installed file size changed during scan [{$filename}].");
                }

                $hashesByFilename[$filename] = $hashes;
                if ($extractDescriptor && !$this->hasCustomHashComputationOverride()) {
                    $preextractedDescriptors[$filename] = $descriptor;
                }
            } catch (Exception $exception) {
                report($exception);
                $hashFailures[] = $filename;
            }

            $onFileHashed();
        }
    }

    /** @param array<int, string> $filenames */
    protected function canUseParallelWingsDownload(array $filenames): bool
    {
        return count($filenames) > 1
            && !$this->hasCustomHashComputationOverride()
            && !$this->hasCustomStreamOverride();
    }

    protected function hasCustomHashComputationOverride(): bool
    {
        return (new ReflectionMethod($this, 'computeDaemonFileHashes'))->getDeclaringClass()->getName() !== self::class;
    }

    protected function hasCustomStreamOverride(): bool
    {
        return (new ReflectionMethod($this, 'openDaemonFileStream'))->getDeclaringClass()->getName() !== self::class;
    }

    /**
     * Download files from Wings in bounded parallel batches straight to local
     * temp files, then compute all hashes (and Plugin descriptors) locally
     * before unlinking each temp file.
     *
     * @param  array<int, string>  $filenames
     * @param  array<string, int|null>  $expectedSizes
     * @param  array<string, array{murmur2?: string, sha512?: string, sha256?: string}>  $hashesByFilename
     * @param  array<string, BukkitPluginDescriptor|null>  $preextractedDescriptors
     * @param  array<int, string>  $hashFailures
     * @param  Closure(): void  $onFileHashed
     * @param  Closure(bool=): bool  $pulseHeartbeat
     */
    protected function computeScanHashesParallel(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $folder,
        array $filenames,
        array $expectedSizes,
        bool $extractPluginDescriptors,
        bool $computeMurmur2,
        array &$hashesByFilename,
        array &$preextractedDescriptors,
        array &$hashFailures,
        Closure $onFileHashed,
        Closure $pulseHeartbeat,
    ): void {
        $repo = $fileRepository->setServer($server);
        $handler = HttpUtils::chooseHandler();

        foreach (array_chunk($filenames, self::WINGS_DOWNLOAD_CONCURRENCY) as $chunk) {
            if (!$pulseHeartbeat()) {
                return;
            }

            $tempPaths = [];
            $promises = [];

            foreach ($chunk as $filename) {
                $tmp = tempnam(sys_get_temp_dir(), 'pmm-scan-');
                if ($tmp === false) {
                    $hashFailures[] = $filename;
                    $onFileHashed();

                    continue;
                }

                $tempPaths[$filename] = $tmp;
                if ($this->debugTimingEnabled) {
                    $this->hashScanWingsGetCount++;
                }

                try {
                    $promise = $repo->getHttpClient()
                        ->setHandler($handler)
                        ->withOptions(['sink' => $tmp])
                        ->async()
                        ->get("/api/servers/{$server->uuid}/files/contents", ['file' => "{$folder}/{$filename}"]);
                    // Newer Laravel versions defer starting async requests
                    // until their lazy promises are built or awaited.
                    $promises[$filename] = $promise instanceof LazyPromise ? $promise->buildPromise() : $promise;
                } catch (Throwable $exception) {
                    report($exception);
                    @unlink($tmp);
                    unset($tempPaths[$filename]);
                    $hashFailures[] = $filename;
                    $onFileHashed();
                }
            }

            if ($promises === []) {
                continue;
            }

            $settled = PromiseUtils::settle($promises)->wait();

            foreach ($promises as $filename => $_promise) {
                $tmp = $tempPaths[$filename];

                try {
                    $outcome = $settled[$filename] ?? null;
                    if (!is_array($outcome) || ($outcome['state'] ?? null) !== 'fulfilled') {
                        $reason = is_array($outcome) ? ($outcome['reason'] ?? null) : null;
                        throw $reason instanceof Throwable
                            ? $reason
                            : new Exception("Wings download failed for [{$filename}].");
                    }

                    $response = $outcome['value'] ?? null;
                    if ($response instanceof Throwable) {
                        throw $response;
                    }
                    if (!$response instanceof HttpClientResponse || $response->status() !== 200) {
                        throw new Exception("Wings did not return a complete file for [{$filename}].");
                    }

                    $expectedSize = $expectedSizes[$filename] ?? null;
                    if ($expectedSize !== null && filesize($tmp) !== $expectedSize) {
                        $preextractedDescriptors[$filename] = null;
                        throw new Exception("Installed file size changed during scan [{$filename}].");
                    }
                    $hashesByFilename[$filename] = $this->computeLocalFileHashes($tmp, $computeMurmur2);

                    if ($extractPluginDescriptors && str_ends_with(strtolower($filename), '.jar')) {
                        $preextractedDescriptors[$filename] = BukkitPluginDescriptor::fromJar($tmp, $filename);
                    }
                } catch (Throwable $exception) {
                    report($exception);
                    $hashFailures[] = $filename;
                } finally {
                    @unlink($tmp);
                }

                $onFileHashed();
            }
        }
    }

    /**
     * Identify remaining Plugin JARs from plugin.yml / paper-plugin.yml when
     * upstream sources have no hash reverse lookup. Ambiguous matches are
     * left unresolved rather than guessed.
     *
     * @param  array<int, string>  $remainingFilenames
     * @param  array<string, array<string, mixed>>  $filesToResolve
     * @param  array<string, array{murmur2?: string, sha512?: string, sha256?: string}>  $hashesByFilename
     * @param  array<string, array<string, mixed>>  $installedByFilename
     * @param  array<string, BukkitPluginDescriptor|null>  $preextractedDescriptors
     * @param  (Closure(bool=): bool)|null  $pulseHeartbeat
     * @param  array<string, array<string, mixed>>  $deferredDescriptors
     * @param  array<string, bool>  $descriptorFailures
     * @return array<string, array<string, mixed>>
     */
    protected function identifyRemainingFromArchiveMetadata(
        Server $server,
        DaemonFileRepository $fileRepository,
        string $folder,
        ProjectType $type,
        array $remainingFilenames,
        array $filesToResolve,
        array $hashesByFilename,
        array $installedByFilename,
        array $preextractedDescriptors = [],
        bool &$hadFailure = false,
        ?Closure $pulseHeartbeat = null,
        array &$deferredDescriptors = [],
        array &$descriptorFailures = [],
    ): array {
        $source = $this->sourceRegistry->get(ProjectSourceKey::Spigot);
        if (!$source instanceof ArchiveMetadataIdentificationInterface
            || !$source->isConfigured()
            || !$source->supportsProjectType($type)
            || !in_array($source, $this->sourceRegistry->availableFor($server, $type), true)) {
            return [];
        }

        $matched = [];
        /** @var array<string, array{version: array<string, mixed>, descriptor: BukkitPluginDescriptor}> $identified */
        $identified = [];
        $identifiedProjectIds = [];
        $examined = 0;

        foreach ($remainingFilenames as $filename) {
            if ($pulseHeartbeat !== null && !$pulseHeartbeat()) {
                return $matched;
            }

            if (!str_ends_with(strtolower($filename), '.jar')) {
                continue;
            }

            $existing = $installedByFilename[strtolower($filename)] ?? null;
            // A recorded signature that no longer matches means the JAR was
            // replaced outside the manager, so its saved version is stale.
            $replaced = is_array($existing)
                && ($existing['file_signature'] ?? null) !== null
                && !self::sameScanSignature($existing['file_signature'], $filesToResolve[$filename]['file_signature'] ?? null);

            if (!$replaced && $this->isReusableSpigotIdentity($existing)) {
                $entry = $existing;
                $entry['filename'] = $filename;
                $entry['file_signature'] = $filesToResolve[$filename]['file_signature'] ?? ($existing['file_signature'] ?? null);
                if (isset($hashesByFilename[$filename])) {
                    $entry['hashes'] = $hashesByFilename[$filename];
                }
                $matched[$filename] = $entry;

                continue;
            }

            // No descriptor means no Spigot lookup; it costs no budget.
            if (array_key_exists($filename, $preextractedDescriptors) && $preextractedDescriptors[$filename] === null) {
                continue;
            }

            if ($examined >= self::ARCHIVE_IDENTIFICATION_MAX_FILES) {
                // We already downloaded and hashed the JAR. Retain its small
                // descriptor until the next scan, not a 24h negative result.
                $descriptor = $preextractedDescriptors[$filename] ?? null;
                $data = $descriptor?->toArray() ?? [];
                $encoded = json_encode($data);
                $deferredDescriptors[$filename] = is_string($encoded) && strlen($encoded) <= 4096 ? $data : [];

                continue;
            }

            $examined++;
            $snapshotMismatch = false;
            try {
                $descriptor = array_key_exists($filename, $preextractedDescriptors)
                    ? $preextractedDescriptors[$filename]
                    : $this->extractBukkitPluginDescriptor(
                        $fileRepository,
                        $server,
                        "{$folder}/{$filename}",
                        $filename,
                        $hashesByFilename[$filename]['sha256'] ?? null,
                        $snapshotMismatch,
                    );
            } catch (Throwable $exception) {
                report($exception);
                $descriptorFailures[$filename] = false;

                continue;
            }
            if ($snapshotMismatch) {
                $descriptorFailures[$filename] = true;

                continue;
            }
            if ($descriptor === null) {
                continue;
            }

            $metadata = $descriptor->toArray();
            if (is_array($existing)
                && (!$replaced || ($descriptor->spigotResourceId() === null
                    && $descriptor->normalizedName() !== null
                    && $descriptor->normalizedName() === BukkitPluginDescriptor::normalizeIdentity((string) ($existing['project_title'] ?? ''))))
                && ($existing['source'] ?? null) === ProjectSourceKey::Spigot->value
                && is_string($existing['project_id'] ?? null)
                && $existing['project_id'] !== '') {
                $metadata['known_project_id'] = $existing['project_id'];
                if (!$replaced && is_string($existing['version_id'] ?? null) && $existing['version_id'] !== '') {
                    $metadata['known_version_id'] = $existing['version_id'];
                }
                if (!$replaced && is_string($existing['version_number'] ?? null) && $existing['version_number'] !== '') {
                    $metadata['known_version_number'] = $existing['version_number'];
                }
            }

            try {
                $versionData = $source->identifyFromArchiveMetadata(
                    $metadata,
                    $hashesByFilename[$filename] ?? [],
                );
            } catch (Throwable $exception) {
                report($exception);
                $hadFailure = true;

                continue;
            }

            if (!is_array($versionData) || !isset($versionData['project_id'], $versionData['id'], $versionData['version_number'])) {
                continue;
            }

            $projectId = (string) $versionData['project_id'];
            $identified[$filename] = [
                'version' => $versionData,
                'descriptor' => $descriptor,
            ];
            $identifiedProjectIds[] = $projectId;
        }

        if ($identified === []) {
            return $matched;
        }

        $uniqueProjectIds = array_values(array_unique($identifiedProjectIds));
        try {
            $projectsMap = $source instanceof SourceFetchAuthoritativeInterface
                ? $source->getProjectsByIdsAuthoritatively($uniqueProjectIds)
                : $source->getProjectsByIds($uniqueProjectIds);
        } catch (Exception $exception) {
            report($exception);
            $projectsMap = [];
        }

        foreach ($identified as $filename => $item) {
            $versionData = $item['version'];
            $descriptor = $item['descriptor'];
            $projectId = (string) $versionData['project_id'];
            $project = $projectsMap[$projectId] ?? null;

            $entry = [
                'source' => $source->getKey()->value,
                'project_id' => $projectId,
                'project_slug' => $project['slug'] ?? $projectId,
                'project_title' => $project['title'] ?? ($descriptor->name ?? $projectId),
                'version_id' => (string) $versionData['id'],
                'version_number' => (string) $versionData['version_number'],
                'filename' => $filename,
                'installed_at' => now()->toIso8601String(),
                'file_signature' => $filesToResolve[$filename]['file_signature'] ?? null,
                'hashes' => $hashesByFilename[$filename] ?? [],
            ];
            if (is_string($versionData['date_published'] ?? null)) {
                $entry['date_published'] = $versionData['date_published'];
            }
            if (($loaders = LoaderCompatibility::buildLoaders($versionData)) !== null) {
                $entry['loaders'] = $loaders;
            }
            $author = $this->resolveMatchAuthor($source, $project, $versionData);
            if ($author !== null) {
                $entry['author'] = $author;
            }

            $matched[$filename] = $entry;
        }

        return $matched;
    }

    protected function extractBukkitPluginDescriptor(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $path,
        string $filename,
        ?string $expectedSha256 = null,
        bool &$snapshotMismatch = false,
    ): ?BukkitPluginDescriptor {
        $tmp = tempnam(sys_get_temp_dir(), 'pmm-plugin-');
        if ($tmp === false) {
            throw new Exception('Unable to create a temporary plugin descriptor file.');
        }

        $sha256 = $expectedSha256 === null ? null : hash_init('sha256');
        $jar = $tmp.'.jar';
        @unlink($tmp);

        try {
            $body = $this->openDaemonFileStream($fileRepository, $server, $path);
            try {
                $out = fopen($jar, 'wb');
                if ($out === false) {
                    throw new Exception('Unable to open the temporary plugin descriptor file.');
                }

                try {
                    while (!$body->eof()) {
                        $chunk = $body->read(65536);
                        if ($chunk === '') {
                            if (!$body->eof()) {
                                throw new Exception('Wings plugin descriptor stream made no progress.');
                            }

                            break;
                        }

                        if ($sha256 !== null) {
                            hash_update($sha256, $chunk);
                        }
                        if (fwrite($out, $chunk) !== strlen($chunk)) {
                            throw new Exception('Unable to write the temporary plugin descriptor file.');
                        }
                    }
                } finally {
                    fclose($out);
                }
            } finally {
                $body->close();
            }

            if ($sha256 !== null && hash_final($sha256) !== strtolower($expectedSha256)) {
                $snapshotMismatch = true;

                return null;
            }

            return BukkitPluginDescriptor::fromJar($jar, $filename);
        } finally {
            @unlink($jar);
        }
    }

    /**
     * Saved Spigot provider/project/version metadata is authoritative.
     * Reuse it instead of re-extracting JAR descriptors or guessing from
     * an incomplete upstream hash reverse lookup.
     *
     * @param  array<string, mixed>|null  $existing
     */
    protected function isReusableSpigotIdentity(?array $existing): bool
    {
        return is_array($existing)
            && ($existing['source'] ?? null) === ProjectSourceKey::Spigot->value
            && is_string($existing['project_id'] ?? null) && $existing['project_id'] !== ''
            && is_string($existing['version_id'] ?? null) && $existing['version_id'] !== ''
            && is_string($existing['version_number'] ?? null) && $existing['version_number'] !== '';
    }

    /** @param array<string, mixed> $entry */
    protected function rememberSpigotIndex(array $entry): void
    {
        if (($entry['source'] ?? null) !== ProjectSourceKey::Spigot->value) {
            return;
        }

        $source = $this->sourceRegistry->get(ProjectSourceKey::Spigot);
        if ($source instanceof SpigotSource) {
            $source->rememberInstalledEntry($entry);
        }
    }

    /**
     * Downloads a daemon file once and computes every hash needed by the
     * installed-source resolvers during that single streaming pass.
     *
     * @return array{murmur2: string, sha512: string, sha256: string}
     */
    protected function computeDaemonFileHashes(DaemonFileRepository $fileRepository, Server $server, string $path): array
    {
        $byteCount = null;

        return $this->computeDaemonFileHashesWithSize($fileRepository, $server, $path, $byteCount);
    }

    /** @return array{murmur2: string, sha512: string, sha256: string} */
    private function computeDaemonFileHashesWithSize(DaemonFileRepository $fileRepository, Server $server, string $path, ?int &$byteCount): array
    {
        $byteCount = 0;
        $sha512 = hash_init('sha512');
        $sha256 = hash_init('sha256');

        $murmur2 = CurseForgeFingerprint::hashStream(
            fn () => $this->openDaemonFileStream($fileRepository, $server, $path),
            static function (string $chunk) use ($sha512, $sha256, &$byteCount): void {
                $byteCount += strlen($chunk);
                hash_update($sha512, $chunk);
                hash_update($sha256, $chunk);
            },
        );

        return [
            'murmur2' => (string) $murmur2,
            'sha512' => hash_final($sha512),
            'sha256' => hash_final($sha256),
        ];
    }

    /**
     * Downloads a daemon file once and computes only native cryptographic
     * hashes (SHA-512 and SHA-256) when CurseForge MurmurHash2 is not needed.
     *
     * @return array{sha512: string, sha256: string}
     */
    protected function computeDaemonFileCryptoHashes(DaemonFileRepository $fileRepository, Server $server, string $path, ?int &$byteCount = null): array
    {
        $byteCount = 0;
        $sha512 = hash_init('sha512');
        $sha256 = hash_init('sha256');
        $stream = $this->openDaemonFileStream($fileRepository, $server, $path);

        try {
            while (!$stream->eof()) {
                $chunk = $stream->read(262_144);
                if ($chunk === '') {
                    continue;
                }
                $byteCount += strlen($chunk);
                hash_update($sha512, $chunk);
                hash_update($sha256, $chunk);
            }
        } finally {
            $stream->close();
        }

        return [
            'sha512' => hash_final($sha512),
            'sha256' => hash_final($sha256),
        ];
    }

    /**
     * Downloads a Plugin JAR once, computes required hashes, and extracts its
     * Bukkit/Paper descriptor before immediately removing the temporary file.
     *
     * @return array{0: array{murmur2?: string, sha512: string, sha256: string}, 1: ?BukkitPluginDescriptor}
     */
    protected function computeDaemonFileHashesAndDescriptor(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $path,
        string $filename,
        bool $computeMurmur2 = true,
        ?int &$byteCount = null,
    ): array {
        $byteCount = 0;
        $tmp = tempnam(sys_get_temp_dir(), 'pmm-scan-jar-');
        $jarPath = $tmp !== false ? $tmp.'.jar' : null;
        if ($tmp !== false) {
            @unlink($tmp);
        }

        $jarOut = $jarPath !== null ? fopen($jarPath, 'wb') : false;
        if ($jarOut === false) {
            $jarPath = null;
        }

        $sha512 = hash_init('sha512');
        $sha256 = hash_init('sha256');

        try {
            $consumeChunk = static function (string $chunk) use ($sha512, $sha256, &$jarOut, &$byteCount): void {
                $byteCount += strlen($chunk);
                hash_update($sha512, $chunk);
                hash_update($sha256, $chunk);
                if (is_resource($jarOut)) {
                    if (fwrite($jarOut, $chunk) !== strlen($chunk)) {
                        fclose($jarOut);
                        $jarOut = false;
                    }
                }
            };

            $murmur2 = null;
            if ($computeMurmur2) {
                $murmur2 = (string) CurseForgeFingerprint::hashStream(
                    fn () => $this->openDaemonFileStream($fileRepository, $server, $path),
                    $consumeChunk,
                );
            } else {
                $stream = $this->openDaemonFileStream($fileRepository, $server, $path);
                try {
                    while (!$stream->eof()) {
                        $chunk = $stream->read(262_144);
                        if ($chunk === '') {
                            continue;
                        }
                        $consumeChunk($chunk);
                    }
                } finally {
                    $stream->close();
                }
            }

            $descriptor = null;
            if (is_resource($jarOut)) {
                fclose($jarOut);
                $jarOut = false;
                if ($jarPath !== null) {
                    $descriptor = BukkitPluginDescriptor::fromJar($jarPath, $filename);
                }
            }

            $hashes = [
                'sha512' => hash_final($sha512),
                'sha256' => hash_final($sha256),
            ];
            if ($murmur2 !== null) {
                $hashes['murmur2'] = $murmur2;
            }

            return [$hashes, $descriptor];
        } finally {
            if (is_resource($jarOut)) {
                fclose($jarOut);
            }
            if ($jarPath !== null) {
                @unlink($jarPath);
            }
        }
    }

    /**
     * Computes required hashes from an already-downloaded local file in one pass.
     *
     * @return array{murmur2?: string, sha512: string, sha256: string}
     */
    protected function computeLocalFileHashes(string $path, bool $computeMurmur2 = true): array
    {
        $sha512 = hash_init('sha512');
        $sha256 = hash_init('sha256');

        if ($computeMurmur2) {
            $murmur2 = CurseForgeFingerprint::hashFile(
                $path,
                static function (string $chunk) use ($sha512, $sha256): void {
                    hash_update($sha512, $chunk);
                    hash_update($sha256, $chunk);
                },
            );

            return [
                'murmur2' => (string) $murmur2,
                'sha512' => hash_final($sha512),
                'sha256' => hash_final($sha256),
            ];
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new Exception("Unable to open [{$path}] for hashing.");
        }

        try {
            while (!feof($handle)) {
                $chunk = fread($handle, 262_144);
                if ($chunk === false) {
                    throw new Exception("Unable to read [{$path}] for hashing.");
                }
                if ($chunk === '') {
                    continue;
                }
                hash_update($sha512, $chunk);
                hash_update($sha256, $chunk);
            }
        } finally {
            fclose($handle);
        }

        return [
            'sha512' => hash_final($sha512),
            'sha256' => hash_final($sha256),
        ];
    }

    /** Opens a Wings response without converting its body into a string. */
    protected function openDaemonFileStream(DaemonFileRepository $fileRepository, Server $server, string $path): object
    {
        if ($this->debugTimingEnabled) {
            $this->hashScanWingsGetCount++;
        }

        $response = $fileRepository->setServer($server)->getHttpClient()->withOptions(['stream' => true])->get("/api/servers/{$server->uuid}/files/contents", ['file' => $path]);

        $body = $response->toPsrResponse()->getBody();
        if ($response->status() !== 200) {
            $body->close();
            throw new Exception("Wings did not return a complete file for [{$path}] (HTTP {$response->status()}).");
        }

        return $body;
    }

    /**
     * Modrinth's raw project data doesn't reliably include an author, so
     * ModrinthSource resolves it separately via resolveAuthor(). The other
     * sources already bake author into their normalized project data.
     *
     * @param array<string, mixed>|null $project
     * @param array<string, mixed> $versionData
     */
    protected function resolveMatchAuthor(ProjectSourceInterface $hashSource, ?array $project, array $versionData): ?string
    {
        if ($hashSource instanceof ModrinthSource) {
            return $hashSource->resolveAuthor($project, $versionData);
        }

        $author = $project['author'] ?? null;

        return (is_string($author) && $author !== '') ? $author : null;
    }

    /**
     * @throws Exception
     */
    protected function resolveMetadataFolder(Server $server, DaemonFileRepository $fileRepository, ?ProjectType $type = null): string
    {
        $type ??= ProjectType::fromServer($server);

        if (!$type) {
            throw new Exception("Server {$server->id} does not support managed mods or plugins");
        }

        $this->assertArchiveMetadataType($type);

        return $this->getProjectFolder($server, $fileRepository, $type);
    }

    protected function assertArchiveMetadataType(ProjectType $type): void
    {
        if (!$type->usesArchiveMetadata()) {
            throw new InvalidArgumentException('Resource packs use dedicated URL and SHA-1 metadata, not installed archive metadata.');
        }
    }

    /**
     * Read the complete installed metadata document, including the persistent
     * file-signature and hash index used by incremental scans.
     */
    public function getInstalledMetadataReadResult(Server $server, DaemonFileRepository $fileRepository, ?ProjectType $type = null): InstalledMetadataReadResult
    {
        try {
            $folder = $this->resolveMetadataFolder($server, $fileRepository, $type);
        } catch (Exception) {
            return new InstalledMetadataReadResult(
                InstalledMetadataDocument::empty(),
                InstalledMetadataReadStatus::Unavailable,
            );
        }

        return $this->metadataRepository->read($server, $fileRepository, $folder);
    }

    /** @param array<string, mixed> $fileDetails */
    public function saveModMetadata(
        Server $server,
        DaemonFileRepository $fileRepository,
        string $projectId,
        string $projectSlug,
        string $projectTitle,
        string $versionId,
        string $versionNumber,
        string $filename,
        ?string $author = null,
        ?ProjectType $type = null,
        ProjectSourceKey $source = ProjectSourceKey::Modrinth,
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
            'installed_at' => now()->toIso8601String(),
        ];

        if ($type === ProjectType::Mod) {
            $entry['managed_by'] = 'catalog';
        }
        if ($author !== null) {
            $entry['author'] = $author;
        }

        // file_signature / hashes let the next scan trust this file without
        // downloading it again.
        $entry += array_intersect_key($fileDetails, ['file_signature' => true, 'hashes' => true, 'date_published' => true, 'loaders' => true]);

        return $this->upsertInstalledMetadataEntry($server, $fileRepository, $entry, $type);
    }

    /** @param array<string, mixed> $entry */
    public function upsertInstalledMetadataEntry(Server $server, DaemonFileRepository $fileRepository, array $entry, ?ProjectType $type = null): bool
    {
        try {
            $folder = $this->resolveMetadataFolder($server, $fileRepository, $type);
        } catch (Exception $exception) {
            report($exception);

            return false;
        }

        return $this->metadataRepository->mutate(
            $server,
            $fileRepository,
            $folder,
            fn (InstalledMetadataDocument $document): InstalledMetadataDocument => $document->withUpsertedInstalledMod($entry),
        );
    }

    public function saveInstalledMetadataDocument(Server $server, DaemonFileRepository $fileRepository, InstalledMetadataDocument $document, ?ProjectType $type = null): bool
    {
        try {
            $folder = $this->resolveMetadataFolder($server, $fileRepository, $type);
        } catch (Exception $exception) {
            report($exception);

            return false;
        }

        return $this->metadataRepository->replace($server, $fileRepository, $folder, $document);
    }

    public function removeModMetadata(Server $server, DaemonFileRepository $fileRepository, string $projectId, ?ProjectType $type = null, ProjectSourceKey $source = ProjectSourceKey::Modrinth): bool
    {
        try {
            $folder = $this->resolveMetadataFolder($server, $fileRepository, $type);
        } catch (Exception $exception) {
            report($exception);

            return false;
        }

        return $this->metadataRepository->mutate(
            $server,
            $fileRepository,
            $folder,
            function (InstalledMetadataDocument $document) use ($projectId, $source): InstalledMetadataDocument {
                $installedMods = array_values(array_filter(
                    $document->installedMods(),
                    fn (array $mod): bool => !(($mod['source'] ?? ProjectSourceKey::Modrinth->value) === $source->value && ($mod['project_id'] ?? null) === $projectId),
                ));

                return $document->withInstalledMods($installedMods);
            },
        );
    }
}
