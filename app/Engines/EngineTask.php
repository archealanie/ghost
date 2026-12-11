<?php

namespace App\Engines;

final readonly class EngineTask
{
    public function __construct(
        public string $workingDirectory,
        public string $prompt,
        public string $systemPrompt = '',
        public bool $readOnly = false,
        public ?int $timeout = null,
    ) {}
}
