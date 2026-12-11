<?php

namespace App\Engines;

final readonly class RouteDecision
{
    public function __construct(
        public string $engine,
        public string $tier,
        public ?string $model,
        public ?string $effort,
        public string $reason,
    ) {}
}
