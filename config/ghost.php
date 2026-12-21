<?php

use App\Engines\ClaudeEngine;
use App\Engines\CodexEngine;
use App\Engines\GeminiEngine;
use App\Engines\OpenAIEngine;

return [
    // Time zone for every time Ghost shows you (UI, memory notes). Storage stays UTC.
    'timezone' => env('GHOST_TIMEZONE', 'Asia/Manila'),

    // Who the suggested commit command commits as. Empty = the name and email in your own git config.
    // Ghost never commits: this only goes into the command you copy.
    'commit_name' => (string) env('GHOST_COMMIT_NAME', ''),
    'commit_email' => (string) env('GHOST_COMMIT_EMAIL', ''),

    // Folders Ghost may onboard. A project path must sit under one of these.
    // Live updates bigger than this are shortened (Reverb refuses messages over its 10 KB default).
    'broadcast_max_bytes' => (int) env('GHOST_BROADCAST_MAX_BYTES', 8000),

    'projects_roots' => array_values(array_filter([
        ...explode(',', (string) env('GHOST_PROJECTS_ROOT_IN_CONTAINER', env('GHOST_PROJECTS_ROOT', ''))),
        // A separate folder for trying Ghost out, so test projects stay out of your real projects folder.
        (string) env('GHOST_PLAYGROUND_ROOT_IN_CONTAINER', env('GHOST_PLAYGROUND_ROOT', '')),
    ])),

    'agent_timeout' => (int) env('GHOST_AGENT_TIMEOUT', 1800),

    // Every agent CLI runs in ghost-jail (Linux Landlock): it can open only its project folder, the CLIs'
    // home (login, caches) and /tmp read-write, and system folders read-only. Other projects, Ghost's own
    // source and .env, and other processes (their environment, signals) are out of reach.
    'jail' => [
        'enabled' => (bool) env('GHOST_AGENT_JAIL', true),
        'binary' => env('GHOST_JAIL_BINARY', 'ghost-jail'),
        'read_write' => ['~', '/tmp', '/var/tmp', '/dev'],
        'read_only' => ['/usr', '/bin', '/sbin', '/lib', '/lib32', '/lib64', '/libx32', '/etc', '/opt', '/proc', '/sys', '/run',
            // Ghost's defaults for Gemini CLI (no secrets there).
            resource_path('gemini')],
    ],

    // DevOps may run Docker: the host's socket is mounted in the worker (docker-compose.yml), and only these
    // agents' edit steps get DOCKER_HOST for it. Docker access is root-equal on the host: ghost-bash-guard
    // refuses privileged containers, host mounts outside the project, prunes and Ghost's own containers
    // (Claude only; Codex and Gemini have no guard). Off, or no socket: agents give you the commands instead.
    'agent_docker' => [
        'enabled' => (bool) env('GHOST_AGENT_DOCKER', true),
        'socket' => env('GHOST_DOCKER_SOCKET', '/run/ghost/docker.sock'),
        'agents' => ['devops'],
    ],

    // Claude's shell commands go through ghost-bash-guard first: no root, no remote machines, no Docker,
    // no publishing, no downloads piped into a shell, no rm of the project, home or system.
    'bash_guard' => (bool) env('GHOST_BASH_GUARD', true),

    'agent_queue' => env('GHOST_AGENT_QUEUE', 'agents'),

    // CLI sign-ins and sign-in checks run here (the worker's engine-auth process), never behind an agent run.
    'auth_queue' => env('GHOST_AUTH_QUEUE', 'engine-auth'),

    // Failing checks climb a fixed ladder per story (WorkflowRunner::climb): retry one tier up, another
    // engine on deep, the Architect's diagnosis, another engine again, then pause and tell you. No skip.

    // Default approval gates for a new request. ask = stop for you, auto = continue.
    'gates' => ['plan' => true, 'architecture' => true, 'design' => true, 'environment' => true, 'review' => false, 'handoff' => true],

    // Host ports Ghost publishes. A project's Docker stack must use others (ProjectEnvironment).
    'reserved_ports' => [env('APP_PORT', 8080), env('REVERB_HOST_PORT', 8081), env('VITE_PORT', 5173), env('FORWARD_DB_PORT', 3307)],

    // Cached re-reads (prompt cache hits) count at this weight in budgets and cost: they are billed at about 10%.
    'cached_token_weight' => (float) env('GHOST_CACHED_TOKEN_WEIGHT', 0.1),

    // The first fix round continues the developer's own Claude session instead of starting cold. Only when it
    // pays off: same agent, engine and model (the prompt cache is per model), a conversation of at most
    // `max_context` tokens (it is re-read every turn), and the last round ended within `within_minutes`
    // (the cache lasts 1 hour on a subscription; use 4 with an API key, where it lasts 5 minutes).
    'resume' => [
        'enabled' => (bool) env('GHOST_RESUME_FIXES', true),
        'max_context' => (int) env('GHOST_RESUME_MAX_CONTEXT', 60000),
        'within_minutes' => (int) env('GHOST_RESUME_WITHIN_MINUTES', 50),
    ],

    // New projects: the most services (containers) a project's Docker Compose stack may have. Agents are told,
    // and Ghost sends an edit step back (twice at most) when the compose file has more. 0 = no limit.
    'max_containers' => (int) env('GHOST_MAX_CONTAINERS', 4),

    // The agents' skills, one folder each, used in every project (Agents > Skills).
    'skill_library' => env('GHOST_SKILL_LIBRARY', storage_path('app/skill-library')),

    'default_budget_tokens' => (int) env('GHOST_DEFAULT_BUDGET_TOKENS', 800000),

    // Build stories: each runs implement, review and test, so the PRD's stories are merged (same side,
    // in order) down to at most `max`. With the default budget, the run's budget grows by
    // `budget_per_story` per build story (a budget you type is kept).
    'stories' => [
        'max' => (int) env('GHOST_MAX_STORIES', 8),
        'budget_per_story' => (int) env('GHOST_BUDGET_PER_STORY', 500000),
    ],

    // Stop: Ctrl+C to the agent's process group, then SIGTERM, then SIGKILL, this many seconds apart.
    'stop_grace_seconds' => (float) env('GHOST_STOP_GRACE_SECONDS', 5),

    /*
     | Phase presets for the request composer. Each lists step ids; only those that exist in the
     | chosen workflow are used. null = every step (the full cycle).
     */
    'phase_presets' => [
        'full' => ['label' => 'Full cycle', 'steps' => null],
        // Small changes: build, then one combined check by QA (tests, build, a look at the diff).
        'quick' => ['label' => 'Quick fix', 'steps' => ['scaffold', 'implement', 'test', 'verify'], 'quick' => true],
        'plan' => ['label' => 'Plan only', 'steps' => ['spec', 'brief', 'architecture', 'plan', 'prd', 'reproduce']],
        'implement' => ['label' => 'Just implement', 'steps' => ['implement', 'scaffold']],
        'implement_review' => ['label' => 'Implement + review', 'steps' => ['implement', 'scaffold', 'review']],
        'review' => ['label' => 'Just review (current diff)', 'steps' => ['review']],
        'test' => ['label' => 'Just test', 'steps' => ['test', 'verify']],
    ],

    /*
     | Engines. Ghost runs each official CLI unmodified; each one owns its login.
     | `kind: agent` engines may touch the repo; `kind: chat` engines never do.
     */
    'engines' => [
        'claude' => [
            'driver' => ClaudeEngine::class,
            'label' => 'Claude',
            'product' => 'Claude Code CLI',
            'runs' => 'claude -p',
            'auth' => 'CLI login',
            'kind' => 'agent',
            'binary' => env('GHOST_CLAUDE_BIN', 'claude'),
            'edit_tools' => env('GHOST_CLAUDE_EDIT_TOOLS', 'Read,Edit,Write,MultiEdit,Glob,Grep,Bash'),
            // Read-only steps may look at git history but not change anything.
            'read_tools' => 'Read,Glob,Grep,Bash(git diff:*),Bash(git log:*),Bash(git show:*),Bash(git status:*)',
            // Let Claude Code load the project's own skills (.claude/skills/) when one fits the step.
            'cli_skills' => (bool) env('GHOST_CLAUDE_CLI_SKILLS', true),
            'enabled' => (bool) env('GHOST_CLAUDE_ENABLED', true),
        ],
        'codex' => [
            'driver' => CodexEngine::class,
            'label' => 'Codex',
            'product' => 'Codex CLI',
            'runs' => 'codex exec',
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
            'product' => 'Gemini CLI',
            'runs' => 'gemini -p',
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
            'product' => 'OpenAI API',
            'runs' => 'POST /v1/responses',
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
        // Reviewer: standard, moved to deep for COMPLEXITY: high, security-sensitive work or a second failed round (Router).
        'reviewer' => 'standard', 'qa' => 'standard', 'security' => 'deep', 'writer' => 'fast',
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
