<?php

namespace Kazaminosuke\ModManager\Contracts;

use App\Models\Server;

/**
 * For explicit selection in the Versions dialog only. Never use these
 * candidates to install the latest release, resolve dependencies or update.
 */
interface PluginVersionHistoryInterface
{
    /**
     * Remove only the Minecraft-version constraint, keeping the same plugin
     * platform and download policy. A failed lookup must throw, not return [].
     *
     * @return array<int, mixed>
     */
    public function getPluginVersionsAcrossMinecraftReleases(string $projectId, Server $server): array;
}
