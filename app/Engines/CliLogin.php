<?php

namespace App\Engines;

/**
 * An engine whose official CLI has its own sign-in flow.
 * Ghost only starts these commands and relays the sign-in link and code; the CLI keeps its tokens.
 */
interface CliLogin
{
    /** @return list<string> */
    public function loginCommand(): array;

    /** @return list<string> */
    public function logoutCommand(): array;

    /** @return list<string> */
    public function statusCommand(): array;

    /** @return array{logged_in: bool, detail: ?string} */
    public function parseStatus(int $exitCode, string $output): array;

    /** True when the browser shows a code that must be pasted back into the CLI. */
    public function loginNeedsCode(): bool;
}
