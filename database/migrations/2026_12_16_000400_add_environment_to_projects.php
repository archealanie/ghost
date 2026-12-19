<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The project's own Docker database (encrypted: it holds the password). See ProjectEnvironment.
        Schema::table('projects', fn (Blueprint $t) => $t->text('environment')->nullable()->after('stack'));
    }

    public function down(): void
    {
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn('environment'));
    }
};
