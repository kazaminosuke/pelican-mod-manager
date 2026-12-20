<?php

namespace Kazaminosuke\ModManager\Sources;

use Illuminate\Support\Facades\Cache;
use Kazaminosuke\ModManager\Enums\ModpackProvider;
use Kazaminosuke\ModManager\Exceptions\ModpackException;
use Kazaminosuke\ModManager\Support\Modpacks\ModpackDescriptor;
use Kazaminosuke\ModManager\Support\UpstreamHttp;
use Throwable;

/**
 * ATLauncher's public pack list. Versions expose a Minecraft version, but not
 * a loader or a server archive, and pelican-eggs has no ATLauncher egg.
 * Packs can be looked up and are then reported as unsupported.
 */
final class AtlauncherModpackSource
{
    public const UNSUPPORTED = 'ATLauncher has no Pelican egg, and the public version API does not include a loader or a server archive. The pack cannot be provisioned without guessing.';

    private const SIMPLE = 'https://api.atlauncher.com/v1/packs/simple';

    private const PUBLIC_LIST_CACHE_KEY = 'mod-manager:atlauncher-public-list:v1';

    private const PUBLIC_LIST_TTL_SECONDS = 60;

    private const PACK = 'https://api.atlauncher.com/v1/pack/';

    /**
     * @return list<ModpackDescriptor>
     */
    public function search(string $query): array
    {
        $query = mb_strtolower(trim($query));
        if (mb_strlen($query) < 2) {
            return [];
        }

        $packs = $this->publicList();
        $descriptors = [];
        foreach ($packs as ['safeName' => $safeName, 'name' => $name]) {
            if (!str_contains(mb_strtolower($name), $query) && !str_contains(mb_strtolower($safeName), $query)) {
                continue;
            }

            $descriptors[] = $this->unsupported($safeName, $name !== '' ? $name : $safeName, null, null);
            if (count($descriptors) >= 12) {
                break;
            }
        }

        return $descriptors;
    }

    /** @return list<array{safeName: string, name: string}> */
    private function publicList(): array
    {
        try {
            $cached = Cache::get(self::PUBLIC_LIST_CACHE_KEY);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        $packs = $this->loadPublicList();
        try {
            Cache::put(self::PUBLIC_LIST_CACHE_KEY, $packs, self::PUBLIC_LIST_TTL_SECONDS);
        } catch (Throwable $exception) {
            report($exception);
        }

        return $packs;
    }

    /**
     * The API serves the whole list regardless of search term. Keep only
     * public search fields, and never cache upstream failures as an empty list.
     *
     * @return list<array{safeName: string, name: string}>
     */
    private function loadPublicList(): array
    {
        $response = UpstreamHttp::json()
            ->timeout(12)
            ->connectTimeout(3)
            ->get(self::SIMPLE)
            ->throw();
        $payload = json_decode($response->body());

        if (($payload->error ?? false) === true || !is_array($payload->data ?? null)) {
            throw new ModpackException('ATLauncher returned an invalid catalog response.');
        }

        $packs = [];
        foreach ($payload->data as $pack) {
            if (($pack->type ?? null) !== 'public' || !is_string($pack->safeName ?? null)) {
                continue;
            }

            $safeName = trim($pack->safeName);
            if (preg_match('/^[A-Za-z0-9]+$/D', $safeName) !== 1) {
                continue;
            }

            $packs[] = ['safeName' => $safeName, 'name' => is_string($pack->name ?? null) ? $pack->name : ''];
        }

        return $packs;
    }

    /**
     * @return list<array{id: string, label: string, minecraft: ?string}>
     */
    public function versions(string $safeName): array
    {
        return $this->versionsFromPack($this->fetch($safeName));
    }

    /**
     * @param  array<string, mixed>  $pack
     * @return list<array{id: string, label: string, minecraft: ?string}>
     */
    private function versionsFromPack(array $pack): array
    {
        $versions = [];
        foreach (is_array($pack['versions'] ?? null) ? $pack['versions'] : [] as $version) {
            if (!is_array($version)) {
                continue;
            }

            $id = trim((string) ($version['version'] ?? ''));
            if ($id === '') {
                continue;
            }

            $minecraft = trim((string) ($version['minecraft'] ?? '')) ?: null;
            $versions[] = [
                'id' => $id,
                'label' => $minecraft !== null ? $id.' (Minecraft '.$minecraft.')' : $id,
                'minecraft' => $minecraft,
            ];
        }

        return $versions;
    }

    public function describe(string $safeName, ?string $versionId = null): ?ModpackDescriptor
    {
        $safeName = trim($safeName);
        if (preg_match('/^[A-Za-z0-9]+$/', $safeName) !== 1) {
            return null;
        }

        $pack = $this->fetch($safeName);
        if ($pack === []) {
            return null;
        }

        $minecraft = null;
        $selected = null;
        foreach ($this->versionsFromPack($pack) as $version) {
            if ($versionId === null || $versionId === '' || $version['id'] === $versionId) {
                $selected = $version;
                $minecraft = $version['minecraft'];
                break;
            }
        }

        if ($versionId !== null && $versionId !== '' && $selected === null) {
            return null;
        }

        return $this->unsupported(
            $safeName,
            (string) ($pack['name'] ?? $safeName),
            $selected['id'] ?? null,
            $minecraft,
        );
    }

    /** @return array<string, mixed> */
    private function fetch(string $safeName): array
    {
        if (preg_match('/^[A-Za-z0-9]+$/', $safeName) !== 1) {
            return [];
        }

        $response = UpstreamHttp::json()
            ->timeout(8)
            ->connectTimeout(3)
            ->get(self::PACK.$safeName.'/')
            ->throw();
        $payload = json_decode($response->body());
        $data = $payload->data ?? null;

        if (($payload->error ?? false) === true
            || !($data instanceof \stdClass)
            || ($data->safeName ?? null) !== $safeName
            || !is_array($data->versions ?? null)) {
            throw new ModpackException('ATLauncher returned invalid pack details.');
        }

        foreach ($data->versions as $version) {
            if (!($version instanceof \stdClass)
                || !is_string($version->version ?? null)
                || trim($version->version) === ''
                || (isset($version->minecraft) && !is_string($version->minecraft))) {
                throw new ModpackException('ATLauncher returned invalid pack versions.');
            }
        }

        return [
            'name' => is_string($data->name ?? null) ? $data->name : $safeName,
            'versions' => array_map(static fn (\stdClass $version): array => (array) $version, $data->versions),
        ];
    }

    private function unsupported(string $id, string $title, ?string $versionId, ?string $minecraft): ModpackDescriptor
    {
        return new ModpackDescriptor(
            provider: ModpackProvider::Atlauncher->value,
            id: $id,
            title: $title,
            versionId: $versionId,
            versionName: $versionId,
            minecraftVersion: $minecraft,
            loader: null,
            loaderVersion: null,
            iconUrl: null,
            provisioningProfileId: null,
            variables: [],
            archiveAllowed: false,
            unsupportedReason: self::UNSUPPORTED,
        );
    }
}
