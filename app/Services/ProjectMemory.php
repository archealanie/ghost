<?php

namespace App\Services;

use App\Models\Project;
use App\Models\WorkRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/** Reads and appends the markdown memory in a project's .aiw/ folder. */
class ProjectMemory
{
    public function contextFor(Project $project): string
    {
        $parts = [];
        foreach (['context.md', 'learnings.md'] as $file) {
            $path = $project->memoryPath($file);
            if (File::exists($path)) {
                $parts[] = "## .aiw/$file\n".Str::limit(File::get($path), 6000);
            }
        }

        return implode("\n\n", $parts);
    }

    public function recordRun(WorkRequest $request, string $summary): void
    {
        $dir = $request->project->memoryPath('runs');
        File::ensureDirectoryExists($dir);

        $file = sprintf('%s/%s-%d-%s.md', $dir, now()->format('Y-m-d'), $request->id, Str::slug(Str::limit($request->title, 40, '')));
        File::put($file, "# {$request->title}\n\n- Type: {$request->type->value}\n- Status: {$request->status->value}\n- Finished: ".now()->toDateTimeString()."\n\n## Request\n{$request->body}\n\n## Summary\n$summary\n");
    }
}
