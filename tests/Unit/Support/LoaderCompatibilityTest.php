<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Support;

use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Support\LoaderCompatibility;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class LoaderCompatibilityTest extends TestCase
{
    public function test_compatible_loaders_follow_what_the_server_software_documents(): void
    {
        self::assertSame(['quilt', 'fabric'], LoaderCompatibility::accepted(ProjectType::Mod, 'quilt'));
        self::assertSame(['fabric'], LoaderCompatibility::accepted(ProjectType::Mod, 'fabric'));
        self::assertSame(['purpur', 'paper', 'spigot', 'bukkit'], LoaderCompatibility::accepted(ProjectType::Plugin, 'purpur'));
        self::assertSame(['paper', 'spigot', 'bukkit'], LoaderCompatibility::accepted(ProjectType::Plugin, 'paper'));
        self::assertSame(['waterfall', 'bungeecord'], LoaderCompatibility::accepted(ProjectType::Plugin, 'waterfall'));
        // Folia only loads plugins that opt in; Velocity has its own API.
        self::assertSame(['folia'], LoaderCompatibility::accepted(ProjectType::Plugin, 'folia'));
        self::assertSame(['velocity'], LoaderCompatibility::accepted(ProjectType::Plugin, 'velocity'));
        self::assertSame([], LoaderCompatibility::accepted(ProjectType::Plugin, null));
    }

    #[TestWith(['mod', 'quilt', ['quilt', 'fabric'], 'confirmed'])]
    #[TestWith(['mod', 'quilt', ['fabric'], 'unconfirmed'])]
    #[TestWith(['plugin', 'paper', ['spigot'], 'unconfirmed'])]
    #[TestWith(['plugin', 'purpur', ['paper'], 'confirmed'])]
    #[TestWith(['plugin', 'purpur', ['bukkit'], 'unconfirmed'])]
    #[TestWith(['plugin', 'folia', ['paper'], 'unconfirmed'])]
    #[TestWith(['plugin', 'paper', null, 'unknown'])]
    public function test_confirmation_names_builds_that_only_list_a_compatible_loader(string $type, string $loader, ?array $listed, string $expected): void
    {
        self::assertSame($expected, LoaderCompatibility::confirmation(ProjectType::from($type), $loader, $listed));
    }

    public function test_curseforge_loader_names_are_read_from_game_versions(): void
    {
        self::assertSame(['fabric', 'quilt'], LoaderCompatibility::buildLoaders(['game_versions' => ['1.21.1', 'Fabric', 'Quilt']]));
        self::assertNull(LoaderCompatibility::buildLoaders(['game_versions' => ['1.21.1']]));
        self::assertSame(['paper'], LoaderCompatibility::buildLoaders(['loaders' => ['PAPER']]));
    }

    public function test_bulk_updates_never_trade_a_confirmed_build_for_an_unconfirmed_one(): void
    {
        $fabricOnly = ['loaders' => ['fabric']];

        self::assertTrue(LoaderCompatibility::lowersConfirmation(ProjectType::Mod, 'quilt', ['source' => 'modrinth', 'loaders' => ['quilt']], $fabricOnly));
        self::assertFalse(LoaderCompatibility::lowersConfirmation(ProjectType::Mod, 'quilt', ['source' => 'modrinth', 'loaders' => ['fabric']], $fabricOnly));
        self::assertFalse(LoaderCompatibility::lowersConfirmation(ProjectType::Mod, 'quilt', ['source' => 'modrinth', 'loaders' => ['quilt']], ['loaders' => ['quilt']]));
        // Earlier Modrinth and CurseForge lookups only returned native builds.
        self::assertTrue(LoaderCompatibility::lowersConfirmation(ProjectType::Mod, 'quilt', ['source' => 'curseforge'], $fabricOnly));
        // Other sources keep their earlier behaviour.
        self::assertFalse(LoaderCompatibility::lowersConfirmation(ProjectType::Plugin, 'paper', ['source' => 'spigot'], ['loaders' => ['spigot']]));
    }
}
