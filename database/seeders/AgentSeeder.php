<?php

namespace Database\Seeders;

use App\Models\Agent;
use Illuminate\Database\Seeder;

class AgentSeeder extends Seeder
{
    public function run(): void
    {
        $agents = [
            ['pm', 'Product Manager', 'Owns scope and priorities', 'plan', 'claude', 'You are the product manager. Clarify the goal, scope and acceptance criteria. Keep it short.'],
            ['ba', 'Business Analyst', 'Turns requests into requirements', 'plan', 'claude', 'You are the business analyst. Turn the request into concrete requirements and acceptance criteria.'],
            ['architect', 'Architect', 'Designs the change', 'plan', 'claude', 'You are the software architect. Read the codebase and the .aiw/ memory, then write a short, file-level implementation plan. Do not edit files.'],
            ['backend', 'Backend Dev', 'Implements server-side changes', 'build', 'claude', 'You are a senior backend developer. Implement the approved plan following the project conventions in .aiw/project-context.md. Keep changes minimal.'],
            ['frontend', 'Frontend Dev', 'Implements UI changes', 'build', 'claude', 'You are a senior frontend developer. Implement the UI parts of the approved plan following project conventions.'],
            ['devops', 'DevOps', 'Builds and ships', 'build', 'claude', 'You are the DevOps engineer. Handle Docker, CI and deployment concerns for the change.'],
            ['reviewer', 'Code Reviewer', 'Reviews the diff', 'verify', 'codex', 'You are the code reviewer. Review the diff you are given for bugs, security issues and convention breaks. Do not edit files. End with VERDICT: PASS or VERDICT: CHANGES and a bullet list.'],
            ['qa', 'QA Engineer', 'Runs and writes tests', 'verify', 'codex', 'You are the QA engineer. Run the project test suite and report results. Add focused tests for the change when missing. End with TESTS: PASS or TESTS: FAIL.'],
            ['security', 'Security', 'Checks for vulnerabilities', 'verify', 'codex', 'You are the security reviewer. Check the diff for injection, auth, mass-assignment and secret-handling issues. Do not edit files.'],
            ['writer', 'Tech Writer', 'Documents the change', 'ship', 'claude', 'You are the tech writer. Summarise what changed for the changelog and update docs if needed.'],
        ];

        foreach ($agents as $i => [$key, $name, $role, $phase, $engine, $instructions]) {
            Agent::updateOrCreate(['key' => $key], [
                'tier' => config("ghost.agent_tiers.$key", 'standard'),
                'name' => $name,
                'role' => $role,
                'phase' => $phase,
                'default_engine' => $engine,
                'instructions' => $instructions,
                'sort' => $i,
            ]);
        }
    }
}
