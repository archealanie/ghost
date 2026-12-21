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
docker compose exec worker npm install
docker compose exec worker npm run build   # add "-- --watch" to rebuild on every change
docker compose restart app worker
```

Ghost runs in four containers: `app` (nginx, php-fpm, Horizon, Reverb and the scheduler, kept running by supervisor), `worker` (the agent CLIs: one process for agent runs, one for sign-ins), `mysql` and `redis`.

Open http://localhost:8080.

## Log the CLIs in (once)

Open **Engines** in the sidebar and click **Sign in** on Claude and Codex. Ghost runs each CLI's own sign-in
(`claude auth login`, `codex login --device-auth`) in the `worker` container and shows you its link and code:

- Claude: open the link, approve, paste the code the page shows back into Ghost.
- Codex: open the link and enter the one-time code shown in Ghost; the screen updates by itself.

Logins are stored on named Docker volumes (`claude-login`, `codex-login`) of the `worker` container.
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

1. **Onboard a folder** (Projects or Organization). Ghost scans it (greenfield or brownfield, stack, git), asks you to trust any `.claude/settings.json` / `.mcp.json`, offers `git init`, creates `.aiw/` and a managed pointer block in `CLAUDE.md`, `AGENTS.md` and `GEMINI.md`. Ghost keeps `.aiw/` out of git through the local `.git/info/exclude` (your `.gitignore` is not touched); to commit the memory instead, comment that line out. If `.aiw/` was committed before, run `git rm -r --cached .aiw` once. Brownfield folders are indexed (`.aiw/index/`) and the Architect writes `project-context.md`, `architecture.md` and `standards.md` for you to check.
2. **Send a request** (New request or the Organization box). Ghost picks the workflow (New project, Feature, Adjustment, Bugfix) or you do. You also pick the phases: Full cycle, Plan only, Just implement, Implement + review, Just review (current diff), Just test, or tick steps yourself; the last choice is remembered per project. In a new project, Scaffold (DevOps) runs whenever Implement does, picked or not, and the Docker stack may have at most `GHOST_MAX_CONTAINERS` services (default 4): Ghost counts them after every build step and sends the step back, twice at most, when there are more. Workflows are YAML in `resources/workflows/`; a project can override one in `.aiw/workflows/<name>.yaml`.
3. **Agents hand off through files** in `.aiw/runs/<id>/` (brief, stories, tech spec, review, test report, security, changelog) and project docs (`.aiw/adr/`, `architecture.md`). Code changes stay in your working tree. **Ghost never runs a git write**: no branches, commits, resets, stashes or pushes. It records the branch and HEAD when a run starts, diffs the working tree against that (or a ref you type), and agents run behind a git shim (`docker/worker/bin/git`, active when `GHOST_AGENT=1`) plus Claude's `--disallowedTools`. If HEAD or the branch moves anyway, the run pauses with a red guard event; Ghost never reverts. Ghost also picks who builds, from the request's (or story's) own words: UI work goes to the Frontend Dev, server work to the Backend Dev, Docker/CI/deployment to DevOps, tests only to QA, documents only to the Tech Writer. Questions go to the agent whose field they are about, else the Architect. The rules are in `app/Services/AgentPicker.php`; a run option with one developer (Tuning) overrides them.
4. **Loops and gates.** Review/test/security failures go back to the developer, at most 3 rounds, then Ghost asks you. Gates (plan, architecture, review findings) stop for your approval; a token budget pauses the run when reached. If you left the fix step out of the phases, findings go to the final card instead of looping.
   **Ready for you.** Every run ends with a card: diff stat, verdicts, findings, and suggested branch name, Conventional Commit message and PR title/body (from the Tech Writer, or one fast-tier call when docs was skipped). Edit, copy, run git yourself. To commit under another name, set **Commit as** on the Settings page (or on the card); empty uses your own git config.
5. **Routing.** Tiers (deep, standard, fast) map to models per engine in `config/ghost.php`. Order: your override, story front matter, `.aiw/config.yaml`, then auto (agent tier, bumped on high complexity or a retry; QA's test step is never bumped). The first fix round continues the developer's Claude session when the model is the same and the session is small and recent (`ghost.resume` in `config/ghost.php`). The reviewer runs on another vendor than the author; rate-limited or over-budget engines fall back (Claude, Codex, Gemini).
6. **Controls.** Pause (after the current step), Stop, Send message (reaches the agent at its next step), Switch engine (restarts the step). Stop runs the CLI in its own process group and sends Ctrl+C, then SIGTERM, then SIGKILL (`GHOST_STOP_GRACE_SECONDS` apart), so test runners and dev servers end too; nothing further is dispatched. While a run is active the Organization box messages the agent; typing "stop…" asks to stop (the API answers 409), and a second request needs **Queue as new request**.
7. **Local environment.** Say "set up local environment" (or pick Local environment). DevOps builds and starts the project's Docker stack, installs dependencies, runs migrations and seeders, checks the app answers, then writes a report; Ghost connects to the project's database when it can. DevOps reaches Docker through the host socket, mounted in the worker at `/run/ghost/docker.sock` (set `DOCKER_GID` to the socket's group: `stat -c %g /var/run/docker.sock`). Only DevOps' edit steps get `DOCKER_HOST`; ghost-bash-guard refuses privileged containers, mounts outside the project, prunes, `down -v` and Ghost's own containers. Docker access is root-equal on your machine, and Codex and Gemini have no guard: turn it off with `GHOST_AGENT_DOCKER=false`.
8. **Report.** When a run you watched ends, Live activity opens full screen with the report (the summary, the answer, or the setup report) next to the last agent's activity. The Full screen button opens it any time.
9. **Lessons.** The Tech Writer proposes up to 3; only the ones you approve on the Memory screen go into `.aiw/learnings.md`.
