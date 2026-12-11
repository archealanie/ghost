<?php

namespace App\Engines;

use Closure;

interface Engine
{
    public function key(): string;

    /** agent engines may edit the repo; chat engines only answer from the prompt. */
    public function kind(): string;

    /**
     * Run one agent task headless in the project folder.
     *
     * @param  Closure(string $type, array $payload): void  $onEvent  receives normalized events as they stream
     */
    public function run(EngineTask $task, Closure $onEvent): EngineResult;

    /**
     * Command that prints the CLI version, for the health check. Null for API engines.
     *
     * @return list<string>|null
     */
    public function versionCommand(): ?array;
}
