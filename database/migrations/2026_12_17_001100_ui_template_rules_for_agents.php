<?php

use App\Services\AgentDefaults;
use Illuminate\Database\Migrations\Migration;

/** Frontend Dev, Code Reviewer, Architect and DevOps learn that saved UI templates are optional. Only unedited agents move. */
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
