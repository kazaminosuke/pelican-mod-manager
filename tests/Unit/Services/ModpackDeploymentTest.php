<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Kazaminosuke\ModManager\Exceptions\ModpackException;
use Kazaminosuke\ModManager\Services\ModpackDeployment;
use Kazaminosuke\ModManager\Services\ModpackInstaller;
use Kazaminosuke\ModManager\Services\ModpackInventory;
use Kazaminosuke\ModManager\Sources\CurseForgeSource;
use Kazaminosuke\ModManager\Support\CurseForgeFile;
use Kazaminosuke\ModManager\Support\WingsRemoteFilesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use ZipArchive;

final class ModpackDeploymentTest extends TestCase
{
    public function test_ftb_assets_use_normal_staging_recovery_and_ownership_on_pack_switch(): void
    {
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $service = new ModpackDeployment($wings, $store);
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $release = ['provider' => 'ftb', 'pack_id' => '5', 'version_id' => '89', 'server_pack' => false];
        $image = 'artwork/1024_1024.png';
        $log = 'changelogs/1_3_0..txt';
        $target = [$image => [...$this->file('image'), 'required' => true], $log => [...$this->file('log'), 'required' => true]];
        $service->run($server, $repo, $release, $target, null, false, null, static fn () => null);
        self::assertSame('image', $wings->files[$image]);
        self::assertSame(hash('sha256', 'log'), $store->data['inventory']['files'][$log]['sha256']);

        $store->begin($server, $store->data['revision'], 'token', 'backup', [$image => hash('sha256', 'image')]);
        $service->confirmRestored($server, $repo, 'token');
        self::assertNull($store->data['recovery']);
        $wings->files[$log] = 'edited';
        $result = $service->run($server, $repo, [...$this->release('2'), 'switch' => true], [], null, false, 'backup', static fn () => null);
        self::assertSame(2, $result['counts']['preserve']);
        self::assertSame('image', $wings->files[$image]);
        self::assertSame('edited', $wings->files[$log]);
    }

    public function test_ftb_assets_reject_other_providers_archives_worlds_case_collisions_and_bad_hashes(): void
    {
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $ftb = ['provider' => 'ftb', 'pack_id' => '5', 'version_id' => '89', 'server_pack' => false];
        $image = [...$this->file('image'), 'required' => true];
        foreach ([
            [$this->release('1'), [], $image, 'protected directory'],
            [[...$ftb, 'server_pack' => true], [], $image, 'protected directory'],
            [$ftb, ['server.properties' => 'level-name=artwork'], $image, 'protected directory'],
            [$ftb, ['artwork/level.dat' => 'world'], $image, 'contains world data'],
            [$ftb, ['artwork/Logo.png' => 'local'], $image, 'differs in case'],
            [$ftb, [], [...$image, 'hashes' => ['sha1' => sha1('other')]], 'published hash'],
        ] as [$release, $files, $target, $error]) {
            $wings = new DeploymentWings();
            $wings->files = $files;
            $service = new ModpackDeployment($wings, new DeploymentInventory());
            try {
                $service->run($server, $repo, $release, ['artwork/logo.png' => $target], null, false, null, static fn () => null);
                self::fail('Expected rejection: '.$error);
            } catch (ModpackException $e) {
                self::assertStringContainsString($error, $e->getMessage());
                self::assertSame($files, $wings->files);
            }
        }
    }

    public function test_updates_only_owned_files_and_keeps_custom_world_and_changed_config(): void
    {
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $service = new ModpackDeployment($wings, $store);
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $properties = "motd=Welcome \\\n  level-name=just the MOTD\nlevel-name=config/cus\\\n  tom\n";
        $wings->files = ['server.properties' => $properties, 'config/custom/keep' => 'map', 'mods/personal.bin' => 'personal'];

        $old = $this->release('1');
        $new = $this->release('2');
        $service->run($server, $repo, $old, [
            'mods/old.bin' => $this->file('outdated'), 'mods/same.bin' => $this->file('stable'),
            'config/edit.toml' => $this->file('initial'), 'config/default.toml' => $this->file('v1'),
        ], null, false, null, static fn () => null);
        $wings->files['config/edit.toml'] = 'operator changed this';
        // The scanner identifies installed pack mods by hash, too.
        $wings->files['mods/.pelican-mod-manager.json'] = '{"installed_mods":[{"filename":"old.bin"}]}';
        $newFiles = [
            'mods/new.bin' => $this->file('replacement'), 'mods/same.bin' => $this->file('stable'),
            'config/edit.toml' => $this->file('new template'), 'config/default.toml' => $this->file('v2'),
            'config/custom/keep' => $this->file('wrong'),
        ];
        $preview = $service->run($server, $repo, $new, $newFiles, null, true, null, static fn () => null);
        self::assertSame(1, $preview['mods']['add']);
        self::assertSame(1, $preview['mods']['delete']);
        self::assertSame(['config/edit.toml'], $preview['conflicts']);
        self::assertSame(['config/custom/keep'], $preview['protected']);
        $wings->uploads = 0;
        $service->run($server, $repo, $new, $newFiles, $preview['digest'], false, 'test backup', static fn () => null);
        self::assertSame(2, $wings->uploads);
        self::assertSame('2', $store->data['inventory']['version_id']);
        self::assertArrayNotHasKey('mods/old.bin', $wings->files);
        self::assertSame('replacement', $wings->files['mods/new.bin']);
        self::assertSame('personal', $wings->files['mods/personal.bin']);
        self::assertSame('operator changed this', $wings->files['config/edit.toml']);
        self::assertSame('map', $wings->files['config/custom/keep']);
        self::assertSame('v2', $wings->files['config/default.toml']);
    }

    public function test_legacy_mod_conflicts_are_preserved_and_changed_preview_is_rejected(): void
    {
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $service = new ModpackDeployment($wings, $store);
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $target = ['mods/unowned.bin' => $this->file('pack')];
        $release = $this->release('2');
        $preview = $service->run($server, $repo, $release, $target, null, true, null, static fn () => null);
        $wings->files['mods/unowned.bin'] = 'untouched';
        try {
            $service->run($server, $repo, $release, $target, $preview['digest'], false, 'test backup', static fn () => null);
            self::fail('An approved preview must be rechecked.');
        } catch (ModpackException $error) {
            self::assertStringContainsString('changed since the preview', $error->getMessage());
        }
        $conflict = $service->run($server, $repo, $release, $target, null, true, null, static fn () => null);
        self::assertSame(['mods/unowned.bin'], $conflict['mod_conflicts']);
        self::assertSame('untouched', $wings->files['mods/unowned.bin']);
        self::assertSame(0, $wings->uploads);
    }

    public function test_legacy_modpack_inventory_only_flags_existing_mods_not_directories(): void
    {
        $wings = new DeploymentWings();
        $wings->files = [
            'mods/notes.jar/README.txt' => 'directory with notes',
            'mods/untracked.jar' => 'existing mod',
        ];
        $service = new ModpackDeployment($wings, new DeploymentInventory());
        $repo = $this->createStub(DaemonFileRepository::class);
        $plan = $service->run(new Server(), $repo, [...$this->release('2'), 'legacy' => true], [],
            null, true, null, static fn () => null);

        self::assertSame(['mods/untracked.jar'], $plan['blocking_conflicts']);
        self::assertSame(1, $plan['mods']['conflict']);
        self::assertSame(0, $wings->uploads);
    }

    public function test_approval_is_invalidated_if_a_modpack_file_becomes_optional(): void
    {
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $service = new ModpackDeployment($wings, $store);
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $guard = static fn () => null;
        $path = 'mods/download.bin';
        $url = 'https://cdn.example/download.bin';
        $target = [$path => array_replace($this->file('pack'), ['open' => null, 'url' => $url, 'required' => true])];
        $wings->downloadFiles[$url] = 'pack';
        $release = $this->release('2');
        $preview = $service->run($server, $repo, $release, $target, null, true, null, $guard);

        $target[$path]['required'] = false;
        $this->expectException(ModpackException::class);
        $this->expectExceptionMessage('changed since the preview');
        try {
            $service->run($server, $repo, $release, $target, $preview['digest'], false, 'backup', $guard);
        } finally {
            self::assertSame([], $wings->files);
            self::assertNull($store->data['inventory']);
        }
    }

    public function test_explicit_catalog_install_is_protected_even_if_bytes_match_the_pack_inventory(): void
    {
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $service = new ModpackDeployment($wings, $store);
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $service->run($server, $repo, $this->release('1'), ['mods/same.bin' => $this->file('old')], null, false, null, static fn () => null);
        $wings->files['mods/.pelican-mod-manager.json'] = '{"installed_mods":[{"filename":"same.bin","managed_by":"catalog"}]}';
        $plan = $service->run($server, $repo, $this->release('2'), [], null, true, null, static fn () => null);
        self::assertSame(['mods/same.bin'], $plan['mod_conflicts']);
        self::assertSame(0, $plan['mods']['delete']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_rollback_restore_needs_confirmed_original_after_lost_reply(bool $applied): void
    {
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $service = new ModpackDeployment($wings, $store);
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $service->run($server, $repo, $this->release('1'), ['mods/a.bin' => $this->file('old')], null, false, null, static fn () => null);
        $wings->failMove = 'z.bin';
        $wings->loseRestoreReply = $applied;
        $previousContainer = Container::getInstance();
        $container = new Container();
        $container->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Container::setInstance($container);
        try {
            $service->run($server, $repo, $this->release('2'), ['mods/z.bin' => $this->file('new')], null, false, 'test backup', static fn () => null);
            self::fail('The original Wings activation failure must reach the caller.');
        } catch (ModpackException $error) {
            if ($applied) {
                self::assertSame('simulated move failure', $error->getMessage());
            } else {
                self::assertStringContainsString('Rollback could not be verified', $error->getMessage());
            }
        } finally {
            Container::setInstance($previousContainer);
        }

        self::assertSame(1, $wings->restoreAttempts);
        self::assertSame('1', $store->data['inventory']['version_id']);
        if ($applied) {
            self::assertSame(['mods/a.bin' => 'old'], $wings->files);
            self::assertNull($store->data['recovery']);
        } else {
            self::assertArrayNotHasKey('mods/a.bin', $wings->files);
            self::assertNotNull($store->data['recovery']);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_rollback_delete_needs_confirmed_absence_after_lost_reply(bool $applied): void
    {
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $service = new ModpackDeployment($wings, $store);
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $service->run($server, $repo, $this->release('1'), ['mods/a.bin' => $this->file('old')], null, false, null, static fn () => null);
        $wings->failMove = 'z.bin';
        $wings->loseDeleteReply = $applied;
        $previousContainer = Container::getInstance();
        $container = new Container();
        $container->instance(ExceptionHandler::class, $this->createStub(ExceptionHandler::class));
        Container::setInstance($container);
        try {
            $service->run($server, $repo, $this->release('2'), ['mods/a.bin' => $this->file('replacement'), 'mods/z.bin' => $this->file('new')], null, false, 'test backup', static fn () => null);
            self::fail('The original Wings activation failure must reach the caller.');
        } catch (ModpackException $error) {
            if ($applied) {
                self::assertSame('simulated move failure', $error->getMessage());
            } else {
                self::assertStringContainsString('Rollback could not be verified', $error->getMessage());
            }
        } finally {
            Container::setInstance($previousContainer);
        }

        self::assertSame(1, $wings->deleteAttempts);
        self::assertSame('1', $store->data['inventory']['version_id']);
        if ($applied) {
            self::assertSame(['mods/a.bin' => 'old'], $wings->files);
            self::assertNull($store->data['recovery']);
        } else {
            self::assertSame('replacement', $wings->files['mods/a.bin']);
            self::assertNotNull($store->data['recovery']);
        }
    }

    public function test_later_activation_failure_rolls_back_staged_removals(): void
    {
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $service = new ModpackDeployment($wings, $store);
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $service->run($server, $repo, $this->release('1'), ['mods/a.bin' => $this->file('old')], null, false, null, static fn () => null);
        $wings->failMove = 'z.bin';
        try {
            $service->run($server, $repo, $this->release('2'), ['mods/z.bin' => $this->file('new')], null, false, 'test backup', static fn () => null);
            self::fail('Wings failure expected.');
        } catch (ModpackException $error) {
            self::assertSame('simulated move failure', $error->getMessage());
        }
        self::assertSame(['mods/a.bin' => 'old'], $wings->files);
        self::assertSame('1', $store->data['inventory']['version_id']);
        self::assertNull($store->data['recovery']);
    }

    public function test_interrupted_upload_removes_partial_staging_file_and_preserves_inventory(): void
    {
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $service = new ModpackDeployment($wings, $store);
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $service->run($server, $repo, $this->release('1'), ['mods/a.bin' => $this->file('old')], null, false, null, static fn () => null);
        $wings->interruptUpload = true;

        try {
            $service->run($server, $repo, $this->release('2'), ['mods/a.bin' => $this->file('replacement')], null, false, 'test backup', static fn () => null);
            self::fail('Wings failure expected.');
        } catch (ConnectionException $error) {
            self::assertSame('simulated interrupted Wings upload', $error->getMessage());
        }

        self::assertSame(['mods/a.bin' => 'old'], $wings->files);
        self::assertSame('1', $store->data['inventory']['version_id']);
        self::assertNull($store->data['recovery']);
    }

    public function test_crash_journal_can_only_be_cleared_after_restoration_is_verified(): void
    {
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $store->begin($server, null, 'token', 'backup', ['mods/old.bin' => hash('sha256', 'old'), 'mods/new.bin' => null]);
        $wings->files = ['mods/old.bin' => 'wrong', 'mods/new.bin' => 'unfinished update'];
        $service = new ModpackDeployment($wings, $store);
        try {
            $service->confirmRestored($server, $repo, 'token');
            self::fail('Incomplete restoration must be refused.');
        } catch (ModpackException $error) {
            self::assertStringContainsString('before clearing', $error->getMessage());
        }
        self::assertNotNull($store->data['recovery']);

        $wings->files = ['mods/old.bin' => 'old'];
        $service->confirmRestored($server, $repo, 'token');

        self::assertNull($store->data['recovery']);
        self::assertSame(['mods/old.bin' => 'old'], $wings->files);
    }

    #[DataProvider('formats')]
    public function test_managed_archive_formats_reconcile_version_two(string $format, bool $manual): void
    {
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $oldContainer = Container::getInstance();
        $container = new Container();
        Container::setInstance($container);
        $container->instance(ModpackDeployment::class, new ModpackDeployment($wings, $store));

        $jar = $this->zip(['fixture/Main.class' => 'test bytes']);
        $bytes = file_get_contents($jar);
        unlink($jar);
        $dependency = $this->createStub(CurseForgeSource::class);
        $dependency->method('dependencyFiles')->willReturnCallback(function (array $pairs) use ($manual, $bytes): array {
            $pair = $pairs[0];
            $id = $pair['file_id'];
            $name = 'mod-'.$id.'.jar';

            return ["1/$id" => new CurseForgeFile(1, $id, $name, $manual ? null : "https://files.example.test/$name",
                strlen($bytes), ['sha1' => sha1($bytes)], reason: $manual ? 'distribution' : null)];
        });
        $installer = new ModpackInstaller($wings, $dependency);
        try {
            foreach ([1, 2] as $number) {
                $name = "mod-$number.jar";
                $entries = match ($format) {
                    'modrinth' => ['modrinth.index.json' => json_encode([
                        'formatVersion' => 1, 'game' => 'minecraft', 'dependencies' => ['minecraft' => '1.20.1', 'fabric-loader' => '0.15.0'],
                        'files' => [['path' => "mods/$name", 'downloads' => ["https://files.example.test/$name"],
                            'fileSize' => strlen($bytes), 'hashes' => ['sha1' => sha1($bytes)]]],
                    ], JSON_THROW_ON_ERROR)],
                    'server' => ["wrapped/mods/$name" => $bytes, 'wrapped/config/default.toml' => "value=$number"],
                    default => ['manifest.json' => json_encode([
                        'manifestType' => 'minecraftModpack', 'minecraft' => ['version' => '1.20.1', 'modLoaders' => [['id' => 'fabric-0.15.0', 'primary' => true]]],
                        'files' => [['projectID' => 1, 'fileID' => $number, 'required' => true]],
                    ], JSON_THROW_ON_ERROR)],
                };
                $wings->downloadFiles["https://files.example.test/$name"] = $bytes;
                if ($manual) {
                    $wings->files[".mod-manager-curseforge/1-$number.jar"] = $bytes;
                }
                $path = $this->zip($entries);
                $release = [...$this->release((string) $number), 'loader' => 'fabric', 'minecraft_version' => '1.20.1',
                    'provider' => $format === 'modrinth' ? 'modrinth' : 'curseforge', 'server_pack' => $format === 'server'];
                try {
                    $args = [$server, $repo, $path, $release, 'fabric', '1.20.1'];
                    $preview = $installer->deploy(...[...$args, true, null, null, static fn () => null]);
                    $result = $installer->deploy(...[...$args, false, $preview['digest'], 'test backup', static fn () => null]);
                    self::assertSame(1, $result['mods']['add']);
                    self::assertSame($number - 1, $result['mods']['delete']);
                    self::assertSame($bytes, $wings->files["mods/$name"]);
                } finally {
                    unlink($path);
                }
            }
            self::assertArrayNotHasKey('mods/mod-1.jar', $wings->files);
            self::assertSame('2', $store->data['inventory']['version_id']);
            if ($manual || $format === 'curseforge') {
                self::assertSame('2', $store->data['inventory']['files']['mods/mod-2.jar']['file_id']);
            }
        } finally {
            Container::setInstance($oldContainer);
        }
    }

    public static function formats(): array
    {
        return [['modrinth', false], ['server', false], ['curseforge', false], ['curseforge', true]];
    }

    public function test_optional_file_that_could_not_be_resolved_is_not_obsolete(): void
    {
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $service = new ModpackDeployment($wings, $store);
        $service->run($server, $repo, $this->release('1'), [
            'mods/optional.bin' => array_replace($this->file('old'), ['project_id' => '32', 'file_id' => '1']),
        ], null, false, null, static fn () => null);
        $plan = $service->run($server, $repo, $this->release('2'), [], null, false, 'backup', static fn () => null,
            ['unavailable:32/2:api_forbidden']);
        self::assertSame(0, $plan['mods']['delete']);
        self::assertSame(1, $plan['mods']['preserve']);
        self::assertSame('old', $wings->files['mods/optional.bin']);
        self::assertSame('1', $store->data['inventory']['files']['mods/optional.bin']['file_id']);
    }

    public function test_a_failed_optional_rename_keeps_the_previous_release_until_retry(): void
    {
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $service = new ModpackDeployment($wings, $store);
        $guard = static fn () => null;
        $oldPath = 'mods/optional-old.jar';
        $newPath = 'mods/optional-new.jar';
        $old = "PK\x03\x04old-mod";
        $new = "PK\x03\x04new-mod";
        $url = 'https://cdn.example/optional-new.jar';
        $service->run($server, $repo, $this->release('1'), [
            $oldPath => array_replace($this->file($old), ['project_id' => '32', 'file_id' => '1']),
        ], null, false, null, $guard);
        $previousInventory = $store->data;
        $target = [
            $newPath => array_replace($this->file($new), [
                'project_id' => '32', 'file_id' => '2', 'required' => false, 'open' => null, 'url' => $url,
            ]),
        ];

        $wings->downloadFiles[$url] = $new;
        $wings->missingDownload = $url;
        try {
            $service->run($server, $repo, $this->release('2'), $target, null, false, 'backup', $guard);
            self::fail('A failed replacement must not remove the current mod or activate a partial update.');
        } catch (ModpackException $exception) {
            self::assertStringContainsString($newPath, $exception->getMessage());
            self::assertSame([$oldPath => $old], $wings->files);
            self::assertSame($previousInventory, $store->data);
        }

        $wings->missingDownload = null;
        $result = $service->run($server, $repo, $this->release('2'), $target, null, false, 'backup', $guard);
        self::assertSame(1, $result['mods']['delete']);
        self::assertSame(1, $result['mods']['add']);
        self::assertSame([$newPath => $new], $wings->files);
        self::assertSame('2', $store->data['inventory']['files'][$newPath]['file_id']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_staging_recovers_transient_download_or_verification_without_reusing_a_failed_pull(bool $readFailure): void
    {
        $wings = new DeploymentWings();
        $service = new ModpackDeployment($wings, new DeploymentInventory());
        $url = 'https://cdn.example/mod.bin';
        $bytes = 'original release';
        $wings->downloadFiles[$url] = $bytes;
        if ($readFailure) {
            $wings->verificationTimeoutContents = $bytes;
            $wings->transientVerificationTimeout = true;
        } else {
            $wings->interruptedDownload = $url;
            $wings->transientInterruptedDownload = true;
        }
        $target = ['mods/test.bin' => array_replace($this->file($bytes), ['open' => null, 'url' => $url, 'required' => true])];

        $result = $service->run(new Server(), $this->createStub(DaemonFileRepository::class), $this->release('1'), $target,
            null, false, null, static fn () => null);

        self::assertSame(1, $result['counts']['add']);
        self::assertSame(['mods/test.bin' => $bytes], $wings->files);
        self::assertSame($readFailure ? [$url] : [$url, $url], array_values($wings->pullUrls));
        self::assertCount($readFailure ? 1 : 2, $wings->pullUrls);
        self::assertSame(2, $readFailure ? $wings->reads : count($wings->pullUrls));
    }

    public function test_a_skipped_optional_file_never_reuses_its_staging_name_for_the_next_file(): void
    {
        $wings = new DeploymentWings();
        $service = new ModpackDeployment($wings, new DeploymentInventory());
        $first = 'https://cdn.example/a.bin';
        $second = 'https://cdn.example/b.bin';
        $wings->downloadFiles = [$first => 'optional', $second => 'required'];
        $wings->interruptedDownload = $first;
        $target = [
            'mods/a.bin' => array_replace($this->file('optional'), ['open' => null, 'url' => $first, 'required' => false]),
            'mods/b.bin' => array_replace($this->file('required'), ['open' => null, 'url' => $second, 'required' => true]),
        ];

        $oldContainer = Container::getInstance();
        $container = new Container();
        $container->instance('translator', new Translator(new ArrayLoader(), 'en'));
        Container::setInstance($container);
        try {
            $result = $service->run(new Server(), $this->createStub(DaemonFileRepository::class), $this->release('1'), $target,
                null, false, null, static fn () => null);
        } finally {
            Container::setInstance($oldContainer);
        }

        self::assertSame([$first, $first, $second], array_values($wings->pullUrls));
        self::assertSame(['mods/b.bin' => 'required'], $wings->files);
        self::assertContains('unavailable-optional:mods/a.bin', $result['warnings']);
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function test_staged_download_failure_skips_only_an_optional_file(bool $verifyTimeout, bool $required): void
    {
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $service = new ModpackDeployment($wings, $store);

        $expectedMod = "PK\x03\x04valid-rftools";
        $wrongMod = "PK\x03\x04wrong-l2artifacts";
        $primaryUrl = 'https://edge.forgecdn.net/files/4069/974/l2artifacts.jar';
        $mirrorUrl = 'https://files.feed-the-beast.com/blob/right.jar';
        $brokenOptionalUrl = 'https://cdn.example/missing-optional.jar';

        $wings->downloadFiles[$primaryUrl] = $wrongMod;
        $wings->downloadFiles[$mirrorUrl] = $expectedMod;
        $optionalContents = "PK\x03\x04unused";
        $wings->downloadFiles[$brokenOptionalUrl] = $optionalContents;
        if ($verifyTimeout) {
            $wings->verificationTimeoutContents = $optionalContents;
        } else {
            $wings->missingDownload = $brokenOptionalUrl;
        }

        $target = [
            'mods/rftools.jar' => [
                'identity' => hash('sha256', $expectedMod),
                'sha256' => hash('sha256', $expectedMod),
                'size' => strlen($expectedMod),
                'hashes' => ['sha1' => sha1($expectedMod), 'sha256' => hash('sha256', $expectedMod)],
                'file_id' => null,
                'project_id' => null,
                'open' => null,
                'url' => $primaryUrl,
                'fallback_urls' => [$mirrorUrl],
                'required' => true,
            ],
            'mods/optional.jar' => [
                'identity' => hash('sha256', 'opt'),
                'sha256' => hash('sha256', 'opt'),
                'size' => 10,
                'hashes' => ['sha1' => sha1('opt')],
                'file_id' => null,
                'project_id' => null,
                'open' => null,
                'url' => $brokenOptionalUrl,
                'fallback_urls' => [],
                'required' => $required,
            ],
        ];

        if ($required) {
            $this->expectException(ModpackException::class);
            $this->expectExceptionMessage('Failed to read [mods/optional.jar].');
            try {
                $service->run($server, $repo, $this->release('1'), $target, null, false, null, static fn () => null);
            } finally {
                self::assertSame([], $wings->files, 'Even the successfully staged mirror is not activated.');
                self::assertNull($store->data['inventory']);
            }

            return;
        }

        $result = $service->run($server, $repo, $this->release('1'), $target, null, false, null, static fn () => null);
        self::assertSame($expectedMod, $wings->files['mods/rftools.jar']);
        self::assertSame(['mods/rftools.jar' => $expectedMod], $wings->files);
        self::assertSame(['unavailable-optional:mods/optional.jar'], $result['warnings']);
        self::assertArrayHasKey('mods/rftools.jar', $store->data['inventory']['files']);
        self::assertArrayNotHasKey('mods/optional.jar', $store->data['inventory']['files']);
    }

    public function test_individually_managed_curseforge_project_with_different_filename_blocks_duplicate_mod(): void
    {
        $wings = new DeploymentWings();
        $wings->files['mods/jei-old.jar'] = 'individual-jei';
        $wings->files['mods/.pelican-mod-manager.json'] = json_encode([
            'installed_mods' => [[
                'filename' => 'jei-old.jar',
                'managed_by' => 'catalog',
                'source' => 'curseforge',
                'project_id' => '238222',
            ]],
        ], JSON_THROW_ON_ERROR);
        $store = new DeploymentInventory();
        $service = new ModpackDeployment($wings, $store);
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $target = [
            'mods/jei-new.jar' => [
                ...$this->file('pack-jei'),
                'project_id' => '238222',
            ],
        ];

        $preview = $service->run($server, $repo, $this->release('1'), $target, null, true, null, static fn () => null);

        self::assertSame(['mods/jei-old.jar'], $preview['mod_conflicts']);
        self::assertSame(['mods/jei-old.jar'], $preview['blocking_conflicts']);
        self::assertSame(1, $preview['mods']['conflict']);
    }

    public static function staleCatalogPaths(): array
    {
        return ['missing' => [false], 'directory with the same name' => [true]];
    }

    #[DataProvider('staleCatalogPaths')]
    public function test_stale_individual_metadata_does_not_block_a_pack_after_the_old_mod_was_removed(bool $sameNameDirectory): void
    {
        $wings = new DeploymentWings();
        if ($sameNameDirectory) {
            $wings->files['mods/jei-old.jar/README.txt'] = 'backup notes, not an active mod';
        }
        $wings->files['mods/.pelican-mod-manager.json'] = json_encode([
            'installed_mods' => [[
                'filename' => 'jei-old.jar',
                'managed_by' => 'catalog',
                'source' => 'curseforge',
                'project_id' => '238222',
            ]],
        ], JSON_THROW_ON_ERROR);
        $store = new DeploymentInventory();
        $service = new ModpackDeployment($wings, $store);
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $guard = static fn () => null;
        $release = $this->release('2');
        $target = ['mods/jei-new.jar' => [...$this->file("PK\x03\x04pack-jei"), 'project_id' => '238222']];

        $preview = $service->run($server, $repo, $release, $target, null, true, null, $guard);
        self::assertSame([], $preview['blocking_conflicts']);
        self::assertSame('add', $preview['paths']['mods/jei-new.jar']);
        $service->run($server, $repo, $release, $target, $preview['digest'], false, 'backup', $guard);
        self::assertArrayNotHasKey('mods/jei-old.jar', $wings->files);
        self::assertSame("PK\x03\x04pack-jei", $wings->files['mods/jei-new.jar']);
        if ($sameNameDirectory) {
            self::assertSame('backup notes, not an active mod', $wings->files['mods/jei-old.jar/README.txt']);
        }
        self::assertSame('2', $store->data['inventory']['version_id']);
    }

    public function test_wings_success_without_activation_aborts_update_and_restores_removals(): void
    {
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $service = new ModpackDeployment($wings, $store);
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);
        $guard = static fn () => null;

        $service->run($server, $repo, $this->release('1'), ['mods/a.bin' => $this->file('old')], null, false, null, $guard);
        $inventory = $store->data;
        $wings->vanishBeforeMove = 'z.bin';
        try {
            $service->run($server, $repo, $this->release('2'), ['mods/z.bin' => $this->file('replacement')], null, false, 'backup', $guard);
            self::fail('Missing activation must not commit the new inventory.');
        } catch (ModpackException $error) {
            self::assertStringContainsString('Wings did not apply [mods/z.bin]', $error->getMessage());
        }

        self::assertSame(['mods/a.bin' => 'old'], $wings->files);
        self::assertSame($inventory, $store->data);
    }

    public function test_deploy_verifies_staged_bytes_once_without_duplicate_post_move_downloads(): void
    {
        $wings = new DeploymentWings();
        $store = new DeploymentInventory();
        $service = new ModpackDeployment($wings, $store);
        $server = new Server();
        $repo = $this->createStub(DaemonFileRepository::class);

        $modBytes = "PK\x03\x04mod-one";
        $service->run($server, $repo, $this->release('1'), [
            'mods/one.jar' => $this->file($modBytes),
            'config/app.toml' => $this->file('cfg-one'),
        ], null, false, null, static fn () => null);

        // Each staged file is read once on Wings during stage() inspection, without a second post-move download.
        self::assertSame(2, $wings->reads);
        self::assertSame($modBytes, $wings->files['mods/one.jar']);
        self::assertSame('cfg-one', $wings->files['config/app.toml']);
    }

    #[TestWith(['valid'])]
    #[TestWith(['short'])]
    #[TestWith(['non-archive'])]
    public function test_staged_archive_signature_can_span_stream_chunks(string $kind): void
    {
        $zip = $this->zip(['example.txt' => 'a normal test archive']);
        try {
            $bytes = match ($kind) {
                'valid' => file_get_contents($zip),
                'short' => "PK\x03",
                'non-archive' => '<html>Download unavailable</html>',
            };
        } finally {
            unlink($zip);
        }

        $wings = new DeploymentWings();
        $wings->chunkedReads = true;
        $store = new DeploymentInventory();
        $service = new ModpackDeployment($wings, $store);
        $target = ['mods/example.jar' => $this->file($bytes)];

        if ($kind !== 'valid') {
            try {
                $service->run(new Server(), $this->createStub(DaemonFileRepository::class), $this->release('1'), $target,
                    null, false, null, static fn () => null);
                self::fail('An invalid archive must not be activated.');
            } catch (ModpackException) {
                self::assertSame([], $wings->files);
                self::assertNull($store->data['inventory']);
            }

            return;
        }

        $service->run(new Server(), $this->createStub(DaemonFileRepository::class), $this->release('1'), $target,
            null, false, null, static fn () => null);
        self::assertSame(['mods/example.jar' => $bytes], $wings->files);
        self::assertSame(hash('sha256', $bytes), $store->data['inventory']['files']['mods/example.jar']['sha256']);
        self::assertSame(1, $wings->reads);
    }

    private function zip(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'managed-modpack-test');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();

        return $path;
    }

    private function file(string $contents): array
    {
        $hash = hash('sha256', $contents);

        return ['identity' => $hash, 'sha256' => $hash, 'size' => strlen($contents), 'hashes' => [],
            'file_id' => null, 'project_id' => null, 'open' => static fn () => Utils::streamFor($contents), 'url' => null];
    }

    private function release(string $version): array
    {
        return ['provider' => 'curseforge', 'pack_id' => '123', 'version_id' => $version];
    }
}

final class DeploymentInventory extends ModpackInventory
{
    public array $data = ['revision' => null, 'inventory' => null, 'recovery' => null];

    public function read(Server $server): array
    {
        return $this->data;
    }

    public function begin(Server $server, ?string $revision, string $token, ?string $backup, array $originals = [], bool $unlockBackup = false): void
    {
        $this->data['recovery'] = ['backup' => $backup, 'transaction' => $token, 'originals' => $originals, 'unlock_backup' => $unlockBackup];
    }

    public function finish(Server $server, string $token, array $inventory): void
    {
        $this->data = ['revision' => $token, 'inventory' => $inventory, 'recovery' => null];
    }

    public function abort(Server $server, string $token): void
    {
        $this->data['recovery'] = null;
    }
}

final class DeploymentWings extends WingsRemoteFilesystem
{
    public array $files = [];

    public array $downloadFiles = [];

    public ?string $missingDownload = null;

    public ?string $interruptedDownload = null;

    public ?string $verificationTimeoutContents = null;

    public bool $transientInterruptedDownload = false;

    public bool $transientVerificationTimeout = false;

    /** @var array<string, string> */
    public array $pullUrls = [];

    public function pullForeground(DaemonFileRepository $fileRepository, Server $server, string $url, string $directory, string $filename): array
    {
        $this->pullUrls[$filename] = $url;
        $bytes = $this->downloadFiles[$url];
        if ($this->missingDownload === $url) {
            return ['name' => $filename, 'size' => strlen($bytes)];
        }
        if ($this->interruptedDownload === $url) {
            $this->files[$directory.'/'.$filename] = substr($bytes, 0, 4);
            if ($this->transientInterruptedDownload) {
                $this->interruptedDownload = null;
            }
            throw new ConnectionException('simulated interrupted Wings pull');
        }
        $this->files[$directory.'/'.$filename] = $bytes;

        return ['name' => $filename, 'size' => strlen($bytes)];
    }

    public int $uploads = 0;

    public bool $interruptUpload = false;

    public int $reads = 0;

    public bool $chunkedReads = false;

    public ?string $failMove = null;

    public ?bool $loseRestoreReply = null;

    public int $restoreAttempts = 0;

    public ?bool $loseDeleteReply = null;

    public int $deleteAttempts = 0;

    public function confirmsExactAbsence(DaemonFileRepository $repo, Server $server, string $directory, string $filename, ?string $requiredFile = null): bool
    {
        return !isset($this->files[$directory.'/'.$filename])
            && ($requiredFile === null || isset($this->files[$directory.'/'.$requiredFile]));
    }

    public ?string $vanishBeforeMove = null;

    public function listDirectory(DaemonFileRepository $fileRepository, Server $server, string $directory): array
    {
        $prefix = $directory === '' ? '' : $directory.'/';
        $result = [];
        foreach ($this->files as $path => $contents) {
            if (!str_starts_with($path, $prefix)) {
                continue;
            }
            $parts = explode('/', substr($path, strlen($prefix)));
            $result[$parts[0]] = ['name' => $parts[0], 'file' => count($parts) === 1,
                'directory' => count($parts) > 1, 'symlink' => false, 'size' => strlen($contents)];
        }

        return array_values($result);
    }

    public function readStream(DaemonFileRepository $fileRepository, Server $server, string $path): StreamInterface
    {
        $this->reads++;
        if (!isset($this->files[$path])) {
            throw new ModpackException("Missing file $path");
        }

        if ($this->files[$path] === $this->verificationTimeoutContents) {
            if ($this->transientVerificationTimeout) {
                $this->verificationTimeoutContents = null;
            }
            throw new ConnectionException('simulated Wings read timeout while verifying a staged download');
        }

        $stream = Utils::streamFor($this->files[$path]);
        if (!$this->chunkedReads) {
            return $stream;
        }

        return new FnStream([
            'read' => static fn (int $length) => $stream->read(min(2, $length)),
            'eof' => $stream->eof(...),
            'close' => $stream->close(...),
        ]);
    }

    public function put(DaemonFileRepository $fileRepository, Server $server, string $path, string $contents): void
    {
        $this->files[$path] = $contents;
    }

    public function putStream(DaemonFileRepository $fileRepository, Server $server, string $path, StreamInterface $contents): void
    {
        $this->uploads++;
        if ($this->interruptUpload) {
            $this->files[$path] = $contents->read(4);
            throw new ConnectionException('simulated interrupted Wings upload');
        }
        $this->files[$path] = $contents->getContents();
    }

    public function move(DaemonFileRepository $fileRepository, Server $server, string $directory, string $from, string $to): void
    {
        if ($this->failMove === $to) {
            throw new ModpackException('simulated move failure');
        }
        if ($this->vanishBeforeMove === $to) {
            // Wings v1.0.0 returns success even if the source disappeared.
            unset($this->files[$directory.'/'.$from]);

            return;
        }
        $loseReply = $this->loseRestoreReply !== null && str_starts_with($from, '.mod-manager-prev-');
        if ($loseReply) {
            $this->restoreAttempts++;
            if ($this->loseRestoreReply === false) {
                throw new ConnectionException('simulated lost restore before applying');
            }
        }
        $this->files[$directory.'/'.$to] = $this->files[$directory.'/'.$from];
        unset($this->files[$directory.'/'.$from]);
        if ($loseReply) {
            throw new ConnectionException('simulated lost restore after applying');
        }
    }

    public function delete(DaemonFileRepository $fileRepository, Server $server, string $directory, string $filename): void
    {
        $lose = $this->loseDeleteReply !== null && ($this->files[$directory.'/'.$filename] ?? null) === 'replacement' && $filename === 'a.bin';
        if ($lose) {
            $this->deleteAttempts++;
            if (!$this->loseDeleteReply) {
                throw new ConnectionException('simulated lost delete before applying');
            }
        }
        unset($this->files[$directory.'/'.$filename]);
        if ($lose) {
            throw new ConnectionException('simulated lost delete after applying');
        }
    }

    public function deleteManyQuietly(DaemonFileRepository $fileRepository, Server $server, string $directory, array $filenames): void
    {
        foreach ($filenames as $filename) {
            $this->delete($fileRepository, $server, $directory, $filename);
        }
    }

    public function deleteQuietly(DaemonFileRepository $fileRepository, Server $server, string $directory, string $filename): void
    {
        $this->delete($fileRepository, $server, $directory, $filename);
    }
}
