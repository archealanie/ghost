<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Reference images: paths in the project's .aiw/attachments/ (see Attachments).
        Schema::table('work_requests', fn (Blueprint $t) => $t->json('attachments')->nullable()->after('body'));
    }

    public function down(): void
    {
        Schema::table('work_requests', fn (Blueprint $t) => $t->dropColumn('attachments'));
    }
};
