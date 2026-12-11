<?php

namespace Database\Seeders;

use App\Enums\ApprovalStatus;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Enums\RunStatus;
use App\Models\Agent;
use App\Models\Project;
use App\Services\ProjectIndexer;
use App\Services\ProjectMemory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;

/**
 * Demo data for screenshots and a first look: `php artisan db:seed --class=DemoSeeder`.
 * Creates sample folders under the first GHOST_PROJECTS_ROOT and a feature run mid-flight.
 * No agent CLI is called.
 */
class DemoSeeder extends Seeder
{
    public function run(ProjectMemory $memory, ProjectIndexer $indexer): void
    {
        $this->call(AgentSeeder::class);
        $root = rtrim((string) (config('ghost.projects_roots')[0] ?? sys_get_temp_dir().'/ghost-projects'), '/');

        $clinic = $this->project($root, 'clinic-booking', ['laravel', 'vue', 'tailwind', 'docker', 'git'], $memory, $indexer);
        $this->project($root, 'inventory-api', ['laravel', 'docker', 'git'], $memory, $indexer);
        $this->project($root, 'marketing-site', ['vue', 'tailwind', 'git'], $memory, $indexer);

        File::put($clinic->memoryPath('project-context.md'), "---\ntitle: Project context\ntype: context\n---\n\n# clinic-booking\n\nAppointment booking for small clinics. Patients book online, staff manage the calendar, admins configure clinic settings.\n\n## Stack\n- Laravel 13, PHP 8.3, MySQL 8, Redis\n- Vue 3 script setup, Pinia, Vue Router, Tailwind 4\n\n## Conventions\n- Business logic in app/Services, controllers stay thin\n- Validation in Form Requests, responses through API Resources\n- Every list endpoint: check for N+1, add an index if filtered\n\n## Commands\n- Tests: docker compose exec app php artisan test\n");
        File::put($clinic->memoryPath('learnings.md'), "---\ntitle: Learnings\ntype: learnings\n---\n\n# Learnings\n\n- Appointment times are stored in UTC; display in the clinic timezone.\n- Do not use Carbon::now() in tests; use \$this->travelTo().\n- The staff calendar endpoint is hot: always eager-load patient and service.\n");

        $a = Agent::all()->keyBy('key');
        $req = $clinic->workRequests()->create([
            'type' => RequestType::Feature, 'workflow' => 'feature',
            'title' => 'SMS appointment reminders',
            'body' => 'Send patients an SMS reminder 24 hours before their appointment. Clinic admins can turn reminders on or off and edit the message template. Skip cancelled appointments. Log every send.',
            'engine_mode' => 'auto', 'gates' => ['plan' => true, 'architecture' => true, 'review' => false, 'merge' => true],
            'overrides' => ['agents' => []], 'budget_tokens' => 800000,
            'status' => RequestStatus::Running, 'current_step' => 'implement',
            'branch' => 'aiw/1-sms-appointment-reminders', 'base_branch' => 'main',
        ]);

        $req->forceFill(['created_at' => now()->subMinutes(30)])->save();

        $brief = "# Brief: SMS reminders\n\n## Story 1: Queue reminders 24h ahead\nGiven an appointment tomorrow, when the scheduler runs, then one reminder is queued. Security: no\n\n## Story 2: Reminder settings page\nGiven a clinic admin, when they toggle reminders and edit the template, then it is saved. Security: yes\n\n## Story 3: Skip cancelled appointments\nGiven a cancelled appointment, then no reminder is sent. Security: no\n\nCOMPLEXITY: low";
        $stories = $memory->splitStories($req, $brief);
        $req->putState(['stories' => $stories, 'story' => 0, 'loops' => [], 'messages' => [], 'flags' => ['security' => true], 'complexity' => 'low']);
        $memory->writeRunFile($req, 'request.md', $req->title, $req->body);
        $memory->writeRunFile($req, 'brief.md', 'Brief', $brief);
        $adr = $memory->writeAdr($clinic, "# SMS behind a gateway interface\n\n## Context\nWe need to send SMS reminders without tying the code to one provider.\n\n## Decision\nSmsGateway interface with a log driver for local and a provider driver selected by config. Reminders are queued jobs on Redis.\n\n## Consequences\nProvider credentials live only in .env. Tests run offline with the log driver.");

        $t = now()->subMinutes(29);
        $runs = [
            ['brief', 'ba', 'claude', 'sonnet', 'standard', 'Wrote 3 stories with acceptance criteria.', '.aiw/runs/1/brief.md', 192, 61200, 8400, null],
            ['architecture', 'architect', 'claude', 'opus', 'deep', 'ADR: SMS behind a gateway interface.', $adr, 400, 88400, 11800, null],
            ['implement', 'backend', 'claude', 'sonnet', 'standard', null, null, 540, 182400, 21300, 1],
        ];
        $created = [];
        foreach ($runs as [$step, $agent, $engine, $model, $tier, $out, $artifact, $secs, $in, $outTok, $story]) {
            $created[$step] = $run = $req->runs()->create([
                'agent_id' => $a[$agent]->id, 'step' => $step, 'story' => $story, 'engine' => $engine, 'model' => $model, 'tier' => $tier,
                'status' => $out ? RunStatus::Succeeded : RunStatus::Running, 'prompt' => "# Task\n…", 'output' => $out, 'artifact' => $artifact,
                'tokens_in' => $in, 'tokens_out' => $outTok, 'started_at' => $t, 'finished_at' => $out ? $t->copy()->addSeconds($secs) : null,
            ]);
            $t = $t->copy()->addSeconds($secs + 30);
        }

        $req->approvals()->create(['agent_run_id' => $created['brief']->id, 'kind' => 'plan', 'title' => 'Approve the plan and stories', 'details' => $brief, 'status' => ApprovalStatus::Approved, 'decided_at' => now()->subMinutes(24)]);
        $req->approvals()->create(['agent_run_id' => $created['architecture']->id, 'kind' => 'architecture', 'title' => 'Approve the architecture and ADRs', 'details' => 'ADR: SMS behind a gateway interface', 'status' => ApprovalStatus::Approved, 'feedback' => 'Use the queue, not a cron loop.', 'decided_at' => now()->subMinutes(17)]);

        $impl = $created['implement'];
        $ev = fn (string $type, array $p) => $impl->events()->create(['type' => $type, 'payload' => $p]);
        $ev('status', ['text' => 'Routed to Claude sonnet (agent default, tier standard)', 'model' => 'sonnet']);
        $ev('message', ['text' => 'Picking up story 1. Plan: Reminder model and migration, a queued SendAppointmentReminder job, an SmsGateway interface with a log driver for local.']);
        $ev('tool', ['name' => 'Read', 'input' => '.aiw/adr/001-sms-behind-a-gateway-interface.md']);
        $ev('tool', ['name' => 'Grep', 'input' => '"Appointment" in app/']);
        $ev('command', ['command' => 'php artisan make:model Reminder -m', 'exit_code' => 0, 'output' => 'INFO  Model [app/Models/Reminder.php] created successfully.']);
        $ev('diff', ['files' => [['path' => 'database/migrations/2026_12_11_080112_create_reminders_table.php', 'added' => 6, 'removed' => 0, 'lines' => [
            " Schema::create('reminders', function (Blueprint \$table) {", '+    $table->id();', "+    \$table->foreignId('appointment_id')->constrained()->cascadeOnDelete();", "+    \$table->string('status')->default('queued');", "+    \$table->timestamp('sent_at')->nullable();", '+    $table->timestamps();', "+    \$table->index(['status', 'created_at']);", ' });',
        ]]]]);
        $ev('command', ['command' => 'php artisan test --filter=Reminder', 'exit_code' => 1, 'output' => "FAIL  Tests\\Feature\\ReminderTest\n  ✗ skips cancelled appointments\n    Expected 0 jobs, 1 dispatched."]);
        $ev('message', ['text' => 'One failure: cancelled appointments are still queued. Adding a status filter in QueueDueReminders.']);
        $ev('diff', ['files' => [['path' => 'app/Jobs/QueueDueReminders.php', 'added' => 1, 'removed' => 0, 'lines' => ['     Appointment::query()', "         ->whereBetween('starts_at', [\$from, \$to])", "+        ->where('status', '!=', AppointmentStatus::Cancelled)", '         ->chunkById(200, fn ($batch) => $batch->each(...));']]]]);
        $ev('command', ['command' => 'php artisan test --filter=Reminder', 'exit_code' => 0, 'output' => "PASS  Tests\\Feature\\ReminderTest\n  ✓ queues a reminder 24h before the appointment\n  ✓ skips cancelled appointments\n\nTests: 3 passed (9 assertions)"]);

        $clinic->learnings()->create(['work_request_id' => $req->id, 'text' => 'Reminder jobs must use withoutOverlapping() or reminders can double-send when a run is slow.', 'status' => 'pending']);
        $clinic->learnings()->create(['work_request_id' => $req->id, 'text' => 'Clinic settings forms use the useClinicSettings composable; do not call the API from the page directly.', 'status' => 'pending']);

        // A finished run on another project so Runs and Projects have history.
        $inv = Project::where('name', 'inventory-api')->first();
        $done = $inv->workRequests()->create([
            'type' => RequestType::Bugfix, 'workflow' => 'bugfix', 'title' => 'Stock count goes negative on concurrent orders',
            'body' => 'Two orders at once can push stock below zero.', 'engine_mode' => 'auto', 'status' => RequestStatus::Completed,
            'branch' => 'aiw/2-stock-count-goes-negative', 'base_branch' => 'main', 'budget_tokens' => 800000,
        ]);
        foreach ([['reproduce', 'qa', 'codex'], ['implement', 'backend', 'claude'], ['review', 'reviewer', 'codex'], ['verify', 'qa', 'codex'], ['docs', 'writer', 'claude']] as $i => [$step, $agent, $engine]) {
            $done->runs()->create(['agent_id' => $a[$agent]->id, 'step' => $step, 'engine' => $engine, 'tier' => 'standard', 'status' => RunStatus::Succeeded, 'prompt' => '…', 'output' => 'ok',
                'tokens_in' => 40000, 'tokens_out' => 5000, 'started_at' => now()->subHours(3)->addMinutes($i * 4), 'finished_at' => now()->subHours(3)->addMinutes($i * 4 + 3)]);
        }
        $done->forceFill(['updated_at' => now()->subHours(3)->addMinutes(21)])->save();
    }

    private function project(string $root, string $name, array $stack, ProjectMemory $memory, ProjectIndexer $indexer): Project
    {
        $path = "$root/$name";
        File::ensureDirectoryExists("$path/app/Models");
        File::put("$path/app/Models/Appointment.php", "<?php\n\nnamespace App\\Models;\n\nclass Appointment extends Model\n{\n    public function patient() {}\n}\n");
        File::put("$path/README.md", "# $name\n");
        File::put("$path/composer.json", '{"require":{"laravel/framework":"^13.0"}}');

        $project = Project::updateOrCreate(['path' => $path], ['name' => $name, 'kind' => 'brownfield', 'default_engine' => 'claude', 'stack' => $stack, 'onboarded_at' => now()->subDays(2)]);
        $memory->seed($project, $stack);
        $indexer->index($project);

        return $project;
    }
}
