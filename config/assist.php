<?php

return [
    /*
     * Driver chat untuk halaman /chat.
     *  - hermes  : jalankan Hermes agent (sama seperti /status di Telegram) — model custom, punya tools
     *  - provider: panggil API provider langsung (groq/gemini/openrouter/custom), tanpa tools
     */
    'chat_driver' => env('ASSIST_CHAT_DRIVER', 'hermes'),

    'hermes_bin' => env('HERMES_BIN', '/home/expressa/.local/bin/hermes'),
    'hermes_home' => env('HERMES_HOME', '/home/expressa/.hermes'),
    'chat_timeout' => (int) env('ASSIST_CHAT_TIMEOUT', 240),
    'chat_max_turns' => (int) env('ASSIST_CHAT_MAX_TURNS', 8),
    'chat_run_budget' => (int) env('ASSIST_CHAT_RUN_BUDGET', 180),
];
