<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who does the build steps of a saved run option (e.g. only the Backend Dev). Null = both, picked per story. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phase_presets', fn (Blueprint $t) => $t->json('developers')->nullable()->after('steps'));
    }

    public function down(): void
    {
        Schema::table('phase_presets', fn (Blueprint $t) => $t->dropColumn('developers'));
    }
};
