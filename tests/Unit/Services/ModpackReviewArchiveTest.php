<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Services;

use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Kazaminosuke\ModManager\Services\ModpackReviewArchive;
use PHPUnit\Framework\TestCase;

final class ModpackReviewArchiveTest extends TestCase
{
    public function test_remember_refreshes_existing_archive_for_the_new_preview(): void
    {
        $previous = Container::getInstance();
        $directory = sys_get_temp_dir().'/modpack-review-'.bin2hex(random_bytes(8));
        $app = new Application($directory);
        $app->useStoragePath($directory);
        $store = new ModpackReviewArchive();
        $data = 'verified pack archive bytes';
        $hash = hash('sha256', $data);
        $archive = $directory.'/input.zip';
        $cached = $directory.'/app/private/mod-manager-review/'.$hash.'.zip';

        try {
            self::assertTrue(mkdir($directory, 0700));
            file_put_contents($archive, $data);
            $store->remember($archive, $hash);
            $old = time() - 23 * 3600;
            self::assertTrue(touch($cached, $old));
            clearstatcache(true, $cached);

            $store->remember($archive, $hash);

            clearstatcache(true, $cached);
            // Simulate two hours passing: the previous entry would now be
            // expired, while the renewed entry should still be restorable.
            self::assertTrue(touch($cached, (int) filemtime($cached) - 2 * 3600));
            clearstatcache(true, $cached);
            self::assertTrue($store->restore($hash, $directory.'/output.zip'));
            self::assertSame($data, file_get_contents($directory.'/output.zip'));
        } finally {
            Container::setInstance($previous);
            (new Filesystem())->deleteDirectory($directory);
        }
    }
}
