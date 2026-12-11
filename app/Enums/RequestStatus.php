<?php

namespace App\Enums;

enum RequestStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case NeedsApproval = 'needs_approval';
    case Completed = 'completed';
    case Failed = 'failed';
    case Rejected = 'rejected';

    public function isActive(): bool
    {
        return in_array($this, [self::Queued, self::Running, self::NeedsApproval], true);
    }
}
