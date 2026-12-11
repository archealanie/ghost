<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/** Git plumbing for runs: one aiw/<id> branch per run, one commit per step that changes code. */
class GitService
{
    public function isRepo(string $path): bool
    {
        return File::isDirectory("$path/.git");
    }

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

    /** Create (or switch to) the run branch from the current HEAD. */
    public function startBranch(string $path, string $branch): bool
    {
        if ($this->git($path, ['checkout', $branch])['ok']) {
            return true;
        }

        return $this->git($path, ['checkout', '-b', $branch])['ok'];
    }

    /** Commit everything Ghost changed, excluding agent scratch, as Ghost. Returns the short sha or null. */
    public function commitAll(string $path, string $message): ?string
    {
        $this->git($path, ['add', '-A']);
        if ($this->git($path, ['diff', '--cached', '--quiet'])['ok']) {
            return null; // nothing to commit
        }
        $r = $this->git($path, ['-c', 'user.name=Ghost', '-c', 'user.email=ghost@localhost', 'commit', '-m', $message, '--no-verify']);
        if (! $r['ok']) {
            return null;
        }

        return $this->git($path, ['rev-parse', '--short', 'HEAD'])['out'] ?: null;
    }

    /** `git diff --stat` of the working tree plus run commits against the base branch. */
    public function diffStat(string $path, ?string $base = null): string
    {
        return $this->git($path, array_values(array_filter(['diff', '--stat', $base])))['out'];
    }

    /** Unified diff for the reviewer prompt, capped so it fits in context. */
    public function diff(string $path, ?string $base = null, int $maxChars = 60000): string
    {
        $out = $this->git($path, array_values(array_filter(['diff', '--no-color', $base])))['out'];

        return mb_strlen($out) > $maxChars ? mb_substr($out, 0, $maxChars)."\n… (diff truncated)" : $out;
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
    private function git(string $path, array $args): array
    {
        if (! $this->isRepo($path) && ($args[0] ?? null) !== 'init') {
            return ['ok' => false, 'out' => ''];
        }
        $r = Process::path($path)->timeout(60)->run(['git', ...$args]);

        return ['ok' => $r->successful(), 'out' => trim($r->output())];
    }
}
