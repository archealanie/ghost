<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The project's tuning for new requests: approval stops (gates) and token budget.
        // Null or a missing key means Ghost's default from config/ghost.php.
        Schema::table('projects', fn (Blueprint $t) => $t->json('run_defaults')->nullable()->after('default_phases'));
    }

    public function down(): void
    {
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn('run_defaults'));
    }
};
