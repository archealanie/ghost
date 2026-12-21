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
        // "Set up the local environment", "run the project locally": DevOps starts it (workflow setup).
        if (preg_match('/\b(set ?up|start|run|spin up|bring up|boot|prepare|install)\b[\w\s,]{0,25}\b(local|dev(elopment)?)\b[\w\s]{0,15}\b(env(ironment)?s?|stack|setup|server)\b'
            .'|\b(run|start) (it|this|the (app|project|stack|site)) (up )?locally\b|^\s*(please\s+)?(set ?up|start) (the )?(local )?(docker|environment|env)\b/', $t)
            && ! preg_match('/^\s*(how|what|why|where|which|should|is|are|does|do i)\b/', $t)) {
            return RequestType::Setup;
        }
        if ($this->wantsReport($t)) {
            return RequestType::Question;
        }
        if (preg_match('/\b(bug|fix|broken|error|exception|crash|fails?|failing|regression|500|not working|(doesn|didn)\'?t work|stopped working|nothing happens|not (showing|visible|loading|saving|running|starting)|won\'?t (start|run|load|open)|already (in use|used|allocated)|eaddrinuse|connection refused|i (can\'?t|can ?not) (see|click|open|find|select|use|save|add|edit|delete|log ?in))\b/', $t)) {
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
            || preg_match('/^\s*(what|whats|what\'s|why|how|where|which|who|when|is|are|was|were|can|could|does|do (i|you|we|they)|did|should|will|would|explain|tell me|show me)\b/', $t);
        // "How do I add a theme?" asks how, even though it names a change.
        if (preg_match('/^\s*(how (do|can|should|to|does|did)|what(\'?s| is| are| does| did| do)|where|which|who)\b/', $t)
            && ! preg_match('/\b(please|i want|i need|can you|could you|make it)\b/', $t)) {
            return true;
        }
        $changes = preg_match('/\b(add|create|build|make|implement|change|update|remove|delete|rename|refactor|redesign|design|improve|replace|convert|migrate|write|generate|install|upgrade|optimi[sz]e|edit)\b/', $t)
            // Without a question mark these are orders too: "when I click add, show a message".
            || (! str_contains($t, '?') && preg_match('/\b(put|hide|enable|disable|move|set up|apply|adjust|display|show(?! me))\b/', $t));

        return $asks && ! $changes;
    }

    /** "Audit the security", "explain the login flow": someone looks and reports, nothing is changed. */
    private function wantsReport(string $t): bool
    {
        return preg_match('/^\s*(please\s+|can you\s+|could you\s+)?(((do|run|make|perform)\s+)?(an?\s+|the\s+)?(security (audit|review|check|scan))|audit|explain|summari[sz]e|analy[sz]e|check (the |for |our )?(security|vulnerabilit))/', $t)
            && ! preg_match('/\b(fix|add|change|update|implement|remove|replace|improve)\b/', $t);
    }
}
