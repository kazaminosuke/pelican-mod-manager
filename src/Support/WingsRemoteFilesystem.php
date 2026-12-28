<?php

namespace Kazaminosuke\ModManager\Support;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\StreamInterface;

/**
 * Thin Wings file operations used by install/update transactions.
 *
 * Panel's DaemonFileRepository::pull() uses the default Guzzle timeout (15s)
 * and does not wait for a background download. Wings only blocks until the
 * archive is fully written when `foreground` is true, and then returns 200
 * with the written file Stat. Rename refuses to overwrite an existing
 * destination, so callers must swap via a backup name.
 */
class WingsRemoteFilesystem
{
    /**
     * Match Wings' remote-download request timeout (15 minutes) and Panel's
     * archive compress/decompress daemon client timeout. The default Panel
     * Guzzle timeout of 15 seconds is shorter than a single foreground pull.
     */
    public const FOREGROUND_PULL_TIMEOUT_SECONDS = 900;

    /**
     * @return array<string, mixed> Wings file Stat for the completed download
     */
    public function pullForeground(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $url,
        string $directory,
        string $filename,
    ): array {
        $response = $fileRepository
            ->setServer($server)
            ->getHttpClient()
            ->timeout(self::FOREGROUND_PULL_TIMEOUT_SECONDS)
            ->post("/api/servers/{$server->uuid}/files/pull", array_filter([
                'url' => $url,
                'root' => $directory === '' ? '/' : $directory,
                'file_name' => $filename,
                'foreground' => true,
            ], fn (mixed $value): bool => $value !== null));

        if ($response->status() === 202) {
            throw new Exception('Wings accepted a background pull; foreground completion is required.');
        }

        $response->throw();

        $stat = $response->json();

        return is_array($stat) ? $stat : [];
    }

    public static function isTransientTransferFailure(ConnectionException|RequestException $error, bool $foregroundPull = false): bool
    {
        if ($error instanceof ConnectionException) {
            return true;
        }

        $status = $error->response->status();
        if (in_array($status, [408, 500, 502, 503, 504], true)) {
            return true;
        }

        // Stock Wings returns a single generic 400 for upstream transfer
        // failures, including transient upstream errors. Its invalid
        // destination, validation and download-limit errors are distinct.
        return $foregroundPull && $status === 400 && $error->response->json('message')
            === 'An error was encountered while trying to download this file. Please try again later.';
    }

    public function matchesDigest(
        DaemonFileRepository $files,
        Server $server,
        string $path,
        string $algorithm,
        string $expected,
        int $expectedSize,
    ): bool {
        $stream = $this->readStream($files, $server, $path);
        try {
            $digest = hash_init($algorithm);
            $size = 0;
            while (!$stream->eof()) {
                $chunk = $stream->read(262144);
                $size += strlen($chunk);
                if (($chunk === '' && !$stream->eof()) || $size > $expectedSize) {
                    return false;
                }
                hash_update($digest, $chunk);
            }

            return $size === $expectedSize && hash_equals(strtolower($expected), hash_final($digest));
        } finally {
            $stream->close();
        }
    }

    public function move(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $directory,
        string $from,
        string $to,
    ): void {
        $fileRepository
            ->setServer($server)
            ->renameFiles($directory === '' ? '/' : $directory, [
                ['from' => $from, 'to' => $to],
            ])
            ->throw();
    }

    public function delete(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $directory,
        string $filename,
    ): void {
        $this->deleteMany($fileRepository, $server, $directory, [$filename]);
    }

    public function deleteQuietly(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $directory,
        string $filename,
    ): void {
        try {
            $this->delete($fileRepository, $server, $directory, $filename);
        } catch (Exception $exception) {
            report($exception);
        }
    }

    /** @param list<string> $filenames */
    public function deleteManyQuietly(DaemonFileRepository $fileRepository, Server $server, string $directory, array $filenames): void
    {
        foreach (array_chunk($filenames, 100) as $chunk) {
            try {
                $this->deleteMany($fileRepository, $server, $directory, $chunk);
            } catch (Exception $exception) {
                report($exception);
            }
        }
    }

    private function deleteMany(DaemonFileRepository $repo, Server $server, string $directory, array $filenames): void
    {
        $repo->setServer($server)->deleteFiles($directory === '' ? '/' : $directory, $filenames)->throw();
    }

    public function confirmsExactAbsence(
        DaemonFileRepository $repo,
        Server $server,
        string $directory,
        string $filename,
        ?string $requiredFile = null,
    ): bool {
        // Panel's getDirectory() collapses JSON [] and {} into the same PHP array.
        $response = $repo->setServer($server)->getHttpClient()
            ->get("/api/servers/{$server->uuid}/files/list-directory", ['directory' => $directory === '' ? '/' : $directory]);
        $listing = $response->status() === 200 ? json_decode($response->body()) : null;
        if (!is_array($listing)) {
            return false;
        }
        $names = [];
        $hasRequiredFile = $requiredFile === null;
        foreach ($listing as $entry) {
            $name = $entry instanceof \stdClass ? ($entry->name ?? null) : null;
            if (!is_string($name) || $name === '') {
                return false;
            }
            $key = strtolower($name);
            if (isset($names[$key]) || $key === strtolower($filename)) {
                return false;
            }
            $names[$key] = true;
            if ($name === $requiredFile && ($entry->file ?? false) === true && ($entry->symlink ?? true) === false) {
                $hasRequiredFile = true;
            }
        }

        return $hasRequiredFile;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listDirectory(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $directory,
    ): array {
        try {
            $listing = $fileRepository
                ->setServer($server)
                ->getDirectory($directory === '' ? '/' : $directory);
        } catch (RequestException $exception) {
            // A foreground pull creates its parent directory on the first install.
            if (self::isMissingDirectory($directory, $exception->response)) {
                return [];
            }

            throw $exception;
        }

        return array_values($listing);
    }

    public static function isMissingDirectory(string $directory, Response $response): bool
    {
        return trim($directory, '/') !== ''
            && $response->status() === 404
            && $response->json('error') === 'The requested directory was not found on the server.';
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findListedFile(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $directory,
        string $filename,
    ): ?array {
        return self::findFileInListing($this->listDirectory($fileRepository, $server, $directory), $filename);
    }

    /**
     * @param  array<array-key, mixed>  $listing
     * @return array<string, mixed>|null
     */
    public static function findFileInListing(array $listing, string $filename): ?array
    {
        $target = strtolower($filename);
        $foldedMatch = null;

        foreach ($listing as $item) {
            if (!is_array($item) || !is_string($item['name'] ?? null)) {
                continue;
            }

            if (($item['directory'] ?? false) === true) {
                continue;
            }

            if ($item['name'] === $filename) {
                return $item;
            }

            if (strtolower($item['name']) === $target) {
                $foldedMatch ??= $item;
            }
        }

        return $foldedMatch;
    }

    /**
     * Read only the start of a file. Callers use this to reject an HTML
     * error page before renaming it over a live archive.
     */
    public function readPrefix(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $directory,
        string $filename,
        int $bytes = 4,
    ): string {
        $directory = trim($directory, '/');
        $path = $directory === '' ? $filename : $directory.'/'.$filename;
        $body = $this->readStream($fileRepository, $server, $path);
        $limit = max(1, $bytes);
        $prefix = '';
        try {
            while (strlen($prefix) < $limit) {
                $chunk = $body->read($limit - strlen($prefix));
                if ($chunk === '') {
                    break;
                }
                $prefix .= $chunk;
            }
        } finally {
            $body->close();
        }

        return $prefix;
    }

    public function readStream(DaemonFileRepository $fileRepository, Server $server, string $path): StreamInterface
    {
        $response = $fileRepository
            ->setServer($server)
            ->getHttpClient()
            ->withOptions(['stream' => true])
            ->get("/api/servers/{$server->uuid}/files/contents", ['file' => $path]);
        $body = $response->toPsrResponse()->getBody();
        if ($response->status() === 200) {
            return $body;
        }

        try {
            $response->throw();
            throw new \RuntimeException("Wings did not return a complete file for [{$path}] (HTTP {$response->status()}).");
        } finally {
            $body->close();
        }
    }

    public function put(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $path,
        string $contents,
    ): void {
        $response = $fileRepository->setServer($server)->putContent(ltrim($path, '/'), $contents);
        if ($response->failed()) {
            throw new Exception("Failed to write [{$path}].");
        }
    }

    public function putStream(
        DaemonFileRepository $fileRepository,
        Server $server,
        string $path,
        StreamInterface $contents,
    ): void {
        $fileRepository->setServer($server)
            ->getHttpClient()
            ->timeout(self::FOREGROUND_PULL_TIMEOUT_SECONDS)
            ->withQueryParameters(['file' => $path])
            ->withBody($contents, 'application/octet-stream')
            ->post("/api/servers/{$server->uuid}/files/write")
            ->throw();
    }

    public function listedFileSize(array $item): ?int
    {
        $size = $item['size'] ?? null;

        if (is_numeric($size) && (int) $size >= 0) {
            return (int) $size;
        }

        return null;
    }
}
