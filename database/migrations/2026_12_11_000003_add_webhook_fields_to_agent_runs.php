<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('global.agent_runs', function (Blueprint $table) {
            $table->string('callback_url', 500)->nullable()->after('output_excerpt');
            $table->json('metadata')->nullable()->after('callback_url');
            $table->json('files_changed')->nullable()->after('metadata');
            $table->unsignedInteger('turns_used')->nullable()->after('files_changed');
            $table->timestamp('webhook_sent_at')->nullable()->after('finished_at');
        });
    }

    public function down(): void
    {
        Schema::table('global.agent_runs', function (Blueprint $table) {
            $table->dropColumn(['callback_url', 'metadata', 'files_changed', 'turns_used', 'webhook_sent_at']);
        });
    }
};
