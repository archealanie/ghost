<?php

use App\Services\AgentDefaults;
use Illuminate\Database\Migrations\Migration;

/** QA no longer fails a run for checks it cannot run where it runs. Only an unedited QA moves. */
return new class extends Migration
{
    public function up(): void
    {
        AgentDefaults::upgradeUnedited();
    }

    public function down(): void
    {
        // Nothing to undo: earlier texts are in AgentDefaults::previous().
    }
};
