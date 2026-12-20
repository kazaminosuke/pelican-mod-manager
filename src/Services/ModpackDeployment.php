<?php

namespace Kazaminosuke\ModManager\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Kazaminosuke\ModManager\Exceptions\ModpackException;
use Kazaminosuke\ModManager\Support\ArchiveSignature;
use Kazaminosuke\ModManager\Support\Modpacks\ModpackDelta;
use Kazaminosuke\ModManager\Support\Modpacks\ModpackManifest;
use Kazaminosuke\ModManager\Support\Modpacks\ModpackPaths;
use Kazaminosuke\ModManager\Support\ServerProperties;
use Kazaminosuke\ModManager\Support\WingsRemoteFilesystem;
use Throwable;
use ZipArchive;

/**
 * A single deployment. Listings are shared while planning, then discarded
 * before the final recheck. Once live writes start, backups remain until the
 * Panel database accepts the new inventory.
 */
final class ModpackDeployment
{
    private array $listings = [];

    public function __construct(
        private readonly WingsRemoteFilesystem $wings,
        private readonly ModpackInventory $inventory,
    ) {}

    /**
     * @param array<string, array{identity: ?string, sha256: ?string, size: ?int, hashes: array, file_id: ?string, project_id: ?string, open: ?callable, url: ?string}> $target
     * @return array<string, mixed>
     */
    public function run(Server $server, DaemonFileRepository $repo, array $release, array $target, ?string $approval, bool $preview, ?string $backup, callable $guard, array $warnings = [], bool $unlockBackup = false, ?ModpackProvisioning $provisioning = null): array
    {
        $this->listings = [];
        $state = $this->inventory->read($server);
        if ($state['recovery'] !== null) {
            throw new ModpackException('A previous modpack change requires recovery. Restore the recorded backup before making further changes.');
        }

        $world = $this->world($server, $repo);
        $owned = $state['inventory']['files'] ?? [];
        $protected = [];
        $switch = (bool) ($release['switch'] ?? false);
        $ftbManifest = ($release['provider'] ?? null) === ModpackManifest::FORMAT_FTB && !($release['server_pack'] ?? false);
        foreach (array_unique([...array_keys($target), ...array_keys($owned)]) as $path) {
            // Track previous FTB assets as preserved on switch, without allowing the next provider to write them.
            $allowFtbAssets = isset($target[$path]) ? $ftbManifest : ($owned[$path]['provider'] ?? null) === ModpackManifest::FORMAT_FTB;
            if (!ModpackPaths::isManaged($path, $world, allowFtbAssets: $allowFtbAssets)) {
                if ($target[$path]['required'] ?? false) {
                    throw new ModpackException("Required modpack file [$path] cannot be placed in a protected directory.");
                }
                $protected[] = $path;
                unset($target[$path], $owned[$path]);
            }
        }
        $retained = $this->retainUnavailable($owned, $target, $warnings);
        $owned = array_diff_key($owned, $retained);
        $this->assertDistinctPaths($target);
        $individual = $this->individuallyManaged($server, $repo);
        $plan = $this->plan($server, $repo, $owned, $target, $individual['files']);
        $summary = $this->summary($plan, $protected, $switch);
        foreach (array_keys($retained) as $path) {
            if ($switch && ModpackPaths::isExecutablePackContent($path)) {
                $summary['blocking_conflicts'][] = $path;
                $summary['conflicts'][] = $path;
                $summary['paths'][$path] = 'conflict';
                $summary['counts']['conflict']++;
                if (str_starts_with(strtolower($path), 'mods/')) {
                    $summary['mod_conflicts'][] = $path;
                    $summary['mods']['conflict']++;
                }

                continue;
            }
            $summary['counts']['preserve']++;
            $summary['paths'][$path] = 'preserve';
            if (str_starts_with($path, 'mods/')) {
                $summary['mods']['preserve']++;
            }
        }
        if (($release['legacy'] ?? false) && ModpackPaths::isManaged('mods/placeholder.jar', $world)) {
            foreach ($this->listing($server, $repo, 'mods') as $entry) {
                $path = 'mods/'.$entry['name'];
                if (str_ends_with(strtolower($path), '.jar')
                    && !$this->plainDirectory($entry)
                    && !isset($individual['files'][strtolower($path)]) && !isset($plan[$path])) {
                    $summary['mod_conflicts'][] = $path;
                    $summary['blocking_conflicts'][] = $path;
                    $summary['conflicts'][] = $path;
                    $summary['mods']['conflict']++;
                    $summary['counts']['conflict']++;
                }
            }
        }
        if ($individual['projects'] !== []) {
            $source = (string) ($release['provider'] ?? '');
            foreach ($target as $path => $entry) {
                $projectId = $entry['project_id'] ?? null;
                if (!is_string($projectId) || $projectId === '') {
                    continue;
                }
                $key = strtolower($source.':'.$projectId);
                $conflictPath = $individual['projects'][$key] ?? null;
                if ($conflictPath === null || strtolower($conflictPath) === strtolower($path)
                    || isset($plan[$conflictPath]) || isset($summary['paths'][$conflictPath])) {
                    continue;
                }
                $summary['mod_conflicts'][] = $conflictPath;
                $summary['blocking_conflicts'][] = $conflictPath;
                $summary['conflicts'][] = $conflictPath;
                $summary['paths'][$conflictPath] = 'conflict';
                $summary['mods']['conflict']++;
                $summary['counts']['conflict']++;
            }
        }
        if ($preview) {
            return [...$summary, 'digest' => $this->fingerprint($state['revision'], $release, $world, $plan, $target, array_keys($retained))];
        }
        if ($approval !== null && !hash_equals($approval, $this->fingerprint($state['revision'], $release, $world, $plan, $target, array_keys($retained)))) {
            throw new ModpackException('The files or ownership changed since the preview. Generate a new preview.');
        }
        if ($summary['blocking_conflicts'] !== []) {
            throw new ModpackException('Conflicting active files were preserved. Resolve the conflicts in the update preview before updating.');
        }

        // Pair renamed releases by provider and project, not by filename.
        $retiringProjects = [];
        foreach ($plan as $path => $change) {
            $project = $owned[$path]['project_id'] ?? null;
            if ($change['action'] === 'delete' && $project !== null
                && ($owned[$path]['provider'] ?? null) === ($release['provider'] ?? null)) {
                $retiringProjects[$project] = true;
            }
        }

        $guard();
        $token = bin2hex(random_bytes(8));
        $staged = [];
        $applied = [];
        $previousFiles = [];
        $started = false;
        $recovered = true;
        try {
            $skippedOptional = [];
            $stageIndex = 0;
            foreach ($plan as $path => $change) {
                if (!in_array($change['action'], ['add', 'replace'], true)) {
                    continue;
                }
                [$directory] = ModpackPaths::split($path);
                $temp = '.mod-manager-next-'.$token.'-'.$stageIndex++;
                try {
                    $staged[$path] = $this->stage($server, $repo, $directory, $temp, $path, $target[$path]);
                } catch (ModpackException $error) {
                    // Skipping an optional download must not leave its previous release scheduled for deletion.
                    if (($target[$path]['required'] ?? true) || $target[$path]['open'] !== null) {
                        throw $error;
                    }
                    if (isset($retiringProjects[$target[$path]['project_id'] ?? ''])) {
                        throw new ModpackException("Could not stage [$path]. The previously installed release was kept.", 0, $error);
                    }
                    $skippedOptional[$path] = true;
                    $plan[$path]['action'] = isset($owned[$path]) ? 'keep' : 'preserve';
                    $warnings[] = 'unavailable-optional:'.$path;
                    $summary['counts'][$change['action']]--;
                    $summary['counts'][$plan[$path]['action']]++;
                    $summary['paths'][$path] = $plan[$path]['action'];
                    if (str_starts_with(strtolower($path), 'mods/')) {
                        $summary['mods'][$change['action']]--;
                        $summary['mods'][$plan[$path]['action']]++;
                    }
                }
                $guard(false);
            }
            $summary['warnings'] = $warnings;

            $guard();
            if ($staged !== [] || $summary['counts']['delete'] > 0) {
                $this->listings = [];
                $recheck = $this->plan($server, $repo, $owned, $target, $this->individuallyManaged($server, $repo)['files']);
                foreach (array_keys($skippedOptional) as $skippedPath) {
                    if (isset($recheck[$skippedPath], $plan[$skippedPath])) {
                        $recheck[$skippedPath]['action'] = $plan[$skippedPath]['action'];
                    }
                }
                if ($world !== $this->world($server, $repo) || $plan !== $recheck) {
                    throw new ModpackException('Server files changed during staging. No modpack files were applied.');
                }
                $guard();
            }
            $originals = [];
            foreach ($plan as $path => $change) {
                if (in_array($change['action'], ['add', 'replace', 'delete'], true)) {
                    $originals[$path] = $change['observed'];
                }
            }
            $this->inventory->begin($server, $state['revision'], $token, $backup, $originals, $unlockBackup);
            $started = true;
            $next = $retained;
            foreach ($plan as $path => $change) {
                $action = $change['action'];
                if (in_array($action, ['keep', 'conflict', 'modified'], true) && isset($owned[$path])) {
                    $next[$path] = $owned[$path];
                }
                if (!in_array($action, ['add', 'replace', 'delete'], true)) {
                    continue;
                }
                $guard(false);
                [$directory, $filename] = ModpackPaths::split($path);
                $previous = $action === 'add' ? null : '.mod-manager-prev-'.$token.'-'.count($applied);
                $applied[$path] = ['previous' => $previous, 'original' => $change['observed'], 'new' => $staged[$path]['sha256'] ?? null];
                if ($previous !== null) {
                    $previousFiles[$directory][] = $previous;
                    $this->wings->move($repo, $server, $directory, $filename, $previous);
                    if ($this->digest($server, $repo, $directory.'/'.$previous) !== $change['observed']) {
                        throw new ModpackException("The backup move of [$path] did not preserve its content.");
                    }
                }
                if ($action !== 'delete') {
                    $this->wings->move($repo, $server, $directory, $staged[$path]['temp'], $filename);
                    $next[$path] = $this->ownership($release, $target[$path], $staged[$path]['sha256']);
                }
            }

            if ($applied !== []) {
                // Wings can report rename success when a source no longer exists.
                // Refresh each touched directory once and check the destination
                // against the already verified stage, without downloading it again.
                $this->listings = [];
                foreach ($applied as $path => $change) {
                    $guard(false);
                    $entry = $this->entry($server, $repo, $path);
                    $matches = $change['new'] === null
                        ? $entry === null
                        : $entry !== null && $this->regular($entry)
                            && $this->wings->listedFileSize($entry) === $staged[$path]['bytes'];
                    if (!$matches) {
                        throw new ModpackException("Wings did not apply [$path] with its verified content.");
                    }
                }
            }
            foreach (array_keys($applied) as $path) {
                unset($staged[$path]);
            }

            $guard();
            $inventory = [...$release, 'files' => $next];
            if ($provisioning === null) {
                $this->inventory->finish($server, $token, $inventory);
            } else {
                $server->getConnection()->transaction(function () use ($server, $token, $inventory, $provisioning): void {
                    $this->inventory->finish($server, $token, $inventory);
                    $provisioning->finish($server, true);
                });
            }
        } catch (Throwable $error) {
            if ($started) {
                try {
                    $guard();
                    $recovered = $this->rollback($server, $repo, $applied);
                } catch (Throwable $rollbackError) {
                    report($rollbackError);
                    $recovered = false;
                }
                if ($recovered) {
                    $this->inventory->abort($server, $token);
                }
            }
            if (!$recovered) {
                throw new ModpackException('Rollback could not be verified. Further updates are blocked pending backup recovery.', 0, $error);
            }

            throw $error;
        } finally {
            $remaining = [];
            foreach ($staged as $path => $stage) {
                $remaining[ModpackPaths::split($path)[0]][] = $stage['temp'];
            }
            foreach ($remaining as $directory => $names) {
                $this->wings->deleteManyQuietly($repo, $server, $directory, $names);
            }
        }
        foreach ($previousFiles as $directory => $names) {
            $this->wings->deleteManyQuietly($repo, $server, $directory, $names);
        }

        return $summary;
    }

    /**
     * Clear a crash journal only after proving that every touched path
     * is back at its previous value. Restoration itself belongs to Panel.
     */
    public function confirmRestored(Server $server, DaemonFileRepository $repo, string $token): void
    {
        $this->listings = [];
        $journal = $this->inventory->read($server)['recovery'];
        if ($journal === null || !hash_equals($journal['transaction'], $token) || !is_array($journal['originals'] ?? null)) {
            throw new ModpackException('The modpack recovery journal no longer matches this request.');
        }
        $world = $this->world($server, $repo);
        foreach ($journal['originals'] as $path => $expected) {
            // A recovery journal stores paths and digests, not the incoming provider. This check is read-only.
            if (!ModpackPaths::isManaged($path, $world, allowFtbAssets: true)) {
                throw new ModpackException("Cannot verify recovery of protected path [$path].");
            }
            $entry = $this->entry($server, $repo, $path);
            $actual = $entry === null ? null : ($this->regular($entry) ? $this->digest($server, $repo, $path) : false);
            if ($actual !== $expected) {
                throw new ModpackException("Restore the previous file at [$path] before clearing the recovery journal.");
            }
        }
        $this->inventory->abort($server, $token);
    }

    private function retainUnavailable(array $owned, array $target, array $warnings): array
    {
        $projects = $paths = [];
        foreach ($warnings as $warning) {
            if (preg_match('~^unavailable:([0-9]+)/[0-9]+:~', $warning, $match) === 1) {
                $projects[$match[1]] = true;
            }
            foreach (['no-download:', 'override-too-large:'] as $prefix) {
                if (str_starts_with($warning, $prefix)) {
                    $paths[substr($warning, strlen($prefix))] = true;
                }
            }
        }

        return array_filter($owned, static fn (array $file, string $path): bool => !isset($target[$path])
            && (isset($paths[$path]) || isset($projects[$file['project_id'] ?? ''])), ARRAY_FILTER_USE_BOTH);
    }

    private function fingerprint(?string $revision, array $release, string $world, array $plan, array $target, array $retained): string
    {
        $identities = [];
        foreach (array_keys($plan) as $path) {
            if (isset($target[$path])) {
                $file = $target[$path];
                $identities[$path] = [$file['identity'], $file['sha256'], $file['hashes'], $file['size'], $file['required'] ?? null];
            }
        }

        return hash('sha256', json_encode([$revision, $release, $world, $plan, $identities, $retained], JSON_THROW_ON_ERROR));
    }

    private function ownership(array $release, array $item, string $sha256): array
    {
        return ['sha256' => $sha256, 'identity' => $item['identity'], 'provider' => $release['provider'],
            'version_id' => $release['version_id'], 'file_id' => $item['file_id'], 'project_id' => $item['project_id'],
            'size' => $item['size']];
    }

    private function plan(Server $server, DaemonFileRepository $repo, array $owned, array $target, array $individual): array
    {
        return ModpackDelta::plan($owned, $target, function (string $path, bool $tracked) use ($server, $repo, $individual) {
            $entry = $this->entry($server, $repo, $path);
            if ($entry === null) {
                return null;
            }
            if (!$tracked || isset($individual[strtolower($path)]) || !$this->regular($entry)) {
                return false;
            }

            return $this->digest($server, $repo, $path);
        });
    }

    private function summary(array $plan, array $protected, bool $switch): array
    {
        $counts = array_fill_keys(['add', 'replace', 'delete', 'keep', 'conflict', 'modified', 'preserve'], 0);
        $mods = $counts;
        $conflicts = $modConflicts = $blocking = $paths = [];
        $bytes = $unknown = 0;
        foreach ($plan as $path => $entry) {
            $action = $entry['action'];
            $counts[$action]++;
            $isMod = str_starts_with(strtolower($path), 'mods/');
            if ($isMod) {
                $mods[$action]++;
            }
            if (in_array($action, ['conflict', 'modified'], true)) {
                $conflicts[] = $path;
                if ($isMod) {
                    $modConflicts[] = $path;
                }
                if (ModpackPaths::isExecutablePackContent($path) && ($isMod || $switch || $action === 'conflict')) {
                    $blocking[] = $path;
                }
            }
            if (in_array($action, ['add', 'replace'], true)) {
                $bytes += $entry['size'] ?? 0;
                $unknown += (int) ($entry['size'] === null);
            }
            if ($action !== 'keep') {
                $paths[$path] = $action;
            }
        }

        return ['counts' => $counts, 'mods' => $mods, 'conflicts' => $conflicts, 'mod_conflicts' => $modConflicts,
            'blocking_conflicts' => $blocking, 'paths' => $paths, 'protected' => $protected, 'stage_bytes' => $bytes, 'unknown_sizes' => $unknown];
    }

    private function assertDistinctPaths(array $target): void
    {
        $paths = array_change_key_case($target);
        if (count($paths) !== count($target)) {
            throw new ModpackException('The modpack contains case-insensitive duplicate paths.');
        }
        foreach (array_keys($paths) as $path) {
            [$directory] = ModpackPaths::split($path);
            while ($directory !== '') {
                if (isset($paths[$directory])) {
                    throw new ModpackException('A modpack file conflicts with a target directory.');
                }
                [$directory] = ModpackPaths::split($directory);
            }
        }
    }

    /**
     * @return array{files: array<string, true>, projects: array<string, string>}
     */
    private function individuallyManaged(Server $server, DaemonFileRepository $repo): array
    {
        $entry = $this->entry($server, $repo, 'mods/.pelican-mod-manager.json');
        if ($entry === null) {
            return ['files' => [], 'projects' => []];
        }
        $metadata = json_decode($this->smallFile($server, $repo, 'mods/.pelican-mod-manager.json', $entry, 4_000_000), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($metadata['installed_mods'] ?? null)) {
            throw new ModpackException('The individual mod inventory is unreadable.');
        }
        $directory = $this->listing($server, $repo, 'mods');
        $files = [];
        $projects = [];
        foreach ($metadata['installed_mods'] as $mod) {
            if (($mod['managed_by'] ?? null) !== 'catalog' || !is_string($mod['filename'] ?? null)) {
                continue;
            }
            // Scan metadata can lag an external removal. A real directory
            // replacing the archive is not another installed copy of the mod.
            $listed = $directory[strtolower($mod['filename'])] ?? null;
            if ($listed === null || $this->plainDirectory($listed)) {
                continue;
            }
            $path = 'mods/'.$listed['name'];
            $files[strtolower($path)] = true;
            $source = $mod['source'] ?? null;
            $projectId = $mod['project_id'] ?? null;
            if (is_string($source) && $source !== '' && (is_string($projectId) || is_int($projectId)) && (string) $projectId !== '') {
                $projects[strtolower($source.':'.(string) $projectId)] = $path;
            }
        }

        return ['files' => $files, 'projects' => $projects];
    }

    private function world(Server $server, DaemonFileRepository $repo): string
    {
        $entry = $this->entry($server, $repo, 'server.properties');
        if ($entry === null) {
            return 'world';
        }
        $properties = $this->smallFile($server, $repo, 'server.properties', $entry, 262144);
        $world = 'world';
        foreach (ServerProperties::unfoldedLines($properties) as $line) {
            $line = ltrim($line, " \t\x0c\xef\xbb\xbf");
            if ($line === '' || str_contains('#!', $line[0])) {
                continue;
            }
            // Continuations have already been unfolded. Keep refusing
            // escaped keys rather than guessing which world they designate.
            if (preg_match('/^[^\s=:]*\\\\/', $line) === 1) {
                throw new ModpackException('The world directory cannot be safely resolved from server.properties.');
            }
            if (preg_match('/^level-name(?:\s*[:=]\s*|\s+)(.*)$/D', $line, $match) === 1 || $line === 'level-name') {
                $world = trim($match[1] ?? '');
                if ($world === '' || ModpackPaths::safeRelative($world) !== $world || str_contains($world, ':')) {
                    throw new ModpackException('The custom world path is unsafe or unsupported.');
                }
            }
        }

        return $world;
    }

    private function smallFile(Server $server, DaemonFileRepository $repo, string $path, array $entry, int $limit): string
    {
        if (!$this->regular($entry) || ($this->wings->listedFileSize($entry) ?? PHP_INT_MAX) > $limit) {
            throw new ModpackException("Cannot safely read [$path].");
        }
        $stream = $this->wings->readStream($repo, $server, $path);
        try {
            $body = '';
            while (!$stream->eof() && strlen($body) <= $limit) {
                $chunk = $stream->read($limit + 1 - strlen($body));
                if ($chunk === '') {
                    break;
                }
                $body .= $chunk;
            }
            if (strlen($body) !== $this->wings->listedFileSize($entry)) {
                throw new ModpackException("An incomplete file was read at [$path].");
            }

            return $body;
        } finally {
            $stream->close();
        }
    }

    private function plainDirectory(array $entry): bool
    {
        return ($entry['directory'] ?? false) === true && ($entry['symlink'] ?? true) === false;
    }

    private function regular(array $entry): bool
    {
        return ($entry['file'] ?? false) === true && ($entry['symlink'] ?? true) === false;
    }

    private function entry(Server $server, DaemonFileRepository $repo, string $path): ?array
    {
        [$directory, $filename] = ModpackPaths::split($path);
        if ($directory !== '' && !isset($this->listings[$directory])) {
            $parent = $this->entry($server, $repo, $directory);
            if ($parent === null) {
                return null;
            }
            if (($parent['directory'] ?? false) !== true || ($parent['symlink'] ?? true) !== false || $parent['name'] !== basename($directory)) {
                throw new ModpackException("The parent directory [$directory] is not safe to update.");
            }
            // Protect worlds stored under a pack directory even if a server mod
            // loads them separately from the level-name setting.
            $this->listing($server, $repo, $directory);
            foreach (['level.dat', 'level.dat_old', 'session.lock', 'uid.dat'] as $marker) {
                if (isset($this->listings[$directory][$marker])) {
                    throw new ModpackException("The directory [$directory] contains world data.");
                }
            }
        }

        $entry = $this->listing($server, $repo, $directory)[strtolower($filename)] ?? null;
        if ($entry !== null && $entry['name'] !== $filename) {
            throw new ModpackException("The path [$path] differs in case from an existing path.");
        }

        return $entry;
    }

    private function listing(Server $server, DaemonFileRepository $repo, string $directory): array
    {
        if (!isset($this->listings[$directory])) {
            $entries = [];
            foreach ($this->wings->listDirectory($repo, $server, $directory) as $entry) {
                $key = strtolower($entry['name']);
                if (isset($entries[$key])) {
                    throw new ModpackException("The directory [$directory] has ambiguous file names.");
                }
                $entries[$key] = $entry;
            }
            $this->listings[$directory] = $entries;
        }

        return $this->listings[$directory];
    }

    private function digest(Server $server, DaemonFileRepository $repo, string $path): string
    {
        return $this->inspect($server, $repo, $path)['sha256'];
    }

    /** @return array{sha256: string, bytes: int, temp: string} */
    private function stage(Server $server, DaemonFileRepository $repo, string $directory, string $temp, string $path, array $item): array
    {
        $expected = $item['hashes'];
        if ($item['sha256'] !== null) {
            $expected['sha256'] = $item['sha256'];
        }
        $jar = preg_match('/\.(jar|zip)$/iD', $path) === 1;

        if ($item['open'] !== null) {
            $stream = ($item['open'])();
            try {
                try {
                    $this->wings->putStream($repo, $server, $directory.'/'.$temp, $stream);
                } finally {
                    $stream->close();
                }

                return ['temp' => $temp, ...$this->inspect($server, $repo, $directory.'/'.$temp, $expected, $item['size'], $jar)];
            } catch (Throwable $error) {
                $this->wings->deleteQuietly($repo, $server, $directory, $temp);
                throw $error;
            }
        }

        $urls = array_values(array_unique(array_filter(
            [$item['url'] ?? null, ...($item['fallback_urls'] ?? [])],
            is_string(...),
        )));
        $lastError = null;
        $singleUrl = count($urls) === 1;
        foreach ($urls as $index => $url) {
            $startedAt = hrtime(true);
            for ($attempt = 0; ; $attempt++) {
                // Failed pulls may still be writing. A retry or mirror must not
                // reuse another attempt's path, even after a cleanup request.
                $attemptTemp = $index === 0 && $attempt === 0 ? $temp : "$temp-$index-$attempt";
                try {
                    $this->wings->pullForeground($repo, $server, $url, $directory, $attemptTemp);

                    break;
                } catch (ConnectionException|RequestException $error) {
                    $this->wings->deleteQuietly($repo, $server, $directory, $attemptTemp);
                    $lastError = $error;
                    if ($singleUrl && $attempt === 0 && hrtime(true) - $startedAt <= 60_000_000_000
                        && WingsRemoteFilesystem::isTransientTransferFailure($error, foregroundPull: true)) {
                        continue;
                    }

                    continue 2;
                } catch (Throwable $error) {
                    $this->wings->deleteQuietly($repo, $server, $directory, $attemptTemp);
                    $lastError = $error;

                    continue 2;
                }
            }
            try {
                $attemptPath = $directory.'/'.$attemptTemp;
                try {
                    $verified = $this->inspect($server, $repo, $attemptPath, $expected, $item['size'], $jar);
                } catch (ConnectionException|RequestException $error) {
                    if (!WingsRemoteFilesystem::isTransientTransferFailure($error)) {
                        throw $error;
                    }
                    // The foreground transfer completed: retry the verification
                    // read, rather than downloading the same file from upstream.
                    $verified = $this->inspect($server, $repo, $attemptPath, $expected, $item['size'], $jar);
                }

                return ['temp' => $attemptTemp, ...$verified];
            } catch (Throwable $error) {
                $this->wings->deleteQuietly($repo, $server, $directory, $attemptTemp);
                $lastError = $error instanceof ConnectionException || $error instanceof RequestException
                    ? new ModpackException("Failed to read [$path].", 0, $error)
                    : $error;
            }
        }

        if ($lastError === null || $lastError instanceof ConnectionException || $lastError instanceof RequestException) {
            throw new ModpackException(trans('pelican-mod-manager::strings.modpacks.file_download_failed', ['path' => $path]), previous: $lastError);
        }
        throw $lastError;
    }

    /** @return array{sha256: string, bytes: int} */
    private function inspect(Server $server, DaemonFileRepository $repo, string $path, array $expected = [], ?int $size = null, bool $archive = false): array
    {
        $stream = $this->wings->readStream($repo, $server, $path);
        $algorithms = ['sha256' => hash_init('sha256')];
        foreach (array_intersect(array_keys($expected), ['sha1', 'sha512', 'md5']) as $algorithm) {
            $algorithms[$algorithm] = hash_init($algorithm);
        }
        $bytes = 0;
        $header = '';
        $copy = null;
        try {
            if ($archive && $expected === []) {
                $copy = tmpfile();
                if ($copy === false) {
                    throw new ModpackException('Cannot allocate a temporary file to validate the archive.');
                }
            }
            while (!$stream->eof()) {
                $chunk = $stream->read(262144);
                if ($chunk === '' && !$stream->eof()) {
                    throw new ModpackException("Failed to read [$path].");
                }
                if ($archive && $bytes < 4) {
                    $header .= substr($chunk, 0, 4 - $bytes);
                    if (strlen($header) === 4 && !ArchiveSignature::isZip($header)) {
                        throw new ModpackException("File [$path] is not an archive.");
                    }
                }
                $bytes += strlen($chunk);
                if ($bytes > ($size ?? 1024 ** 3)) {
                    throw new ModpackException("File [$path] exceeds its expected size.");
                }
                if (is_resource($copy) && fwrite($copy, $chunk) !== strlen($chunk)) {
                    throw new ModpackException('Cannot write a temporary copy for archive validation.');
                }
                foreach ($algorithms as $context) {
                    hash_update($context, $chunk);
                }
            }
            if (($size !== null && $bytes !== $size) || ($archive && $bytes < 4)) {
                throw new ModpackException("File [$path] does not match its expected size.");
            }
            if (is_resource($copy)) {
                $zip = new ZipArchive();
                if ($zip->open(stream_get_meta_data($copy)['uri'], ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
                    throw new ModpackException("File [$path] does not have a valid ZIP structure.");
                }
                $zip->close();
            }
            $actual = array_map(hash_final(...), $algorithms);
            foreach ($expected as $algorithm => $hash) {
                if (isset($actual[$algorithm]) && !hash_equals($hash, $actual[$algorithm])) {
                    throw new ModpackException("File [$path] does not match its published hash.");
                }
            }

            return ['sha256' => $actual['sha256'], 'bytes' => $bytes];
        } finally {
            $stream->close();
            if (is_resource($copy)) {
                fclose($copy);
            }
        }
    }

    private function rollback(Server $server, DaemonFileRepository $repo, array $changes): bool
    {
        $ok = true;
        foreach (array_reverse($changes, true) as $path => $change) {
            try {
                $this->listings = [];
                [$directory, $filename] = ModpackPaths::split($path);
                $entry = $this->entry($server, $repo, $path);
                $current = $entry === null ? null : ($this->regular($entry) ? $this->digest($server, $repo, $path) : false);
                if ($current === $change['original']) {
                    continue;
                }
                if ($current !== null) {
                    if ($current !== $change['new']) {
                        throw new ModpackException("File [$path] changed during rollback.");
                    }
                    try {
                        $this->wings->delete($repo, $server, $directory, $filename);
                    } catch (ConnectionException $error) {
                        // Never replay the DELETE; require a fresh, valid listing.
                        if (!$this->wings->confirmsExactAbsence($repo, $server, $directory, $filename, $change['previous'])) {
                            throw $error;
                        }
                    }
                }
                if ($change['previous'] === null) {
                    $this->listings = [];
                    if ($this->entry($server, $repo, $path) !== null) {
                        throw new ModpackException("New file [$path] could not be removed.");
                    }
                } else {
                    try {
                        $this->wings->move($repo, $server, $directory, $change['previous'], $filename);
                    } catch (ConnectionException $error) {
                        // A lost response is not proof that the restore failed.
                        // Do not repeat the rename; verify the resulting file.
                        $this->listings = [];
                        $restored = $this->entry($server, $repo, $path);
                        if ($restored === null || !$this->regular($restored)) {
                            throw $error;
                        }
                    }
                    if ($this->digest($server, $repo, $path) !== $change['original']) {
                        throw new ModpackException("File [$path] could not be restored.");
                    }
                }
            } catch (Throwable $error) {
                report($error);
                $ok = false;
            }
        }

        return $ok;
    }
}
