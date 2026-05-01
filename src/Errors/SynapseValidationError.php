<?php

declare(strict_types=1);

namespace PyrxSynapse\Errors;

class SynapseValidationError extends SynapseError
{
    /** @var array<int, array{field: string, message: string}> */
    public readonly array $errors;

    /**
     * @param array<int, array{field: string, message: string}> $errors
     */
    public function __construct(
        string $message,
        int $status,
        ?string $errorCode = null,
        ?string $requestId = null,
        array $errors = [],
    ) {
        parent::__construct($message, $status, $errorCode, $requestId);
        $this->errors = $errors;
    }
}
