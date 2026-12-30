<?php

namespace Kazaminosuke\ModManager\Enums;

use App\Models\Server;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Kazaminosuke\ModManager\Support\CatalogCompatibilityOverride;
use Kazaminosuke\ModManager\Support\EggProfileResolver;

enum MinecraftLoader: string implements HasIcon, HasLabel
{
    case Babric = 'babric';
    case BtaBabric = 'bta-babric';
    case Canvas = 'canvas';
    case NeoForge = 'neoforge';
    case Forge = 'forge';
    case Fabric = 'fabric';
    case Quilt = 'quilt';
    case JavaAgent = 'java-agent';
    case LegacyFabric = 'legacy-fabric';
    case LiteLoader = 'liteloader';
    case ModLoader = 'modloader';
    case NilLoader = 'nilloader';
    case Ornithe = 'ornithe';
    case Rift = 'rift';
    case Folia = 'folia';
    case Purpur = 'purpur';
    case Paper = 'paper';
    case Calcite = 'calcite';
    case Spigot = 'spigot';
    case Bukkit = 'bukkit';
    case Sponge = 'sponge';
    case Velocity = 'velocity';
    case Waterfall = 'waterfall';
    case Bungeecord = 'bungeecord';
    case Geyser = 'geyser';

    public function getLabel(): string
    {
        return match ($this) {
            self::BtaBabric => 'BTA Babric',
            self::JavaAgent => 'Java Agent',
            self::LegacyFabric => 'Legacy Fabric',
            self::LiteLoader => 'LiteLoader',
            self::ModLoader => 'ModLoader',
            self::NeoForge => 'NeoForge',
            self::NilLoader => 'NilLoader',
            self::Bungeecord => 'BungeeCord',
            default => str($this->name)->title(),
        };
    }

    public function getIcon(): string
    {
        return match ($this) {
            self::NeoForge => 'mcloader-neoforge',
            self::Forge => 'mcloader-forge',
            self::Fabric => 'mcloader-fabric',
            self::Quilt => 'mcloader-quilt',
            self::Folia => 'mcloader-folia',
            self::Purpur => 'mcloader-purpur',
            self::Paper => 'mcloader-paper',
            self::Spigot => 'mcloader-spigot',
            self::Bukkit => 'mcloader-bukkit',
            self::Sponge => 'mcloader-sponge',
            self::Velocity => 'mcloader-velocity',
            self::Waterfall => 'mcloader-waterfall',
            self::Bungeecord => 'mcloader-bungeecord',
            default => 'tabler-package',
        };
    }

    /**
     * Explicit tag first (fromTags() is unchanged - still a pure function of
     * the egg's tags alone). Only when no loader tag is present does this
     * fall back to EggProfileResolver, which the 0/54-official-eggs-carry-a-
     * loader-tag finding in Stage 8's design doc is what makes necessary in
     * the first place. The resolver only ever returns a loader here from an
     * *exact* match (uuid/update_url/name+signature) or the non-colliding-
     * signature tier - never from the heuristic tier, which by design
     * (Stage 8 依頼B) never guesses a loader, only a project type.
     */
    public static function fromServer(Server $server): ?MinecraftLoader
    {
        if (($override = CatalogCompatibilityOverride::loader($server)) !== null) {
            return self::tryFrom($override);
        }

        $server->loadMissing('egg');

        $tags = $server->egg->tags ?? [];
        $explicit = self::fromTags($tags);

        if ($explicit !== null) {
            return $explicit;
        }

        if (!(bool) config('pelican-mod-manager.egg_autodetect_enabled', true)) {
            return null;
        }

        $loader = EggProfileResolver::resolve($server)->loader;

        return $loader !== null ? self::tryFrom($loader) : null;
    }

    /**
     * The loader a page for $type works with. A hybrid server (Mohist,
     * Arclight, Ketting...) runs mods with its primary loader and plugins
     * through a Bukkit-family API.
     */
    public static function forType(Server $server, ProjectType $type): ?MinecraftLoader
    {
        if (($override = CatalogCompatibilityOverride::loader($server)) !== null) {
            return self::tryFrom($override);
        }

        if ($type === ProjectType::Plugin && ($plugin = self::hybridPluginLoader($server)) !== null) {
            return self::tryFrom($plugin);
        }

        return self::fromServer($server);
    }

    /**
     * The plugin API of an auto-detected hybrid egg whose primary project
     * type is mods, or null. Eggs that declare their own type through
     * features or tags are never treated as hybrids.
     */
    public static function hybridPluginLoader(Server $server): ?string
    {
        if (!(bool) config('pelican-mod-manager.egg_autodetect_enabled', true)
            || ProjectType::fromServerExplicit($server) !== null
            || self::fromTags($server->egg->tags ?? []) !== null) {
            return null;
        }

        $resolved = EggProfileResolver::resolve($server);

        return $resolved->projectType === 'mod' ? $resolved->pluginLoader : null;
    }

    /**
     * Egg tags as the plugin compares them. Admins type tags freely, so
     * "Minecraft" or " Paper " mean the same as the lowercase tag.
     *
     * @param array<mixed> $tags
     * @return list<string>
     */
    public static function normalizeTags(array $tags): array
    {
        $normalized = [];
        foreach ($tags as $tag) {
            if (is_string($tag) && ($tag = strtolower(trim($tag))) !== '') {
                $normalized[] = $tag;
            }
        }

        return $normalized;
    }

    /** @param array<mixed> $tags */
    public static function fromTags(array $tags): ?MinecraftLoader
    {
        $tags = self::normalizeTags($tags);

        if (in_array('minecraft', $tags, true)) {
            if (in_array('calcite', $tags, true)) {
                return self::Calcite;
            }

            if (in_array('neoforge', $tags) || in_array('neoforged', $tags)) {
                return self::NeoForge;
            }

            if (in_array('forge', $tags)) {
                return self::Forge;
            }

            if (in_array('fabric', $tags)) {
                return self::Fabric;
            }

            if (in_array('quilt', $tags)) {
                return self::Quilt;
            }

            // Canvas (CanvasMC) is a Folia fork, DivineMC a Purpur fork, and
            // the rest Paper forks that load Paper plugins.
            if (in_array('folia', $tags) || in_array('canvasmc', $tags)) {
                return self::Folia;
            }

            if (in_array('purpur', $tags) || in_array('divinemc', $tags)) {
                return self::Purpur;
            }

            if (array_intersect(['paper', 'leaf', 'pufferfish', 'gale', 'leaves', 'plazma'], $tags) !== []) {
                return self::Paper;
            }

            if (in_array('bukkit', $tags)) {
                return self::Bukkit;
            }

            if (in_array('spigot', $tags)) {
                return self::Spigot;
            }

            if (in_array('sponge', $tags)) {
                return self::Sponge;
            }

            if (in_array('velocity', $tags)) {
                return self::Velocity;
            }

            if (in_array('waterfall', $tags)) {
                return self::Waterfall;
            }

            if (in_array('bungeecord', $tags)) {
                return self::Bungeecord;
            }

        }

        return null;
    }
}
