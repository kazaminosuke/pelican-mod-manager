<?php

namespace Kazaminosuke\ModManager\Support;

use App\Models\Server;
use Kazaminosuke\ModManager\Contracts\PluginVersionHistoryInterface;
use Kazaminosuke\ModManager\Contracts\ProjectSourceInterface;
use Kazaminosuke\ModManager\Contracts\SourceFetchAuthoritativeInterface;
use Kazaminosuke\ModManager\Enums\MinecraftLoader;
use Kazaminosuke\ModManager\Enums\ProjectSourceKey;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Exceptions\DownloadUnavailableException;
use Kazaminosuke\ModManager\Exceptions\VersionSelectionException;
use Kazaminosuke\ModManager\Sources\HangarSource;
use Kazaminosuke\ModManager\Sources\SpigotSource;
use Throwable;

/** Only the Versions dialog can request unverified plugin candidates. */
final readonly class CatalogVersionSelection
{
    /** @param array<int, array<string, mixed>> $versions */
    private function __construct(
        public array $versions,
        public bool $unverified = false,
        public ?string $unlistedSpigotMinecraft = null,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public static function compatible(ProjectSourceInterface $source, string $projectId, Server $server, ProjectType $type): array
    {
        try {
            $versions = $source instanceof SourceFetchAuthoritativeInterface
                ? $source->getVersionsAuthoritatively($projectId, $server, $type)
                : $source->getVersions($projectId, $server, $type);
        } catch (DownloadUnavailableException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new VersionSelectionException(VersionSelectionException::UNAVAILABLE, $exception);
        }

        return self::validated($versions);
    }

    public static function forDialog(ProjectSourceInterface $source, string $projectId, Server $server, ProjectType $type): self
    {
        try {
            // Spigot has separate latest-only and full-history endpoints.
            if ($source instanceof SpigotSource) {
                $history = $source->versionHistory($projectId, $type, $server);

                return new self(self::validated($history['versions']), unlistedSpigotMinecraft: $history['unlistedMinecraft']);
            }

            $versions = self::compatible($source, $projectId, $server, $type);
            if ($versions !== [] || $type !== ProjectType::Plugin || !$source instanceof PluginVersionHistoryInterface) {
                return new self($versions);
            }

            $candidates = self::validated($source->getPluginVersionsAcrossMinecraftReleases($projectId, $server));
        } catch (DownloadUnavailableException|VersionSelectionException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new VersionSelectionException(VersionSelectionException::UNAVAILABLE, $exception);
        }

        // Preserve blocked releases for the explanatory UI, never as a way
        // around a distribution restriction or a missing downloadable JAR.
        foreach ($candidates as &$candidate) {
            $file = ProjectPrimaryFile::fromVersion($candidate);
            if ($file !== null && !str_ends_with(strtolower($file['filename']), '.jar')) {
                $candidate['files'] = [];
                $candidate['download_unavailable'] ??= DownloadUnavailableException::UNSUPPORTED_FILE;
            }
        }
        unset($candidate);

        return new self($candidates, $candidates !== []);
    }

    /**
     * Empty project metadata isn't evidence of incompatibility. In particular,
     * do not infer a loader mismatch from a project lacking a loader list.
     *
     * @param  array<string, mixed>  $record
     */
    public static function emptyReason(array $record, ProjectType $type, ?string $minecraft, ?string $loader, bool $dialog): string
    {
        $source = ProjectSourceKey::tryFrom((string) ($record['source'] ?? ''));
        if (in_array($source, [ProjectSourceKey::Spigot, ProjectSourceKey::GitHubReleases], true)) {
            return 'no_releases';
        }

        $needsLoader = $source === ProjectSourceKey::Hangar
            || ($source === ProjectSourceKey::Modrinth && $type === ProjectType::Plugin)
            || $type === ProjectType::Mod;
        $listedLoaders = is_array($record['loaders'] ?? null) ? $record['loaders'] : [];
        if ($needsLoader && ($loader === null || ($type === ProjectType::Mod && $listedLoaders !== [] && !in_array($loader, $listedLoaders, true)))) {
            return 'loader';
        }

        if ($source === ProjectSourceKey::Hangar && HangarSource::platformForLoader(MinecraftLoader::tryFrom($loader ?? '')) === null) {
            return 'platform';
        }

        if ($type === ProjectType::Plugin) {
            return $dialog ? 'no_releases' : 'plugin_not_listed';
        }

        $listedVersions = is_array($record['minecraft_versions'] ?? null) ? $record['minecraft_versions'] : [];
        if ($minecraft === null || ($listedVersions !== [] && !in_array($minecraft, $listedVersions, true)) || !$needsLoader) {
            return 'minecraft';
        }

        return 'no_match';
    }

    /**
     * @param  array<int, mixed>  $versions
     * @return array<int, array<string, mixed>>
     */
    private static function validated(array $versions): array
    {
        foreach ($versions as $version) {
            if (!is_array($version) || !is_scalar($version['id'] ?? null) || trim((string) $version['id']) === '') {
                throw new VersionSelectionException(VersionSelectionException::UNAVAILABLE);
            }
        }

        return $versions;
    }
}
