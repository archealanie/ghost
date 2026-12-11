<?php

return [
    // Folders Ghost may onboard. A project path must sit under one of these.
    'projects_roots' => array_filter(explode(',', (string) env('GHOST_PROJECTS_ROOT_IN_CONTAINER', env('GHOST_PROJECTS_ROOT', '')))),

    'agent_timeout' => (int) env('GHOST_AGENT_TIMEOUT', 1800),

    'agent_queue' => env('GHOST_AGENT_QUEUE', 'agents'),

    'engines' => [
        'claude' => [
            'driver' => App\Engines\ClaudeEngine::class,
            'label' => 'Claude Code',
            'binary' => env('GHOST_CLAUDE_BIN', 'claude'),
            // Headless runs cannot answer permission prompts, so pick what agents may do up front.
            'permission_mode' => env('GHOST_CLAUDE_PERMISSION_MODE', 'acceptEdits'),
            'allowed_tools' => env('GHOST_CLAUDE_ALLOWED_TOOLS', 'Read,Edit,Write,Glob,Grep,Bash'),
            'model' => env('GHOST_CLAUDE_MODEL'),
        ],
        'codex' => [
            'driver' => App\Engines\CodexEngine::class,
            'label' => 'Codex',
            'binary' => env('GHOST_CODEX_BIN', 'codex'),
            // read-only | workspace-write | danger-full-access
            'sandbox' => env('GHOST_CODEX_SANDBOX', 'workspace-write'),
            'model' => env('GHOST_CODEX_MODEL'),
        ],
    ],

    // Every engine the UI lists. Gemini and OpenAI run on API keys and arrive in a later release.
    'catalog' => [
        'claude' => ['label' => 'Claude', 'auth' => 'CLI login', 'available' => true],
        'codex' => ['label' => 'Codex', 'auth' => 'ChatGPT login', 'available' => true],
        'gemini' => ['label' => 'Gemini', 'auth' => 'API key', 'available' => false, 'configured' => filled(env('GEMINI_API_KEY'))],
        'openai' => ['label' => 'OpenAI', 'auth' => 'API key', 'available' => false, 'configured' => filled(env('OPENAI_API_KEY'))],
    ],

    // Auto mode: which engine each step prefers. Manual mode uses the request's engine for every step.
    'routing' => [
        'analyze' => 'claude',
        'implement' => 'claude',
        'review' => 'codex',
        'test' => 'codex',
    ],
];
