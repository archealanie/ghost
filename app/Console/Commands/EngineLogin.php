<?php

namespace App\Console\Commands;

use App\Services\EngineAuth;
use Illuminate\Console\Command;

/** Internal: drives one dashboard sign-in. Started by EngineAuthJob in the worker's engine-auth process. */
class EngineLogin extends Command
{
    protected $signature = 'ghost:engine-login {engine} {session}';

    protected $description = 'Run a CLI sign-in started from the Engines screen';

    protected $hidden = true;

    public function handle(EngineAuth $auth): int
    {
        $auth->runSession($this->argument('engine'), $this->argument('session'));

        return self::SUCCESS;
    }
}
