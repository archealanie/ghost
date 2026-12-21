<?php

namespace App\Services;

use App\Enums\RequestType;
use App\Models\WorkRequest;

/**
 * Which agent fits a request, from its own words (deterministic, no tokens spent):
 * who does a "developer" step, who answers a question, and whether security should look at it.
 */
class AgentPicker
{
    /** Words that mean UI work, whatever else the text says. */
    private const UI = '/\b(ui|ux|gui|vue|react|s?css|html|tailwind|front-?end|components?|(web)?pages?|buttons?|layouts?|styles?|styling|restyle|modals?|dialogs?|popups?|forms?|screens?'
        .'|themes?|theming|colou?rs?|palettes?|fonts?|typography|icons?|logos?|favicon|emojis?|dropdowns?|menus?|nav ?bars?|side ?bars?|footers?|tooltips?|toasts?|tabs?|animations?|responsive'
        .'|(dark|light|design) ?modes?|outlines?|borders?|hover|spacing|paddings?|redesign|look and feel)\b/i';

    /** Words that mean UI work only when nothing points at the server ("background" colour or background job). */
    private const UI_MAYBE = '/\b(designs?|back ?grounds?|headers?|images?|pictures?|inputs?|labels?|cards?|visuals?|mobile|prettier|beautiful|nicer)\b/i';

    /** Words that mean server work, unless the text is also clearly about UI. */
    private const SERVER = '/\b(apis?|endpoints?|back-?end|databases?|db|sql|migrations?|quer(y|ies)|queues?|jobs?|cron|seeders?|controllers?|middleware|webhooks?|servers?)\b/i';

    /** Tools that only ever mean infrastructure. */
    private const INFRA = '/\b(docker(file|ize|ise)?|docker-?compose|compose\.ya?ml|kubernetes|k8s|helm|nginx|terraform|ansible|dev-?ops|ci ?\/ ?cd|github actions?|gitlab[- ]ci'
        // A port or address someone else holds: the stack's setup, not the app's code.
        .'|eaddrinuse|address (is )?already in use|ports?\b[\w\s:]{0,20}\b(is |are )?(already )?(in use|used|allocated|taken|busy|occupied|conflicts?))\b/i';

    /** Infrastructure, unless the text is also clearly about UI ("a deploy button"). */
    private const INFRA_MAYBE = '/\b(deploy(s|ing|ments?)?|hosting|ssl|https certificates?|(hot|live) reload(ing)?|ci pipelines?|containers?)\b/i';

    private const POLITE = '(?:please\s+|pls\s+|can you\s+|could you\s+|i want (?:you )?to\s+|i need (?:you )?to\s+)?';

    /** The request starts by asking for documents: "Update the README", "write API documentation". */
    private const DOCS = '/^\s*'.self::POLITE.'(?:write|update|add|create|improve|fix|rewrite|generate|complete)\s+(?:(?:the|a|an|our|some|more|missing|api|project|user|developer|setup|install(?:ation)?)\s+)*(?:readme(?:\.md)?|documentation|docs|changelog|release notes|user guide)\b(?!\s+(?:pages?|sites?|links?|buttons?|tabs?|menus?|screens?|sections?)\b)/i';

    /** The request starts by asking for tests or a check: "Add tests for the cart", "test the app". */
    private const TESTS = '/^\s*'.self::POLITE.'(?:(?:write|add|create|improve|increase|run)\s+(?:(?:the|a|all|our|some|more|missing|unit|feature|e2e|end-to-end|integration|regression|automated|browser|api|ui|frontend|backend)\s+)*(?:tests?|test cases?|(?:test )?coverage)\b|test\s+(?:the|this|my|if|that|everything|all)\b)/i';

    /** "… and add a page": more than documents or tests is asked. */
    private const MORE = '/(?:\band\b|\bthen\b|[,.;]|\n)\s*(?:then\s+|also\s+|please\s+)*(?:add|create|build|make|implement|change|remove|delete|rename|refactor|redesign|replace|fix|move)\b/i';

    private const SECURITY = '/\b(security|secure|vulnerabilit(y|ies)|owasp|xss|csrf|(sql )?injections?|secrets? (leak|scan)|pentest|exploits?)\b/i';

    /** Work that touches sign-in, rights, uploads, money or private data. */
    private const SENSITIVE = '/\b(log ?in|sign ?(in|up)|auth\w*|passwords?|permissions?|roles?|access control|tokens?|api keys?|secrets?|sessions?|uploads?|payments?|checkout|personal data|encrypt\w*|admin)\b/i';

    /**
     * Who does a "developer" step: for one story, or for the whole request (no story title).
     * The story's own words count first, then the request's; when neither says, a project with
     * only a UI goes to the Frontend Dev.
     *
     * $only: the one developer a run option names. It decides between the Backend and Frontend Dev only:
     * work that belongs to DevOps, QA or the Tech Writer still goes to them.
     */
    public static function builder(WorkRequest $request, string $story = '', ?string $only = null): string
    {
        $picked = self::pick($request, $story);

        return $only !== null && in_array($picked, StoryPlanner::DEVELOPERS, true) ? $only : $picked;
    }

    private static function pick(WorkRequest $request, string $story): string
    {
        $new = $request->type === RequestType::NewProject;
        $title = (string) $request->title;
        $body = (string) $request->body;
        if ($story !== '') {
            // The request's tools say nothing about one story: "an app with Docker" is not all DevOps work.
            return self::specialist($story) ?? self::side($story) ?? self::side($title) ?? self::bySides($request);
        }

        // The title is the start of the body, cut off: only the body says whether more is asked.
        $specialist = $new ? null : self::specialist($body !== '' ? $body : $title, $title);
        if ($specialist === 'qa' && $request->type === RequestType::Bugfix) {
            $specialist = null; // "Test the app, I get an error": QA proves the bug, a developer fixes it
        }

        return $specialist
            ?? self::side($title)
            ?? self::side($body)
            ?? self::bySides($request);
    }

    /** Who answers a question: the agent whose field it is about, else the Architect, who knows the whole project. */
    public static function answerer(string $text): string
    {
        return match (true) {
            self::has(self::SECURITY, $text) => 'security',
            self::infra($text) => 'devops',
            self::has('/\b(tests?|testing|coverage|qa)\b/i', $text) => 'qa',
            self::has(self::UI, $text) => 'frontend',
            default => 'architect',
        };
    }

    /** For runs without a plan step, which is what normally says whether security must check the change. */
    public static function sensitive(string $text): bool
    {
        return self::has(self::SECURITY, $text) || self::has(self::SENSITIVE, $text);
    }

    /** Which developer a text is about, or null when it does not say. */
    public static function side(string $text): ?string
    {
        return match (true) {
            self::has(self::UI, $text) => 'frontend',
            self::has(self::SERVER, $text) => 'backend',
            self::has(self::UI_MAYBE, $text) => 'frontend',
            default => null,
        };
    }

    /** DevOps, QA or the Tech Writer when the work is only theirs. $about: the part that says what the work is about. */
    private static function specialist(string $text, ?string $about = null): ?string
    {
        $more = self::has(self::MORE, $text);

        return match (true) {
            ! $more && self::has(self::DOCS, $text) => 'writer',
            ! $more && self::has(self::TESTS, $text) => 'qa',
            self::infra($about ?? $text) => 'devops',
            // Long requests: the title can be too short to say it.
            $about !== null && self::side($about) === null && self::infra($text) => 'devops',
            default => null,
        };
    }

    private static function infra(string $text): bool
    {
        return self::has(self::INFRA, $text) || (self::has(self::INFRA_MAYBE, $text) && ! self::has(self::UI, $text));
    }

    /** Nothing in the words: a project that only has a UI goes to the Frontend Dev. */
    private static function bySides(WorkRequest $request): string
    {
        // A new project has no server side yet, which says nothing about the one it will get.
        return $request->type !== RequestType::NewProject && self::onlyUi((string) $request->project?->path) ? 'frontend' : 'backend';
    }

    private static function has(string $pattern, string $text): bool
    {
        return preg_match($pattern, $text) === 1;
    }

    /** True when the folder holds a browser app and nothing that runs on a server. */
    public static function onlyUi(string $path): bool
    {
        if ($path === '' || ! is_dir($path)) {
            return false;
        }
        $ui = false;
        $folders = array_filter(glob("$path/*", GLOB_ONLYDIR) ?: [], fn ($d) => ! in_array(basename($d), ['node_modules', 'vendor', 'dist', 'build', 'public', 'tests'], true));
        foreach ([$path, ...$folders] as $dir) {
            if (in_array(basename($dir), ['backend', 'server', 'api'], true) && $dir !== $path) {
                return false;
            }
            foreach (['composer.json', 'artisan', 'requirements.txt', 'pyproject.toml', 'manage.py', 'go.mod', 'Gemfile', 'Cargo.toml', 'pom.xml', 'build.gradle'] as $file) {
                if (is_file("$dir/$file")) {
                    return false;
                }
            }
            $package = is_file("$dir/package.json") ? json_decode((string) file_get_contents("$dir/package.json"), true) : null;
            $deps = array_keys(array_merge((array) ($package['dependencies'] ?? []), (array) ($package['devDependencies'] ?? [])));
            if (array_intersect($deps, ['express', 'fastify', 'koa', 'hono', '@nestjs/core', 'next', 'nuxt', '@remix-run/node', '@sveltejs/kit', 'prisma', '@prisma/client', 'pg', 'mysql2', 'mongoose', 'sequelize', 'knex'])) {
                return false;
            }
            $ui = $ui || array_intersect($deps, ['vue', 'react', 'svelte', 'preact', 'solid-js', '@angular/core']) || is_file("$dir/index.html");
        }

        return $ui;
    }
}
