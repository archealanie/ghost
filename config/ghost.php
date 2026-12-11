<?php

use App\Engines\ClaudeEngine;
use App\Engines\CodexEngine;
use App\Engines\GeminiEngine;
use App\Engines\OpenAIEngine;

return [
    // Folders Ghost may onboard. A project path must sit under one of these.
    'projects_roots' => array_filter(explode(',', (string) env('GHOST_PROJECTS_ROOT_IN_CONTAINER', env('GHOST_PROJECTS_ROOT', '')))),

    'agent_timeout' => (int) env('GHOST_AGENT_TIMEOUT', 1800),

    'agent_queue' => env('GHOST_AGENT_QUEUE', 'agents'),

    // Fix loops per story before Ghost stops and asks you (plan: at most 3).
    'max_fix_rounds' => (int) env('GHOST_MAX_FIX_ROUNDS', 3),

    // Default approval gates for a new request. ask = stop for you, auto = continue.
    'gates' => ['plan' => true, 'architecture' => true, 'review' => false, 'merge' => true],

    'default_budget_tokens' => (int) env('GHOST_DEFAULT_BUDGET_TOKENS', 800000),

    /*
     | Engines. Ghost runs each official CLI unmodified; each one owns its login.
     | `kind: agent` engines may touch the repo; `kind: chat` engines never do.
     */
    'engines' => [
        'claude' => [
            'driver' => ClaudeEngine::class,
            'label' => 'Claude',
            'auth' => 'CLI login',
            'kind' => 'agent',
            'binary' => env('GHOST_CLAUDE_BIN', 'claude'),
            'edit_tools' => env('GHOST_CLAUDE_EDIT_TOOLS', 'Read,Edit,Write,MultiEdit,Glob,Grep,Bash'),
            // Read-only steps may look at git history but not change anything.
            'read_tools' => 'Read,Glob,Grep,Bash(git diff:*),Bash(git log:*),Bash(git show:*),Bash(git status:*)',
            'enabled' => (bool) env('GHOST_CLAUDE_ENABLED', true),
        ],
        'codex' => [
            'driver' => CodexEngine::class,
            'label' => 'Codex',
            'auth' => 'ChatGPT login',
            'kind' => 'agent',
            'binary' => env('GHOST_CODEX_BIN', 'codex'),
            // read-only | workspace-write | danger-full-access (Docker may need the last one for edits)
            'edit_sandbox' => env('GHOST_CODEX_EDIT_SANDBOX', 'workspace-write'),
            'enabled' => (bool) env('GHOST_CODEX_ENABLED', true),
        ],
        'gemini' => [
            'driver' => GeminiEngine::class,
            'label' => 'Gemini',
            'auth' => 'API key',
            'kind' => 'agent',
            'binary' => env('GHOST_GEMINI_BIN', 'gemini'),
            'enabled' => filled(env('GEMINI_API_KEY')) || filled(env('GOOGLE_CLOUD_PROJECT')),
            'edit_approval_mode' => env('GHOST_GEMINI_EDIT_APPROVAL_MODE', 'auto_edit'),
            'monthly_budget_usd' => (float) env('GHOST_GEMINI_BUDGET_USD', 20),
            // USD per million tokens, for budget caps. Check current pricing and override in .env.
            'price_per_mtok' => ['in' => (float) env('GHOST_GEMINI_PRICE_IN', 1.25), 'out' => (float) env('GHOST_GEMINI_PRICE_OUT', 10)],
        ],
        'openai' => [
            'driver' => OpenAIEngine::class,
            'label' => 'OpenAI',
            'auth' => 'API key',
            'kind' => 'chat',
            'api_key' => env('OPENAI_API_KEY'),
            'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
            'enabled' => filled(env('OPENAI_API_KEY')),
            'monthly_budget_usd' => (float) env('GHOST_OPENAI_BUDGET_USD', 20),
            'price_per_mtok' => ['in' => (float) env('GHOST_OPENAI_PRICE_IN', 1.25), 'out' => (float) env('GHOST_OPENAI_PRICE_OUT', 10)],
        ],
    ],

    // Tiers, not model names: a model release is a config change.
    'tiers' => [
        'deep' => [
            'claude' => ['model' => env('GHOST_CLAUDE_DEEP', 'opus')],
            'codex' => ['model' => env('GHOST_CODEX_DEEP'), 'effort' => 'high'],
            'gemini' => ['model' => env('GHOST_GEMINI_DEEP', 'pro')],
            'openai' => ['model' => env('GHOST_OPENAI_DEEP', 'gpt-5')],
        ],
        'standard' => [
            'claude' => ['model' => env('GHOST_CLAUDE_STANDARD', 'sonnet')],
            'codex' => ['model' => env('GHOST_CODEX_STANDARD'), 'effort' => 'medium'],
            'gemini' => ['model' => env('GHOST_GEMINI_STANDARD', 'pro')],
            'openai' => null, // chat engines don't write code
        ],
        'fast' => [
            'claude' => ['model' => env('GHOST_CLAUDE_FAST', 'haiku')],
            'codex' => ['model' => env('GHOST_CODEX_FAST'), 'effort' => 'low'],
            'gemini' => ['model' => env('GHOST_GEMINI_FAST', 'flash')],
            'openai' => ['model' => env('GHOST_OPENAI_FAST', 'gpt-5-mini')],
        ],
    ],

    // Default tier per agent when the agent row has none.
    'agent_tiers' => [
        'pm' => 'standard', 'ba' => 'standard', 'architect' => 'deep',
        'backend' => 'standard', 'frontend' => 'standard', 'devops' => 'standard',
        'reviewer' => 'deep', 'qa' => 'standard', 'security' => 'deep', 'writer' => 'fast',
    ],

    // Default engine per agent ("Auto" on the Agents screen). The reviewer still switches vendor when needed.
    'agent_engines' => [
        'pm' => 'claude', 'ba' => 'claude', 'architect' => 'claude',
        'backend' => 'claude', 'frontend' => 'claude', 'devops' => 'codex',
        'reviewer' => 'codex', 'qa' => 'codex', 'security' => 'claude', 'writer' => 'claude',
    ],

    // Fallback when an engine is rate-limited or unhealthy (plan default: Claude, Codex, Gemini).
    'fallback_order' => ['claude', 'codex', 'gemini'],
];
