<?php

namespace App\Engines;

use Closure;

interface Engine
{
    public function key(): string;

    /**
     * Run one agent task headless in the project folder.
     *
     * @param  Closure(string $type, array $payload): void  $onEvent  receives normalized events as they stream
     */
    public function run(EngineTask $task, Closure $onEvent): EngineResult;
}
