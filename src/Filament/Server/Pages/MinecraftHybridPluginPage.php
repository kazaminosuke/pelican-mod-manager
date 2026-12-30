<?php

namespace Kazaminosuke\ModManager\Filament\Server\Pages;

use App\Models\Server;
use Filament\Facades\Filament;
use Kazaminosuke\ModManager\Enums\ProjectType;

/**
 * The plugin side of a hybrid server (Mohist, Arclight, Ketting, Magma,
 * Banner). ModManagerPage keeps managing its mods; this page manages
 * plugins/ with the server's Bukkit-family plugin API as the loader.
 */
class MinecraftHybridPluginPage extends ModManagerPage
{
    protected static string|\BackedEnum|null $navigationIcon = 'tabler-plug';

    protected static ?string $slug = 'mod-manager-plugins';

    public static function getNavigationSort(): ?int
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return static::navigationSortFor(ProjectType::Plugin, $server);
    }

    public static function getNavigationLabel(): string
    {
        return trans('pelican-mod-manager::strings.minecraft_plugins');
    }

    /** @return array<int, ProjectType> */
    protected static function enabledProjectTypesForAccess(): array
    {
        return [ProjectType::Plugin];
    }

    protected static function detectProjectType(Server $server): ?ProjectType
    {
        return ProjectType::supportsHybridPlugins($server) ? ProjectType::Plugin : null;
    }

    /** The manual-setup prompt belongs to ModManagerPage only. */
    protected static function needsManualEggSetup(Server $server): bool
    {
        return false;
    }
}
