<?php

namespace Tests\Feature;

use App\Models\WorkRequest;
use Illuminate\Support\Facades\File;
use Tests\Support\WorkflowTestCase;

/** New projects: DevOps always sets up the stack, and the stack stays within ghost.max_containers. */
class ContainerLimitTest extends WorkflowTestCase
{
    private function compose(int $services): void
    {
        $names = array_slice(['app', 'mysql', 'redis', 'reverb', 'horizon', 'scheduler', 'nginx'], 0, $services);
        File::put($this->dir.'/compose.yaml', "services:\n".implode('', array_map(fn ($n) => "  $n:\n    image: x\n", $names)));
    }

    private function newProject(array $phases, ?callable $sideEffect = null): WorkRequest
    {
        $this->fakeAgents([], $sideEffect);
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'A to-do app', 'type' => 'new_project', 'phases' => $phases, 'gates' => ['environment' => false, 'architecture' => false, 'plan' => false]])
            ->assertCreated()->json('data.id');

        return WorkRequest::find($id);
    }

    public function test_devops_scaffolds_a_new_project_even_when_the_run_option_leaves_it_out(): void
    {
        $request = $this->newProject(['implement']);

        $this->assertSame(['scaffold', 'implement'], array_slice($this->steps($request->id), 0, 2));
        $this->assertSame('devops', $request->runs()->where('step', 'scaffold')->sole()->agent->key);
    }

    public function test_plan_only_runs_do_not_scaffold(): void
    {
        $this->assertNotContains('scaffold', $this->steps($this->newProject(['plan'])->id));
    }

    public function test_the_preview_shows_scaffold_as_running(): void
    {
        $steps = $this->postJson("/api/projects/{$this->project->id}/preview", ['type' => 'new_project', 'phases' => ['plan', 'implement']])->json('data.steps');

        $this->assertTrue(collect($steps)->firstWhere('id', 'scaffold')['selected']);
        $this->assertFalse(collect($steps)->firstWhere('id', 'prd')['selected']);
    }

    public function test_agents_are_told_the_limit(): void
    {
        $request = $this->newProject(['architecture', 'implement']);

        foreach (['architecture', 'scaffold', 'implement'] as $step) {
            $this->assertStringContainsString('at most 4 services', $request->runs()->where('step', $step)->first()->prompt, $step);
        }
    }

    public function test_too_many_containers_go_back_to_devops_until_merged(): void
    {
        $scaffolds = 0;
        $request = $this->newProject(['scaffold'], function (string $step) use (&$scaffolds) {
            if ($step === 'implement') { // the scaffold task text is matched as implement by the fake
                $this->compose(++$scaffolds === 1 ? 7 : 4);
            }
        });

        $this->assertSame(['scaffold', 'scaffold', 'handoff'], $this->steps($request->id));
        $second = $request->runs()->where('step', 'scaffold')->orderBy('id')->get()[1];
        $this->assertStringContainsString('7 services (app, mysql, redis, reverb, horizon, scheduler, nginx)', $second->prompt);
        $this->assertSame('devops', $second->agent->key);
    }

    public function test_after_two_tries_the_run_goes_on_and_says_so(): void
    {
        $request = $this->newProject(['scaffold'], fn () => $this->compose(5));

        $this->assertSame(['scaffold', 'scaffold', 'scaffold', 'handoff'], $this->steps($request->id));
        $last = $request->runs()->where('step', 'scaffold')->latest('id')->first();
        $this->assertTrue($last->events()->where('type', 'status')->get()->contains(fn ($e) => str_contains($e->payload['text'], 'Going on')));
    }

    public function test_other_request_types_and_no_limit_are_left_alone(): void
    {
        config(['ghost.max_containers' => 0]);
        $request = $this->newProject(['scaffold'], fn () => $this->compose(7));

        $this->assertSame(['scaffold', 'handoff'], $this->steps($request->id));
        $this->assertStringNotContainsString('## Containers', $request->runs()->where('step', 'scaffold')->sole()->prompt);
    }
}
