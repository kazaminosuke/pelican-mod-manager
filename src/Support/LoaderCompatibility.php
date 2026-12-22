<?php

namespace Kazaminosuke\ModManager\Support;

use Closure;
use Kazaminosuke\ModManager\Enums\ProjectType;

/**
 * One table for which published builds a server loader can run.
 *
 * accepted() widens search, version lists and update lookups to builds the
 * server software itself documents as loadable. confirmation() tells the
 * caller whether a particular build's distributor named this environment:
 * builds that only list a compatible loader install with a warning and are
 * never chosen by a bulk update over a build that was confirmed.
 */
final class LoaderCompatibility
{
    public const CONFIRMED = 'confirmed';

    public const UNCONFIRMED = 'unconfirmed';

    public const UNKNOWN = 'unknown';

    /**
     * Compatible loaders beyond the server's own, in preference order.
     * Folia and Velocity deliberately have none: Folia loads only plugins
     * that opt in, and Velocity has its own plugin API.
     */
    private const COMPATIBLE = [
        'mod' => [
            'quilt' => ['fabric'],
        ],
        'plugin' => [
            'purpur' => ['paper', 'spigot', 'bukkit'],
            'paper' => ['spigot', 'bukkit'],
            'spigot' => ['bukkit'],
            'waterfall' => ['bungeecord'],
        ],
    ];

    /**
     * Loaders whose builds count as declared for the server. Purpur is a
     * drop-in Paper replacement and Paper plugins rarely list it, which the
     * catalog has always treated as a match.
     */
    private const DECLARED = [
        'plugin' => [
            'purpur' => ['paper'],
        ],
    ];

    /** @return list<string> */
    public static function accepted(ProjectType $type, ?string $loader): array
    {
        if ($loader === null || $loader === '') {
            return [];
        }

        return [$loader, ...(self::COMPATIBLE[$type->value][$loader] ?? [])];
    }

    /** @return list<string> */
    public static function declared(ProjectType $type, ?string $loader): array
    {
        if ($loader === null || $loader === '') {
            return [];
        }

        return [$loader, ...(self::DECLARED[$type->value][$loader] ?? [])];
    }

    /**
     * @param list<string>|null $buildLoaders loaders a build's distributor listed, or null when the source publishes none
     * @return self::CONFIRMED|self::UNCONFIRMED|self::UNKNOWN
     */
    public static function confirmation(ProjectType $type, ?string $loader, ?array $buildLoaders): string
    {
        if ($buildLoaders === null || $loader === null || $loader === '' || !in_array($type, [ProjectType::Mod, ProjectType::Plugin], true)) {
            return self::UNKNOWN;
        }

        // A source can only offer builds it judged loadable (Hangar maps
        // Folia to its Paper platform), so any build that does not name the
        // server's loader is one its distributor never confirmed.
        return array_intersect(self::declared($type, $loader), array_map('strtolower', $buildLoaders)) !== []
            ? self::CONFIRMED
            : self::UNCONFIRMED;
    }

    /**
     * The loaders a normalized version lists. Modrinth, Hangar and Spigot
     * versions carry a loaders list; CurseForge mixes loader names into
     * game_versions.
     *
     * @param array<string, mixed> $version
     * @return list<string>|null
     */
    public static function buildLoaders(array $version): ?array
    {
        if (is_array($version['loaders'] ?? null)) {
            $loaders = array_values(array_filter(array_map(
                static fn (mixed $loader): ?string => is_string($loader) && $loader !== '' ? strtolower($loader) : null,
                $version['loaders'],
            )));

            return $loaders !== [] ? $loaders : null;
        }

        $loaders = [];
        foreach ((array) ($version['game_versions'] ?? []) as $entry) {
            $name = is_string($entry) ? strtolower(trim($entry)) : '';
            if (in_array($name, ['forge', 'neoforge', 'fabric', 'quilt'], true)) {
                $loaders[] = $name;
            }
        }

        return $loaders !== [] ? $loaders : null;
    }

    /**
     * Whether moving from $installed to $candidate would lower how well the
     * distributor confirms the server environment. Entries recorded before
     * loaders were stored came from Modrinth and CurseForge lookups that
     * only ever returned builds for the server's own loader, so they count
     * as confirmed; other sources keep their previous update behaviour.
     *
     * @param (Closure(): ?string)|string|null $loader resolved only when the candidate lists loaders
     * @param array<string, mixed> $installed
     * @param array<string, mixed> $candidate
     */
    public static function lowersConfirmation(ProjectType $type, Closure|string|null $loader, array $installed, array $candidate): bool
    {
        $listed = self::buildLoaders($candidate);
        if ($listed === null) {
            return false;
        }

        $loader = $loader instanceof Closure ? $loader() : $loader;
        if (self::confirmation($type, $loader, $listed) !== self::UNCONFIRMED) {
            return false;
        }

        if (!is_array($installed['loaders'] ?? null)) {
            return in_array($installed['source'] ?? null, ['modrinth', 'curseforge'], true);
        }

        return self::confirmation($type, $loader, self::buildLoaders(['loaders' => $installed['loaders']])) === self::CONFIRMED;
    }
}
