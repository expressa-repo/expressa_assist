<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Jalur /v1/runs (Logbook AI-QC) tidak mengisi kolom project/prompt milik
 * AgentRunnerService, jadi keduanya harus nullable agar kedua jalur bisa
 * menulis ke tabel yang sama.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE global.agent_runs ALTER COLUMN project DROP NOT NULL');
        DB::statement('ALTER TABLE global.agent_runs ALTER COLUMN prompt DROP NOT NULL');
    }

    public function down(): void
    {
        DB::statement("UPDATE global.agent_runs SET project = 'unknown' WHERE project IS NULL");
        DB::statement("UPDATE global.agent_runs SET prompt = '' WHERE prompt IS NULL");
        DB::statement('ALTER TABLE global.agent_runs ALTER COLUMN project SET NOT NULL');
        DB::statement('ALTER TABLE global.agent_runs ALTER COLUMN prompt SET NOT NULL');
    }
};
