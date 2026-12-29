<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The plugin API of a manually configured hybrid egg (Mohist, Arclight...),
// which runs plugins beside its mods. Null keeps the egg mods-only.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mod_manager_egg_profiles', function (Blueprint $table): void {
            $table->string('plugin_loader', 32)->nullable()->after('loader');
        });
    }

    public function down(): void
    {
        Schema::table('mod_manager_egg_profiles', function (Blueprint $table): void {
            $table->dropColumn('plugin_loader');
        });
    }
};
