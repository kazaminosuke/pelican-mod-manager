<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Support;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as LaravelCacheRepository;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Kazaminosuke\ModManager\Enums\ProjectType;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Support\BackgroundJobRuntime;
use PHPUnit\Framework\TestCase;

final class BackgroundJobRuntimeTest extends TestCase
{
    public function test_job_boundary_drops_progress_buffered_by_the_previous_job(): void
    {
        $previous = Container::getInstance();
        $cache = new LaravelCacheRepository(new ArrayStore());
        $operations = new InstalledOperationManager($cache, new ConfigRepository());
        $container = new Container();
        $container->instance(InstalledOperationManager::class, $operations);
        Container::setInstance($container);

        try {
            // A job reports progress and then ends without a terminal write,
            // for example after it lost its lease.
            $operations->queue(42, ProjectType::Mod, InstalledOperationManager::OPERATION_SCAN);
            $operations->progress(42, ProjectType::Mod, InstalledOperationManager::OPERATION_SCAN, 3, 10);
            BackgroundJobRuntime::forgetRequestState();

            // A new dispatch for the same server and type is stored meanwhile.
            (new InstalledOperationManager($cache, new ConfigRepository()))
                ->queue(42, ProjectType::Mod, InstalledOperationManager::OPERATION_SCAN, ['force' => true]);

            $state = $operations->state(42, ProjectType::Mod, InstalledOperationManager::OPERATION_SCAN);
            self::assertSame(0, $state?->progress);
            self::assertTrue(($state?->result['force'] ?? false) === true);
        } finally {
            Container::setInstance($previous);
        }
    }
}
