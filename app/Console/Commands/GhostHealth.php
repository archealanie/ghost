<?php

namespace App\Console\Commands;

use App\Services\HealthCheck;
use Illuminate\Console\Command;

class GhostHealth extends Command
{
    protected $signature = 'ghost:health';

    protected $description = 'Check the agent CLIs and API keys (run inside the worker container)';

    public function handle(HealthCheck $health): int
    {
        $result = $health->run();
        $this->table(['Engine', 'Enabled', 'OK', 'Version', 'Detail'], array_map(
            fn ($e) => [$e['label'], $e['enabled'] ? 'yes' : 'no', $e['ok'] ? 'yes' : 'no', $e['version'] ?? '', $e['detail'] ?? ''],
            $result['engines'],
        ));
        $this->line('git: '.($result['git'] ?? 'missing'));

        return self::SUCCESS;
    }
}
