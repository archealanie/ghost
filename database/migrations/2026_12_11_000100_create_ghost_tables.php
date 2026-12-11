<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('path', 512)->unique();
            $table->string('default_engine', 32)->default('claude');
            $table->json('stack')->nullable();
            $table->timestamp('onboarded_at')->nullable();
            $table->timestamps();
        });

        Schema::create('agents', function (Blueprint $table) {
            $table->id();
            $table->string('key', 32)->unique();
            $table->string('name');
            $table->string('role');
            $table->string('phase', 16)->index();
            $table->string('default_engine', 32)->default('claude');
            $table->text('instructions');
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('work_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('type', 32);
            $table->string('title');
            $table->text('body');
            $table->string('engine_mode', 16)->default('auto');
            $table->string('status', 24)->default('queued');
            $table->string('current_step', 32)->nullable();
            $table->text('summary')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'status']);
        });

        Schema::create('agent_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agent_id')->constrained();
            $table->string('step', 32);
            $table->string('engine', 32);
            $table->string('status', 24)->default('queued');
            $table->longText('prompt');
            $table->longText('output')->nullable();
            $table->integer('exit_code')->nullable();
            $table->unsignedInteger('tokens_in')->default(0);
            $table->unsignedInteger('tokens_out')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['work_request_id', 'step']);
            $table->index('status');
        });

        Schema::create('run_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_run_id')->constrained()->cascadeOnDelete();
            $table->string('type', 24);
            $table->json('payload');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['agent_run_id', 'id']);
        });

        Schema::create('approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agent_run_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 32);
            $table->string('title');
            $table->longText('details')->nullable();
            $table->string('status', 16)->default('pending')->index();
            $table->text('feedback')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approvals');
        Schema::dropIfExists('run_events');
        Schema::dropIfExists('agent_runs');
        Schema::dropIfExists('work_requests');
        Schema::dropIfExists('agents');
        Schema::dropIfExists('projects');
    }
};
