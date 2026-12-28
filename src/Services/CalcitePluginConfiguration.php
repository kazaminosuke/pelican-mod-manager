<?php

namespace Kazaminosuke\ModManager\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Exception;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Kazaminosuke\ModManager\Support\CalciteCapabilityReview;
use Kazaminosuke\ModManager\Support\CalciteSettingsDocument;
use Kazaminosuke\ModManager\Support\WingsRemoteFilesystem;
use RuntimeException;
use Throwable;

/** Reads and applies narrowly scoped Calcite plugin settings through Wings. */
final class CalcitePluginConfiguration
{
    private const PROPERTIES = 'calcite.properties';

    private const CAPABILITIES = 'plugins/capabilities.toml';

    /** @param list<string> $requested */
    public function review(Server $server, DaemonFileRepository $files, string $id, array $requested, string $variant): array
    {
        [$properties, $toml] = $this->read($server, $files);
        $review = CalciteCapabilityReview::build($properties, $toml, $id, $requested, $variant);
        $configured = CalciteSettingsDocument::capabilities($toml, $id);
        $review['id'] = $id;
        $review['variant'] = $variant;
        $review['grant'] = $configured['grant'];
        $review['deny'] = $configured['deny'];
        $review['token'] = hash('sha256', json_encode([$id, $variant, $requested, $properties, $toml], JSON_THROW_ON_ERROR));

        return $review;
    }

    /** @param list<string> $requested */
    public function apply(
        Server $server,
        DaemonFileRepository $files,
        string $id,
        array $requested,
        string $variant,
        string $expectedToken,
        bool $trusted,
        bool $wasm,
        array $grant,
        array $deny,
    ): void {
        [$properties, $toml] = $this->read($server, $files);
        $actual = hash('sha256', json_encode([$id, $variant, $requested, $properties, $toml], JSON_THROW_ON_ERROR));
        if (!hash_equals($actual, $expectedToken)) {
            throw new RuntimeException(trans('pelican-mod-manager::strings.version.calcite_review_required'));
        }

        $review = CalciteCapabilityReview::build($properties, $toml, $id, $requested, $variant);
        $newToml = $toml;
        $newProperties = CalciteSettingsDocument::setListItem($properties, 'trusted-plugins', $id, $trusted);
        $newProperties = CalciteSettingsDocument::setListItem($newProperties, 'wasm-plugins', $id, $wasm);
        $requestedSet = array_fill_keys($review['requested'], true);
        foreach ($grant as $capability) {
            if (!isset($requestedSet[$capability])) {
                throw new RuntimeException('Only capabilities requested by this Calcite plugin can be granted here.');
            }
        }
        foreach ($deny as $capability) {
            if (!isset($requestedSet[$capability])) {
                throw new RuntimeException('Only capabilities requested by this Calcite plugin can be denied here.');
            }
        }
        if (array_intersect($grant, $deny) !== []) {
            throw new RuntimeException('A Calcite capability cannot be granted and denied at the same time.');
        }
        foreach ($review['requested'] as $capability) {
            $newToml = CalciteSettingsDocument::setCapability($newToml, $id, $capability, 'grant', in_array($capability, $grant, true));
            $newToml = CalciteSettingsDocument::setCapability($newToml, $id, $capability, 'deny', in_array($capability, $deny, true));
        }
        if ($newProperties === $properties && $newToml === $toml) {
            return;
        }

        $wings = app(WingsRemoteFilesystem::class);
        $tomlExists = $toml !== '' || $this->exists($wings, $files, $server, self::CAPABILITIES);
        try {
            if ($newToml !== $toml) {
                if (!$tomlExists) {
                    $this->ensureDirectory($files, $server, 'plugins');
                }
                $files->setServer($server)->putContent(self::CAPABILITIES, $newToml)->throw();
            }
            if ($newProperties !== $properties) {
                $files->setServer($server)->putContent(self::PROPERTIES, $newProperties)->throw();
            }
        } catch (Throwable $error) {
            if ($newToml !== $toml) {
                try {
                    // A manual edit may have landed after the original write.
                    // Restore only when Wings still has exactly what we wrote.
                    if ($files->setServer($server)->getContent(self::CAPABILITIES, 1024 * 1024) !== $newToml) {
                        throw new RuntimeException('The Calcite capability file changed during rollback.');
                    }
                    if ($tomlExists) {
                        $files->setServer($server)->putContent(self::CAPABILITIES, $toml)->throw();
                    } else {
                        $files->setServer($server)->deleteFiles('/', [self::CAPABILITIES])->throw();
                    }
                } catch (FileNotFoundException) {
                    // The attempted creation did not reach Wings.
                } catch (Throwable $rollbackError) {
                    report($rollbackError);
                }
            }
            throw $error;
        }
    }

    /** @return array{string, string} */
    private function read(Server $server, DaemonFileRepository $files): array
    {
        $files->setServer($server);
        $properties = $files->getContent(self::PROPERTIES, 1024 * 1024);
        try {
            $toml = $files->getContent(self::CAPABILITIES, 1024 * 1024);
        } catch (FileNotFoundException) {
            $toml = '';
        }

        return [$properties, $toml];
    }

    private function exists(WingsRemoteFilesystem $wings, DaemonFileRepository $files, Server $server, string $path): bool
    {
        $folder = dirname($path);
        $name = basename($path);
        foreach ($wings->listDirectory($files, $server, $folder) as $item) {
            if (($item['name'] ?? null) === $name && ($item['file'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    private function ensureDirectory(DaemonFileRepository $files, Server $server, string $directory): void
    {
        try {
            $files->setServer($server)->createDirectory(basename($directory), dirname($directory))->throw();
        } catch (Exception $error) {
            $found = false;
            foreach (app(WingsRemoteFilesystem::class)->listDirectory($files, $server, dirname($directory)) as $item) {
                if (($item['name'] ?? null) === basename($directory) && ($item['directory'] ?? false) === true) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                throw $error;
            }
        }
    }
}
