<?php

return [
    /*
     * Driver chat untuk halaman /chat.
     *  - hermes  : jalankan Hermes agent (sama seperti /status di Telegram) — model custom, punya tools
     *  - provider: panggil API provider langsung (groq/gemini/openrouter/custom), tanpa tools
     */
    'chat_driver' => env('ASSIST_CHAT_DRIVER', 'hermes'),

    /*
    |--------------------------------------------------------------------------
    | OpenAI-compatible endpoint (/v1/chat/completions)
    |--------------------------------------------------------------------------
    | Dipakai Logbook (Navbar AI / RbacAiAssistantService) sebagai model
    | "hermes-agent". System prompt dari klien diteruskan apa adanya.
    */
    'openai_compat' => [
        'alias' => env('ASSIST_OPENAI_ALIAS', 'hermes-agent'),
        'base_url' => env('ASSIST_OPENAI_BASE_URL', 'https://api.river.ai/v1'),
        'api_key_env' => env('ASSIST_OPENAI_KEY_ENV', 'HERMES_CUSTOM_API_RIVER_AI_API_KEY'),
        'text_model' => env('ASSIST_OPENAI_TEXT_MODEL', 'deepseek-ai/DeepSeek-V4.1-Flash-1017'),
        'vision_model' => env('ASSIST_OPENAI_VISION_MODEL', 'nvidia/NVIDIA-Nemotron-3.5-Super-VL-120B-A12B-NVFP4'),
        'timeout' => (int) env('ASSIST_OPENAI_TIMEOUT', 45),
    ],

    'hermes_bin' => env('HERMES_BIN', '/home/expressa/.local/bin/hermes'),
    'hermes_home' => env('HERMES_HOME', '/home/expressa/.hermes'),
    'chat_timeout' => (int) env('ASSIST_CHAT_TIMEOUT', 240),
    'chat_max_turns' => (int) env('ASSIST_CHAT_MAX_TURNS', 8),
    'chat_run_budget' => (int) env('ASSIST_CHAT_RUN_BUDGET', 180),
];
