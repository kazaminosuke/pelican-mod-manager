<?php

namespace Kazaminosuke\ModManager\Support;

use Kazaminosuke\ModManager\Models\ModManagerEggProfile;

/**
 * The outcome of EggProfileResolver's cascade for one server's egg.
 * Immutable; carries enough to both drive the four wired methods
 * (ProjectType::fromServer()/supportsDatapacks(), MinecraftLoader::
 * fromServer(), MinecraftVersionResolver::resolve()) and to explain, for the
 * diagnostic display, what actually decided the result.
 */
final class ResolvedEggProfile
{
    private const MOD_LOADERS = ['forge', 'neoforge', 'fabric', 'quilt'];

    /**
     * @param 'mod'|'plugin'|'datapack'|null $projectType
     * @param array<int, string> $minecraftVersionVariables env_variable names to check, in priority order (empty when the egg family has none reliable - e.g. Bungeecord)
     * @param 'resolved'|'manual_required'|'none' $status
     * @param 'uuid'|'update_url'|'name_signature'|'name'|'signature'|'heuristic'|'manual'|'server_jar'|'none' $source
     * @param string|null $pluginLoader plugin API of a hybrid server whose primary project type is mods
     * @param array{name: string, values: array<string, string>}|null $loaderVariable
     */
    private function __construct(
        public readonly ?string $projectType,
        public readonly ?string $loader,
        public readonly bool $supportsDatapacks,
        public readonly array $minecraftVersionVariables,
        public readonly ?string $minecraftVersionOverride,
        public readonly string $status,
        public readonly string $source,
        public readonly ?string $pluginLoader = null,
        public readonly ?array $loaderVariable = null,
    ) {}

    public static function fromProfile(EggProfile $profile, string $source): self
    {
        return new self(
            projectType: $profile->projectType,
            loader: $profile->loader,
            // Datapack support only auto-enables for profiles the JSON
            // database itself resolved (never for proxies, and never for
            // manual_required/none, which fall through to false here and
            // are handled by fromManual()/manualRequired() instead) - see
            // Stage 8 design 5 章.
            supportsDatapacks: $profile->status === 'resolved' && !$profile->isProxy,
            minecraftVersionVariables: $profile->minecraftVersionVariables,
            minecraftVersionOverride: null,
            status: $profile->status,
            source: $source,
            pluginLoader: $profile->projectType === 'mod' ? $profile->pluginLoader : null,
            loaderVariable: $profile->loaderVariable,
        );
    }

    public static function fromManual(ModManagerEggProfile $manual): self
    {
        return new self(
            projectType: $manual->project_type,
            loader: $manual->loader,
            supportsDatapacks: (bool) $manual->supports_datapacks,
            minecraftVersionVariables: [],
            minecraftVersionOverride: $manual->minecraft_version,
            status: 'resolved',
            source: 'manual',
            pluginLoader: $manual->project_type === 'mod' && is_string($manual->plugin_loader) && $manual->plugin_loader !== ''
                ? $manual->plugin_loader
                : null,
        );
    }

    /**
     * What the server's own JAR turned out to be (see ServerJarDetector),
     * for an egg the profile database could not identify exactly.
     *
     * @param array{project_type: string, loader: string|null, plugin_loader: string|null, minecraft: string|null, type: string} $match
     */
    public static function fromServerJar(array $match, self $egg): self
    {
        $proxy = in_array($match['loader'], ['velocity', 'waterfall', 'bungeecord'], true);

        return new self(
            projectType: $match['project_type'],
            loader: $match['loader'],
            supportsDatapacks: !$proxy,
            minecraftVersionVariables: $egg->minecraftVersionVariables,
            minecraftVersionOverride: $proxy ? null : $match['minecraft'],
            status: 'resolved',
            source: 'server_jar',
            pluginLoader: $match['project_type'] === 'mod' ? $match['plugin_loader'] : null,
        );
    }

    public static function manualRequired(?string $heuristicProjectType): self
    {
        return new self(
            projectType: $heuristicProjectType,
            loader: null,
            supportsDatapacks: false,
            minecraftVersionVariables: [],
            minecraftVersionOverride: null,
            status: 'manual_required',
            source: $heuristicProjectType !== null ? 'heuristic' : 'none',
        );
    }

    public static function none(): self
    {
        return new self(
            projectType: null,
            loader: null,
            supportsDatapacks: false,
            minecraftVersionVariables: [],
            minecraftVersionOverride: null,
            status: 'none',
            source: 'none',
        );
    }

    /**
     * The same profile with the loader an egg variable selected for this
     * server. The Sponge egg's SPONGE_TYPE can turn a plugin server into
     * SpongeForge, so the project type follows the selected loader.
     */
    public function withLoader(string $loader): self
    {
        $projectType = in_array($loader, self::MOD_LOADERS, true) ? 'mod' : 'plugin';

        return new self(
            projectType: $projectType,
            loader: $loader,
            supportsDatapacks: $this->supportsDatapacks,
            minecraftVersionVariables: $this->minecraftVersionVariables,
            minecraftVersionOverride: $this->minecraftVersionOverride,
            status: $this->status,
            source: $this->source,
            pluginLoader: $projectType === 'mod' ? $this->pluginLoader : null,
            loaderVariable: null,
        );
    }

    public function needsManualSetup(): bool
    {
        return $this->status === 'manual_required';
    }
}
