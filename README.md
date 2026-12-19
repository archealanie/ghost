# Ghost

Your AI workforce: a PM, BA, Architect, Backend/Frontend devs, Reviewer, QA, Security, DevOps and Tech Writer, coordinated by Ghost (the AI manager), working on local project folders through the official Claude Code, Codex and Gemini CLIs (plus an optional text-only OpenAI API engine).

## Quick start

```bash
cp .env.example .env
# set HOST_UID/HOST_GID (id -u / id -g) and GHOST_PROJECTS_ROOT to the folder holding your projects
# optional: GHOST_PLAYGROUND_ROOT, a separate folder for test projects (shown next to it in the folder picker)
docker compose build
docker compose up -d
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate --seed
docker compose --profile dev up -d vite   # or: npm run build
```

Open http://localhost:8080.

## Log the CLIs in (once)

Open **Engines** in the sidebar and click **Sign in** on Claude and Codex. Ghost runs each CLI's own sign-in
(`claude auth login`, `codex login --device-auth`) in the `engine-auth` container and shows you its link and code:

- Claude: open the link, approve, paste the code the page shows back into Ghost.
- Codex: open the link and enter the one-time code shown in Ghost; the screen updates by itself.

Logins are stored on named Docker volumes (`claude-login`, `codex-login`), shared by `worker` and `engine-auth`.
From a terminal instead:

```bash
docker compose exec -it worker claude auth login
docker compose exec -it worker codex login --device-auth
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
2. **Send a request** (New request or the Organization box). Ghost picks the workflow (New project, Feature, Adjustment, Bugfix) or you do. You also pick the phases: Full cycle, Plan only, Just implement, Implement + review, Just review (current diff), Just test, or tick steps yourself; the last choice is remembered per project. Workflows are YAML in `resources/workflows/`; a project can override one in `.aiw/workflows/<name>.yaml`.
3. **Agents hand off through files** in `.aiw/runs/<id>/` (brief, stories, tech spec, review, test report, security, changelog) and project docs (`.aiw/adr/`, `architecture.md`). Code changes stay in your working tree. **Ghost never runs a git write**: no branches, commits, resets, stashes or pushes. It records the branch and HEAD when a run starts, diffs the working tree against that (or a ref you type), and agents run behind a git shim (`docker/worker/bin/git`, active when `GHOST_AGENT=1`) plus Claude's `--disallowedTools`. If HEAD or the branch moves anyway, the run pauses with a red guard event; Ghost never reverts.
4. **Loops and gates.** Review/test/security failures go back to the developer, at most 3 rounds, then Ghost asks you. Gates (plan, architecture, review findings) stop for your approval; a token budget pauses the run when reached. If you left the fix step out of the phases, findings go to the final card instead of looping.
   **Ready for you.** Every run ends with a card: diff stat, verdicts, findings, and suggested branch name, Conventional Commit message and PR title/body (from the Tech Writer, or one fast-tier call when docs was skipped). Edit, copy, run git yourself.
5. **Routing.** Tiers (deep, standard, fast) map to models per engine in `config/ghost.php`. Order: your override, story front matter, `.aiw/config.yaml`, then auto (agent tier, bumped on high complexity or a retry). The reviewer runs on another vendor than the author; rate-limited or over-budget engines fall back (Claude, Codex, Gemini).
6. **Controls.** Pause (after the current step), Stop, Send message (reaches the agent at its next step), Switch engine (restarts the step). Stop runs the CLI in its own process group and sends Ctrl+C, then SIGTERM, then SIGKILL (`GHOST_STOP_GRACE_SECONDS` apart), so test runners and dev servers end too; nothing further is dispatched. While a run is active the Organization box messages the agent; typing "stop…" asks to stop (the API answers 409), and a second request needs **Queue as new request**.
7. **Lessons.** The Tech Writer proposes up to 3; only the ones you approve on the Memory screen go into `.aiw/learnings.md`.
