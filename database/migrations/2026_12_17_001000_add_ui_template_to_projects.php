<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The project's UI design: a design template's code, "auto" (the agents design it themselves),
        // or null (never chosen: no saved template applies unless a request names one).
        Schema::table('projects', fn (Blueprint $t) => $t->string('ui_template', 40)->nullable()->after('suggest_git'));
    }

    public function down(): void
    {
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn('ui_template'));
    }
};
