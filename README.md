# Ghost

Your AI workforce: a PM, BA, Architect, Backend/Frontend devs, Reviewer, QA, Security, DevOps and Tech Writer, coordinated by Ghost (the AI manager), working on local project folders through the official Claude Code, Codex and Gemini CLIs (plus an optional text-only OpenAI API engine).

## Quick start

```bash
cp .env.example .env
# set HOST_UID/HOST_GID (id -u / id -g) and GHOST_PROJECTS_ROOT to the folder holding your projects
docker compose build
docker compose up -d
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate --seed
docker compose --profile dev up -d vite   # or: npm run build
```

Open http://localhost:8080.

## Log the CLIs in (once)

Logins are stored on named Docker volumes, inside the worker only.

```bash
docker compose exec -it worker claude      # follow the login prompt, then /exit
docker compose exec -it worker codex login
```

Ghost never reads or copies these tokens; it only runs the CLIs.

Gemini and OpenAI are optional and run on paid API keys: set `GEMINI_API_KEY` and/or `OPENAI_API_KEY` in `.env`. Check everything with:

```bash
docker compose exec worker php artisan ghost:health
```

## Try it with demo data

```bash
docker compose exec app php artisan db:seed --class=DemoSeeder
```

Creates three sample folders under `GHOST_PROJECTS_ROOT` and a feature run in progress, without calling any CLI.

## How a run works

1. **Onboard a folder** (Projects or Organization). Ghost scans it (greenfield or brownfield, stack, git), asks you to trust any `.claude/settings.json` / `.mcp.json`, offers `git init`, creates `.aiw/` and a managed pointer block in `CLAUDE.md`, `AGENTS.md` and `GEMINI.md`. Brownfield folders are indexed (`.aiw/index/`) and the Architect writes `project-context.md`, `architecture.md` and `standards.md` for you to check.
2. **Send a request** (New request or the Organization box). Ghost picks the workflow (New project, Feature, Adjustment, Bugfix) or you do. Workflows are YAML in `resources/workflows/`; a project can override one in `.aiw/workflows/<name>.yaml`.
3. **Agents hand off through files** in `.aiw/runs/<id>/` (brief, stories, tech spec, review, test report, security, changelog) and project docs (`.aiw/adr/`, `architecture.md`). Code changes are committed per step on an `aiw/<id>-<slug>` branch; your branch is never touched.
4. **Loops and gates.** Review/test/security failures go back to the developer, at most 3 rounds, then Ghost asks you. Gates (plan, architecture, review findings, final) stop for your approval; a token budget pauses the run when reached.
5. **Routing.** Tiers (deep, standard, fast) map to models per engine in `config/ghost.php`. Order: your override, story front matter, `.aiw/config.yaml`, then auto (agent tier, bumped on high complexity or a retry). The reviewer runs on another vendor than the author; rate-limited or over-budget engines fall back (Claude, Codex, Gemini).
6. **Controls.** Pause (after the current step), Stop (Ctrl+C to the CLI), Send message (reaches the agent at its next step), Switch engine (restarts the step).
7. **Lessons.** The Tech Writer proposes up to 3; only the ones you approve on the Memory screen go into `.aiw/learnings.md`.
