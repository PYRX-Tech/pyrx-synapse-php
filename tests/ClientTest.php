<?php

declare(strict_types=1);

namespace PyrxSynapse\Tests;

use PHPUnit\Framework\TestCase;
use PyrxSynapse\Client;
use PyrxSynapse\ContactsClient;
use PyrxSynapse\TemplatesClient;
use PyrxSynapse\Errors\SynapseAuthError;
use PyrxSynapse\Errors\SynapseError;
use PyrxSynapse\Errors\SynapseRateLimitError;
use PyrxSynapse\Errors\SynapseValidationError;

/**
 * Testable client that intercepts executeRequest to avoid real HTTP calls.
 */
class TestableClient extends Client
{
    /** @var array[] Queue of responses: ['status' => int, 'body' => string, 'headers' => string] */
    public array $responses = [];

    /** @var array[] Recorded requests: ['method' => string, 'url' => string, 'body' => ?array] */
    public array $requests = [];

    public int $sleepCallCount = 0;

    protected function executeRequest(string $method, string $url, ?array $body): array|null
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'body' => $body];

        if (empty($this->responses)) {
            throw new \RuntimeException('No mock responses queued');
        }

        $response = array_shift($this->responses);
        $status = $response['status'];
        $responseBody = $response['body'] ?? '{}';
        $responseHeaders = $response['headers'] ?? '';

        // Reproduce handleResponse logic via reflection
        $reflMethod = new \ReflectionMethod(Client::class, 'handleResponse');
        return $reflMethod->invoke($this, $status, $responseBody, $responseHeaders);
    }

    protected function sleep(float $seconds): void
    {
        $this->sleepCallCount++;
        // No-op in tests
    }
}

class ClientTest extends TestCase
{
    private const API_KEY = 'psk_test_abc123';
    private const WORKSPACE_ID = 'ws_test_1';
    private const BASE_URL = 'https://api.test.local';

    private function makeClient(): TestableClient
    {
        return new TestableClient(
            apiKey: self::API_KEY,
            workspaceId: self::WORKSPACE_ID,
            baseUrl: self::BASE_URL,
            timeout: 5,
            maxRetries: 1,
        );
    }

    // -- Constructor -----------------------------------------------------------

    public function testThrowsWhenApiKeyEmpty(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('api_key');
        new Client(apiKey: '', workspaceId: self::WORKSPACE_ID);
    }

    public function testThrowsWhenWorkspaceIdEmpty(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('workspace_id');
        new Client(apiKey: self::API_KEY, workspaceId: '');
    }

    public function testDetectsTestEnvironment(): void
    {
        $client = new Client(apiKey: 'psk_test_abc', workspaceId: 'ws_1');
        $this->assertSame('test', $client->environment);
    }

    public function testDetectsLiveEnvironment(): void
    {
        $client = new Client(apiKey: 'psk_live_abc', workspaceId: 'ws_1');
        $this->assertSame('live', $client->environment);
    }

    public function testDetectsUnknownEnvironment(): void
    {
        $client = new Client(apiKey: 'custom_key', workspaceId: 'ws_1');
        $this->assertSame('unknown', $client->environment);
    }

    public function testStripsTrailingSlashFromBaseUrl(): void
    {
        $client = $this->makeClient();
        // The base_url has no trailing slash internally; we verify via a request URL
        $client->responses[] = ['status' => 200, 'body' => '{"event_id":"e1","status":"ok"}'];
        $client->track('u1', 'test');
        $this->assertStringStartsWith(self::BASE_URL . '/v1/events', $client->requests[0]['url']);
        $this->assertStringNotContainsString('//', substr($client->requests[0]['url'], 8));
    }

    public function testExposesSubClients(): void
    {
        $client = new Client(apiKey: self::API_KEY, workspaceId: self::WORKSPACE_ID);
        $this->assertInstanceOf(ContactsClient::class, $client->contacts);
        $this->assertInstanceOf(TemplatesClient::class, $client->templates);
    }

    // -- Track -----------------------------------------------------------------

    public function testTrackSendsCorrectRequest(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => '{"event_id":"evt_1","status":"accepted"}'];

        $result = $client->track('user_1', 'purchase');

        $this->assertSame('evt_1', $result['event_id']);
        $this->assertSame('accepted', $result['status']);
        $this->assertSame('POST', $client->requests[0]['method']);
        $this->assertStringEndsWith('/v1/events', $client->requests[0]['url']);
    }

    public function testTrackSendsOnlyNonNullFields(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => '{"event_id":"e1","status":"ok"}'];

        $client->track('u1', 'click');

        $body = $client->requests[0]['body'];
        $this->assertArrayHasKey('external_id', $body);
        $this->assertArrayHasKey('event_name', $body);
        $this->assertArrayNotHasKey('attributes', $body);
        $this->assertArrayNotHasKey('contact', $body);
        $this->assertArrayNotHasKey('idempotency_key', $body);
        $this->assertArrayNotHasKey('occurred_at', $body);
    }

    public function testTrackIncludesOptionalFields(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => '{"event_id":"e1","status":"ok"}'];

        $client->track(
            'u1',
            'purchase',
            attributes: ['amount' => 99],
            idempotencyKey: 'idk_1',
            occurredAt: '2026-01-01T00:00:00Z',
        );

        $body = $client->requests[0]['body'];
        $this->assertSame(['amount' => 99], $body['attributes']);
        $this->assertSame('idk_1', $body['idempotency_key']);
        $this->assertSame('2026-01-01T00:00:00Z', $body['occurred_at']);
    }

    // -- Track Batch -----------------------------------------------------------

    public function testTrackBatch(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => '{"accepted":2,"rejected":0}'];

        $events = [
            ['external_id' => 'u1', 'event_name' => 'click'],
            ['external_id' => 'u2', 'event_name' => 'view'],
        ];
        $result = $client->trackBatch($events);

        $this->assertSame(2, $result['accepted']);
        $this->assertSame(0, $result['rejected']);
        $this->assertSame('POST', $client->requests[0]['method']);
        $this->assertStringEndsWith('/v1/events/batch', $client->requests[0]['url']);
    }

    // -- Identify --------------------------------------------------------------

    public function testIdentify(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => json_encode([
            'id' => 'c_1', 'external_id' => 'u_1', 'email' => 'a@b.com',
            'created_at' => '2026-01-01', 'updated_at' => '2026-01-01',
        ])];

        $result = $client->identify('u_1', email: 'a@b.com');

        $this->assertSame('c_1', $result['id']);
        $this->assertSame('u_1', $result['external_id']);
        $this->assertSame('a@b.com', $result['email']);
    }

    // -- Identify Batch --------------------------------------------------------

    public function testIdentifyBatch(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => json_encode([
            'total' => 2, 'created' => 1, 'updated' => 1, 'skipped' => 0, 'errors' => [],
        ])];

        $result = $client->identifyBatch([['external_id' => 'u1']]);

        $this->assertSame(2, $result['total']);
        $this->assertSame(1, $result['created']);
    }

    // -- Send Email ------------------------------------------------------------

    public function testSendEmail(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => '{"email_log_id":"el_1","status":"queued"}'];

        $result = $client->sendEmail('welcome', ['email' => 'a@b.com']);

        $this->assertSame('el_1', $result['email_log_id']);
        $this->assertSame('queued', $result['status']);
        $this->assertStringEndsWith('/v1/send', $client->requests[0]['url']);
    }

    // -- Send Email idempotency (REQ-0001) -------------------------------------

    private const UUID_V4_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    private function makeClientWithRetries(int $maxRetries): TestableClient
    {
        return new TestableClient(
            apiKey: self::API_KEY,
            workspaceId: self::WORKSPACE_ID,
            baseUrl: self::BASE_URL,
            timeout: 5,
            maxRetries: $maxRetries,
        );
    }

    public function testSendEmailGeneratesUuidV4KeyAndReusesItOnRetry(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 503, 'body' => '{"detail":"unavailable"}'];
        $client->responses[] = ['status' => 200, 'body' => '{"email_log_id":"el_1","status":"queued"}'];

        $result = $client->sendEmail('welcome', ['email' => 'a@b.com']);

        $this->assertSame('el_1', $result['email_log_id']);
        $this->assertCount(2, $client->requests);
        $first = $client->requests[0]['body']['idempotency_key'];
        $second = $client->requests[1]['body']['idempotency_key'];
        $this->assertMatchesRegularExpression(self::UUID_V4_PATTERN, $first);
        $this->assertSame($first, $second);
        $this->assertSame('/v1/send', substr($client->requests[0]['url'], strlen(self::BASE_URL)));
    }

    public function testSendEmailKeepsCallerKeyUnchangedOnEveryRetry(): void
    {
        $client = $this->makeClientWithRetries(3);
        $client->responses[] = ['status' => 500, 'body' => '{"detail":"boom"}'];
        $client->responses[] = ['status' => 502, 'body' => '{"detail":"bad gateway"}'];
        $client->responses[] = ['status' => 200, 'body' => '{"email_log_id":"el_1","status":"queued"}'];

        $client->sendEmail('welcome', ['email' => 'a@b.com'], idempotencyKey: 'k1');

        $this->assertCount(3, $client->requests);
        foreach ($client->requests as $request) {
            $this->assertSame('k1', $request['body']['idempotency_key']);
        }
    }

    public function testSendEmailGeneratesDifferentKeysForSeparateCalls(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => '{"email_log_id":"el_1","status":"queued"}'];
        $client->responses[] = ['status' => 200, 'body' => '{"email_log_id":"el_2","status":"queued"}'];

        $client->sendEmail('welcome', ['email' => 'a@b.com']);
        $client->sendEmail('welcome', ['email' => 'a@b.com']);

        $this->assertNotSame(
            $client->requests[0]['body']['idempotency_key'],
            $client->requests[1]['body']['idempotency_key'],
        );
    }

    public function testSendEmailGeneratesKeyWhenEmptyString(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => '{"email_log_id":"el_1","status":"queued"}'];

        $client->sendEmail('welcome', ['email' => 'a@b.com'], idempotencyKey: '');

        $this->assertMatchesRegularExpression(
            self::UUID_V4_PATTERN,
            $client->requests[0]['body']['idempotency_key'],
        );
    }

    public function testSendEmailDoesNotMutateCallerArguments(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => '{"email_log_id":"el_1","status":"queued"}'];
        $to = ['email' => 'a@b.com'];
        $attributes = ['name' => 'Jane'];

        $client->sendEmail('welcome', $to, $attributes);

        $this->assertSame(['email' => 'a@b.com'], $to);
        $this->assertSame(['name' => 'Jane'], $attributes);
        $this->assertSame(['template_slug', 'to', 'attributes', 'idempotency_key'], array_keys($client->requests[0]['body']));
    }

    public function testSendEmailDoesNotRetry409IdempotencyInProgress(): void
    {
        $client = $this->makeClientWithRetries(3);
        $client->responses[] = ['status' => 409, 'body' => '{"detail":"in progress","code":"idempotency_in_progress"}'];
        $client->responses[] = ['status' => 200, 'body' => '{"email_log_id":"el_1","status":"queued"}'];

        try {
            $client->sendEmail('welcome', ['email' => 'a@b.com']);
            $this->fail('Expected SynapseError');
        } catch (SynapseError $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame('idempotency_in_progress', $e->errorCode);
            $this->assertCount(1, $client->requests);
            $this->assertSame(0, $client->sleepCallCount);
        }
    }

    public function testSendEmailDoesNotRetry422IdempotencyKeyReused(): void
    {
        $client = $this->makeClientWithRetries(3);
        $client->responses[] = ['status' => 422, 'body' => '{"detail":"key reused","code":"idempotency_key_reused"}'];
        $client->responses[] = ['status' => 200, 'body' => '{"email_log_id":"el_1","status":"queued"}'];

        try {
            $client->sendEmail('welcome', ['email' => 'a@b.com'], idempotencyKey: 'k1');
            $this->fail('Expected SynapseValidationError');
        } catch (SynapseValidationError $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('idempotency_key_reused', $e->errorCode);
            $this->assertCount(1, $client->requests);
        }
    }

    public function testSendEmailRetries503IdempotencyStoreUnavailableWithSameKey(): void
    {
        $client = $this->makeClient();
        $client->responses[] = [
            'status' => 503,
            'body' => '{"detail":"store down","code":"idempotency_store_unavailable"}',
            'headers' => "retry-after: 2\r\n",
        ];
        $client->responses[] = ['status' => 200, 'body' => '{"email_log_id":"el_1","status":"queued"}'];

        $client->sendEmail('welcome', ['email' => 'a@b.com']);

        $this->assertCount(2, $client->requests);
        $this->assertSame(
            $client->requests[0]['body']['idempotency_key'],
            $client->requests[1]['body']['idempotency_key'],
        );
    }

    public function testOtherMethodsDoNotGenerateIdempotencyKey(): void
    {
        $client = $this->makeClient();
        $ok = ['status' => 200, 'body' => '{}'];
        array_push($client->responses, $ok, $ok, $ok, $ok);

        $client->track('u1', 'click');
        $client->trackBatch([['external_id' => 'u1', 'event_name' => 'click']]);
        $client->identify('u1', email: 'a@b.com');
        $client->identifyBatch([['external_id' => 'u1']]);

        $this->assertCount(4, $client->requests);
        foreach ($client->requests as $request) {
            $this->assertArrayNotHasKey('idempotency_key', $request['body']);
            foreach ($request['body']['events'] ?? $request['body']['contacts'] ?? [] as $item) {
                $this->assertArrayNotHasKey('idempotency_key', $item);
            }
        }
    }

    // -- Contacts sub-client ---------------------------------------------------

    public function testContactsList(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => json_encode([
            'data' => [['id' => 'c_1', 'external_id' => 'u_1']],
            'meta' => ['total' => 1, 'page' => 2, 'per_page' => 10, 'total_pages' => 1],
        ])];

        $result = $client->contacts->list(page: 2, perPage: 10);

        $this->assertCount(1, $result['data']);
        $this->assertSame(2, $result['meta']['page']);
        $this->assertStringContainsString('page=2', $client->requests[0]['url']);
        $this->assertStringContainsString('per_page=10', $client->requests[0]['url']);
    }

    public function testContactsGet(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => '{"id":"c_1","external_id":"u_1"}'];

        $result = $client->contacts->get('c_1');

        $this->assertSame('c_1', $result['id']);
        $this->assertStringEndsWith('/v1/contacts/c_1', $client->requests[0]['url']);
    }

    public function testContactsUpdate(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => '{"id":"c_1","external_id":"u_1","email":"new@b.com"}'];

        $result = $client->contacts->update('u_1', ['email' => 'new@b.com']);

        $this->assertSame('new@b.com', $result['email']);
        $this->assertSame('PATCH', $client->requests[0]['method']);
    }

    public function testContactsDelete(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 204, 'body' => ''];

        $client->contacts->delete('u_1');

        $this->assertSame('DELETE', $client->requests[0]['method']);
        $this->assertStringEndsWith('/v1/contacts/u_1', $client->requests[0]['url']);
    }

    // -- Templates sub-client --------------------------------------------------

    public function testTemplatesList(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => json_encode([
            ['id' => 't_1', 'name' => 'Welcome', 'slug' => 'welcome'],
        ])];

        $result = $client->templates->list();

        $this->assertCount(1, $result);
        $this->assertSame('welcome', $result[0]['slug']);
    }

    public function testTemplatesGet(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => json_encode([
            'id' => 't_1', 'name' => 'Welcome', 'slug' => 'welcome', 'subject' => 'Hello',
        ])];

        $result = $client->templates->get('welcome');

        $this->assertSame('Hello', $result['subject']);
    }

    public function testTemplatesCreate(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => json_encode([
            'id' => 't_2', 'name' => 'New', 'slug' => 'new-tmpl', 'subject' => 'Hi',
        ])];

        $result = $client->templates->create(['name' => 'New', 'slug' => 'new-tmpl', 'subject' => 'Hi']);

        $this->assertSame('new-tmpl', $result['slug']);
        $this->assertSame('POST', $client->requests[0]['method']);
    }

    public function testTemplatesUpdate(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => json_encode([
            'id' => 't_1', 'name' => 'Welcome v2', 'slug' => 'welcome', 'subject' => 'Updated',
        ])];

        $result = $client->templates->update('welcome', ['subject' => 'Updated']);

        $this->assertSame('Updated', $result['subject']);
        $this->assertSame('PUT', $client->requests[0]['method']);
    }

    public function testTemplatesDelete(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 204, 'body' => ''];

        $client->templates->delete('welcome');

        $this->assertSame('DELETE', $client->requests[0]['method']);
        $this->assertStringEndsWith('/v1/templates/welcome', $client->requests[0]['url']);
    }

    public function testTemplatesPreview(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 200, 'body' => json_encode([
            'subject' => 'Hello Jane', 'html' => '<p>Hi</p>',
            'suppressed' => false, 'suppressed_reason' => null,
        ])];

        $result = $client->templates->preview('welcome', ['attributes' => ['name' => 'Jane']]);

        $this->assertSame('Hello Jane', $result['subject']);
        $this->assertSame('<p>Hi</p>', $result['html']);
        $this->assertFalse($result['suppressed']);
    }

    // -- Error mapping ---------------------------------------------------------

    public function testRaisesAuthErrorOn401(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 401, 'body' => '{"message":"unauthorized"}'];

        try {
            $client->track('u1', 'test');
            $this->fail('Expected SynapseAuthError');
        } catch (SynapseAuthError $e) {
            $this->assertSame(401, $e->status);
            $this->assertSame('unauthorized', $e->getMessage());
        }
    }

    public function testRaisesRateLimitErrorOn429(): void
    {
        $client = $this->makeClient();
        // 429 is retryable, maxRetries=1 means 2 attempts total
        $client->responses[] = ['status' => 429, 'body' => '{"message":"rate limited"}', 'headers' => "retry-after: 30\r\n"];
        $client->responses[] = ['status' => 429, 'body' => '{"message":"rate limited"}', 'headers' => "retry-after: 30\r\n"];

        $this->expectException(SynapseRateLimitError::class);
        $client->track('u1', 'test');
    }

    public function testRaisesValidationErrorOn422(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 422, 'body' => json_encode([
            'message' => 'validation failed',
            'errors' => [['field' => 'email', 'message' => 'invalid']],
        ])];

        try {
            $client->track('u1', 'test');
            $this->fail('Expected SynapseValidationError');
        } catch (SynapseValidationError $e) {
            $this->assertCount(1, $e->errors);
        }
    }

    // -- Retry logic -----------------------------------------------------------

    public function testRetriesOn500AndSucceedsOnSecondAttempt(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 500, 'body' => '{"message":"internal error"}'];
        $client->responses[] = ['status' => 200, 'body' => '{"event_id":"e1","status":"ok"}'];

        $result = $client->track('u1', 'test');

        $this->assertCount(2, $client->requests);
        $this->assertSame('e1', $result['event_id']);
        $this->assertSame(1, $client->sleepCallCount);
    }

    public function testDoesNotRetryOn401(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 401, 'body' => '{"message":"unauthorized"}'];

        try {
            $client->track('u1', 'test');
            $this->fail('Expected SynapseAuthError');
        } catch (SynapseAuthError $e) {
            $this->assertCount(1, $client->requests);
        }
    }

    public function testRetriesOn502AndGivesUpAfterMaxRetries(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 502, 'body' => '{"message":"bad gateway"}'];
        $client->responses[] = ['status' => 502, 'body' => '{"message":"bad gateway"}'];

        try {
            $client->track('u1', 'test');
            $this->fail('Expected SynapseError');
        } catch (SynapseError $e) {
            // maxRetries=1 means 2 total attempts
            $this->assertCount(2, $client->requests);
        }
    }

    // -- 204 handling ----------------------------------------------------------

    public function testReturnsNullFor204(): void
    {
        $client = $this->makeClient();
        $client->responses[] = ['status' => 204, 'body' => ''];

        $result = $client->request('DELETE', '/v1/contacts/u_1');

        $this->assertNull($result);
    }
}
