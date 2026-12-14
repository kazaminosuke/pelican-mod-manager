<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Sources;

use App\Models\Server;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Kazaminosuke\ModManager\Contracts\SourceFetchExecutorInterface;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Sources\GitHubReleasesSource;
use Kazaminosuke\ModManager\Support\SourceCache;
use Kazaminosuke\ModManager\Support\SourceFetchSpec;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class GitHubReleasesVersionSelectionTest extends TestCase
{
    private Container $previousContainer;

    private mixed $previousFacadeApplication;

    private GitHubReleasesSource $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $container = new Container();
        $config = new Config(['pelican-mod-manager' => ['github_token' => '']]);
        $factory = new Factory();
        $container->instance('config', $config);
        $container->instance(Factory::class, $factory);
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        Http::swap($factory);
        Http::preventStrayRequests();

        $cache = new Repository(new ArrayStore());
        $executor = Mockery::mock(SourceFetchExecutorInterface::class);
        $executor->allows('fetch')->andReturnUsing(fn (SourceFetchSpec $spec, float $timeout): mixed => $this->source->fetchSourceData($spec, $timeout));
        $executor->allows('emptyResult')->andReturnUsing(fn (SourceFetchSpec $spec): mixed => $this->source->emptySourceData($spec));
        $this->source = new GitHubReleasesSource(new SourceCache($cache, new InstalledOperationManager($cache, $config), $executor));
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstance(Factory::class);
        Container::setInstance($this->previousContainer);
        Facade::setFacadeApplication($this->previousFacadeApplication);
        Mockery::close();

        parent::tearDown();
    }

    public function test_repository_tracking_returns_only_published_jar_versions_and_reuses_canonical_cache_key(): void
    {
        $sha256 = str_repeat('b', 64);
        Http::fake([
            'https://api.github.com/repos/example/project/releases?per_page=30' => Http::response([
                ['tag_name' => 'v3', 'draft' => true, 'assets' => [$this->asset('private-draft.jar')]],
                ['tag_name' => 'v2', 'assets' => [$this->asset('sources.zip')]],
                ['tag_name' => 'v2-rc1', 'prerelease' => true, 'assets' => [$this->asset('readme.txt'), $this->asset('paper.JAR', "sha256:$sha256"), $this->asset('velocity.jar')]],
                ['tag_name' => 'v1', 'assets' => [$this->asset('server.jar')]],
            ]),
        ]);

        $server = new Server();
        $versions = $this->source->getVersionsAuthoritatively('  Example/PROJECT  ', $server, ProjectType::Plugin);

        self::assertSame(['v2-rc1', 'v1'], array_column($versions, 'id'));
        self::assertSame(['beta', 'release'], array_column($versions, 'version_type'));
        self::assertSame(['paper.JAR', 'velocity.jar'], array_column($versions[0]['files'], 'filename'));
        self::assertSame([true, false], array_column($versions[0]['files'], 'primary'));
        self::assertSame(['sha256' => $sha256], $versions[0]['files'][0]['hashes']);
        self::assertSame([], $versions[0]['files'][1]['hashes']);
        self::assertSame('https://github.com/example/project/releases/download/v1/paper.JAR', $versions[0]['files'][0]['url']);
        self::assertSame($versions, $this->source->getVersionsAuthoritatively('example/project', $server, ProjectType::Plugin));
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => !$request->hasHeader('Authorization'));
    }

    public function test_no_published_versions_and_invalid_repository_are_empty_without_extra_requests(): void
    {
        Http::fake(['https://api.github.com/repos/example/empty/releases*' => Http::response([])]);

        $server = new Server();
        self::assertSame([], $this->source->getVersionsAuthoritatively('example/empty', $server, ProjectType::Mod));
        self::assertSame([], $this->source->getVersionsAuthoritatively('not a repository', $server, ProjectType::Mod));
        Http::assertSentCount(1);
    }

    #[DataProvider('outageStatuses')]
    public function test_provider_failure_is_not_reported_as_no_versions_and_respects_retry_cooldown(int $status): void
    {
        Http::fake(['https://api.github.com/repos/example/project/releases*' => Http::response(['message' => 'fixture error'], $status)]);

        $server = new Server();
        try {
            $this->source->getVersionsAuthoritatively('example/project', $server, ProjectType::Mod);
            self::fail('Provider failure must be raised rather than returned as an empty list.');
        } catch (RequestException $exception) {
            self::assertSame($status, $exception->response->status());
        }
        Http::assertSentCount(1);

        try {
            $this->source->getVersionsAuthoritatively('example/project', $server, ProjectType::Mod);
            self::fail('A cold cache with an active failure marker must not return an empty list.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('temporarily unavailable', $exception->getMessage());
        }
        Http::assertSentCount(1);
    }

    public static function outageStatuses(): array
    {
        return [[401], [429], [503]];
    }

    private function asset(string $name, ?string $digest = null): array
    {
        return [
            'name' => $name,
            'browser_download_url' => 'https://github.com/example/project/releases/download/v1/'.$name,
            'digest' => $digest,
        ];
    }
}
