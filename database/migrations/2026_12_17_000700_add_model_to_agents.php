<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An exact model id you pin for an agent (e.g. claude-opus-5-5). Null: the tier picks the model.
        Schema::table('agents', fn (Blueprint $t) => $t->string('model', 120)->nullable()->after('tier'));
    }

    public function down(): void
    {
        Schema::table('agents', fn (Blueprint $t) => $t->dropColumn('model'));
    }
};
