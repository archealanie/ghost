<?php

namespace App\Services;

use App\Models\Project;
use App\Models\WorkRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The markdown memory in a project's .aiw/ folder. Agents hand off through these files;
 * the folder opens as an Obsidian vault (front matter + [[links]]), .obsidian/ is ignored.
 */
class ProjectMemory
{
    public const CORE_FILES = ['project-context.md', 'architecture.md', 'standards.md', 'learnings.md'];

    private const POINTER_BEGIN = '<!-- ghost:begin (managed by Ghost, edits inside are replaced) -->';

    private const POINTER_END = '<!-- ghost:end -->';

    public function seed(Project $project, array $stack): void
    {
        foreach (['adr', 'runs', 'index'] as $dir) {
            File::ensureDirectoryExists($project->memoryPath($dir));
        }

        $stackList = implode("\n", array_map(fn ($s) => "- $s", $stack ?: ['unknown']));
        $files = [
            'README.md' => "# Ghost memory\n\nGhost's memory for **{$project->name}**. Agents read it before every task. Edit freely, or open this folder in Obsidian.\n\n- [[project-context]]: stack, conventions, do and don't\n- [[architecture]]: how the system is built\n- [[standards]]: coding standards\n- [[learnings]]: lessons you approved after past runs\n- `adr/`: architecture decision records\n- `runs/`: plans, stories, reviews and reports per run\n- `index/`: structure map and symbol index (generated)\n- `config.yaml`: optional routing policy per agent\n",
            'project-context.md' => $this->frontMatter('Project context', 'context')."# {$project->name}\n\n## Stack\n$stackList\n\n## Conventions\n- (Ghost's architect fills this in when it indexes the project; correct it here.)\n\n## Commands\n- Tests: \n- Lint: \n",
            'architecture.md' => $this->frontMatter('Architecture', 'architecture')."# Architecture\n\n(Written by the architect on onboarding or a new project.)\n",
            'standards.md' => $this->frontMatter('Standards', 'standards')."# Coding standards\n\n(Inferred from the code on onboarding. Edit to taste.)\n",
            'learnings.md' => $this->frontMatter('Learnings', 'learnings')."# Learnings\n\nApproved lessons from past runs. Agents must follow these.\n",
            'config.yaml' => "# Optional routing policy. Uncomment to pin an agent to an engine or tier.\n# agents:\n#   reviewer: { engine: codex, tier: deep }\n#   writer: { tier: fast }\n",
            '.gitignore' => ".obsidian/\n",
        ];

        foreach ($files as $file => $contents) {
            $target = $project->memoryPath($file);
            if (! File::exists($target)) {
                File::put($target, $contents);
            }
        }

        $this->writePointers($project);
        $this->hideFromGit($project);
    }

    /**
     * Keep .aiw/ out of the project's git status and commits, through .git/info/exclude: local to this
     * clone, so the project's own .gitignore is not touched. Runs when a project is onboarded and when
     * a run starts (you may have created the repo later). Files already committed stay tracked until
     * you run `git rm -r --cached .aiw`.
     *
     * A line about .aiw/ that is already there is left alone, also when it is commented out: that is
     * how you choose to commit the memory.
     */
    public function hideFromGit(Project $project): void
    {
        $git = rtrim($project->path, '/').'/.git';
        if (! File::isDirectory($git) || ! File::isDirectory($project->memoryPath())) {
            return;
        }

        // Gemini CLI refuses to open git-ignored files; this makes .aiw/ readable for it again
        // (resources/gemini/system-defaults.json tells it to load this file).
        $gemini = $project->memoryPath('.geminiignore');
        if (! File::exists($gemini)) {
            File::put($gemini, "# Written by Ghost: lets Gemini CLI read this folder although git ignores it.\n!/.aiw/\n");
        }

        $file = "$git/info/exclude";
        $current = File::exists($file) ? File::get($file) : '';
        if (preg_match('#^[ \t]*\#?[ \t]*/?\.aiw/?[ \t]*\r?$#m', $current)) {
            return;
        }
        File::ensureDirectoryExists(dirname($file));
        File::put($file, rtrim($current).($current !== '' ? "\n\n" : '')
            ."# Ghost keeps its project memory out of git. To commit it, put a # in front of the next line.\n/.aiw/\n");
    }

    /**
     * Keep a short managed block in CLAUDE.md, AGENTS.md and GEMINI.md that points every CLI at .aiw/.
     * Only the block between the markers is Ghost's; the rest of the file is never touched.
     */
    public function writePointers(Project $project): void
    {
        $block = self::POINTER_BEGIN."\n## Project memory (Ghost)\nBefore any task, read `.aiw/project-context.md`, `.aiw/standards.md` and `.aiw/learnings.md`. Architecture decisions are in `.aiw/adr/`. Follow approved learnings.\n".self::POINTER_END;

        foreach (['CLAUDE.md', 'AGENTS.md', 'GEMINI.md'] as $name) {
            $file = rtrim($project->path, '/')."/$name";
            $current = File::exists($file) ? File::get($file) : '';
            $pattern = '/'.preg_quote(self::POINTER_BEGIN, '/').'.*?'.preg_quote(self::POINTER_END, '/').'/s';
            $next = preg_match($pattern, $current)
                ? preg_replace($pattern, $block, $current)
                : rtrim($current).($current !== '' ? "\n\n" : '').$block."\n";
            if ($next !== $current) {
                File::put($file, $next);
            }
        }
    }

    /** Text an agent reads for one `reads:` key of a workflow step. */
    public function read(Project $project, string $key, int $limit = 8000): string
    {
        $file = match ($key) {
            'project-context', 'architecture', 'standards', 'learnings' => "$key.md",
            'structure' => 'index/structure.md',
            default => null,
        };

        if ($key === 'adr') {
            $adrs = collect(File::glob($project->memoryPath('adr/*.md')))->sort()->take(-5);

            return $adrs->map(fn ($f) => '### adr/'.basename($f)."\n".Str::limit(File::get($f), 3000))->implode("\n\n");
        }

        return $file && File::exists($project->memoryPath($file)) ? Str::limit(File::get($project->memoryPath($file)), $limit) : '';
    }

    public function readRunFile(WorkRequest $request, string $file): string
    {
        $path = $request->project->memoryPath($request->runDir().'/'.$file);

        return File::exists($path) ? File::get($path) : '';
    }

    /** Replace a story's text (after its author corrected it), keeping its front matter. */
    public function rewriteStory(WorkRequest $request, string $file, string $body): void
    {
        $path = $request->project->memoryPath($request->runDir().'/'.$file);
        $old = File::exists($path) ? File::get($path) : '';
        $front = preg_match('/\A---\R.*?\R---\R+/s', $old, $m) ? $m[0] : '';
        File::ensureDirectoryExists(dirname($path));
        File::put($path, $front.trim($body)."\n");
    }

    /** Write an artifact into .aiw/runs/<id>/; returns the path relative to the project. */
    public function writeRunFile(WorkRequest $request, string $file, string $title, string $body): string
    {
        $rel = $request->runDir().'/'.$file;
        $path = $request->project->memoryPath($rel);
        File::ensureDirectoryExists(dirname($path));
        File::put($path, $this->frontMatter($title, 'run-artifact', ['run' => $request->id])."# $title\n\n".trim($body)."\n");

        return '.aiw/'.$rel;
    }

    public function writeAdr(Project $project, string $body): string
    {
        $dir = $project->memoryPath('adr');
        File::ensureDirectoryExists($dir);
        $n = count(File::glob("$dir/*.md")) + 1;
        $title = preg_match('/^#\s+(.+)$/m', $body, $m) ? trim($m[1]) : 'Architecture decision';
        $title = preg_replace('/^ADR[\s\-:0-9]*/i', '', $title) ?: 'Architecture decision';
        $file = sprintf('%03d-%s.md', $n, Str::slug(Str::limit($title, 50, '')) ?: 'decision');
        File::put("$dir/$file", $this->frontMatter("ADR $n: $title", 'adr', ['status' => 'accepted'])."# ADR $n: $title\n\n".trim(preg_replace('/^#\s+.+$/m', '', $body, 1))."\n");

        return ".aiw/adr/$file";
    }

    public function writeCore(Project $project, string $file, string $body): string
    {
        if (! in_array($file, self::CORE_FILES, true)) {
            throw new InvalidArgumentException("Not a core memory file: $file");
        }
        $title = Str::of($file)->beforeLast('.md')->replace('-', ' ')->title();
        File::put($project->memoryPath($file), $this->frontMatter((string) $title, Str::beforeLast($file, '.md')).trim($body)."\n");

        return ".aiw/$file";
    }

    /**
     * Split "## Story N: title" sections into .aiw/runs/<id>/stories/NN-slug.md files.
     *
     * @return list<array{n: int, title: string, file: string, security: bool, engine: ?string, tier: ?string}>
     */
    public function splitStories(WorkRequest $request, string $markdown): array
    {
        preg_match_all('/^##\s*Story\s+(\d+)\s*[:.\-]\s*(.+)$/mi', $markdown, $heads, PREG_OFFSET_CAPTURE);
        $stories = [];
        foreach ($heads[0] as $i => [$heading, $offset]) {
            $end = $heads[0][$i + 1][1] ?? strlen($markdown);
            $body = trim(substr($markdown, $offset, $end - $offset));
            $n = (int) $heads[1][$i][0];
            $title = trim($heads[2][$i][0]);
            $file = sprintf('stories/%02d-%s.md', $n, Str::slug(Str::limit($title, 40, '')) ?: 'story');
            $security = (bool) preg_match('/security:\s*yes/i', $body);
            $engine = preg_match('/^engine:\s*(\w+)/mi', $body, $em) ? strtolower($em[1]) : null;
            $tier = preg_match('/^tier:\s*(deep|standard|fast)/mi', $body, $tm) ? strtolower($tm[1]) : null;

            $path = $request->project->memoryPath($request->runDir().'/'.$file);
            File::ensureDirectoryExists(dirname($path));
            File::put($path, $this->frontMatter("Story $n: $title", 'story', array_filter([
                'run' => $request->id, 'story' => $n, 'security' => $security ? 'yes' : 'no', 'engine' => $engine, 'tier' => $tier,
            ])).$body."\n");

            $stories[] = compact('n', 'title', 'file', 'security', 'engine', 'tier');
        }

        return $stories;
    }

    /**
     * Onboarding output has "# project-context.md", "# architecture.md", "# standards.md" sections.
     *
     * @return list<string> files written
     */
    public function writeOnboarding(Project $project, string $markdown): array
    {
        $written = [];
        foreach (['project-context.md', 'architecture.md', 'standards.md'] as $file) {
            $pattern = '/^#\s*'.preg_quote($file, '/').'\s*$(.*?)(?=^#\s*[\w\-]+\.md\s*$|\z)/ms';
            if (preg_match($pattern, $markdown, $m) && trim($m[1]) !== '') {
                $written[] = $this->writeCore($project, $file, trim($m[1]));
            }
        }

        return $written;
    }

    public function appendLearning(Project $project, string $text): void
    {
        $file = $project->memoryPath('learnings.md');
        if (! File::exists($file)) {
            File::put($file, $this->frontMatter('Learnings', 'learnings')."# Learnings\n");
        }
        File::append($file, '- '.trim(Str::of($text)->ltrim('-* '))."\n");
    }

    /** @return list<string> lesson bullets under a "## Lessons" heading, at most 3 */
    public function extractLessons(string $markdown): array
    {
        if (! preg_match('/^##\s*Lessons\s*$(.*?)(?=^##\s|\z)/msi', $markdown, $m)) {
            return [];
        }
        preg_match_all('/^\s*[-*]\s+(.+)$/m', $m[1], $bullets);

        return array_slice(array_values(array_filter(array_map('trim', $bullets[1]))), 0, 3);
    }

    public function recordRun(WorkRequest $request, string $summary): string
    {
        return $this->writeRunFile($request, 'summary.md', $request->title, "- Type: {$request->type->label()}\n- Status: {$request->status->value}\n- Branch: ".($request->start_branch ?: 'none')." (Ghost made no commits)\n- Finished: ".now(config('ghost.timezone'))->format('Y-m-d H:i:s P')."\n\n".$this->tokenReport($request)."## Request\n{$request->body}\n\n## Summary\n$summary");
    }

    /** Tokens per agent run and in total. Input includes the cached re-reads, which are also listed on their own. */
    private function tokenReport(WorkRequest $request): string
    {
        $runs = $request->runs()->orderBy('id')->get(['id', 'step', 'story', 'engine', 'model', 'status', 'tokens_in', 'tokens_cached', 'tokens_out']);
        if ($runs->isEmpty()) {
            return '';
        }

        $rows = $runs->map(fn ($r) => "| #{$r->id} | {$r->step} | ".($r->story ?: '-')." | {$r->engine}".($r->model ? " ({$r->model})" : '')." | {$r->status->value} | "
            .number_format((int) $r->tokens_in).' | '.number_format((int) $r->tokens_cached).' | '.number_format((int) $r->tokens_out).' |');

        return "## Tokens\nInput includes cached tokens.\n\n"
            ."| Run | Step | Story | Engine | Status | Input | Cached | Output |\n| --- | --- | --- | --- | --- | ---: | ---: | ---: |\n"
            .$rows->implode("\n")
            ."\n| **Total** | | | | | **".number_format((int) $runs->sum('tokens_in')).'** | **'.number_format((int) $runs->sum('tokens_cached')).'** | **'.number_format((int) $runs->sum('tokens_out'))."** |\n\n";
    }

    /**
     * Memory screen file tree.
     *
     * @return list<array{path: string, size: int, updated_at: string, group: string}>
     */
    public function files(Project $project): array
    {
        $root = $project->memoryPath();
        if (! File::isDirectory($root)) {
            return [];
        }

        return collect(File::allFiles($root, true))
            ->reject(fn ($f) => str_starts_with($f->getRelativePathname(), '.obsidian'))
            ->map(fn ($f) => [
                'path' => str_replace('\\', '/', $f->getRelativePathname()),
                'size' => $f->getSize(),
                'updated_at' => date(DATE_ATOM, $f->getMTime()),
                'group' => str_contains($f->getRelativePathname(), '/') ? Str::before($f->getRelativePathname(), '/') : 'core',
            ])
            ->sortBy('path')->values()->all();
    }

    /** Read one memory file; refuses anything outside .aiw/. */
    public function file(Project $project, string $relative): string
    {
        $root = realpath($project->memoryPath());
        $path = realpath($project->memoryPath($relative));
        if (! $root || ! $path || ! str_starts_with($path, $root.DIRECTORY_SEPARATOR) || ! is_file($path)) {
            throw new InvalidArgumentException('Not a memory file.');
        }

        return File::get($path);
    }

    /** Overwrite one existing memory file; refuses anything outside .aiw/ and the .obsidian folder. */
    public function put(Project $project, string $relative, string $content): void
    {
        if (str_contains($relative, '..') || str_starts_with($relative, '.obsidian')) {
            throw new InvalidArgumentException('Not a memory file.');
        }
        $this->file($project, $relative); // must exist inside .aiw/
        File::put($project->memoryPath($relative), $content);
    }

    private function frontMatter(string $title, string $type, array $extra = []): string
    {
        $lines = ['---', 'title: "'.str_replace('"', "'", $title).'"', "type: $type", 'updated: '.now(config('ghost.timezone'))->toDateString()];
        foreach ($extra as $k => $v) {
            $lines[] = "$k: $v";
        }

        return implode("\n", $lines)."\n---\n\n";
    }
}
