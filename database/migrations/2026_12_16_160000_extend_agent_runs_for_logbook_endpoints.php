<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Menyatukan dua jalur Agent API pada satu tabel global.agent_runs.
 * Menambahkan kolom yang dipakai endpoint /v1/runs (Logbook AI-QC).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('global.agent_runs', function (Blueprint $table): void {
            if (! Schema::hasColumn('global.agent_runs', 'run_id')) {
                $table->string('run_id', 100)->nullable()->unique();
            }
            if (! Schema::hasColumn('global.agent_runs', 'project_slug')) {
                $table->string('project_slug', 120)->nullable()->index();
            }
            if (! Schema::hasColumn('global.agent_runs', 'model')) {
                $table->string('model', 120)->nullable();
            }
            if (! Schema::hasColumn('global.agent_runs', 'provider')) {
                $table->string('provider', 64)->nullable();
            }
            if (! Schema::hasColumn('global.agent_runs', 'input_text')) {
                $table->longText('input_text')->nullable();
            }
            if (! Schema::hasColumn('global.agent_runs', 'metadata_text')) {
                $table->longText('metadata_text')->nullable();
            }
            if (! Schema::hasColumn('global.agent_runs', 'response_text')) {
                $table->longText('response_text')->nullable();
            }
            if (! Schema::hasColumn('global.agent_runs', 'error_message')) {
                $table->text('error_message')->nullable();
            }
            if (! Schema::hasColumn('global.agent_runs', 'idempotency_key')) {
                $table->string('idempotency_key', 128)->nullable()->index();
            }
            if (! Schema::hasColumn('global.agent_runs', 'started_at')) {
                $table->timestamp('started_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('global.agent_runs', function (Blueprint $table): void {
            foreach (['run_id', 'project_slug', 'model', 'provider', 'input_text', 'metadata_text', 'response_text', 'error_message', 'idempotency_key', 'started_at'] as $column) {
                if (Schema::hasColumn('global.agent_runs', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
