<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Sources;

use App\Models\Server;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Kazaminosuke\ModManager\Contracts\SourceFetchExecutorInterface;
use Kazaminosuke\ModManager\Enums\ProjectSourceKey;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Sources\GitHubReleasesSource;
use Kazaminosuke\ModManager\Support\LatestVersionLookupRequest;
use Kazaminosuke\ModManager\Support\SourceCache;
use Kazaminosuke\ModManager\Support\SourceFetchSpec;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class GitHubReleasesVersionSelectionTest extends TestCase
{
    private Repository $cache;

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

        $cache = $this->cache = new Repository(new ArrayStore());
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

    public function test_source_and_development_jars_never_become_the_primary_file(): void
    {
        Http::fake([
            'https://api.github.com/repos/example/project/releases?per_page=30' => Http::response([
                ['tag_name' => 'v2', 'assets' => [
                    $this->asset('project-2.0-sources.jar'),
                    $this->asset('project-2.0-dev.jar'),
                    $this->asset('project-2.0-javadoc.jar'),
                    $this->asset('project-2.0.jar'),
                ]],
                ['tag_name' => 'v1', 'assets' => [$this->asset('project-1.0-sources.jar')]],
            ]),
        ]);

        $versions = $this->source->getVersionsAuthoritatively('example/project', new Server(), ProjectType::Plugin);

        self::assertSame(['v2'], array_column($versions, 'id'));
        self::assertSame(['project-2.0.jar', 'project-2.0-dev.jar'], array_column($versions[0]['files'], 'filename'));
        self::assertSame([true, false], array_column($versions[0]['files'], 'primary'));
    }

    public function test_project_metadata_pool_fetches_each_repository_once_and_preserves_requested_keys(): void
    {
        Http::fake([
            'https://api.github.com/repos/example/project' => Http::response([
                'id' => 42, 'full_name' => 'Example/Project', 'name' => 'Project',
            ]),
            'https://api.github.com/repos/example/other' => Http::response([
                'id' => 43, 'full_name' => 'Example/Other', 'name' => 'Other',
            ]),
        ]);

        $requested = ['Example/PROJECT', 'example/project', 'example/other'];
        $projects = $this->source->getProjectsByIdsAuthoritatively($requested);

        self::assertSame($requested, array_keys($projects));
        self::assertSame($projects['Example/PROJECT'], $projects['example/project']);
        self::assertSame('Other', $projects['example/other']['title']);
        Http::assertSentCount(2);

        self::assertSame($projects, $this->source->getProjectsByIds($requested));
        Http::assertSentCount(2);
    }

    public function test_a_failed_shared_metadata_lookup_does_not_hide_the_other_repository_or_prevent_retry(): void
    {
        app()->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Http::fake([
            'https://api.github.com/repos/example/project' => Http::sequence()
                ->push([], 503)
                ->push(['id' => 42, 'full_name' => 'Example/Project', 'name' => 'Project']),
            'https://api.github.com/repos/example/other' => Http::response([
                'id' => 43, 'full_name' => 'Example/Other', 'name' => 'Other',
            ]),
        ]);

        $requested = ['Example/PROJECT', 'example/project', 'example/other'];
        $available = $this->source->getProjectsByIds($requested);
        self::assertSame(['example/other'], array_keys($available));
        Http::assertSentCount(2);

        // The failed repository waits out the short retry cooldown instead of
        // being asked again by every render in the meantime.
        self::assertSame(['example/other'], array_keys($this->source->getProjectsByIds($requested)));
        self::assertTrue($this->source->peekProject('example/project', false)['retry_delayed']);
        Http::assertSentCount(2);
        $this->forgetFailureMarkers();

        $recovered = $this->source->getProjectsByIds($requested);
        self::assertCount(3, $recovered);
        self::assertSame('Project', $recovered['Example/PROJECT']['title']);
        self::assertSame($recovered['Example/PROJECT'], $recovered['example/project']);
        Http::assertSentCount(3);
    }

    public function test_incomplete_jar_upload_does_not_hide_the_downloadable_release(): void
    {
        Http::fake(['https://api.github.com/repos/example/project/releases*' => Http::response([
            ['tag_name' => 'v3', 'assets' => [$this->asset('starter.jar') + ['state' => 'starter', 'size' => 0]]],
            ['tag_name' => 'v2', 'assets' => [
                $this->asset('empty.jar') + ['state' => 'uploaded', 'size' => 0],
                $this->asset('plugin.jar') + ['state' => 'uploaded', 'size' => 2048],
            ]],
        ])]);

        $versions = $this->source->getVersionsAuthoritatively('example/project', new Server(), ProjectType::Plugin);

        self::assertSame(['v2'], array_column($versions, 'id'));
        self::assertSame(['plugin.jar'], array_column($versions[0]['files'], 'filename'));
        self::assertTrue($versions[0]['files'][0]['primary']);
        self::assertSame(2048, $versions[0]['files'][0]['size']);
    }

    public function test_latest_release_lookup_reuses_fresh_repositories_across_different_batches(): void
    {
        Http::fake([
            'https://api.github.com/repos/example/first/releases*' => Http::response([
                ['tag_name' => 'v1', 'assets' => [$this->asset('first.jar')]],
            ]),
            'https://api.github.com/repos/example/empty/releases*' => Http::response([]),
            'https://api.github.com/repos/example/new/releases*' => Http::response([
                ['tag_name' => 'v2', 'assets' => [$this->asset('new.jar')]],
            ]),
        ]);
        [$first, $empty, $alias, $new] = array_map(
            static fn (string $project) => new LatestVersionLookupRequest(ProjectSourceKey::GitHubReleases->value, $project),
            ['example/first', 'example/empty', 'Example/First', 'example/new'],
        );
        $server = new Server();
        $this->source->lookupLatestVersions([$first, $empty], $server, ProjectType::Plugin);
        $second = $this->source->lookupLatestVersions([$alias, $empty, $new], $server, ProjectType::Plugin);

        self::assertSame('v1', $second->version($alias->key())['id'] ?? null);
        self::assertSame('v2', $second->version($new->key())['id'] ?? null);
        self::assertSame([$empty->key()], $second->unresolvedKeys());
        Http::assertSentCount(3);
    }

    public function test_latest_release_lookup_keeps_warm_rows_when_missing_batch_is_in_cooldown(): void
    {
        app()->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Http::fake([
            'https://api.github.com/repos/example/warm/releases*' => Http::response([
                ['tag_name' => 'v1', 'assets' => [$this->asset('plugin.jar')]],
            ]),
            'https://api.github.com/repos/example/failing/releases*' => Http::response(null, 503),
        ]);
        $warm = new LatestVersionLookupRequest(ProjectSourceKey::GitHubReleases->value, 'example/warm');
        $failing = new LatestVersionLookupRequest(ProjectSourceKey::GitHubReleases->value, 'example/failing');
        $server = new Server();
        $this->source->lookupLatestVersions([$warm], $server, ProjectType::Plugin);
        $this->source->lookupLatestVersions([$failing], $server, ProjectType::Plugin);

        $mixed = $this->source->lookupLatestVersions([$warm, $failing], $server, ProjectType::Plugin);

        self::assertSame('v1', $mixed->version($warm->key())['id'] ?? null);
        self::assertArrayHasKey($failing->key(), $mixed->failures());
        Http::assertSentCount(2);
    }

    public function test_graphql_latest_ignores_zero_byte_jar_assets(): void
    {
        config()->set('pelican-mod-manager.github_token', 'fixture-token');
        $asset = ['name' => 'plugin.jar', 'downloadUrl' => 'https://github.com/example/project/releases/download/v1/plugin.jar'];
        Http::fake(['https://api.github.com/graphql' => Http::response(['data' => [
            'repository_0' => ['releases' => ['nodes' => [
                ['tagName' => 'v2', 'releaseAssets' => ['nodes' => [$asset + ['size' => 0]]]],
                ['tagName' => 'v1', 'releaseAssets' => ['nodes' => [$asset + ['size' => 2048]]]],
            ]]],
        ]])]);

        $request = new LatestVersionLookupRequest(ProjectSourceKey::GitHubReleases->value, 'example/project');
        $result = $this->source->lookupLatestVersions([$request], new Server(), ProjectType::Plugin);

        self::assertSame('v1', $result->version($request->key())['id']);
        self::assertSame(2048, $result->version($request->key())['files'][0]['size']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => str_contains($request['query'], 'size'));
    }

    public function test_malformed_graphql_rows_do_not_look_like_repositories_without_releases(): void
    {
        config()->set('pelican-mod-manager.github_token', 'fixture-token');
        Http::fake(['https://api.github.com/graphql' => Http::response(['data' => [
            'repository_0' => ['releases' => ['nodes' => (object) []]],
            'repository_1' => ['releases' => ['nodes' => []]],
            'repository_2' => null,
            // repository_3 was omitted rather than explicitly null.
            'repository_4' => ['releases' => null],
        ]])]);

        $requests = array_map(
            static fn (string $name) => new LatestVersionLookupRequest(ProjectSourceKey::GitHubReleases->value, 'example/'.$name),
            ['bad', 'empty', 'missing', 'omitted', 'unavailable'],
        );
        $latest = $this->source->lookupLatestVersions($requests, new Server(), ProjectType::Plugin);

        self::assertSame([$requests[0]->key(), $requests[3]->key(), $requests[4]->key()], array_keys($latest->failures()));
        self::assertSame([$requests[1]->key(), $requests[2]->key()], $latest->unresolvedKeys());
        Http::assertSentCount(1);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([false, true])]
    public function test_repository_lookup_failure_is_preserved_for_every_spelling_of_its_name(
        bool $graphql,
        bool $invalidSuccessBody = false,
    ): void {
        app()->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        if ($graphql) {
            config()->set('pelican-mod-manager.github_token', 'fixture-token');
            Http::fake(['https://api.github.com/graphql' => Http::response([
                'data' => [
                    'repository_0' => null,
                    'repository_1' => ['releases' => ['nodes' => [[
                        'tagName' => 'v2',
                        'releaseAssets' => ['nodes' => [[
                            'name' => 'plugin.jar', 'downloadUrl' => 'https://github.com/example/healthy/releases/download/v2/plugin.jar',
                            'size' => 2048,
                        ]]],
                    ]]]],
                    'repository_2' => ['releases' => ['nodes' => []]],
                ],
                'errors' => [['path' => ['repository_0', 'releases'], 'message' => 'Provider temporarily unavailable']],
            ])]);
        } else {
            Http::fake([
                'https://api.github.com/repos/example/failing/releases*' => $invalidSuccessBody
                    ? Http::response(['message' => 'Provider temporarily unavailable'])
                    : Http::response(null, 503),
                'https://api.github.com/repos/example/healthy/releases*' => Http::response([
                    ['tag_name' => 'v2', 'assets' => [$this->asset('plugin.jar')]],
                ]),
                'https://api.github.com/repos/example/no-release/releases*' => Http::response([]),
            ]);
        }

        $requests = array_map(
            static fn (string $repository) => new LatestVersionLookupRequest(ProjectSourceKey::GitHubReleases->value, $repository),
            ['Example/Failing', 'example/failing', 'Example/Healthy', 'Example/No-Release'],
        );
        $server = new Server();
        $latest = $this->source->lookupLatestVersions($requests, $server, ProjectType::Plugin);

        self::assertSame([$requests[0]->key(), $requests[1]->key()], array_keys($latest->failures()));
        self::assertSame($latest->failures()[$requests[0]->key()], $latest->failures()[$requests[1]->key()]);
        self::assertSame('v2', $latest->version($requests[2]->key())['id'] ?? null);
        self::assertSame([$requests[3]->key()], $latest->unresolvedKeys());

        // The installed badge reads the partial cached preview using the
        // same canonical repository, without retrying the failure inline.
        $preview = $this->source->peekLatestVersions($requests, $server, ProjectType::Plugin);
        self::assertSame($latest->failures(), $preview->failures());
        self::assertSame($latest->versions(), $preview->versions());
        self::assertSame($latest->unresolvedKeys(), $preview->unresolvedKeys());
        Http::assertSentCount($graphql ? 1 : 3);
    }

    #[TestWith(['{"message":"Upstream temporarily unavailable"}'])]
    #[TestWith(['{}'])]
    #[TestWith(['{"0":{"tag_name":"v1","assets":[]}}'])]
    public function test_release_list_rejects_non_list_200_response(string $body): void
    {
        Http::fake(['https://api.github.com/repos/example/project/releases*' => Http::response(
            $body, 200, ['Content-Type' => 'application/json'],
        )]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid GitHub response');
        $this->source->getVersionsAuthoritatively('example/project', new Server(), ProjectType::Plugin);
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

    private function forgetFailureMarkers(): void
    {
        $store = $this->cache->getStore();
        foreach (array_keys((new \ReflectionProperty($store, 'storage'))->getValue($store)) as $key) {
            if (str_ends_with((string) $key, ':failure:v1')) {
                $this->cache->forget((string) $key);
            }
        }
    }
}
