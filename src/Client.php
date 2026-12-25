<?php

declare(strict_types=1);

namespace PyrxSynapse;

use PyrxSynapse\Errors\SynapseError;
use PyrxSynapse\Errors\SynapseRateLimitError;

class Client
{
    public const VERSION = '0.1.0';
    public const DEFAULT_BASE_URL = 'https://synapse-api.pyrx.tech';
    public const DEFAULT_TIMEOUT = 30;
    public const DEFAULT_MAX_RETRIES = 3;

    private const RETRYABLE_STATUSES = [429, 500, 502, 503, 504];
    private const MAX_BACKOFF_SEC = 30.0;
    private const JITTER_MAX_SEC = 0.5;

    /**
     * curl error codes that are retryable (timeout, connection refused, etc.)
     */
    private const RETRYABLE_CURL_ERRORS = [
        CURLE_COULDNT_CONNECT,
        CURLE_OPERATION_TIMEDOUT,
        CURLE_GOT_NOTHING,
        CURLE_RECV_ERROR,
        CURLE_SEND_ERROR,
    ];

    private string $apiKey;
    private string $workspaceId;
    private string $baseUrl;
    private int $timeout;
    private int $maxRetries;

    public string $environment;
    public ContactsClient $contacts;
    public TemplatesClient $templates;

    public function __construct(
        string $apiKey,
        string $workspaceId,
        string $baseUrl = self::DEFAULT_BASE_URL,
        int $timeout = self::DEFAULT_TIMEOUT,
        int $maxRetries = self::DEFAULT_MAX_RETRIES,
    ) {
        if (trim($apiKey) === '') {
            throw new \InvalidArgumentException('Synapse: api_key is required');
        }
        if (trim($workspaceId) === '') {
            throw new \InvalidArgumentException('Synapse: workspace_id is required');
        }

        $this->apiKey = $apiKey;
        $this->workspaceId = $workspaceId;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = $timeout;
        $this->maxRetries = $maxRetries;
        $this->environment = $this->detectEnvironment($apiKey);
        $this->contacts = new ContactsClient($this);
        $this->templates = new TemplatesClient($this);
    }

    // -- Track ---------------------------------------------------------------

    /**
     * Track an event for a contact.
     */
    public function track(
        string $externalId,
        string $eventName,
        ?array $attributes = null,
        ?array $contact = null,
        ?string $idempotencyKey = null,
        ?string $occurredAt = null,
    ): array {
        $body = [
            'external_id' => $externalId,
            'event_name' => $eventName,
        ];
        if ($attributes !== null) {
            $body['attributes'] = $attributes;
        }
        if ($contact !== null) {
            $body['contact'] = $contact;
        }
        if ($idempotencyKey !== null) {
            $body['idempotency_key'] = $idempotencyKey;
        }
        if ($occurredAt !== null) {
            $body['occurred_at'] = $occurredAt;
        }

        return $this->request('POST', '/v1/events', body: $body);
    }

    /**
     * Track a batch of events.
     */
    public function trackBatch(array $events): array
    {
        return $this->request('POST', '/v1/events/batch', body: ['events' => $events]);
    }

    // -- Identify ------------------------------------------------------------

    /**
     * Identify (create or update) a contact.
     */
    public function identify(
        string $externalId,
        ?string $email = null,
        ?string $phone = null,
        ?string $firstName = null,
        ?string $lastName = null,
        ?string $timezone = null,
        ?string $locale = null,
        ?array $properties = null,
        ?array $tags = null,
    ): array {
        $body = ['external_id' => $externalId];
        if ($email !== null) {
            $body['email'] = $email;
        }
        if ($phone !== null) {
            $body['phone'] = $phone;
        }
        if ($firstName !== null) {
            $body['first_name'] = $firstName;
        }
        if ($lastName !== null) {
            $body['last_name'] = $lastName;
        }
        if ($timezone !== null) {
            $body['timezone'] = $timezone;
        }
        if ($locale !== null) {
            $body['locale'] = $locale;
        }
        if ($properties !== null) {
            $body['properties'] = $properties;
        }
        if ($tags !== null) {
            $body['tags'] = $tags;
        }

        return $this->request('POST', '/v1/contacts', body: $body);
    }

    /**
     * Identify a batch of contacts.
     */
    public function identifyBatch(array $contacts, ?string $onConflict = null): array
    {
        $body = ['contacts' => $contacts];
        if ($onConflict !== null) {
            $body['on_conflict'] = $onConflict;
        }

        return $this->request('POST', '/v1/contacts/bulk', body: $body);
    }

    // -- Send ----------------------------------------------------------------

    /**
     * Send a transactional email.
     *
     * When $idempotencyKey is null or an empty string, a UUID v4 is generated
     * once per call and sent as `idempotency_key`. The body is built once, so
     * every automatic retry of this call carries the same key and the server
     * (which dedupes /v1/send for 24 h) never sends a duplicate email.
     */
    public function sendEmail(
        string $templateSlug,
        array $to,
        ?array $attributes = null,
        ?string $idempotencyKey = null,
    ): array {
        $body = [
            'template_slug' => $templateSlug,
            'to' => $to,
        ];
        if ($attributes !== null) {
            $body['attributes'] = $attributes;
        }
        $body['idempotency_key'] = ($idempotencyKey === null || $idempotencyKey === '')
            ? self::generateIdempotencyKey()
            : $idempotencyKey;

        return $this->request('POST', '/v1/send', body: $body);
    }

    // -- HTTP ----------------------------------------------------------------

    /**
     * Perform an HTTP request with retry logic.
     *
     * @internal Used by sub-clients. Public for sub-client access only.
     */
    public function request(string $method, string $path, ?array $body = null, ?array $params = null): array|null
    {
        $url = $this->buildUrl($path, $params);
        $lastError = null;

        for ($attempt = 0; $attempt <= $this->maxRetries; $attempt++) {
            try {
                return $this->executeRequest($method, $url, $body);
            } catch (SynapseError $e) {
                $lastError = $e;
                if (!in_array($e->status, self::RETRYABLE_STATUSES, true) || $attempt >= $this->maxRetries) {
                    throw $e;
                }
                $this->sleep($this->backoffDelay($attempt, $e));
            } catch (\RuntimeException $e) {
                // curl connection errors wrapped as RuntimeException
                $lastError = $e;
                if ($attempt >= $this->maxRetries) {
                    throw $e;
                }
                $this->sleep($this->backoffDelay($attempt));
            }
        }

        if ($lastError !== null) {
            throw $lastError;
        }

        return null; // unreachable
    }

    // -- Private helpers ------------------------------------------------------

    /**
     * Generate a random (version 4, RFC 4122) UUID string.
     */
    private static function generateIdempotencyKey(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40); // version 4
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80); // variant 10xx

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function detectEnvironment(string $apiKey): string
    {
        if (str_starts_with($apiKey, 'psk_test_')) {
            return 'test';
        }
        if (str_starts_with($apiKey, 'psk_live_')) {
            return 'live';
        }
        return 'unknown';
    }

    private function buildUrl(string $path, ?array $params): string
    {
        $url = $this->baseUrl . $path;
        if ($params !== null && count($params) > 0) {
            $url .= '?' . http_build_query($params);
        }
        return $url;
    }

    /**
     * @return array<string, string>
     */
    private function defaultHeaders(): array
    {
        return [
            'X-Workspace-Id' => $this->workspaceId,
            'X-Api-Key' => $this->apiKey,
            'Content-Type' => 'application/json',
            'User-Agent' => 'pyrx-synapse-php/' . self::VERSION,
        ];
    }

    /**
     * Execute a single HTTP request via curl.
     */
    protected function executeRequest(string $method, string $url, ?array $body): array|null
    {
        $ch = curl_init();

        $headers = [];
        foreach ($this->defaultHeaders() as $name => $value) {
            $headers[] = "{$name}: {$value}";
        }

        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            CURLOPT_HEADER => true,
        ]);

        switch (strtoupper($method)) {
            case 'GET':
                curl_setopt($ch, CURLOPT_HTTPGET, true);
                break;
            case 'POST':
                curl_setopt($ch, CURLOPT_POST, true);
                if ($body !== null) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, self::jsonEncode($body));
                }
                break;
            case 'PUT':
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
                if ($body !== null) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, self::jsonEncode($body));
                }
                break;
            case 'PATCH':
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PATCH');
                if ($body !== null) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, self::jsonEncode($body));
                }
                break;
            case 'DELETE':
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
                if ($body !== null) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, self::jsonEncode($body));
                }
                break;
            default:
                unset($ch);
                throw new \InvalidArgumentException("Unsupported HTTP method: {$method}");
        }

        $rawResponse = curl_exec($ch);

        if ($rawResponse === false) {
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            unset($ch);
            throw new \RuntimeException("Curl error ({$errno}): {$error}");
        }

        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        unset($ch);

        $responseHeaders = substr((string) $rawResponse, 0, $headerSize);
        $responseBody = substr((string) $rawResponse, $headerSize);

        return $this->handleResponse($status, $responseBody, $responseHeaders);
    }

    /**
     * JSON-encode ensuring empty associative arrays become {} not [].
     */
    private static function jsonEncode(mixed $data): string
    {
        return json_encode(self::emptyArraysToObjects($data));
    }

    private static function emptyArraysToObjects(mixed $data): mixed
    {
        if (!is_array($data)) return $data;
        if ($data === []) return new \stdClass;
        if (array_is_list($data)) {
            return array_map([self::class, 'emptyArraysToObjects'], $data);
        }
        return array_map([self::class, 'emptyArraysToObjects'], $data);
    }

    private function handleResponse(int $status, string $responseBody, string $responseHeaders): array|null
    {
        if ($status === 204) {
            return null;
        }

        $body = json_decode($responseBody, true);
        if (!is_array($body)) {
            $body = [];
        }

        if ($status >= 400) {
            $retryAfter = $this->parseRetryAfterHeader($responseHeaders);
            throw SynapseError::mapError($status, $body, $retryAfter);
        }

        return $body;
    }

    private function parseRetryAfterHeader(string $headers): ?float
    {
        if (preg_match('/^retry-after:\s*(\S+)/mi', $headers, $matches)) {
            return (float) $matches[1];
        }
        return null;
    }

    private function backoffDelay(int $attempt, ?SynapseError $error = null): float
    {
        if ($error instanceof SynapseRateLimitError && $error->retryAfter > 0) {
            return $error->retryAfter + (mt_rand() / mt_getrandmax()) * self::JITTER_MAX_SEC;
        }

        $exponential = 1.0 * (2 ** $attempt);
        $capped = min($exponential, self::MAX_BACKOFF_SEC);
        return $capped + (mt_rand() / mt_getrandmax()) * self::JITTER_MAX_SEC;
    }

    /**
     * Sleep wrapper for testability.
     */
    protected function sleep(float $seconds): void
    {
        usleep((int) ($seconds * 1_000_000));
    }
}
