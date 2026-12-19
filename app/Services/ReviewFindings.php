<?php

namespace App\Services;

use App\Enums\RunStatus;
use App\Models\AgentRun;
use App\Models\WorkRequest;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Review rounds: the check steps (review, tests, security, verify) plus any failed step.
 *
 * Each round's verdict and first findings are worked out once, when the run finishes, and kept
 * on agent_runs (verdict, findings), so listing rounds never has to load the full outputs.
 */
class ReviewFindings
{
    public const CHECK_STEPS = ['review', 'test', 'security', 'verify'];

    public const SENT_BACK = ['changes', 'tests_fail'];

    public const PASSED = ['pass', 'tests_pass'];

    public const FILTERS = ['sent_back', 'passed', 'failed', 'stopped'];

    private const MAX_FINDINGS = 3;

    private const MAX_FINDING_LENGTH = 300;

    public static function isRound(string $step, RunStatus|string $status): bool
    {
        $status = $status instanceof RunStatus ? $status->value : $status;

        return in_array($step, self::CHECK_STEPS, true) || $status === RunStatus::Failed->value;
    }

    /**
     * The stored summary of a finished run: its verdict line and first findings.
     *
     * @return array{verdict: ?string, findings: ?list<string>}
     */
    public function summarize(AgentRun $run): array
    {
        if (! self::isRound($run->step, $run->status)) {
            return ['verdict' => null, 'findings' => null];
        }

        $output = (string) $run->output;
        $findings = $run->status === RunStatus::Failed
            ? array_filter([$this->plain(Str::before(trim($output), "\n"))])
            : $this->findings($output);

        return ['verdict' => $this->verdict($output), 'findings' => $findings ? array_values($findings) : null];
    }

    /** The last VERDICT/SECURITY/TESTS line wins, as in the workflow summary. */
    public function verdict(string $output): ?string
    {
        if (! preg_match_all('/\b(VERDICT|TESTS|SECURITY):\s*(PASS|CHANGES|FAIL)\b/i', $output, $m)) {
            return null;
        }
        $kind = strtoupper(end($m[1]));
        $result = strtoupper(end($m[2]));

        if ($kind === 'TESTS') {
            return $result === 'PASS' ? 'tests_pass' : 'tests_fail';
        }

        return $result === 'PASS' ? 'pass' : 'changes';
    }

    /**
     * The first bullets under a "Findings" heading, else the first bullets anywhere.
     *
     * @return list<string>
     */
    public function findings(string $output): array
    {
        // Line breaks by byte, never \R without /u: that also splits on byte 0x85, which sits inside
        // emoji such as 🌅 (F0 9F 8C 85), and leaves invalid UTF-8 that cannot be stored as JSON.
        $lines = preg_split('/\r\n|\r|\n/', $output) ?: [];
        $start = null;
        foreach ($lines as $i => $line) {
            if (preg_match('/^#{1,4}\s*findings/i', trim($line))) {
                $start = $i;
                break;
            }
        }
        $scope = $start === null ? $lines : array_slice($lines, $start + 1);

        $found = [];
        foreach ($scope as $line) {
            if ($start !== null && preg_match('/^#{1,4}\s/', trim($line))) {
                break;
            }
            if (preg_match('/^\s*[-*]\s+\S/', $line) && ($text = $this->plain($line)) !== '') {
                $found[] = $text;
            }
            if (count($found) === self::MAX_FINDINGS) {
                break;
            }
        }

        return $found;
    }

    /** What the round's status and verdict add up to, the way the UI shows it. */
    public static function outcome(RunStatus $status, ?string $verdict): string
    {
        return match ($status) {
            RunStatus::Queued, RunStatus::Running => 'running',
            RunStatus::Stopped => 'stopped',
            RunStatus::Failed => 'failed',
            RunStatus::Succeeded => $verdict ?? 'done',
        };
    }

    /**
     * Rounds, newest first, without their outputs. Each carries its round number within its
     * request (round) and who reworked it when it was sent back (reworked_by).
     */
    public function paginate(?int $projectId, ?string $filter, int $perPage = 25): LengthAwarePaginator
    {
        $page = AgentRun::query()
            ->select(['id', 'work_request_id', 'agent_id', 'step', 'engine', 'model', 'status', 'verdict', 'findings', 'started_at', 'finished_at'])
            ->with(['agent:id,key,name', 'workRequest:id,project_id,title', 'workRequest.project:id,name'])
            ->where(fn (Builder $q) => $this->rounds($q))
            ->when($projectId, fn (Builder $q) => $q->whereIn('work_request_id', WorkRequest::query()->select('id')->where('project_id', $projectId)))
            ->when($filter, fn (Builder $q) => $this->filter($q, $filter))
            ->orderByDesc('id')
            ->paginate($perPage);

        $this->annotate($page->getCollection());

        return $page;
    }

    private function rounds(Builder $q): void
    {
        $q->whereIn('step', self::CHECK_STEPS)->orWhere('status', RunStatus::Failed);
    }

    private function filter(Builder $q, string $filter): void
    {
        match ($filter) {
            'sent_back' => $q->where('status', RunStatus::Succeeded)->whereIn('verdict', self::SENT_BACK),
            'passed' => $q->where('status', RunStatus::Succeeded)->whereIn('verdict', self::PASSED),
            'failed' => $q->where('status', RunStatus::Failed),
            'stopped' => $q->where('status', RunStatus::Stopped),
            default => null,
        };
    }

    /** Round numbers and follow-up implementers for one page, in two small id-only queries. */
    private function annotate($runs): void
    {
        $requestIds = $runs->pluck('work_request_id')->unique()->values();
        if ($requestIds->isEmpty()) {
            return;
        }

        $numbers = [];
        AgentRun::query()->select(['id', 'work_request_id'])
            ->whereIn('work_request_id', $requestIds)
            ->where(fn (Builder $q) => $this->rounds($q))
            ->orderBy('id')
            ->get()
            ->groupBy('work_request_id')
            ->each(function ($group) use (&$numbers) {
                foreach ($group->values() as $i => $r) {
                    $numbers[$r->id] = $i + 1;
                }
            });

        $implements = AgentRun::query()->select(['id', 'work_request_id', 'agent_id'])
            ->with('agent:id,name')
            ->whereIn('work_request_id', $requestIds)
            ->where('step', 'implement')
            ->orderBy('id')
            ->get()
            ->groupBy('work_request_id');

        foreach ($runs as $run) {
            $run->setAttribute('round', $numbers[$run->id] ?? null);
            $outcome = self::outcome($run->status, $run->verdict);
            $next = in_array($outcome, self::SENT_BACK, true)
                ? ($implements[$run->work_request_id] ?? collect())->first(fn ($r) => $r->id > $run->id)
                : null;
            $run->setAttribute('reworked_by', $next ? ($next->agent?->name ?? 'Developer') : null);
        }
    }

    private function plain(string $line): string
    {
        $text = preg_replace('/^\s*[-*]\s+/', '', $line);
        $text = preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', (string) $text);
        $text = trim(str_replace(['**', '`'], '', (string) $text));

        return Str::limit($text, self::MAX_FINDING_LENGTH);
    }
}
