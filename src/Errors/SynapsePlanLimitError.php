<?php

declare(strict_types=1);

namespace PyrxSynapse\Errors;

class SynapsePlanLimitError extends SynapseError
{
    public readonly string $limitType;
    public readonly int $current;
    public readonly int $maximum;
    public readonly string $plan;

    public function __construct(
        string $message,
        int $status,
        ?string $errorCode = null,
        ?string $requestId = null,
        string $limitType = '',
        int $current = 0,
        int $maximum = 0,
        string $plan = '',
    ) {
        parent::__construct($message, $status, $errorCode, $requestId);
        $this->limitType = $limitType;
        $this->current = $current;
        $this->maximum = $maximum;
        $this->plan = $plan;
    }
}
