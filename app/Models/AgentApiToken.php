<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgentApiToken extends Model
{
    protected $table = 'global.agent_api_tokens';

    protected $fillable = [
        'name', 'token_prefix', 'token_hash', 'scopes', 'is_active', 'last_used_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'is_active' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }
}
