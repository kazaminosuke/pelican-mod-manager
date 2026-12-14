<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Sources;

use App\Models\Server;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Kazaminosuke\ModManager\Contracts\SourceFetchExecutorInterface;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Sources\CurseForgeSource;
use Kazaminosuke\ModManager\Sources\HangarSource;
use Kazaminosuke\ModManager\Sources\ModrinthSource;
use Kazaminosuke\ModManager\Support\CatalogCompatibilityOverride;
use Kazaminosuke\ModManager\Support\SourceCache;
use Kazaminosuke\ModManager\Support\SourceFetchSpec;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CatalogVersionRequestTest extends TestCase
{
    private Container $previousContainer;

    private mixed $previousFacadeApplication;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $container = new Container();
        $factory = new Factory();
        $container->instance('config', new Config(['pelican-mod-manager' => [
            'curseforge_api_key' => 'catalog-fixture',
            'hangar_api_key' => null,
        ]]));
        $container->instance(Factory::class, $factory);
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        Http::swap($factory);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        CatalogCompatibilityOverride::clear();
        Facade::clearResolvedInstance(Factory::class);
        Container::setInstance($this->previousContainer);
        Facade::setFacadeApplication($this->previousFacadeApplication);
        Mockery::close();

        parent::tearDown();
    }

    #[DataProvider('providerVersions')]
    public function test_version_action_preserves_active_server_version_and_loader(
        string $sourceClass,
        ProjectType $type,
        string $loader,
        string $project,
        string $endpoint,
        array $response,
        array $expectedQuery,
    ): void {
        Http::fake([$endpoint.'*' => Http::response($response)]);

        $server = new Server();
        CatalogCompatibilityOverride::set($server, '1.21.4', $loader);

        $cache = new Repository(new ArrayStore());
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $source = new $sourceClass(new SourceCache($cache, new InstalledOperationManager($cache, app('config')), $executor));
        $executor->allows('fetch')->andReturnUsing(fn (SourceFetchSpec $spec, float $timeout): mixed => $source->fetchSourceData($spec, $timeout));

        self::assertSame([], $source->getVersionsAuthoritatively($project, $server, $type));
        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($endpoint, $expectedQuery, $sourceClass): bool {
            [$url, $query] = explode('?', $request->url(), 2);
            parse_str($query, $actualQuery);
            self::assertSame('GET', $request->method());
            self::assertSame($endpoint, $url);
            self::assertSame($expectedQuery, array_intersect_key($actualQuery, $expectedQuery));
            if ($sourceClass === CurseForgeSource::class) {
                self::assertTrue($request->hasHeader('x-api-key', 'catalog-fixture'));
            }

            return true;
        });
    }

    public static function providerVersions(): array
    {
        return [
            'Modrinth Fabric mod' => [ModrinthSource::class, ProjectType::Mod, 'fabric', 'demo',
                'https://api.modrinth.com/v2/project/demo/version', [],
                ['game_versions' => '["1.21.4"]', 'include_changelog' => 'false', 'loaders' => '["fabric"]']],
            'CurseForge Fabric mod' => [CurseForgeSource::class, ProjectType::Mod, 'fabric', '42',
                'https://api.curseforge.com/v1/mods/42/files', ['data' => []],
                ['gameVersion' => '1.21.4', 'pageSize' => '50', 'modLoaderType' => '4']],
            'Hangar Paper plugin' => [HangarSource::class, ProjectType::Plugin, 'paper', 'Demo',
                'https://hangar.papermc.io/api/v1/projects/Demo/versions', ['result' => []],
                ['platform' => 'PAPER', 'platformVersion' => '1.21.4']],
        ];
    }
}
