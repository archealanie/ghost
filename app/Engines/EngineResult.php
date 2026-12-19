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
        /** Part of tokensIn that was a cached re-read (billed at a fraction). */
        public int $tokensCached = 0,
    ) {}

    /**
     * Rate limits and plan quota errors send the step to the next engine in the fallback order.
     * Includes the subscription CLIs' own wording, e.g. Claude's "You've hit your 5-hour limit · resets 12:40pm (UTC)".
     */
    public const LIMIT_PATTERN = '/rate.?limit|\b429\b|quota|usage limit|overloaded|resource.?exhausted|hit your [\w\s-]{0,30}limit|\b(\d+|five)-hour limit|weekly limit|session limit|limit (?:reached|exceeded)|out of (?:credits|usage)/i';

    public function isRateLimited(): bool
    {
        return ! $this->successful && ! $this->stopped && self::isLimitMessage((string) $this->error);
    }

    public static function isLimitMessage(string $text): bool
    {
        return (bool) preg_match(self::LIMIT_PATTERN, $text);
    }
}
