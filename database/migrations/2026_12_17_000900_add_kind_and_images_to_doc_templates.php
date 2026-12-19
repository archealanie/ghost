<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // kind: document (BRD, FSD...) or design (a UI style guide the frontend follows).
        // images: reference screenshots or mockups, stored in storage/app/doc-templates/.
        Schema::table('doc_templates', function (Blueprint $t) {
            $t->string('kind', 20)->default('document')->after('project_id');
            $t->json('images')->nullable()->after('body');
        });
    }

    public function down(): void
    {
        Schema::table('doc_templates', fn (Blueprint $t) => $t->dropColumn(['kind', 'images']));
    }
};
