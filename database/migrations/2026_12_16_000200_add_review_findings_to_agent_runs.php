<?php

use App\Models\AgentRun;
use App\Services\ReviewFindings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A review round's verdict and first findings, kept next to the run so the Review findings list
 * never loads full outputs. Existing rounds are filled in from their outputs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_runs', function (Blueprint $table) {
            $table->string('verdict', 16)->nullable()->after('status');
            $table->json('findings')->nullable()->after('verdict');
            $table->index('verdict');
        });

        $findings = app(ReviewFindings::class);
        AgentRun::query()
            ->select(['id', 'step', 'status', 'output'])
            ->where(fn ($q) => $q->whereIn('step', ReviewFindings::CHECK_STEPS)->orWhere('status', 'failed'))
            ->chunkById(100, function ($runs) use ($findings) {
                foreach ($runs as $run) {
                    $summary = $findings->summarize($run);
                    AgentRun::query()->whereKey($run->id)->update([
                        'verdict' => $summary['verdict'],
                        'findings' => $summary['findings'] === null ? null : json_encode($summary['findings']),
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('agent_runs', function (Blueprint $table) {
            $table->dropIndex(['verdict']);
            $table->dropColumn(['verdict', 'findings']);
        });
    }
};
