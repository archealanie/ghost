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
    ) {}
}
