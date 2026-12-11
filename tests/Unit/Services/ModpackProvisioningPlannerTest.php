<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use Kazaminosuke\ModManager\Services\ModpackProvisioningPlanner;
use Kazaminosuke\ModManager\Support\Compatibility\EggCompatibilityEngine;
use Kazaminosuke\ModManager\Support\Modpacks\ModpackDescriptor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ModpackProvisioningPlannerTest extends TestCase
{
    public static function requirements(): array
    {
        return [
            'Modrinth exact release' => ['modrinth', 'abc123', 'packV123', 'fabric', 'modrinth-generic', [], true, null, null, 'modrinth-generic', ['PROJECT_ID' => 'abc123', 'VERSION_ID' => 'packV123'], ['fabric']],
            'Modrinth missing release falls back to archive' => ['modrinth', 'abc123', null, 'quilt', 'modrinth-generic', [], true, null, null, null, [], ['quilt']],
            'CurseForge exact release with key' => ['curseforge', '123', '456', 'forge', 'curseforge-generic', ['CF_FILE_ID' => '456'], true, null, ' fixture-key ', 'curseforge-generic', ['CF_FILE_ID' => '456', 'API_KEY' => 'fixture-key'], ['forge']],
            'CurseForge archive without key' => ['curseforge', '123', '456', 'neoforge', 'curseforge-generic', [], true, null, '', null, [], ['neoforge']],
            'FTB exact release requires its installer egg' => ['ftb', '13', '14', null, 'ftb-server', ['FTB_MODPACK_ID' => '13', 'FTB_MODPACK_VERSION_ID' => '14'], false, null, null, 'ftb-server', ['FTB_MODPACK_ID' => '13', 'FTB_MODPACK_VERSION_ID' => '14'], []],
            'Technic exact release requires matching egg' => ['technic', 'tekkit', '9', null, 'tekkit', ['TEKKIT_VERSION' => '9'], false, null, null, 'tekkit', ['TEKKIT_VERSION' => '9'], []],
            'ATLauncher cannot invent an install mode' => ['atlauncher', 'pack', '9', null, null, [], false, null, null, null, [], []],
            'provider refusal disables inferred installer and archive' => ['modrinth', 'abc123', 'packV123', 'fabric', 'modrinth-generic', [], true, 'Archive unavailable.', null, null, ['PROJECT_ID' => 'abc123', 'VERSION_ID' => 'packV123'], []],
        ];
    }

    #[DataProvider('requirements')]
    public function test_normalized_provider_metadata_only_enables_supported_provisioning_paths(
        string $provider, string $id, ?string $version, ?string $loader, ?string $profile,
        array $variables, bool $archive, ?string $unsupported, ?string $key,
        ?string $expectedProfile, array $expectedVariables, array $expectedLoaders,
    ): void {
        $pack = new ModpackDescriptor(
            provider: $provider, id: $id, title: 'Example Pack', versionId: $version,
            versionName: null, minecraftVersion: '1.21.8', loader: $loader,
            loaderVersion: null, iconUrl: null, provisioningProfileId: $profile,
            variables: $variables, archiveAllowed: $archive, unsupportedReason: $unsupported,
        );

        $requirement = (new ModpackProvisioningPlanner(new EggCompatibilityEngine()))->requirement($pack, $key);

        self::assertSame($id, $requirement->packId);
        self::assertSame($version, $requirement->versionId);
        self::assertSame($expectedProfile, $requirement->provisioningProfileId);
        self::assertSame($expectedVariables, $requirement->variables);
        self::assertSame($expectedLoaders, $requirement->loaderProfileIds);
        self::assertSame($archive && $unsupported === null, $requirement->archiveAllowed);
        if ($unsupported !== null || (!$archive && $expectedProfile === null)) {
            self::assertNotNull($requirement->unsupportedReason);
        } else {
            self::assertNull($requirement->unsupportedReason);
        }
    }
}
