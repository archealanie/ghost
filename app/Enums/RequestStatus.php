<?php

namespace App\Enums;

enum RequestStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case NeedsApproval = 'needs_approval';
    case Paused = 'paused';
    case Completed = 'completed';
    case Failed = 'failed';
    case Rejected = 'rejected';
    case Stopped = 'stopped';
    // Queued behind the project's active request on purpose ("Queue as new request"); starts when that one completes.
    case Waiting = 'waiting';

    public function isActive(): bool
    {
        return in_array($this, [self::Queued, self::Running, self::NeedsApproval, self::Paused], true);
    }

    /** @return list<string> */
    public static function activeValues(): array
    {
        return array_map(fn (self $s) => $s->value, array_filter(self::cases(), fn (self $s) => $s->isActive()));
    }
}
