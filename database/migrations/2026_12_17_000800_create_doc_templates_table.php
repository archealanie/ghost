<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Document templates (BRD, FSD, DFS...) the agents follow when they write documents.
        // project_id null: every project; set: only that project, and it wins over a shared one with the same code.
        Schema::create('doc_templates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('code', 20);
            $t->string('name', 120);
            $t->json('use_for')->nullable();
            $t->longText('body');
            $t->string('source', 255)->nullable();
            $t->timestamps();
            $t->unique(['project_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doc_templates');
    }
};
