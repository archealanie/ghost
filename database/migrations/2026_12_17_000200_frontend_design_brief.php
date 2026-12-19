<?php

use App\Services\AgentDefaults;
use Illuminate\Database\Migrations\Migration;

/** The Frontend Dev is also the designer of the UI it builds. Only an unedited agent moves. */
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
