<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * One realtime message for the Organization dashboard.
 * kind: run.event | run.updated | request.updated | approval.updated
 */
class ProjectActivity implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(
        public int $projectId,
        public string $kind,
        public array $data,
    ) {}

    public function broadcastOn(): Channel
    {
        // Ghost is a single-user local tool bound to 127.0.0.1; add auth before exposing it on a network.
        return new Channel("projects.{$this->projectId}");
    }

    public function broadcastAs(): string
    {
        return 'activity';
    }

    public function broadcastWith(): array
    {
        return ['kind' => $this->kind, 'data' => $this->data];
    }
}
