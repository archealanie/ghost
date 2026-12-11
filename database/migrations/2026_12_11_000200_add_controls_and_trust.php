<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->string('kind', 16)->default('brownfield')->after('path');
            $table->timestamp('trusted_at')->nullable()->after('onboarded_at');
        });

        Schema::table('work_requests', function (Blueprint $table) {
            $table->string('workflow', 32)->nullable()->after('type');
            $table->string('branch')->nullable()->after('current_step');
            $table->string('base_branch')->nullable()->after('branch');
            $table->boolean('pause_requested')->default(false)->after('status');
            $table->string('pending_step', 32)->nullable()->after('pause_requested');
            $table->text('pending_feedback')->nullable()->after('pending_step');
            $table->json('gates')->nullable()->after('engine_mode');
            $table->json('overrides')->nullable()->after('gates');
            $table->unsignedInteger('budget_tokens')->nullable()->after('overrides');
            $table->json('state')->nullable()->after('summary');
        });

        Schema::table('agents', function (Blueprint $table) {
            $table->string('tier', 16)->nullable()->after('default_engine');
            $table->boolean('enabled')->default(true)->after('tier');
        });

        Schema::create('learnings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('work_request_id')->nullable()->constrained()->nullOnDelete();
            $table->text('text');
            $table->string('status', 16)->default('pending');
            $table->timestamps();
            $table->index(['project_id', 'status']);
        });

        Schema::table('agent_runs', function (Blueprint $table) {
            $table->unsignedSmallInteger('story')->nullable()->after('step');
            $table->string('model', 64)->nullable()->after('engine');
            $table->string('tier', 16)->nullable()->after('model');
            $table->string('session_id')->nullable()->after('tier');
            $table->unsignedInteger('pid')->nullable()->after('session_id');
            $table->decimal('cost_usd', 10, 4)->nullable()->after('tokens_out');
            $table->string('artifact')->nullable()->after('output');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learnings');
        Schema::table('agents', fn (Blueprint $t) => $t->dropColumn(['tier', 'enabled']));
        Schema::table('agent_runs', fn (Blueprint $t) => $t->dropColumn(['story', 'model', 'tier', 'session_id', 'pid', 'cost_usd', 'artifact']));
        Schema::table('work_requests', fn (Blueprint $t) => $t->dropColumn(['workflow', 'branch', 'base_branch', 'pause_requested', 'pending_step', 'pending_feedback', 'gates', 'overrides', 'budget_tokens', 'state']));
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn(['kind', 'trusted_at']));
    }
};
