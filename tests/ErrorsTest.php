<?php

declare(strict_types=1);

namespace PyrxSynapse\Tests;

use PHPUnit\Framework\TestCase;
use PyrxSynapse\Errors\SynapseAuthError;
use PyrxSynapse\Errors\SynapseError;
use PyrxSynapse\Errors\SynapsePlanLimitError;
use PyrxSynapse\Errors\SynapseRateLimitError;
use PyrxSynapse\Errors\SynapseValidationError;

class ErrorsTest extends TestCase
{
    // -- Error hierarchy -------------------------------------------------------

    public function testSynapseErrorExtendsRuntimeException(): void
    {
        $this->assertInstanceOf(\RuntimeException::class, new SynapseError('test', 500));
    }

    public function testSynapseAuthErrorExtendsSynapseError(): void
    {
        $this->assertInstanceOf(SynapseError::class, new SynapseAuthError('test', 401));
    }

    public function testSynapseRateLimitErrorExtendsSynapseError(): void
    {
        $this->assertInstanceOf(SynapseError::class, new SynapseRateLimitError('test', 429));
    }

    public function testSynapsePlanLimitErrorExtendsSynapseError(): void
    {
        $this->assertInstanceOf(SynapseError::class, new SynapsePlanLimitError('test', 403));
    }

    public function testSynapseValidationErrorExtendsSynapseError(): void
    {
        $this->assertInstanceOf(SynapseError::class, new SynapseValidationError('test', 422));
    }

    // -- SynapseError attributes -----------------------------------------------

    public function testExposesMessageStatusCodeRequestId(): void
    {
        $err = new SynapseError('boom', 500, 'internal', 'req_1');
        $this->assertSame('boom', $err->getMessage());
        $this->assertSame(500, $err->status);
        $this->assertSame('internal', $err->errorCode);
        $this->assertSame('req_1', $err->requestId);
    }

    // -- SynapseRateLimitError -------------------------------------------------

    public function testRetryAfterDefaultsTo60(): void
    {
        $err = new SynapseRateLimitError('slow down', 429);
        $this->assertSame(60.0, $err->retryAfter);
    }

    public function testAcceptsCustomRetryAfter(): void
    {
        $err = new SynapseRateLimitError('slow down', 429, retryAfter: 120.0);
        $this->assertSame(120.0, $err->retryAfter);
    }

    // -- SynapsePlanLimitError -------------------------------------------------

    public function testExposesPlanLimitAttributes(): void
    {
        $err = new SynapsePlanLimitError(
            'limit reached',
            403,
            'plan_limit_reached',
            null,
            'contacts',
            1000,
            1000,
            'starter',
        );
        $this->assertSame('contacts', $err->limitType);
        $this->assertSame(1000, $err->current);
        $this->assertSame(1000, $err->maximum);
        $this->assertSame('starter', $err->plan);
    }

    // -- SynapseValidationError ------------------------------------------------

    public function testExposesErrorsArray(): void
    {
        $errors = [['field' => 'email', 'message' => 'is required']];
        $err = new SynapseValidationError('invalid', 422, errors: $errors);
        $this->assertSame($errors, $err->errors);
    }

    public function testDefaultsErrorsToEmptyArray(): void
    {
        $err = new SynapseValidationError('invalid', 422);
        $this->assertSame([], $err->errors);
    }

    // -- mapError --------------------------------------------------------------

    public function testMaps429ToRateLimitError(): void
    {
        $err = SynapseError::mapError(429, ['message' => 'too fast'], 30.0);
        $this->assertInstanceOf(SynapseRateLimitError::class, $err);
        $this->assertSame(30.0, $err->retryAfter);
        $this->assertSame('too fast', $err->getMessage());
    }

    public function testMaps429WithDefaultRetryAfterWhenNull(): void
    {
        $err = SynapseError::mapError(429, ['message' => 'too fast']);
        $this->assertInstanceOf(SynapseRateLimitError::class, $err);
        $this->assertSame(60.0, $err->retryAfter);
    }

    public function testMaps403WithPlanLimitReachedToPlanLimitError(): void
    {
        $body = [
            'message' => 'Contact limit reached',
            'code' => 'plan_limit_reached',
            'limit_type' => 'contacts',
            'current' => 500,
            'maximum' => 500,
            'plan' => 'free',
        ];
        $err = SynapseError::mapError(403, $body);
        $this->assertInstanceOf(SynapsePlanLimitError::class, $err);
        $this->assertSame('contacts', $err->limitType);
        $this->assertSame(500, $err->current);
        $this->assertSame(500, $err->maximum);
        $this->assertSame('free', $err->plan);
    }

    public function testMaps403WithoutPlanLimitToAuthError(): void
    {
        $err = SynapseError::mapError(403, ['message' => 'forbidden']);
        $this->assertInstanceOf(SynapseAuthError::class, $err);
    }

    public function testMaps401ToAuthError(): void
    {
        $err = SynapseError::mapError(401, ['message' => 'unauthorized']);
        $this->assertInstanceOf(SynapseAuthError::class, $err);
        $this->assertSame('unauthorized', $err->getMessage());
    }

    public function testMaps422ToValidationErrorWithErrors(): void
    {
        $body = [
            'message' => 'Validation failed',
            'errors' => [
                ['field' => 'email', 'message' => 'is invalid'],
                ['field' => 'name', 'msg' => 'is required'],
            ],
        ];
        $err = SynapseError::mapError(422, $body);
        $this->assertInstanceOf(SynapseValidationError::class, $err);
        $this->assertCount(2, $err->errors);
        $this->assertSame('email', $err->errors[0]['field']);
        $this->assertSame('is invalid', $err->errors[0]['message']);
        $this->assertSame('is required', $err->errors[1]['message']);
    }

    public function testMapsOtherStatusesToSynapseError(): void
    {
        $err = SynapseError::mapError(500, ['detail' => 'server error']);
        $this->assertInstanceOf(SynapseError::class, $err);
        $this->assertNotInstanceOf(SynapseAuthError::class, $err);
        $this->assertSame('server error', $err->getMessage());
    }

    public function testUsesDetailOverMessage(): void
    {
        $err = SynapseError::mapError(500, ['detail' => 'detail msg', 'message' => 'message msg']);
        $this->assertSame('detail msg', $err->getMessage());
    }

    public function testFallsBackToHttpStatusWhenNoMessageFields(): void
    {
        $err = SynapseError::mapError(503, []);
        $this->assertSame('HTTP 503', $err->getMessage());
    }

    public function testExtractsCodeAndRequestId(): void
    {
        $body = ['message' => 'err', 'code' => 'some_code', 'request_id' => 'req_abc'];
        $err = SynapseError::mapError(400, $body);
        $this->assertSame('some_code', $err->errorCode);
        $this->assertSame('req_abc', $err->requestId);
    }
}
