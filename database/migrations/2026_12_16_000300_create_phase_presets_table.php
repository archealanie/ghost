<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Run options you saved yourself (a name and the steps to run), next to the built-in ones in config/ghost.php. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phase_presets', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->nullable()->unique();
            $table->string('label', 60);
            $table->json('steps');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phase_presets');
    }
};
