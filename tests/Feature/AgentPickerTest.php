<?php

namespace Tests\Feature;

use App\Enums\RequestType;
use App\Models\WorkRequest;
use App\Services\AgentPicker;
use App\Services\RequestClassifier;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\WorkflowTestCase;

/** Every request goes to the agent whose work it is, picked from its own words. */
class AgentPickerTest extends WorkflowTestCase
{
    #[DataProvider('builds')]
    public function test_the_words_of_a_request_pick_who_builds_it(string $agent, array $requests): void
    {
        foreach ($requests as $body) {
            $this->assertSame($agent, AgentPicker::builder($this->draft($body)), $body);
        }
    }

    public static function builds(): array
    {
        return [
            'frontend' => ['frontend', [
                'improve the theme', 'improve the theme/ui', 'Add holloween theme', 'I cant see the additional theme in dropdown',
                'Add forest and sunset in the back ground', 'I want you to add 2 more design mode', 'Remove the keyboard-focus outline',
                'Improve the design', 'Make the colours softer', 'Add an API settings page', 'Add a deploy button to the toolbar menu',
                'Add a documentation page', 'Use a wider container for the layout',
            ]],
            'backend' => ['backend', [
                'Fix rounding', 'Add CSV export of orders', 'Run the import as a background job', 'Design the database',
                'Return an error header from the API', 'Validate the input on the server', 'Fix the failing tests',
            ]],
            'devops' => ['devops', [
                'Auto update docker when files updated', 'Use a smaller Docker image', 'Add a GitHub Actions workflow', 'Set up CI/CD',
                'Deploy the app to a VPS', 'docker compose up --build --watch  I want this automatic once I build and run the docker',
                'Docker is not running', 'The port is already used', 'Port 8080 is already in use', 'The app won\'t start, address already in use',
                'EADDRINUSE on npm run dev', 'The mysql container keeps restarting',
            ]],
            'qa' => ['qa', ['Add tests for the cart', 'Write more unit tests', 'please run the tests', 'Test the app', 'Improve test coverage']],
            'writer' => ['writer', ['Update the README', 'Write API documentation', 'please add the missing docs', 'fix the README']],
            // More than documents or tests is asked: a developer does it.
            'more than tests' => ['frontend', ['Add tests and fix the login page', 'Update the README, then redesign the header']],
        ];
    }

    public function test_a_run_option_with_one_developer_still_sends_other_work_to_its_owner(): void
    {
        $this->assertSame('devops', AgentPicker::builder($this->draft('Port 8080 is already in use'), only: 'frontend'));
        $this->assertSame('devops', AgentPicker::builder($this->draft('Add a page'), 'Fix the docker compose file', 'frontend'));
        $this->assertSame('writer', AgentPicker::builder($this->draft('Update the README'), only: 'backend'));
        $this->assertSame('qa', AgentPicker::builder($this->draft('Add tests for the cart'), only: 'frontend'));
        // Between the two developers, the run option decides.
        $this->assertSame('frontend', AgentPicker::builder($this->draft('Add CSV export of orders'), only: 'frontend'));
        $this->assertSame('backend', AgentPicker::builder($this->draft('Improve the design'), only: 'backend'));
    }

    public function test_environment_problems_are_bugs(): void
    {
        $this->project->update(['kind' => 'brownfield']);
        foreach (['Docker is not running', 'The port is already used', 'The app won\'t start, address already in use'] as $body) {
            $this->assertSame(RequestType::Bugfix, app(RequestClassifier::class)->classify($this->project, $body), $body);
        }
    }

    public function test_a_bug_is_fixed_by_a_developer_even_when_you_ask_to_test(): void
    {
        $this->assertSame('backend', AgentPicker::builder($this->draft('Test the system. I got error "The title is required."', RequestType::Bugfix)));
    }

    #[DataProvider('questions')]
    public function test_a_question_goes_to_the_agent_who_knows(string $body, string $agent): void
    {
        $this->project->update(['kind' => 'brownfield']);
        $this->assertSame(RequestType::Question, app(RequestClassifier::class)->classify($this->project, $body));
        $this->assertSame($agent, AgentPicker::answerer($body));
    }

    public static function questions(): array
    {
        return array_map(null, [
            'what is the big border blue in input.', 'How do I add a theme?', 'whats next? should I run docker?', 'Do we have tests for the import?',
            'Audit the security', 'Do a security review', 'Is the upload secure?', 'What should I do next?', 'How does the login flow work',
        ], ['frontend', 'frontend', 'devops', 'qa', 'security', 'security', 'security', 'architect', 'architect']);
    }

    public function test_orders_are_not_questions(): void
    {
        $this->project->update(['kind' => 'brownfield']);
        foreach (['do the suggestion', 'when I click save, show a message', 'Can you add a dark mode?', 'how about we add a dark mode', 'Audit the uploads and fix what you find'] as $body) {
            $this->assertNotSame(RequestType::Question, app(RequestClassifier::class)->classify($this->project, $body), $body);
        }
        $this->assertSame(RequestType::Bugfix, app(RequestClassifier::class)->classify($this->project, 'I cant see the additional theme in dropdown'));
    }

    public function test_a_project_with_only_a_ui_goes_to_the_frontend_dev_unless_the_request_is_about_a_server(): void
    {
        $dir = $this->dir.'/ui-only';
        File::ensureDirectoryExists("$dir/src");
        File::put("$dir/package.json", json_encode(['devDependencies' => ['vue' => '^3', 'vite' => '^8']]));
        $this->project->update(['path' => $dir]);

        $this->assertSame('frontend', AgentPicker::builder($this->draft('Add two player')));
        $this->assertSame('backend', AgentPicker::builder($this->draft('Save the scores through an API')));
        // A new project may still get its server.
        $this->assertSame('backend', AgentPicker::builder($this->draft('Add two player', RequestType::NewProject)));

        File::ensureDirectoryExists("$dir/backend");
        $this->assertSame('backend', AgentPicker::builder($this->draft('Add two player')));
        File::deleteDirectory("$dir/backend");
        File::put("$dir/composer.json", '{}');
        $this->assertSame('backend', AgentPicker::builder($this->draft('Add two player')));
    }

    public function test_a_story_counts_before_the_request_it_belongs_to(): void
    {
        $request = $this->draft('Let people pick a theme, with Docker', RequestType::Feature);

        $this->assertSame('backend', AgentPicker::builder($request, 'API endpoint for preferences'));
        $this->assertSame('frontend', AgentPicker::builder($request, 'Remember the choice'));
        $this->assertSame('devops', AgentPicker::builder($request, 'Docker Compose setup'));

        // An app that runs in Docker is not DevOps work as a whole.
        $this->assertSame('backend', AgentPicker::builder($this->draft('Build an order tracker with Docker', RequestType::NewProject)));
        $this->assertSame('backend', AgentPicker::builder($this->draft('Build an order tracker with Docker', RequestType::NewProject), 'Import orders'));
    }

    #[DataProvider('runs')]
    public function test_implement_and_review_runs_the_right_agent(string $body, array $agents): void
    {
        $this->assertSame($agents, $this->agentsOf($body, ['implement', 'review']));
    }

    public static function runs(): array
    {
        return [
            ['improve the theme', ['frontend', 'reviewer']],
            ['Use a smaller Docker image', ['devops', 'reviewer']],
            ['Update the README', ['writer', 'reviewer']],
            ['Rename the Foo label to Bar in the API', ['backend', 'reviewer']],
        ];
    }

    public function test_security_checks_a_sensitive_change_when_the_plan_was_skipped(): void
    {
        $this->assertSame(['backend', 'security'], $this->agentsOf('Let the admin reset a password', ['implement', 'security']));
        $this->assertSame(['backend'], $this->agentsOf('Rename the CSV export', ['implement', 'security']));
    }

    /** @return list<string> */
    private function agentsOf(string $body, array $phases): array
    {
        $this->fakeAgents();
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => $body, 'type' => 'adjustment', 'phases' => $phases, 'suggest_git' => false])->assertCreated()->json('data.id');

        return WorkRequest::find($id)->runs()->orderBy('id')->get()->map(fn ($r) => $r->agent->key)->all();
    }

    private function draft(string $body, RequestType $type = RequestType::Adjustment): WorkRequest
    {
        $request = new WorkRequest(['type' => $type, 'title' => $body, 'body' => $body]);
        $request->setRelation('project', $this->project);

        return $request;
    }
}
