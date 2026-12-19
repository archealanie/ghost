<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Part of tokens_in that was a cached re-read (cheap): the budget counts it at a fraction.
        Schema::table('agent_runs', fn (Blueprint $t) => $t->unsignedBigInteger('tokens_cached')->default(0)->after('tokens_in'));
    }

    public function down(): void
    {
        Schema::table('agent_runs', fn (Blueprint $t) => $t->dropColumn('tokens_cached'));
    }
};
