<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Support;

use App\Models\Egg;
use Kazaminosuke\ModManager\Support\EggProfileRegistry;
use Kazaminosuke\ModManager\Support\EggProfileResolver;
use Kazaminosuke\ModManager\Tests\Support\ManualEggProfiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Checks the shipped egg-profiles.json against eggs published by pelican-eggs/minecraft. */
class ShippedEggProfilesTest extends TestCase
{
    private const BASE = 'https://raw.githubusercontent.com/pelican-eggs/minecraft/refs/heads/main/';

    protected function setUp(): void
    {
        parent::setUp();

        $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/resources/egg-profiles.json'), true);
        EggProfileRegistry::seed($decoded['profiles']);
        ManualEggProfiles::ensureTable();
    }

    protected function tearDown(): void
    {
        EggProfileRegistry::clear();
        EggProfileResolver::clear();

        parent::tearDown();
    }

    /** @return iterable<string, array{string, string|null, string|null}> */
    public static function importedEggs(): iterable
    {
        // Pterodactyl-format exports carry no UUID, so Pelican assigns a
        // random one on import and only the update URL identifies them.
        yield 'pterodactyl paper' => ['java/paper/pterodactyl-egg-paper.json', 'plugin', 'paper'];
        yield 'pterodactyl forge' => ['java/forge/pterodactyl-egg-forge-minecraft.json', 'mod', 'forge'];
        yield 'pterodactyl quilt' => ['java/quilt/egg-pterodactyl-quilt.json', 'mod', 'quilt'];
        yield 'pterodactyl purpur' => ['java/purpur/egg-pterodactyl-purpur.json', 'plugin', 'purpur'];
        yield 'pterodactyl velocity' => ['proxy/java/velocity/egg-pterodactyl-velocity.json', 'plugin', 'velocity'];
        yield 'folia json export' => ['java/folia/egg-folia.json', 'plugin', 'folia'];
    }

    #[DataProvider('importedEggs')]
    public function test_imported_official_eggs_resolve_by_update_url(string $path, ?string $type, ?string $loader): void
    {
        $resolved = EggProfileResolver::resolveForEgg($this->egg(self::BASE.$path));

        self::assertSame('update_url', $resolved->source);
        self::assertSame($type, $resolved->projectType);
        self::assertSame($loader, $resolved->loader);
    }

    public function test_community_arclight_and_canvas_eggs_resolve_by_name_and_variables(): void
    {
        $arclight = $this->egg(null, 'Arclight', ['SERVER_JARFILE', 'MINECRAFT_VERSION', 'DOWNLOAD_URL', 'ARCLIGHT_CHANNEL', 'ARCLIGHT_LOADER']);
        $resolved = EggProfileResolver::resolveForEgg($arclight);
        self::assertSame('name_signature', $resolved->source);
        self::assertSame('mod', $resolved->projectType);
        self::assertSame('spigot', $resolved->pluginLoader);
        self::assertSame('ARCLIGHT_LOADER', $resolved->loaderVariable['name'] ?? null);

        $canvas = EggProfileResolver::resolveForEgg($this->egg(null, 'CanvasMC', ['MC_VERSION', 'CANVAS_BUILD']));
        // Canvas is a Folia fork; Modrinth's "canvas" loader is a shader loader.
        self::assertSame('folia', $canvas->loader);
        self::assertSame('plugin', $canvas->projectType);
    }

    public function test_every_profile_uuid_is_unique_to_one_family(): void
    {
        $owners = [];
        foreach (EggProfileRegistry::all() as $profile) {
            foreach ($profile->uuids as $uuid) {
                $owners[$uuid][$profile->loader ?? $profile->status] = true;
            }
        }

        foreach ($owners as $uuid => $families) {
            self::assertCount(1, $families, "UUID $uuid resolves to conflicting families.");
        }
    }

    /** @param list<string> $variables */
    private function egg(?string $updateUrl, string $name = 'Imported egg', array $variables = []): Egg
    {
        $egg = new Egg();
        $egg->forceFill([
            'id' => 1,
            'uuid' => '00000000-0000-4000-8000-000000000001',
            'name' => $name,
            'update_url' => $updateUrl,
            'tags' => ['minecraft'],
            'features' => [],
        ]);
        $egg->setRelation('variables', collect($variables)->map(fn (string $variable) => (object) ['env_variable' => $variable]));

        return $egg;
    }
}
