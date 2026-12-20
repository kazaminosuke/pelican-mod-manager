<?php

namespace Kazaminosuke\ModManager\Repositories;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Closure;
use Exception;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Kazaminosuke\ModManager\Support\CacheVersion;
use Kazaminosuke\ModManager\Support\InstalledMetadataDocument;
use Kazaminosuke\ModManager\Support\InstalledMetadataReadResult;
use Kazaminosuke\ModManager\Support\InstalledMetadataReadStatus;
use Throwable;

class InstalledMetadataRepository
{
    protected const CURRENT_FILENAME = '.pelican-mod-manager.json';

    /**
     * Panel daemon HTTP timeout is 15s. mutate() holds this lock across
     * getContent + putContent, so the TTL must exceed two timeouts. The
     * key includes the metadata folder so mod/plugin/datapack documents
     * do not serialize each other.
     */
    public const LOCK_SECONDS = 60;

    public const LOCK_WAIT_SECONDS = 20;

    /** Read the sole current metadata document. */
    public function read(Server $server, DaemonFileRepository $fileRepository, string $folder): InstalledMetadataReadResult
    {
        $current = $this->readPath(
            $server,
            $fileRepository,
            $this->metadataPath($folder, self::CURRENT_FILENAME),
            InstalledMetadataReadStatus::Current,
        );

        return $current;
    }

    /**
     * Replace the complete metadata document under the metadata lock.
     *
     * Scanners should build their result in memory and call this once rather
     * than writing one project at a time.
     */
    public function replace(
        Server $server,
        DaemonFileRepository $fileRepository,
        string $folder,
        InstalledMetadataDocument $document,
    ): bool {
        return $this->mutateUnderLock($server, $folder, fn (): bool => $this->write($server, $fileRepository, $folder, $document));
    }

    /**
     * Delete the sole current metadata document under the same short-lived
     * document lock used by mutate()/replace(). The long-running operation
     * lease is deliberately owned by the calling workflow, not this
     * repository: the two locks protect different scopes and lifetimes.
     */
    public function delete(
        Server $server,
        DaemonFileRepository $fileRepository,
        string $folder,
    ): bool {
        return $this->mutateUnderLock($server, $folder, function () use ($server, $fileRepository, $folder): bool {
            $files = $fileRepository->setServer($server);
            try {
                if ($files->deleteFiles($folder, [self::CURRENT_FILENAME])->failed()) {
                    return false;
                }
            } catch (ConnectionException $error) {
                // The reset may already have deleted the document. Never
                // repeat DELETE; only a confirmed absence can recover it.
                try {
                    $files->getContent($this->metadataPath($folder, self::CURRENT_FILENAME));
                    throw $error;
                } catch (FileNotFoundException) {
                    // Continue to invalidate caches like an acknowledged reset.
                } catch (Exception) {
                    throw $error;
                }
            }

            $this->invalidateCommittedHydration($server);

            return true;
        });
    }

    /**
     * Atomically read, transform, and write the document. This is intended for
     * individual install, update, and remove actions which must not overwrite
     * concurrent changes.
     *
     * @param Closure(InstalledMetadataDocument): InstalledMetadataDocument $callback
     */
    public function mutate(
        Server $server,
        DaemonFileRepository $fileRepository,
        string $folder,
        Closure $callback,
    ): bool {
        return $this->mutateUnderLock($server, $folder, function () use ($server, $fileRepository, $folder, $callback): bool {
            $result = $this->read($server, $fileRepository, $folder);

            if (!$result->isAuthoritative() && $result->status !== InstalledMetadataReadStatus::Missing) {
                return false;
            }

            $document = $callback($result->document);

            // A cache-miss scan often rebases to the exact current
            // document. Avoid a no-op Wings PUT and its hydration cache
            // invalidation.
            if ($result->status === InstalledMetadataReadStatus::Current
                && $document->toArray() === $result->document->toArray()) {
                return true;
            }

            return $this->write($server, $fileRepository, $folder, $document);
        });
    }

    /** @param Closure(): bool $callback */
    private function mutateUnderLock(Server $server, string $folder, Closure $callback): bool
    {
        $succeeded = false;

        try {
            return $this->withinLock($server, $folder, static function () use ($callback, &$succeeded): bool {
                return $succeeded = $callback();
            }) === true;
        } catch (Exception $exception) {
            report($exception);

            // Lock cleanup executes after the callback. A cache fault here
            // cannot undo a confirmed Wings result, so do not tell the
            // archive transaction to roll back a committed file.
            return $succeeded;
        }

    }

    protected function readPath(
        Server $server,
        DaemonFileRepository $fileRepository,
        string $path,
        InstalledMetadataReadStatus $successStatus,
    ): InstalledMetadataReadResult {
        try {
            $content = $fileRepository->setServer($server)->getContent($path);
        } catch (FileNotFoundException) {
            return new InstalledMetadataReadResult(
                InstalledMetadataDocument::empty(),
                InstalledMetadataReadStatus::Missing,
            );
        } catch (Exception $exception) {
            report($exception);

            return new InstalledMetadataReadResult(
                InstalledMetadataDocument::empty(),
                InstalledMetadataReadStatus::Unavailable,
            );
        }

        $document = InstalledMetadataDocument::fromJson($content);

        if ($document === null) {
            return new InstalledMetadataReadResult(
                InstalledMetadataDocument::empty(),
                InstalledMetadataReadStatus::Invalid,
            );
        }

        return new InstalledMetadataReadResult($document, $successStatus);
    }

    protected function write(
        Server $server,
        DaemonFileRepository $fileRepository,
        string $folder,
        InstalledMetadataDocument $document,
    ): bool {
        $content = json_encode(
            $document->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        $path = $this->metadataPath($folder, self::CURRENT_FILENAME);
        $files = $fileRepository->setServer($server);
        try {
            if ($files->putContent($path, $content)->failed()) {
                return false;
            }
        } catch (ConnectionException $error) {
            // Confirm the exact serialized bytes under the same lock;
            // the original write may have completed, so never replay it.
            try {
                $saved = $files->getContent($path);
            } catch (Exception) {
                throw $error;
            }
            if ($saved !== $content) {
                throw $error;
            }
        }

        $this->invalidateCommittedHydration($server);

        return true;
    }

    private function invalidateCommittedHydration(Server $server): void
    {
        try {
            $this->bumpHydration($server);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public static function lockKey(int $serverId, string $folder): string
    {
        $normalized = strtolower(trim($folder, " \t\n\r\0\x0B/\\"));

        return 'mod_manager_metadata:v1:'.$serverId.':'.hash('sha256', $normalized);
    }

    protected function withinLock(Server $server, string $folder, Closure $callback): mixed
    {
        return Cache::lock(self::lockKey((int) $server->id, $folder), self::LOCK_SECONDS)
            ->block(self::LOCK_WAIT_SECONDS, $callback);
    }

    protected function bumpHydration(Server $server): void
    {
        CacheVersion::bumpHydration($server);
    }

    protected function metadataPath(string $folder, string $filename): string
    {
        $folder = trim($folder, " \t\n\r\0\x0B/\\");

        return $folder === '' ? $filename : "{$folder}/{$filename}";
    }
}
