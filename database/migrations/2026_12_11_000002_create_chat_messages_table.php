<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('global.chat_messages', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('session_id', 120)->index();
            $table->string('profile', 80)->default('default')->index();
            $table->string('role', 20); // user | assistant
            $table->text('content');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('global.chat_messages');
    }
};
