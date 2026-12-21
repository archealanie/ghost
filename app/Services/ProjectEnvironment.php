<?php

namespace App\Services;

use App\Models\Project;
use Carbon\Carbon;
use Dotenv\Dotenv;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PDO;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * The project's own Docker stack and database (not Ghost's).
 *
 * Ghost never runs Docker: after DevOps scaffolds, it asks you to start the stack and confirm the
 * database connection, checks it can reach that database, and saves it on the project. Agents then
 * get DB_HOST and DB_PORT pointing at it, so a project .env that says DB_HOST=mysql can never reach
 * Ghost's own MySQL from inside the worker.
 */
class ProjectEnvironment
{
    public const DRIVERS = ['mysql', 'mariadb', 'pgsql', 'sqlite', 'none'];

    /** Drivers with no server to connect to ('none' = app only: you give QA the app port, no database). */
    public const SERVERLESS = ['sqlite', 'none'];

    private const COMPOSE_FILES = ['compose.yaml', 'compose.yml', 'docker-compose.yml', 'docker-compose.yaml'];

    private const DEFAULT_PORTS = ['mysql' => 3306, 'mariadb' => 3306, 'pgsql' => 5432];

    /** Host the worker reaches your machine's published ports on. */
    public const HOST = 'host.docker.internal';

    /** Host ports Ghost already uses; the project must publish on others. */
    public static function reservedPorts(): array
    {
        return array_values(array_unique(array_map('intval', array_filter(config('ghost.reserved_ports', [])))));
    }

    /**
     * What the "Set up environment" card shows: commands to run and the connection, prefilled from
     * the project's .env and compose file. Best effort: you can edit every field.
     */
    public function suggest(Project $project, string $devNotes = ''): array
    {
        $vars = $this->dotenv($project);
        $compose = $this->composeFile($project);
        $services = $compose ? ($this->yaml($project->path.'/'.$compose)['services'] ?? []) : [];

        $driver = strtolower($vars['DB_CONNECTION'] ?? '');
        $driver = in_array($driver, self::DRIVERS, true) ? $driver : ($this->guessDriver($services) ?? 'mysql');
        [$service, $published] = $this->dbService($services, $vars, $driver);
        $appPort = $this->appPort($services, $vars, $service);

        $commands = $this->commandsFrom($devNotes);
        if ($commands === null) {
            // --build: a plain `up` keeps serving the old image after a code change (a stale build).
            $lines = ['cd '.$project->path, 'docker compose up -d --build'];
            if (isset($services['app']) && is_file($this->laravelRoot($project).'/artisan')) {
                $lines[] = 'docker compose exec app php artisan migrate';
            }
            $commands = implode("\n", $lines);
        }

        return [
            'compose' => $compose,
            'commands' => $commands,
            'db_service' => $service,
            'published' => $published !== null,
            'reserved_ports' => self::reservedPorts(),
            'connection' => [
                'driver' => $driver,
                'host' => $driver === 'sqlite' ? '' : self::HOST,
                'port' => $driver === 'sqlite' ? null : ($published ?? self::DEFAULT_PORTS[$driver] ?? null),
                'database' => $vars['DB_DATABASE'] ?? '',
                'username' => $vars['DB_USERNAME'] ?? '',
                'password' => $vars['DB_PASSWORD'] ?? '',
                'app_port' => $appPort,
            ],
        ];
    }

    /**
     * Try the connection. Refuses Ghost's own database server, whatever host name leads there.
     *
     * @return array{ok: bool, message: string}
     */
    public function check(array $c): array
    {
        $app = (int) ($c['app_port'] ?? 0);
        if ($app && in_array($app, self::reservedPorts(), true)) {
            return ['ok' => false, 'message' => "Port $app belongs to Ghost. Your app must be published on another port."];
        }
        $db = $this->checkDatabase($c);
        if (! $db['ok'] || ! $app) {
            return $db;
        }

        // The app port is a help for QA, not a requirement: report it, never fail on it.
        $answers = @fsockopen(self::ipv4(self::HOST), $app, $errno, $errstr, 2);
        if ($answers) {
            fclose($answers);
        }

        return ['ok' => true, 'message' => $db['message'].($answers ? " The app answers on port $app." : " Nothing answers on app port $app yet (is the web container up?).")];
    }

    /** @return array{ok: bool, message: string} */
    private function checkDatabase(array $c): array
    {
        $driver = $c['driver'] ?? 'mysql';
        if ($driver === 'none') {
            return ['ok' => true, 'message' => 'No database: app only.'];
        }
        if ($driver === 'sqlite') {
            return ['ok' => true, 'message' => 'SQLite needs no server.'];
        }

        $host = trim((string) ($c['host'] ?? ''));
        $port = (int) ($c['port'] ?? 0);
        if ($host === '' || $port < 1) {
            return ['ok' => false, 'message' => 'Enter the host and the port your project publishes its database on.'];
        }
        if (in_array(strtolower($host), $this->ghostHosts(), true)) {
            return ['ok' => false, 'message' => "\"$host\" is Ghost's own service. Use ".self::HOST.' and the port your project publishes.'];
        }
        if ($host === self::HOST && in_array($port, self::reservedPorts(), true)) {
            return ['ok' => false, 'message' => "Port $port belongs to Ghost. Publish your project's database on another port."];
        }

        try {
            $pdo = $this->connect($c);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Could not connect: '.$this->reason($e)];
        }

        if ($this->isGhostServer($pdo, $driver)) {
            return ['ok' => false, 'message' => "That is Ghost's own database server. Point it at your project's database."];
        }

        return ['ok' => true, 'message' => "Connected to {$c['database']} on $host:$port."];
    }

    /**
     * Saved on the project after a passing check. The password is stored encrypted. An empty
     * password keeps the saved one (the dashboard never receives it, so it cannot send it back).
     */
    public function save(Project $project, array $c): void
    {
        if (($c['password'] ?? '') === '' && ($saved = $project->environment) && ($saved['username'] ?? null) === ($c['username'] ?? null)) {
            $c['password'] = $saved['password'] ?? null;
        }
        $project->forceFill(['environment' => [
            'driver' => $c['driver'],
            'host' => $c['host'] ?? null,
            'port' => isset($c['port']) ? (int) $c['port'] : null,
            'database' => $c['database'] ?? null,
            'username' => $c['username'] ?? null,
            'password' => $c['password'] ?? null,
            'app_port' => isset($c['app_port']) ? (int) $c['app_port'] : null,
            'checked_at' => now()->toIso8601String(),
        ]])->save();
    }

    /** What the dashboard may show: never the password. */
    public static function summary(?array $env): ?array
    {
        if (! $env) {
            return null;
        }
        unset($env['password']);

        return $env;
    }

    /**
     * Variables for agent processes: only where the database is. Tests keep their own settings
     * (phpunit.xml / .env.testing set DB_CONNECTION), so they do not switch to this database.
     */
    public function agentEnv(Project $project): array
    {
        $env = $project->environment;
        if (! $env || in_array($env['driver'] ?? null, self::SERVERLESS, true) || empty($env['host'])) {
            return [];
        }

        return ['DB_HOST' => self::ipv4((string) $env['host']), 'DB_PORT' => (string) $env['port']];
    }

    /**
     * Is the app you open older than the code? The web server's Last-Modified (its build time)
     * against the newest changed source file. Null when Ghost cannot tell (no app port, app not
     * answering, no build time, not a git repo).
     *
     * @return array{stale: bool, built_at: string, changed_at: ?string, files: list<string>, url: string, command: string}|null
     */
    public function freshness(Project $project): ?array
    {
        $port = $project->environment['app_port'] ?? null;
        if (! $port) {
            return null;
        }
        try {
            $modified = Http::timeout(3)->head('http://'.self::ipv4(self::HOST).":$port/")->header('Last-Modified');
        } catch (Throwable) {
            return null;
        }
        if (! $modified || ! ($built = strtotime($modified))) {
            return null; // a dev server (live reload) sends no build time: nothing to rebuild
        }

        $newer = [];
        $latest = null;
        foreach (app(GitService::class)->changedFiles($project->path) as $file) {
            if (preg_match('#(^|/)(\.aiw|node_modules|vendor|tests?|__tests__)/|\.(md|spec\.[jt]s|test\.[jt]s)$#', $file) || ! is_file("$project->path/$file")) {
                continue; // notes, docs and tests do not change what the app serves
            }
            $mtime = filemtime("$project->path/$file");
            $latest = max($latest ?? 0, $mtime);
            if ($mtime > $built + 2) {
                $newer[$file] = $mtime;
            }
        }
        arsort($newer);

        return [
            'stale' => $newer !== [],
            'built_at' => date(DATE_ATOM, $built),
            'changed_at' => $latest ? date(DATE_ATOM, $latest) : null,
            'files' => array_slice(array_keys($newer), 0, 6),
            'count' => count($newer),
            'url' => "http://localhost:$port",
            'command' => "cd {$project->path}\ndocker compose up -d --build",
        ];
    }

    /** One paragraph for run summaries and prompts when the app is older than the code. */
    public function staleNote(Project $project): string
    {
        $f = $this->freshness($project);
        if (! ($f['stale'] ?? false)) {
            return '';
        }
        $at = fn (string $iso) => Carbon::parse($iso)->timezone(config('ghost.timezone'))->format('H:i');

        return "## Your app is out of date\nThe app at {$f['url']} was built at {$at($f['built_at'])}; {$f['count']} changed file(s) came after it "
            .'('.implode(', ', $f['files']).'). It will not show these changes until it is rebuilt:'
            ."\n```\n{$f['command']}\n```\nOr keep `docker compose watch` running in a terminal, and it rebuilds by itself after every change.";
    }

    /** Tells agents about the running stack. Empty until you connected it. */
    public function promptSection(Project $project): string
    {
        $env = $project->environment;
        if (! $env) {
            return '';
        }
        $lines = ['## Project environment'];
        if (($env['driver'] ?? null) === 'sqlite') {
            $lines[] = 'The project uses SQLite. No database server to start.';
        } elseif (($env['driver'] ?? null) !== 'none') {
            $lines[] = "The user started the project's Docker stack. Its {$env['driver']} database is reachable from you at "
                ."{$env['host']}:{$env['port']} (database `{$env['database']}`, user `{$env['username']}`). DB_HOST and DB_PORT are set to it, "
                .'so commands that read .env (e.g. `php artisan migrate`) use it. The test suite keeps its own database settings. '
                .'Never run migrate:fresh, db:wipe or anything else that drops data on it unless the story asks for it.';
        }
        if (($stale = $this->staleNote($project)) !== '') {
            $lines[] = 'Right now the running app is OUT OF DATE: it was built before the latest code changes, so the user does not see them yet. '
                .'If the user says a change is missing, this is the likely reason: tell them to rebuild.';
        }
        if (! empty($env['app_port'])) {
            $lines[] = "The running app is what the user opens at http://localhost:{$env['app_port']}. From you it is http://".self::ipv4(self::HOST).":{$env['app_port']}. "
                .'It runs from built images: a source change is not live there until the user rebuilds (e.g. `docker compose up -d --build`). '
                .'Use it to reproduce what the user sees and to check it serves the current code. Read-only requests are fine; do not change its data unless the task needs it.';
        }

        return implode("\n", $lines);
    }

    // Internals ---------------------------------------------------------------

    /**
     * host.docker.internal resolves to IPv6 first inside the containers, and that route is
     * unreachable here, so connect over its IPv4 address. Resolved at each use: it can change.
     */
    public static function ipv4(string $host): string
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $host;
        }
        $ip = gethostbyname($host);

        return $ip !== $host ? $ip : $host;
    }

    private function connect(array $c): PDO
    {
        $driver = $c['driver'] === 'mariadb' ? 'mysql' : $c['driver'];
        $host = self::ipv4($c['host']);
        $dsn = $driver === 'pgsql'
            ? "pgsql:host=$host;port={$c['port']};dbname={$c['database']};connect_timeout=5"
            : "mysql:host=$host;port={$c['port']};dbname={$c['database']}";

        return new PDO($dsn, (string) ($c['username'] ?? ''), (string) ($c['password'] ?? ''), [
            PDO::ATTR_TIMEOUT => 5,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    /** Same server as Ghost's connection, compared by server id (not by host name). */
    private function isGhostServer(PDO $pdo, string $driver): bool
    {
        if (! in_array($driver, ['mysql', 'mariadb'], true) || ! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return false;
        }
        try {
            $theirs = $pdo->query('SELECT @@server_uuid')->fetchColumn();
            $ours = DB::selectOne('SELECT @@server_uuid AS id')->id ?? null;

            return $theirs && $theirs === $ours;
        } catch (Throwable) {
            return false;
        }
    }

    /** Host names that lead to Ghost's own containers from the worker. */
    private function ghostHosts(): array
    {
        return array_values(array_filter(array_map('strtolower', [
            'mysql', 'redis', 'app', 'nginx', 'horizon', 'reverb', 'worker', 'scheduler', 'vite', 'engine-auth', 'localhost', '127.0.0.1', '::1',
            (string) config('database.connections.mysql.host'),
            (string) config('database.redis.default.host'),
        ])));
    }

    private function reason(Throwable $e): string
    {
        $m = $e->getMessage();
        if (preg_match('/Connection refused|could not connect|No route|unreachable|timed out|getaddrinfo|Name or service/i', $m)) {
            return 'nothing answered on that host and port. Is the stack running, and is the database port published?';
        }
        if (preg_match('/Access denied|password authentication failed/i', $m)) {
            return 'the username or password was refused.';
        }
        if (preg_match('/Unknown database|does not exist/i', $m)) {
            return 'that database does not exist yet.';
        }

        return mb_substr($m, 0, 300);
    }

    private function dotenv(Project $project): array
    {
        $vars = [];
        foreach ([$project->path, $this->laravelRoot($project)] as $dir) {
            foreach (['.env.example', '.env'] as $file) {
                if (is_readable("$dir/$file")) {
                    try {
                        $vars = [...$vars, ...Dotenv::parse((string) file_get_contents("$dir/$file"))];
                    } catch (Throwable) {
                        // unreadable .env: keep what we have
                    }
                }
            }
        }

        return $vars;
    }

    /** Laravel may live in the root or in backend/ (monorepo with frontend/). */
    private function laravelRoot(Project $project): string
    {
        foreach (['', '/backend', '/api', '/server'] as $sub) {
            if (is_file($project->path.$sub.'/artisan')) {
                return $project->path.$sub;
            }
        }

        return $project->path;
    }

    /** @return list<string> the services in the project's compose file (each is a container) */
    public function services(Project $project): array
    {
        $compose = $this->composeFile($project);

        return $compose ? array_map('strval', array_keys((array) ($this->yaml($project->path.'/'.$compose)['services'] ?? []))) : [];
    }

    private function composeFile(Project $project): ?string
    {
        foreach (self::COMPOSE_FILES as $file) {
            if (is_file($project->path.'/'.$file)) {
                return $file;
            }
        }

        return null;
    }

    private function yaml(string $file): array
    {
        try {
            $data = Yaml::parseFile($file);

            return is_array($data) ? $data : [];
        } catch (Throwable) {
            return [];
        }
    }

    private function guessDriver(array $services): ?string
    {
        foreach ($services as $s) {
            $image = strtolower((string) ($s['image'] ?? ''));
            foreach (['mariadb' => 'mariadb', 'mysql' => 'mysql', 'postgres' => 'pgsql'] as $needle => $driver) {
                if (str_contains($image, $needle)) {
                    return $driver;
                }
            }
        }

        return null;
    }

    /** @return array{0: ?string, 1: ?int} the database service and the host port it publishes */
    private function dbService(array $services, array $vars, string $driver): array
    {
        $inner = self::DEFAULT_PORTS[$driver] ?? null;
        $named = $vars['DB_HOST'] ?? null;
        $candidates = $named && isset($services[$named]) ? [$named => $services[$named]] : [];
        foreach ($services as $name => $s) {
            if (preg_match('/mysql|mariadb|postgres/i', (string) ($s['image'] ?? '').' '.$name)) {
                $candidates[$name] = $s;
            }
        }

        foreach ($candidates as $name => $s) {
            foreach ((array) ($s['ports'] ?? []) as $port) {
                $published = $this->publishedPort($port, $vars, $inner);
                if ($published !== null) {
                    return [$name, $published];
                }
            }
        }

        return [array_key_first($candidates), null];
    }

    /** The host port of the web service (published to 80, 8080, 8000, 3000 or 5173), not the database. */
    private function appPort(array $services, array $vars, ?string $dbService): ?int
    {
        foreach (['web', 'nginx', 'frontend', 'app', ...array_keys($services)] as $name) {
            if ($name === $dbService || ! isset($services[$name])) {
                continue;
            }
            foreach ([80, 8080, 8000, 3000, 5173] as $inner) {
                foreach ((array) ($services[$name]['ports'] ?? []) as $port) {
                    if (($published = $this->publishedPort($port, $vars, $inner)) !== null) {
                        return $published;
                    }
                }
            }
        }

        return null;
    }

    /** "127.0.0.1:${FORWARD_DB_PORT:-33061}:3306", "33061:3306" or the long syntax. */
    private function publishedPort(mixed $port, array $vars, ?int $inner): ?int
    {
        if (is_array($port)) {
            return (! $inner || (int) ($port['target'] ?? 0) === $inner) && isset($port['published'])
                ? (int) $this->interpolate((string) $port['published'], $vars) : null;
        }
        $parts = explode(':', $this->interpolate((string) $port, $vars));
        if (count($parts) < 2) {
            return null;
        }
        $target = (int) preg_replace('#/.*$#', '', array_pop($parts));
        $host = (int) array_pop($parts);

        return $host > 0 && (! $inner || $target === $inner) ? $host : null;
    }

    /** Compose reads the project's own .env, never Ghost's environment, so only $vars count. */
    private function interpolate(string $text, array $vars): string
    {
        return preg_replace_callback('/\$\{([A-Z0-9_]+)(?::?-([^}]*))?\}/i', fn ($m) => ($vars[$m[1]] ?? '') !== '' ? $vars[$m[1]] : ($m[2] ?? ''), $text);
    }

    /** The scaffold step's "## Start the environment" code block, when DevOps wrote one. */
    private function commandsFrom(string $notes): ?string
    {
        if (! preg_match('/^##\s*Start the environment\s*$(.*?)(?=^##\s|\z)/msi', $notes, $m)) {
            return null;
        }
        if (preg_match('/```[a-z]*\s*\n(.*?)```/s', $m[1], $code)) {
            return trim($code[1]) ?: null;
        }

        return trim($m[1]) ?: null;
    }
}
