<?php

use App\Services\AgentDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sharper reviewer, QA and developer instructions (they judge the current code, run real checks
 * and look for stale builds). Only agents you never edited move; your own text stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (AgentDefaults::previous() as $key => $old) {
            $new = AgentDefaults::for($key);
            $agent = DB::table('agents')->where('key', $key)->first();
            if (! $agent || ! $new || ! in_array(trim((string) $agent->instructions), $old, true)) {
                continue;
            }
            DB::table('agents')->where('key', $key)->update([
                'instructions' => $new['instructions'],
                'role' => $agent->role === $this->oldRole($key) ? $new['role'] : $agent->role,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Nothing to undo: the old text is in AgentDefaults::previous() if you want it back.
    }

    private function oldRole(string $key): ?string
    {
        return ['reviewer' => 'Reviews the diff', 'qa' => 'Runs and writes tests'][$key] ?? null;
    }
};
