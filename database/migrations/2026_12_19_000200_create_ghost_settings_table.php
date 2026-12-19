<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ghost-wide settings changed on the Settings page; each row overrides one config/.env default.
        Schema::create('ghost_settings', function (Blueprint $t) {
            $t->string('key', 64)->primary();
            $t->json('value');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ghost_settings');
    }
};
