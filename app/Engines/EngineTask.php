<?php

namespace App\Engines;

final readonly class EngineTask
{
    /**
     * @param  string  $mode  read | edit | tests | infra | docs (read never touches files)
     */
    public function __construct(
        public string $workingDirectory,
        public string $prompt,
        public string $systemPrompt = '',
        public string $mode = 'read',
        public ?string $model = null,
        public ?string $effort = null,
        public ?string $resumeSession = null,
        public ?int $runId = null,
        public ?int $timeout = null,
    ) {}

    public function readOnly(): bool
    {
        return $this->mode === 'read';
    }

    /** Cache key the dashboard sets to stop this run (checked by the worker while the CLI runs). */
    public static function stopKey(int $runId): string
    {
        return "ghost:stop:run:$runId";
    }
}
