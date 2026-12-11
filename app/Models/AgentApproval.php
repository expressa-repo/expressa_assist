<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgentApproval extends Model
{
    protected $table = 'global.agent_approvals';

    protected $fillable = [
        'run_id', 'tool', 'action', 'reason', 'payload', 'status',
        'requested_at', 'decided_at', 'decided_by', 'decision_reason',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'requested_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }
}
