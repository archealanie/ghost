<?php

namespace App\Services;

use App\Engines\EngineManager;
use App\Enums\ApprovalStatus;
use App\Enums\RequestStatus;
use App\Enums\RunStatus;
use App\Http\Requests\StoreWorkRequestRequest;
use App\Models\Project;
use App\Models\WorkRequest;
use App\Workflows\WorkflowRunner;

/**
 * The request box as a conversation. Ghost decides what your message is and answers in words:
 * continue a paused or ended run, ask which run you mean, pass a note to the agent at work,
 * or (kind "new") let the composer start a new request.
 */
class GhostChat
{
    public function __construct(private ContinueIntent $intent, private WorkflowRunner $workflow, private EngineManager $engines) {}

    /** @return array{kind: string, reply?: string, request?: WorkRequest, choices?: list<array>} */
    public function handle(Project $project, string $text): array
    {
        $active = $project->workRequests()->whereIn('status', RequestStatus::activeValues())->latest('id')->first();
        $continueLike = $this->intent->detect($text) !== null;

        if (! $active) {
            $intent = $this->intent->resolve($project, $text);
            if ($intent === null) {
                return ['kind' => 'new'];
            }
            if ($intent['action'] === 'continue') {
                $this->workflow->continueRun($intent['request']);

                return $this->continued($intent['request']->fresh());
            }

            return [
                'kind' => 'ask',
                'reply' => $intent['choices'] === []
                    ? "There's nothing in this project to continue. Do you want me to start something new with your message?"
                    : $intent['reason'].' Pick one, or tell me what you mean.',
                'choices' => $intent['choices'],
            ];
        }

        if (preg_match(StoreWorkRequestRequest::STOP_PATTERN, $text)) {
            return ['kind' => 'confirm_stop', 'reply' => "Do you want me to stop #{$active->id} “{$active->title}”?", 'request' => $active];
        }

        if ($active->status === RequestStatus::Paused) {
            if ($continueLike) {
                if ($active->stateValue('hold.why') === 'quota' && $this->engines->readyAgents() === []) {
                    $at = ($next = $this->engines->nextQuotaReset()) ? $next->setTimezone(config('ghost.timezone', 'UTC'))->format('M j, g:i A') : 'the reset';

                    return ['kind' => 'info', 'reply' => "Every engine is still out of quota ({$this->engines->quotaText()}). I'll continue #{$active->id} by myself at $at.", 'request' => $active];
                }
                $this->workflow->resume($active);

                return $this->continued($active->fresh());
            }
            $this->workflow->message($active, $text);

            return ['kind' => 'message', 'reply' => "Noted for #{$active->id}: the agent reads it when the run goes on. It's paused at {$this->where($active)}. Say “continue” when it should go on.", 'request' => $active];
        }

        if ($active->status === RequestStatus::NeedsApproval) {
            $gate = $active->approvals()->where('status', ApprovalStatus::Pending)->latest('id')->value('title');
            if ($continueLike) {
                return ['kind' => 'info', 'reply' => "#{$active->id} is waiting for you".($gate ? ": $gate" : '').'. Open it to approve or send it back.', 'request' => $active];
            }
        } elseif ($continueLike) {
            return ['kind' => 'info', 'reply' => "#{$active->id} is already running, at {$this->where($active)}.", 'request' => $active];
        }

        $this->workflow->message($active, $text);
        $agent = $active->runs()->where('status', RunStatus::Running)->latest('id')->first()?->agent?->name;

        return ['kind' => 'message', 'reply' => ($agent ? "Sent to $agent." : "Sent to #{$active->id}.").' It reaches them at their next step.', 'request' => $active];
    }

    /** What Ghost says after continuing a run. */
    private function continued(WorkRequest $request): array
    {
        return ['kind' => 'continued', 'reply' => "Continuing #{$request->id} “{$request->title}” at {$this->where($request)}. Nothing is planned again.", 'request' => $request];
    }

    /** "Build · story 8 of 12" for the run's current step. */
    public function where(WorkRequest $request): string
    {
        $step = $request->current_step ?: $request->pending_step ?: 'start';
        $stories = $request->stateValue('stories', []);
        $story = $stories && in_array($step, ['implement', 'review', 'test', 'security'], true)
            ? $stories[min((int) $request->stateValue('story', 0), count($stories) - 1)]
            : [];

        return $this->workflow->where($step, $story, $request);
    }
}
