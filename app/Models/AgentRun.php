<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu model untuk dua jalur Agent API:
 *  - AgentRunnerService: kolom prompt/output_file/attachments/branch/diff_stat
 *  - Logbook AI-QC (/v1/runs): kolom run_id/input_text/response_text/idempotency_key
 * Keduanya berbagi tabel global.agent_runs.
 */
class AgentRun extends Model
{
    protected $table = 'global.agent_runs';

    protected $fillable = [
        // jalur AgentRunnerService
        'token_id', 'project', 'profile', 'session_id', 'prompt', 'status',
        'exit_code', 'duration_ms', 'output_file', 'output_excerpt', 'finished_at',
        'callback_url', 'metadata', 'files_changed', 'turns_used', 'webhook_sent_at',
        'attachments', 'branch', 'diff_stat',
        // jalur Logbook AI-QC (/v1/runs)
        'run_id', 'project_slug', 'model', 'provider', 'input_text', 'metadata_text',
        'response_text', 'error_message', 'idempotency_key', 'started_at',
    ];

    protected function casts(): array
    {
        return [
            'finished_at' => 'datetime',
            'exit_code' => 'integer',
            'duration_ms' => 'integer',
            'metadata' => 'array',
            'files_changed' => 'array',
            'attachments' => 'array',
            'turns_used' => 'integer',
            'webhook_sent_at' => 'datetime',
            'started_at' => 'datetime',
        ];
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, ['completed', 'failed', 'cancelled', 'timeout'], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function parsedMetadata(): array
    {
        if (is_array($this->metadata) && $this->metadata !== []) {
            return $this->metadata;
        }

        if (! is_string($this->metadata_text) || trim($this->metadata_text) === '') {
            return [];
        }

        $decoded = json_decode($this->metadata_text, true);

        return is_array($decoded) ? $decoded : [];
    }
}
