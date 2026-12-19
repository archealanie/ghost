<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\WorkRequest;
use App\Workflows\WorkflowRunner;
use Illuminate\Support\Facades\File;
use Tests\Support\WorkflowTestCase;

/** Many small PRD stories become a few build stories; review and test see only their story's changes. */
class StoryPlanTest extends WorkflowTestCase
{
    private function brief(array $titles): string
    {
        $out = "# Brief\n";
        foreach ($titles as $i => $title) {
            $n = $i + 1;
            $out .= "## Story $n: $title\nGiven story $n, when used, then it works (criterion $n). Security: no\n";
        }

        return $out.'COMPLEXITY: high';
    }

    public function test_small_stories_are_merged_per_side_and_the_budget_follows(): void
    {
        config(['ghost.stories.max' => 4]);
        $titles = ['Import orders', 'Convert currency', 'Classify risk', 'Compute KPIs', 'Search API', 'Audit history',
            'KPI cards page', 'Search filters form', 'Detail modal layout', 'Loading states screen'];
        $this->fakeAgents(['brief' => [$this->brief($titles)]]);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Build the dispute portal', 'type' => 'feature'])->json('data.id');

        $request = WorkRequest::find($id);
        $stories = $request->stateValue('stories');
        $this->assertCount(4, $stories);
        // Six backend stories in two builds, four UI stories in two builds; never mixed.
        $this->assertSame([[1, 2, 3], [4, 5, 6], [7, 8, 9], [10]], array_column($stories, 'parts'));
        $merged = File::get($this->dir."/.aiw/runs/$id/stories/build-01.md");
        $this->assertStringContainsString('criterion 1', $merged);
        $this->assertStringContainsString('criterion 3', $merged);

        // Budget sized to the build stories, and the plan approval says so.
        $this->assertSame(800000 + 4 * 500000, $request->budget_tokens);
        $gate = Approval::where('kind', 'plan')->latest('id')->first();
        $this->assertStringContainsString("grouped the PRD's 10 stories into 4 build stories", $gate->details);

        $this->approve('plan');
        $this->approve('architecture');

        $implements = $request->runs()->where('step', 'implement')->orderBy('id')->get();
        $this->assertSame([1, 2, 3, 4], $implements->pluck('story')->all());
        $this->assertSame(['backend', 'backend', 'frontend', 'frontend'], $implements->map(fn ($r) => $r->agent->key)->all());
        $this->assertStringContainsString('## Story 1 (PRD stories 1, 2, 3): Import orders · Convert currency · Classify risk', $implements[0]->prompt);
    }

    public function test_a_budget_you_typed_is_kept(): void
    {
        $this->fakeAgents(['brief' => [$this->brief(['Import orders', 'Search API', 'KPI cards page'])]]);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Build it', 'type' => 'feature', 'budget_tokens' => 2000000])->json('data.id');

        $this->assertSame(2000000, WorkRequest::find($id)->budget_tokens);
        $this->assertCount(3, WorkRequest::find($id)->stateValue('stories'));
    }

    public function test_review_sees_only_the_current_story_changes(): void
    {
        $this->initRepo();
        $implement = 0;
        $this->fakeAgents(
            ['brief' => [$this->brief(['Import orders', 'Search API'])]],
            function (string $step, string $bin, array $cmd) use (&$implement) {
                // The fake's step guess reads "architecture" in a feature implement prompt; match the task.
                if (str_contains(implode(' ', $cmd), 'Implement this story')) {
                    $implement++;
                    File::put($this->dir."/app/Story{$implement}.php", "<?php // story $implement\n");
                }
            },
            realGit: true,
        );

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Build it', 'type' => 'feature'])->json('data.id');
        $this->approve('plan');
        $this->approve('architecture');

        $reviews = WorkRequest::find($id)->runs()->where('step', 'review')->orderBy('id')->get();
        $this->assertCount(2, $reviews);
        $this->assertStringContainsString('app/Story1.php', $reviews[0]->prompt);
        $this->assertStringContainsString('app/Story2.php', $reviews[1]->prompt);
        $this->assertStringNotContainsString('// story 1', $reviews[1]->prompt);
        $this->assertStringContainsString('story 2 only', $reviews[1]->prompt);
        $this->assertStringContainsString('1 other file(s) changed earlier in this run are left out', $reviews[1]->prompt);
    }

    public function test_a_run_started_before_this_change_keeps_working(): void
    {
        $this->initRepo();
        $this->fakeAgents(['brief' => [$this->brief(['Import orders', 'Search API'])]], realGit: true);
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Build it', 'type' => 'feature'])->json('data.id');

        // State as a request in flight from before story plans has it: stories without parts, no snapshot.
        $request = WorkRequest::find($id);
        $state = $request->state;
        unset($state['story_base'], $state['story_plan']);
        $state['stories'] = array_map(fn ($s) => array_diff_key($s, ['parts' => 1]), $state['stories']);
        $state['baseline'] = [];
        $request->forceFill(['state' => $state])->save();
        File::put($this->dir.'/app/Orders.php', "<?php // orders\n");

        $runner = app(WorkflowRunner::class);
        $review = $runner->definition($request)->step('review');
        $prompt = (new \ReflectionMethod($runner, 'prompt'))->invoke($runner, $request->fresh(), $review, $state['stories'][0], null, []);

        $this->assertStringContainsString('## Story 1: Import orders', $prompt);
        // No snapshot for this story: the whole run's diff, as before.
        $this->assertStringContainsString('(where the run started)', $prompt);
        $this->assertStringNotContainsString('story 1 only', $prompt);
        $this->assertStringContainsString('app/Orders.php', $prompt);
    }
}
