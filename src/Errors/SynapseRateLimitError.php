<?php

declare(strict_types=1);

namespace PyrxSynapse\Errors;

class SynapseRateLimitError extends SynapseError
{
    public readonly float $retryAfter;

    public function __construct(
        string $message,
        int $status,
        ?string $errorCode = null,
        ?string $requestId = null,
        float $retryAfter = 60.0,
    ) {
        parent::__construct($message, $status, $errorCode, $requestId);
        $this->retryAfter = $retryAfter;
    }
}
