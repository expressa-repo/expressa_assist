<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('global.agent_api_tokens', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name');
            $table->string('token_prefix', 16)->index();
            $table->string('token_hash', 64)->unique();
            $table->json('scopes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_used_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('global.agent_runs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('token_id')->nullable()->index();
            $table->string('project')->index();
            $table->string('profile')->default('default');
            $table->string('session_id')->nullable();
            $table->text('prompt');
            $table->string('status', 20)->default('running')->index();
            $table->integer('exit_code')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('output_file')->nullable();
            $table->text('output_excerpt')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('global.agent_runs');
        Schema::dropIfExists('global.agent_api_tokens');
    }
};
