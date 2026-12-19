<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListReviewFindingsRequest;
use App\Http\Resources\ReviewFindingResource;
use App\Services\ReviewFindings;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ReviewFindingController extends Controller
{
    /** Runs page, Review findings tab: every review round, newest first, a page at a time. */
    public function index(ListReviewFindingsRequest $request, ReviewFindings $findings): AnonymousResourceCollection
    {
        return ReviewFindingResource::collection($findings->paginate(
            $request->integer('project_id') ?: null,
            $request->validated('filter'),
        ));
    }
}
