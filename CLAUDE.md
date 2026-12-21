# Ghost

Ghost is a BMAD-style multi-agent dev tool. It drives the official agent CLIs (`claude -p`, `codex exec`) headless from a worker container; it never implements its own OAuth or touches CLI tokens.

## Stack
- Laravel 13 (PHP 8.3), Horizon (queues), Reverb (websockets), MySQL 8.4, Redis 7
- Vue 3 `<script setup>` + Pinia + Vue Router + Tailwind 4 via Vite
- Docker Compose, four containers: `app` (nginx, php-fpm, Horizon, Reverb, scheduler under supervisor), `worker` (holds the CLIs and Node; agent queue and sign-in queue under supervisor), `mysql`, `redis`
- Frontend build: `docker compose exec worker npm run build` (`-- --watch` while developing)

## Conventions
- Business logic in `app/Services`, engines in `app/Engines` (one class per CLI implementing `Engine`), workflows in `app/Workflows`.
- Controllers stay thin: Form Requests for validation, API Resources for output.
- Realtime: every agent step broadcasts on `projects.{id}` via Reverb.
- Per-project memory lives in the project's own `.aiw/` folder (markdown), run history in MySQL.
- Run artisan/composer inside the container: `docker compose exec app php artisan ...`.
- Tests: `docker compose exec app php artisan test` (SQLite in-memory).
