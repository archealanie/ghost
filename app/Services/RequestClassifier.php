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
        if ($this->isQuestion($t)) {
            return RequestType::Question;
        }
        if (preg_match('/\b(rename|change the (colou?r|text|label|copy|wording)|tweak|adjust|typo|wording|copy change|move the|reorder|spacing|padding|margin|font)\b/', $t)
            || mb_strlen($t) < 90) {
            return RequestType::Adjustment;
        }

        return RequestType::Feature;
    }

    /**
     * A question gets one read-only answer instead of the build-and-check pipeline: it asks
     * (question mark or question word first) and asks for no change ("can you add…" is a change).
     */
    private function isQuestion(string $t): bool
    {
        $asks = str_contains($t, '?')
            || preg_match('/^\s*(what|whats|what\'s|why|how|where|which|who|when|is|are|was|were|can|could|does|do|did|should|will|would|explain|tell me|show me)\b/', $t);
        $changes = preg_match('/\b(add|create|build|make|implement|change|update|remove|delete|rename|refactor|redesign|design|improve|replace|convert|migrate|write|generate|install|upgrade|optimi[sz]e|edit)\b/', $t);

        return $asks && ! $changes;
    }
}
