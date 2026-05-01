<?php

declare(strict_types=1);

namespace PyrxSynapse\Errors;

class SynapseError extends \RuntimeException
{
    public readonly int $status;
    public readonly ?string $errorCode;
    public readonly ?string $requestId;

    public function __construct(
        string $message,
        int $status,
        ?string $errorCode = null,
        ?string $requestId = null,
    ) {
        parent::__construct($message);
        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->requestId = $requestId;
    }

    /**
     * Map an HTTP status and response body to the appropriate error subclass.
     */
    public static function mapError(int $status, array $body, ?float $retryAfter = null): self
    {
        $detail = $body['detail'] ?? null;
        $message = is_string($detail) ? $detail : (is_string($body['message'] ?? null) ? $body['message'] : "HTTP {$status}");
        $code = array_key_exists('code', $body) ? (string) $body['code'] : null;
        $requestId = array_key_exists('request_id', $body) ? (string) $body['request_id'] : null;

        if ($status === 429) {
            return new SynapseRateLimitError(
                $message,
                $status,
                $code,
                $requestId,
                $retryAfter ?? 60.0,
            );
        }

        if ($status === 403 && $code === 'plan_limit_reached') {
            return new SynapsePlanLimitError(
                $message,
                $status,
                $code,
                $requestId,
                (string) ($body['limit_type'] ?? ''),
                self::safeInt($body['current'] ?? null),
                self::safeInt($body['maximum'] ?? null),
                (string) ($body['plan'] ?? ''),
            );
        }

        if ($status === 401 || $status === 403) {
            return new SynapseAuthError($message, $status, $code, $requestId);
        }

        if ($status === 422) {
            $errors = [];
            $rawErrors = $body['errors'] ?? null;
            if (is_array($rawErrors)) {
                foreach ($rawErrors as $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    $errors[] = [
                        'field' => (string) ($entry['field'] ?? ''),
                        'message' => (string) ($entry['message'] ?? $entry['msg'] ?? ''),
                    ];
                }
            }
            return new SynapseValidationError($message, $status, $code, $requestId, $errors);
        }

        return new self($message, $status, $code, $requestId);
    }

    private static function safeInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value;
        }
        return 0;
    }
}
