<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('global.agent_runs', function (Blueprint $table) {
            $table->json('attachments')->nullable()->after('metadata');
            $table->string('branch', 150)->nullable()->after('attachments');
            $table->text('diff_stat')->nullable()->after('files_changed');
        });
    }

    public function down(): void
    {
        Schema::table('global.agent_runs', function (Blueprint $table) {
            $table->dropColumn(['attachments', 'branch', 'diff_stat']);
        });
    }
};
