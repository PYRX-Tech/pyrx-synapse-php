<?php

declare(strict_types=1);

namespace PyrxSynapse\Tests;

use PHPUnit\Framework\TestCase;
use PyrxSynapse\Webhooks;

class WebhooksTest extends TestCase
{
    private string $secretRaw;
    private string $secretB64;
    private string $secretWithPrefix;
    private string $payload;
    private string $svixId;
    private string $svixTimestamp;

    protected function setUp(): void
    {
        $this->secretRaw = random_bytes(32);
        $this->secretB64 = base64_encode($this->secretRaw);
        $this->secretWithPrefix = 'whsec_' . $this->secretB64;
        $this->payload = '{"type":"contact.created","data":{"id":"c_123"}}';
        $this->svixId = 'msg_abc123';
        $this->svixTimestamp = (string) time();
    }

    private function computeSignature(string $secretBytes, string $msgId, string $timestamp, string $body): string
    {
        $signedContent = "{$msgId}.{$timestamp}.{$body}";
        $sig = hash_hmac('sha256', $signedContent, $secretBytes, true);
        return 'v1,' . base64_encode($sig);
    }

    private function validSignature(): string
    {
        return $this->computeSignature($this->secretRaw, $this->svixId, $this->svixTimestamp, $this->payload);
    }

    private function validHeaders(): array
    {
        return [
            'svix-id' => $this->svixId,
            'svix-timestamp' => $this->svixTimestamp,
            'svix-signature' => $this->validSignature(),
        ];
    }

    // -- Valid signature -------------------------------------------------------

    public function testReturnsParsedPayloadWithWhsecPrefix(): void
    {
        $result = Webhooks::verify($this->payload, $this->validHeaders(), $this->secretWithPrefix);
        $this->assertSame(json_decode($this->payload, true), $result);
    }

    public function testReturnsParsedPayloadWithoutWhsecPrefix(): void
    {
        $result = Webhooks::verify($this->payload, $this->validHeaders(), $this->secretB64);
        $this->assertSame(json_decode($this->payload, true), $result);
    }

    // -- Missing headers -------------------------------------------------------

    public function testRaisesWhenSvixIdMissing(): void
    {
        $headers = $this->validHeaders();
        unset($headers['svix-id']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing required webhook headers');
        Webhooks::verify($this->payload, $headers, $this->secretWithPrefix);
    }

    public function testRaisesWhenSvixTimestampMissing(): void
    {
        $headers = $this->validHeaders();
        unset($headers['svix-timestamp']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing required webhook headers');
        Webhooks::verify($this->payload, $headers, $this->secretWithPrefix);
    }

    public function testRaisesWhenSvixSignatureMissing(): void
    {
        $headers = $this->validHeaders();
        unset($headers['svix-signature']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing required webhook headers');
        Webhooks::verify($this->payload, $headers, $this->secretWithPrefix);
    }

    public function testRaisesWhenHeadersHaveEmptyValues(): void
    {
        $headers = $this->validHeaders();
        $headers['svix-id'] = '';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing required webhook headers');
        Webhooks::verify($this->payload, $headers, $this->secretWithPrefix);
    }

    // -- Expired timestamp -----------------------------------------------------

    public function testRaisesWhenTimestampTooOld(): void
    {
        $oldTimestamp = (string) (time() - 600);
        $oldSig = $this->computeSignature($this->secretRaw, $this->svixId, $oldTimestamp, $this->payload);
        $headers = [
            'svix-id' => $this->svixId,
            'svix-timestamp' => $oldTimestamp,
            'svix-signature' => $oldSig,
        ];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Webhook timestamp too old');
        Webhooks::verify($this->payload, $headers, $this->secretWithPrefix);
    }

    public function testSkipsTimestampCheckWhenDisabled(): void
    {
        $oldTimestamp = (string) (time() - 600);
        $oldSig = $this->computeSignature($this->secretRaw, $this->svixId, $oldTimestamp, $this->payload);
        $headers = [
            'svix-id' => $this->svixId,
            'svix-timestamp' => $oldTimestamp,
            'svix-signature' => $oldSig,
        ];

        $result = Webhooks::verify($this->payload, $headers, $this->secretWithPrefix, disableTimestampCheck: true);
        $this->assertSame(json_decode($this->payload, true), $result);
    }

    // -- Invalid signature -----------------------------------------------------

    public function testRaisesWhenSignatureDoesNotMatch(): void
    {
        $headers = $this->validHeaders();
        $headers['svix-signature'] = 'v1,aW52YWxpZHNpZ25hdHVyZWhlcmU=';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Webhook signature verification failed');
        Webhooks::verify($this->payload, $headers, $this->secretWithPrefix);
    }

    // -- Multiple signatures (key rotation) ------------------------------------

    public function testSucceedsWhenOneOfMultipleSignaturesMatches(): void
    {
        $badSig = 'v1,aW52YWxpZHNpZ25hdHVyZWhlcmU=';
        $multiSig = $badSig . ' ' . $this->validSignature();
        $headers = $this->validHeaders();
        $headers['svix-signature'] = $multiSig;

        $result = Webhooks::verify($this->payload, $headers, $this->secretWithPrefix);
        $this->assertSame(json_decode($this->payload, true), $result);
    }

    public function testFailsWhenNoneOfMultipleSignaturesMatch(): void
    {
        $multiSig = 'v1,aW52YWxpZA== v1,YW5vdGhlcmludmFsaWQ=';
        $headers = $this->validHeaders();
        $headers['svix-signature'] = $multiSig;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Webhook signature verification failed');
        Webhooks::verify($this->payload, $headers, $this->secretWithPrefix);
    }

    // -- whsec_ prefix stripping -----------------------------------------------

    public function testDecodesSecretCorrectlyWithPrefix(): void
    {
        $result = Webhooks::verify($this->payload, $this->validHeaders(), $this->secretWithPrefix);
        $this->assertIsArray($result);
    }

    public function testDecodesSecretCorrectlyWithoutPrefix(): void
    {
        $result = Webhooks::verify($this->payload, $this->validHeaders(), $this->secretB64);
        $this->assertIsArray($result);
    }
}
