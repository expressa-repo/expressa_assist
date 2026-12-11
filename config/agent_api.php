<?php

return [
    /*
     * API agen untuk klien eksternal (mis. chat.com).
     * Hanya project di daftar ini yang boleh dijalankan oleh agen.
     */
    'projects' => [
        'jpp-erp' => [
            'label' => 'ERP JPP (Petrokimia Gresik)',
            'path' => '/var/www/html/JPP-ERP',
        ],
        'marketing-agentic' => [
            'label' => 'Marketing Agentic',
            'path' => '/var/www/html/marketing-agentic',
        ],
        'expressa-assist' => [
            'label' => 'Expressa Assist',
            'path' => '/var/www/html/expressa_assist',
        ],
    ],

    'hermes_bin' => env('HERMES_BIN', '/home/expressa/.local/bin/hermes'),
    'home' => env('HERMES_HOME', '/home/expressa/.hermes'),
    'default_profile' => env('AGENT_API_PROFILE', 'default'),
    'max_turns' => (int) env('AGENT_API_MAX_TURNS', 12),
    'run_budget' => (int) env('AGENT_API_RUN_BUDGET', 300),
    'rate_limit_per_minute' => (int) env('AGENT_API_RATE_LIMIT', 20),
    'run_dir' => storage_path('app/agent-runs'),
    'stream_poll_ms' => 400,
    'stream_max_seconds' => (int) env('AGENT_API_STREAM_MAX', 900),
    'webhook_secret' => env('AGENT_API_WEBHOOK_SECRET', ''),
    'webhook_timeout' => (int) env('AGENT_API_WEBHOOK_TIMEOUT', 15),

    // Hard approval gate (pre-tool hook Hermes)
    'gate_token' => env('AGENT_GATE_TOKEN', ''),
    'gate_url' => env('AGENT_GATE_URL', 'http://assist.richz.id/api/v1/agent/internal'),
    'gate_wait_seconds' => (int) env('AGENT_GATE_WAIT', 600),

    // Lampiran tasklist (screenshot) — signed URL diunduh gateway, atau base64 untuk file kecil.
    'attachments' => [
        'max_files' => (int) env('AGENT_ATTACH_MAX_FILES', 5),
        'max_bytes' => (int) env('AGENT_ATTACH_MAX_BYTES', 10 * 1024 * 1024),
        'base64_max_bytes' => (int) env('AGENT_ATTACH_BASE64_MAX', 256 * 1024),
        'download_timeout' => (int) env('AGENT_ATTACH_TIMEOUT', 20),
    ],

    // Isolasi git per task: none | branch
    'git' => [
        'isolation' => env('AGENT_GIT_ISOLATION', 'none'),
        'branch_prefix' => env('AGENT_GIT_BRANCH_PREFIX', 'ai/task-'),
    ],
];
