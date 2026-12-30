<?php

namespace Kazaminosuke\ModManager\Tests\Support;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;

/**
 * EggProfileResolver checks an operator's saved profile before the shipped
 * database, so every resolution reads mod_manager_egg_profiles. Tests that
 * resolve fixture eggs call this to provide an empty table.
 */
final class ManualEggProfiles
{
    public static function ensureTable(): void
    {
        if (Model::getConnectionResolver() === null) {
            $capsule = new Capsule();
            $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
            $capsule->setAsGlobal();
            $capsule->bootEloquent();
        }

        $schema = Model::getConnectionResolver()->connection()->getSchemaBuilder();
        if ($schema->hasTable('mod_manager_egg_profiles')) {
            return;
        }

        $schema->create('mod_manager_egg_profiles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('egg_id')->unique();
            $table->string('egg_uuid')->nullable();
            $table->string('project_type')->nullable();
            $table->string('loader')->nullable();
            $table->string('plugin_loader')->nullable();
            $table->string('minecraft_version')->nullable();
            $table->boolean('supports_datapacks')->default(false);
            $table->timestamps();
        });
    }
}
