<?php

namespace Kazaminosuke\ModManager\Support;

use Illuminate\Container\Container;
use Kazaminosuke\ModManager\Services\InstalledOperationManager;
use Kazaminosuke\ModManager\Services\InstalledProjectService;
use Kazaminosuke\ModManager\Services\ServerJarDetector;
use Throwable;

/**
 * Clears request-local Plugin memos between independent background jobs
 * that share one short-lived `schedule:run` process.
 */
final class BackgroundJobRuntime
{
    public static function forgetRequestState(): void
    {
        EggProfileResolver::clear();
        ServerJarDetector::clearRequestState();
        MinecraftVersionResolver::clear();
        CatalogCompatibilityOverride::clear();

        $app = Container::getInstance();

        if (!is_object($app) || !method_exists($app, 'bound')) {
            return;
        }

        foreach ([SourceCache::class, InstalledProjectService::class, ServerModManagerSettings::class, InstalledOperationManager::class] as $service) {
            if (!$app->bound($service)) {
                continue;
            }

            try {
                $resolved = $app->make($service);
            } catch (Throwable) {
                continue;
            }

            if ($resolved instanceof SourceCache || $resolved instanceof InstalledProjectService) {
                $resolved->clearRuntimeCaches();
            }

            if ($resolved instanceof ServerModManagerSettings) {
                $resolved->clearRuntimeCache();
            }

            if ($resolved instanceof InstalledOperationManager) {
                $resolved->clearRuntimeState();
            }
        }
    }
}
