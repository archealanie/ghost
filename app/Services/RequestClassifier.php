<?php

namespace App\Services;

use App\Enums\RequestType;
use App\Models\Project;

/**
 * "Ghost decides the type": deterministic keyword rules, no tokens spent.
 * An empty (greenfield) folder always starts as a new project.
 */
class RequestClassifier
{
    public function classify(Project $project, string $text): RequestType
    {
        $t = mb_strtolower($text);

        if ($project->kind === 'greenfield' && $project->workRequests()->where('status', 'completed')->doesntExist()) {
            return RequestType::NewProject;
        }
        if (preg_match('/\b(new project|from scratch|scaffold|bootstrap a|build (me )?an? (app|site|tool|platform))\b/', $t)) {
            return RequestType::NewProject;
        }
        if (preg_match('/\b(bug|fix|broken|error|exception|crash|fails?|failing|regression|500|not working|doesn\'?t work)\b/', $t)) {
            return RequestType::Bugfix;
        }
        if (preg_match('/\b(rename|change the (colou?r|text|label|copy|wording)|tweak|adjust|typo|wording|copy change|move the|reorder|spacing|padding|margin|font)\b/', $t)
            || mb_strlen($t) < 90) {
            return RequestType::Adjustment;
        }

        return RequestType::Feature;
    }
}
