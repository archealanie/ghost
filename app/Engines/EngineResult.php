<?php

namespace App\Engines;

final readonly class EngineResult
{
    public function __construct(
        public bool $successful,
        public string $output,
        public ?int $exitCode = null,
        public int $tokensIn = 0,
        public int $tokensOut = 0,
        public ?string $error = null,
        public ?string $sessionId = null,
        public ?string $model = null,
        public bool $stopped = false,
        public float $costUsd = 0.0,
    ) {}

    /** Rate limits and quota errors send the step to the next engine in the fallback order. */
    public function isRateLimited(): bool
    {
        return ! $this->successful && ! $this->stopped
            && (bool) preg_match('/rate.?limit|429|quota|usage limit|overloaded|resource.?exhausted/i', (string) $this->error);
    }
}
