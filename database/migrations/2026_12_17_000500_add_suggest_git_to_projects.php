<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Per project: end runs with branch/commit/PR suggestions ("Ready for you" card) or not.
        Schema::table('projects', fn (Blueprint $t) => $t->boolean('suggest_git')->default(true)->after('default_phases'));
    }

    public function down(): void
    {
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn('suggest_git'));
    }
};
