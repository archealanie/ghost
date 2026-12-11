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
