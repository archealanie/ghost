<?php

namespace App\Services;

use App\Enums\RequestStatus;
use App\Models\Project;
use App\Models\WorkRequest;
use App\Workflows\WorkflowRunner;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * "continue", "resume", "retry"… typed in the request box means an earlier run, not a new request.
 *
 * Sure (a bare continue and exactly one run to continue): continue that run.
 * Not sure (more text, several runs, or none): ask, with the runs as choices.
 */
class ContinueIntent
{
    private const VERBS = '(?:continue|resume|retry|try again|go on|carry on|proceed|keep going|pick (?:it )?up|start again|restart)';

    /** The whole message is the command, e.g. "continue", "please resume", "retry it", "continue where you left off". */
    private const BARE = '/^\s*(?:ok(?:ay)?[,.]?\s*|please\s+|pls\s+)?'.self::VERBS.'(?:\s+(?:it|this|that|the (?:run|request|project|work|build|story)|please|now|where (?:you|it) (?:left|stopped)(?: off)?|from (?:there|where (?:you|it) (?:left|stopped)(?: off)?)))*\s*[.!]*\s*(?:please)?[.!]*\s*$/i';

    /** Starts with the command but says more, e.g. "continue the dashboard story with codex". */
    private const LEADING = '/^\s*(?:ok(?:ay)?[,.]?\s*|please\s+)?'.self::VERBS.'\b/i';

    /** @return 'bare'|'leading'|null */
    public function detect(string $body): ?string
    {
        return match (true) {
            (bool) preg_match(self::BARE, $body) => 'bare',
            (bool) preg_match(self::LEADING, $body) && Str::wordCount($body) <= 12 => 'leading',
            default => null,
        };
    }

    /**
     * Runs in this project that can be continued, newest first. Requests that were themselves only
     * "continue" (sent before Ghost understood it) are left out.
     *
     * @return Collection<int, WorkRequest>
     */
    public function candidates(Project $project): Collection
    {
        return $project->workRequests()
            ->whereIn('status', [RequestStatus::Failed, RequestStatus::Stopped, RequestStatus::Paused])
            ->latest('id')
            ->limit(20)
            ->get()
            ->filter(fn (WorkRequest $r) => WorkflowRunner::canContinue($r) && ! preg_match(self::BARE, (string) $r->body))
            ->take(5)
            ->values();
    }

    /** @return array{action: 'continue', request: WorkRequest}|array{action: 'ask', choices: list<array>, reason: string}|null */
    public function resolve(Project $project, string $body): ?array
    {
        $kind = $this->detect($body);
        if ($kind === null) {
            return null;
        }

        $candidates = $this->candidates($project);
        if ($kind === 'bare' && $candidates->count() === 1) {
            return ['action' => 'continue', 'request' => $candidates->first()];
        }

        return [
            'action' => 'ask',
            'choices' => $candidates->map(fn (WorkRequest $r) => $this->choice($r))->all(),
            'reason' => match (true) {
                $candidates->isEmpty() => 'Nothing in this project is waiting to be continued.',
                $kind === 'leading' => 'Your message starts like "continue". Which one do you mean?',
                default => 'More than one run can be continued. Which one?',
            },
        ];
    }

    public function choice(WorkRequest $r): array
    {
        $stories = $r->stateValue('stories', []);
        $step = $r->current_step ?: $r->pending_step;

        return [
            'id' => $r->id,
            'title' => $r->title,
            'type' => $r->type->value,
            'status' => $r->status->value,
            'step' => $step,
            'story' => $stories ? min((int) $r->stateValue('story', 0) + 1, count($stories)).' / '.count($stories) : null,
            'reason' => $r->status === RequestStatus::Failed ? Str::limit(Str::squish((string) $r->summary), 160) : null,
            'updated_at' => $r->updated_at?->toIso8601String(),
        ];
    }
}
