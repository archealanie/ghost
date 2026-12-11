# Ghost

Your AI workforce: a PM, BA, Architect, Backend/Frontend devs, Reviewer, QA, Security, DevOps and Tech Writer, coordinated by Ghost (the AI manager), working on local project folders through the official Claude Code and Codex CLIs.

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
