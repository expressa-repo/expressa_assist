<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgentRun extends Model
{
    protected $table = 'global.agent_runs';

    protected $fillable = [
        'token_id', 'project', 'profile', 'session_id', 'prompt', 'status',
        'exit_code', 'duration_ms', 'output_file', 'output_excerpt', 'finished_at',
        'callback_url', 'metadata', 'files_changed', 'turns_used', 'webhook_sent_at',
        'attachments', 'branch', 'diff_stat',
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
        ];
    }
}
