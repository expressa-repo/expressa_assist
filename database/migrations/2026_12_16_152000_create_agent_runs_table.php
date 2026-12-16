<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('agent_runs')) {
            return;
        }

        Schema::create('agent_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('run_id', 100)->unique();
            $table->string('session_id', 100)->nullable()->index();
            $table->string('project_slug', 120)->nullable()->index();
            $table->string('profile', 64)->default('default');
            $table->string('model', 120)->nullable();
            $table->string('provider', 64)->nullable();
            $table->string('status', 32)->default('queued')->index();
            $table->longText('input_text');
            $table->longText('metadata_text')->nullable();
            $table->string('callback_url', 500)->nullable();
            $table->longText('response_text')->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedInteger('turns_used')->default(0);
            $table->string('idempotency_key', 128)->nullable()->index();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_runs');
    }
};
