<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ghost no longer branches or commits: a request only records where git stood when it started.
 * The user also picks which phases run, and the final card carries suggestions (approvals.payload).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_requests', function (Blueprint $table) {
            $table->renameColumn('branch', 'start_branch');
            $table->renameColumn('base_branch', 'start_head');
        });

        Schema::table('work_requests', function (Blueprint $table) {
            $table->json('phases')->nullable()->after('workflow');
            $table->string('diff_base')->nullable()->after('start_head');
            $table->boolean('suggest_git')->default(true)->after('diff_base');
        });

        Schema::table('projects', function (Blueprint $table) {
            $table->json('default_phases')->nullable()->after('default_engine');
        });

        Schema::table('approvals', function (Blueprint $table) {
            $table->json('payload')->nullable()->after('details');
        });
    }

    public function down(): void
    {
        Schema::table('approvals', fn (Blueprint $t) => $t->dropColumn('payload'));
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn('default_phases'));
        Schema::table('work_requests', fn (Blueprint $t) => $t->dropColumn(['phases', 'diff_base', 'suggest_git']));
        Schema::table('work_requests', function (Blueprint $table) {
            $table->renameColumn('start_branch', 'branch');
            $table->renameColumn('start_head', 'base_branch');
        });
    }
};
