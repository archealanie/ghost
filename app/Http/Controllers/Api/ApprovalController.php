<?php

namespace App\Http\Controllers\Api;

use App\Enums\ApprovalStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\DecideApprovalRequest;
use App\Http\Resources\ApprovalResource;
use App\Models\Approval;
use App\Workflows\AdjustmentWorkflow;

class ApprovalController extends Controller
{
    public function decide(DecideApprovalRequest $request, Approval $approval, AdjustmentWorkflow $workflow): ApprovalResource
    {
        abort_unless($approval->status === ApprovalStatus::Pending, 409, 'This approval was already decided.');

        $workflow->decide($approval, $request->boolean('approved'), $request->validated('feedback'));

        return new ApprovalResource($approval->fresh());
    }
}
