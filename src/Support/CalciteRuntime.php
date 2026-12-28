<?php

namespace Kazaminosuke\ModManager\Support;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final readonly class CalciteRuntime
{
    private const RELEASES_URL = 'https://calcitemc.com/api/releases.json';

    public function __construct(
        public string $minecraft,
        public int $protocol,
        public string $api,
        public string $target,
        public bool $wasm,
        public ?string $release,
    ) {}

    public static function resolve(Server $server): self
    {
        // The installer and Calcite itself maintain this marker, including
        // on server updates. CALCITE_BUILD takes precedence over egg version variables.
        $tag = trim(app(WingsRemoteFilesystem::class)->readPrefix(
            app(DaemonFileRepository::class), $server, '', '.calcite-build', 128,
        ));
        $node = $server->node->systemInformation();
        $target = match (($node['os'] ?? '').'/'.($node['architecture'] ?? '')) {
            'linux/amd64', 'linux/x86_64' => 'linux-x64',
            'linux/arm64', 'linux/aarch64' => 'linux-arm64',
            default => throw new RuntimeException('Unsupported Calcite node platform.'),
        };

        $catalog = cache()->remember('pmm:calcite:releases:v1', 600, static function (): array {
            $data = Http::timeout(4)->get(self::RELEASES_URL)->throw()->json();
            if (!is_array($data['releases'] ?? null) || !is_array($data['lines'] ?? null)) {
                throw new RuntimeException('Invalid Calcite release metadata.');
            }

            return $data;
        });

        foreach ($catalog['releases'] as $release) {
            if (($release['tag'] ?? null) === $tag) {
                return self::fromRelease($release, $release['minecraft'] ?? $release['minecraft_version'] ?? $release['mc_version'] ?? null, $target, $release['version'] ?? null);
            }
        }
        foreach ($catalog['lines'] as $line) {
            foreach ($line['builds'] ?? [] as $build) {
                if (($build['tag'] ?? null) === $tag) {
                    return self::fromRelease($build, $line['version'] ?? null, $target, null);
                }
            }
        }

        // Older dated nightlies fall out of the website's recent-build list.
        if (preg_match('/^(?:nightly-[0-9.-]+|[0-9.]+-[0-9.-]+)$/D', $tag)) {
            $build = cache()->remember('pmm:calcite:build:'.$tag, 3600, static fn () => Http::timeout(4)
                ->get("https://github.com/ellipog/calcite/releases/download/{$tag}/nightly.json")->throw()->json());
            if (is_array($build)) {
                if (!array_key_exists('wasmtime_version', $build)) {
                    $build['wasmtime_version'] = app(WingsRemoteFilesystem::class)->findListedFile(
                        app(DaemonFileRepository::class), $server, '', 'libwasmtime.so',
                    ) === null ? null : 'installed';
                }

                return self::fromRelease($build, $build['minecraft'] ?? $build['mc_version'] ?? $build['minecraft_version'] ?? null, $target, null);
            }
        }

        throw new RuntimeException('The installed Calcite build is absent from the official release metadata.');
    }

    private static function fromRelease(array $build, mixed $minecraft, string $target, ?string $release): self
    {
        if (!is_string($minecraft) || !is_int($build['protocol'] ?? null) || !is_string($build['plugin_api'] ?? null)) {
            throw new RuntimeException('The installed Calcite build has incomplete compatibility metadata.');
        }

        return new self($minecraft, $build['protocol'], $build['plugin_api'], $target, !empty($build['wasmtime_version']), $release);
    }

    /** Warn if the runtime can select a Trusted Native build for this bundle. */
    public function variant(array $entry): ?string
    {
        $requested = $entry['api_version'] ?? '';
        if (version_compare($requested, $this->api, '>')) {
            return null;
        }

        if ($this->compatibilityRow($entry) === null) {
            return null;
        }

        return $this->executionVariant($entry);
    }

    /** @return array<string, string> */
    public function dependencies(array $entry): array
    {
        $dependencies = $this->compatibilityRow($entry)?->server->dependencies ?? null;
        if ($dependencies === null) {
            return [];
        }
        $dependencies = (array) $dependencies;
        foreach ($dependencies as $id => $requirement) {
            if (!is_string($id) || !is_string($requirement)) {
                throw new RuntimeException('Invalid Calcite plugin dependency metadata.');
            }
        }

        return $dependencies;
    }

    private function compatibilityRow(array $entry): ?object
    {
        foreach ($entry['compatibility'] ?? [] as $row) {
            if (($row->mc_version ?? null) === $this->minecraft && ($row->protocol ?? null) === $this->protocol
                && ($this->release === null || version_compare($this->release, (string) ($row->server->calcite_version ?? ''), '>='))) {
                return $row;
            }
        }

        return null;
    }

    public function executionVariant(array $entry): ?string
    {
        $targets = (array) ($entry['targets'] ?? []);
        $native = $targets[$this->target] ?? null;
        if ($native === 'Trusted Native') {
            return $native;
        }
        if ($this->wasm && ($targets['plugin.wasm'] ?? null) === 'WASM Sandboxed') {
            return 'WASM Sandboxed';
        }

        return $native === 'Safe Native Calx' ? $native : null;
    }
}
