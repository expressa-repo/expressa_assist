<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgentRun extends Model
{
    protected $table = 'agent_runs';

    protected $fillable = [
        'run_id',
        'session_id',
        'project_slug',
        'profile',
        'model',
        'provider',
        'status',
        'input_text',
        'metadata_text',
        'callback_url',
        'response_text',
        'error_message',
        'turns_used',
        'idempotency_key',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'turns_used' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, ['completed', 'failed', 'cancelled'], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function parsedMetadata(): array
    {
        if (! is_string($this->metadata_text) || trim($this->metadata_text) === '') {
            return [];
        }

        $decoded = json_decode($this->metadata_text, true);

        return is_array($decoded) ? $decoded : [];
    }
}
