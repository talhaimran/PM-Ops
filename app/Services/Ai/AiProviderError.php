<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * A failed provider call. The message is safe to show and log: never the response body, headers, endpoint path or key.
 * $tokensIn / $tokensOut estimate what the provider may still have billed (a timeout, or a reply that couldn't be read);
 * zero when it refused or failed (4xx, 5xx), which providers don't bill.
 */
class AiProviderError extends RuntimeException
{
    public function __construct(string $message, public readonly int $tokensIn = 0, public readonly int $tokensOut = 0)
    {
        parent::__construct($message);
    }
}
