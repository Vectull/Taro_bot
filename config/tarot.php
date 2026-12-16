<?php

return [
    'timezone' => 'Europe/Moscow',
    'provider' => env('TAROT_PROVIDER', 'ollama'),
    'ollama' => [
        'model' => env('OLLAMA_MODEL', 'qwen2.5:3b'),
        'timeout' => (int) env('OLLAMA_TIMEOUT', 30),
        'gpu_layers' => (int) env('OLLAMA_GPU_LAYERS', 18),
    ],
    'openai' => [
        'key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4.1-mini'),
        'user_limit' => (int) env('OPENAI_USER_DAILY_LIMIT', 5),
        'bot_limit' => (int) env('OPENAI_BOT_DAILY_LIMIT', 100),
        'timeout' => (int) env('OPENAI_TIMEOUT', 8),
        'max_tokens' => (int) env('OPENAI_MAX_OUTPUT_TOKENS', 300),
    ],
];
