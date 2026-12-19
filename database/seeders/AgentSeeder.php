<?php

namespace Database\Seeders;

use App\Models\Agent;
use App\Services\AgentDefaults;
use Illuminate\Database\Seeder;

class AgentSeeder extends Seeder
{
    public function run(): void
    {
        $i = 0;
        foreach (AgentDefaults::all() as $key => $a) {
            Agent::updateOrCreate(['key' => $key], [
                'name' => $a['name'],
                'role' => $a['role'],
                'phase' => $a['phase'],
                'default_engine' => config("ghost.agent_engines.$key", $a['engine']),
                'instructions' => $a['instructions'],
                'sort' => $i++,
            ]);
        }
    }
}
