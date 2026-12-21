<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Read-only git for runs. Ghost never branches, commits, pushes or resets: the user owns git.
 * The only write is init(), and only when you tick "git init" while onboarding a folder.
 * (ProjectMemory::hideFromGit adds .aiw/ to the local .git/info/exclude; that runs no git command.)
 */
class GitService
{
    public function isRepo(string $path): bool
    {
        return File::isDirectory("$path/.git");
    }

    /** Onboarding checkbox only (ProjectOnboarder, gitInit=true). Never called by a run. */
    public function init(string $path): bool
    {
        if ($this->isRepo($path)) {
            return true;
        }

        return $this->git($path, ['init', '-b', 'main'])['ok'];
    }

    public function currentBranch(string $path): ?string
    {
        $r = $this->git($path, ['rev-parse', '--abbrev-ref', 'HEAD']);

        return $r['ok'] && $r['out'] !== '' && $r['out'] !== 'HEAD' ? $r['out'] : null;
    }

    /** Full sha of HEAD, or null (no repo, or no commits yet). */
    public function head(string $path): ?string
    {
        $r = $this->git($path, ['rev-parse', '--verify', '--quiet', 'HEAD']);

        return $r['ok'] && $r['out'] !== '' ? $r['out'] : null;
    }

    /** True when $ref names a commit in this repo. Refs that look like options are refused. */
    public function verify(string $path, string $ref): bool
    {
        if ($ref === '' || str_starts_with($ref, '-') || ! preg_match('#^[A-Za-z0-9._/@^~{}:-]+$#', $ref)) {
            return false;
        }

        return $this->git($path, ['rev-parse', '--verify', '--quiet', $ref.'^{commit}'])['ok'];
    }

    /** `git status --short` lines. */
    public function status(string $path): string
    {
        return $this->git($path, ['status', '--short', '--untracked-files=all'])['out'];
    }

    /**
     * Short status for prompts: untracked folders stay collapsed (a repo with no commits would
     * otherwise list every file), .aiw/ left out, at most $max lines.
     */
    public function statusSummary(string $path, int $max = 60): string
    {
        $lines = array_values(array_filter(explode("\n", $this->git($path, ['status', '--short'])['out']), fn ($l) => $l !== '' && ! str_starts_with(substr($l, 3), '.aiw/')));

        return implode("\n", array_slice($lines, 0, $max)).(count($lines) > $max ? "\n… ".(count($lines) - $max).' more' : '');
    }

    /** @return list<string> paths changed or untracked in the working tree (renames: the new path), no hashing */
    public function changedFiles(string $path): array
    {
        if (! $this->isRepo($path)) {
            return [];
        }
        $r = Process::path($path)->timeout(30)->run(['git', 'status', '--porcelain=v1', '-z', '--untracked-files=all']);
        $parts = $r->successful() ? explode("\0", $r->output()) : [];
        $files = [];
        for ($i = 0; $i < count($parts); $i++) {
            if (strlen($parts[$i]) < 4) {
                continue;
            }
            $files[] = substr($parts[$i], 3);
            if (in_array($parts[$i][0], ['R', 'C'], true)) {
                $i++;
            }
        }

        return $files;
    }

    /** Branch, HEAD and dirty files, for the Git panel and the stopped-run card. */
    public function snapshot(string $path): array
    {
        if (! $this->isRepo($path)) {
            return ['repo' => false, 'branch' => null, 'head' => null, 'dirty' => 0, 'status' => ''];
        }
        $status = $this->status($path);

        return [
            'repo' => true,
            'branch' => $this->currentBranch($path),
            'head' => $this->head($path),
            'dirty' => $status === '' ? 0 : count(explode("\n", $status)),
            'status' => $status,
        ];
    }

    /**
     * `git diff --stat` of the working tree against $base (uncommitted work plus any commits since), plus new files.
     * $only limits it to those paths (the run's own changes); null means every change in the folder.
     */
    public function diffStat(string $path, ?string $base = null, ?array $only = null): string
    {
        $stat = $only === [] ? '' : $this->git($path, [...array_values(array_filter(['diff', '--stat', $base])), ...$this->pathspec($only)])['out'];
        $new = $this->only($this->untracked($path), $only);

        return trim($stat.($new ? "\n".implode("\n", array_map(fn ($f) => " $f | new file", $new)) : ''));
    }

    /** Unified diff for the reviewer prompt, new files included, capped so it fits in context. */
    public function diff(string $path, ?string $base = null, int $maxChars = 60000, ?array $only = null): string
    {
        $out = $only === [] ? '' : $this->git($path, [...array_values(array_filter(['diff', '--no-color', $base])), ...$this->pathspec($only)])['out'];
        foreach ($this->only($this->untracked($path), $only) as $file) {
            if (mb_strlen($out) > $maxChars) {
                break;
            }
            $full = "$path/$file";
            if (File::isFile($full) && File::size($full) < 200_000) {
                $lines = explode("\n", rtrim(File::get($full), "\n"));
                $out .= "\ndiff --git a/$file b/$file\nnew file\n--- /dev/null\n+++ b/$file\n".implode("\n", array_map(fn ($l) => '+'.$l, $lines));
            }
        }
        $out = trim($out);

        return mb_strlen($out) > $maxChars ? mb_substr($out, 0, $maxChars)."\n… (diff truncated)" : $out;
    }

    /** @return list<string> untracked files, .aiw/ excluded */
    public function untracked(string $path): array
    {
        $out = $this->git($path, ['ls-files', '--others', '--exclude-standard'])['out'];

        return array_values(array_filter(explode("\n", $out), fn ($f) => $f !== '' && ! str_starts_with($f, '.aiw/')));
    }

    /**
     * Added/removed line counts per file and the hunk lines for one file, for diff events.
     *
     * @return list<array{path: string, added: int, removed: int, lines: list<string>}>
     */
    public function fileDiffs(string $path, array $files, int $maxLines = 40): array
    {
        $result = [];
        foreach (array_slice(array_unique(array_filter($files)), 0, 8) as $file) {
            $rel = str_starts_with($file, $path.'/') ? substr($file, strlen($path) + 1) : $file;
            $diff = $this->git($path, ['diff', '--no-color', '-U1', '--', $rel])['out'];
            if ($diff === '' && File::exists("$path/$rel")) {
                // New untracked file: show its first lines as additions.
                $diff = implode("\n", array_map(fn ($l) => '+'.$l, array_slice(explode("\n", File::get("$path/$rel")), 0, $maxLines)));
            }
            $lines = array_values(array_filter(explode("\n", $diff), fn ($l) => $l !== '' && ! preg_match('/^(diff --git|index |--- |\+\+\+ )/', $l)));
            $result[] = [
                'path' => $rel,
                'added' => count(array_filter($lines, fn ($l) => str_starts_with($l, '+'))),
                'removed' => count(array_filter($lines, fn ($l) => str_starts_with($l, '-'))),
                'lines' => array_slice($lines, 0, $maxLines),
            ];
        }

        return $result;
    }

    /** @return array{ok: bool, out: string} */
    /**
     * Every changed or untracked path (.aiw/ excluded) with its status code and content hash.
     * Taken when a run starts, so the run's own changes can later be told apart from yours.
     * Null when it cannot be taken (not a repo, git failed, or more than $max paths).
     *
     * @return array<string, array{code: string, hash: ?string}>|null
     */
    public function fingerprint(string $path, int $max = 5000): ?array
    {
        if (! $this->isRepo($path)) {
            return null;
        }
        $r = Process::path($path)->timeout(60)->run(['git', 'status', '--porcelain=v1', '-z', '--untracked-files=all']);
        if (! $r->successful()) {
            return null;
        }
        $entries = [];
        $parts = explode("\0", $r->output());
        for ($i = 0; $i < count($parts); $i++) {
            $entry = $parts[$i];
            if (strlen($entry) < 4) {
                continue;
            }
            $code = substr($entry, 0, 2);
            $file = substr($entry, 3);
            if ($code[0] === 'R' || $code[0] === 'C') {
                $i++; // -z puts the original path of a rename or copy in the next field
            }
            if (str_starts_with($file, '.aiw/')) {
                continue;
            }
            $entries[$file] = ['code' => $code, 'hash' => null];
            if (count($entries) > $max) {
                return null;
            }
        }
        $existing = array_values(array_filter(array_keys($entries), fn ($f) => is_file("$path/$f")));
        foreach (array_chunk($existing, 200) as $chunk) {
            $h = Process::path($path)->timeout(60)->run(['git', 'hash-object', '--', ...$chunk]);
            if ($h->successful()) {
                foreach (explode("\n", trim($h->output())) as $j => $sha) {
                    if (isset($chunk[$j])) {
                        $entries[$chunk[$j]]['hash'] = $sha;
                    }
                }
            }
        }

        return $entries;
    }

    /**
     * What changed since $baseline (the fingerprint from the run's start).
     * mixed: you had uncommitted edits in that file before the run, and it changed again (or went back to clean).
     *
     * @return list<array{path: string, kind: string, mixed: bool}>
     */
    public function changesSince(string $path, array $baseline): array
    {
        $now = $this->fingerprint($path) ?? [];
        $files = [];
        foreach ($now as $file => $e) {
            $was = $baseline[$file] ?? null;
            if ($was === null) {
                $files[] = ['path' => $file, 'kind' => $this->kind($e['code']), 'mixed' => false];
            } elseif ($was['hash'] !== $e['hash'] || $was['code'] !== $e['code']) {
                $files[] = ['path' => $file, 'kind' => $this->kind($e['code']), 'mixed' => true];
            }
        }
        foreach ($baseline as $file => $was) {
            if (! isset($now[$file])) {
                $files[] = ['path' => $file, 'kind' => is_file("$path/$file") ? 'reverted' : 'removed', 'mixed' => true];
            }
        }
        usort($files, fn ($a, $b) => strcmp($a['path'], $b['path']));

        return $files;
    }

    /**
     * Commands that undo only the run's own changes, for you to copy. Files you had edited before
     * the run (mixed) are left out: those need a look by hand.
     *
     * @param  list<array{path: string, kind: string, mixed: bool}>  $changes
     * @return list<array{label: string, command: string}>
     */
    public function undoCommands(array $changes): array
    {
        $q = fn (string $f) => preg_match('#^[A-Za-z0-9._/@+=-]+$#', $f) ? $f : "'".str_replace("'", "'\\''", $f)."'";
        $own = array_filter($changes, fn ($c) => ! $c['mixed']);
        $tracked = array_map($q, array_column(array_filter($own, fn ($c) => in_array($c['kind'], ['modified', 'deleted'], true)), 'path'));
        $new = array_map($q, array_column(array_filter($own, fn ($c) => $c['kind'] === 'new'), 'path'));

        $commands = [];
        if ($tracked) {
            $commands[] = ['label' => 'Undo the run\'s edits to tracked files', 'command' => 'git restore --staged --worktree -- '.implode(' ', $tracked)];
        }
        if ($new) {
            $commands[] = ['label' => 'Preview: new files the run created', 'command' => 'git clean -n -- '.implode(' ', $new)];
            $commands[] = ['label' => 'Delete those new files', 'command' => 'git clean -f -- '.implode(' ', $new)];
        }

        return $commands;
    }

    /** Commits on HEAD since $from (null when $from is not an ancestor of HEAD, e.g. you switched branch). */
    public function commitsSince(string $path, string $from): ?int
    {
        if (! $this->git($path, ['merge-base', '--is-ancestor', $from, 'HEAD'])['ok']) {
            return null;
        }
        $r = $this->git($path, ['rev-list', '--count', "$from..HEAD"]);

        return $r['ok'] ? (int) $r['out'] : null;
    }

    private function kind(string $code): string
    {
        return match (true) {
            $code === '??' => 'new',
            str_contains($code, 'D') => 'deleted',
            str_contains($code, 'A') => 'added',
            default => 'modified',
        };
    }

    /** @return list<string> `-- paths` for git, or nothing when every path counts */
    private function pathspec(?array $only): array
    {
        return $only === null ? [] : ['--', ...$only];
    }

    private function only(array $files, ?array $only): array
    {
        return $only === null ? $files : array_values(array_intersect($files, $only));
    }

    private function git(string $path, array $args): array
    {
        if (! $this->isRepo($path) && ($args[0] ?? null) !== 'init') {
            return ['ok' => false, 'out' => ''];
        }
        $r = Process::path($path)->timeout(60)->run(['git', ...$args]);

        return ['ok' => $r->successful(), 'out' => trim($r->output())];
    }
}
