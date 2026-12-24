<?php

declare(strict_types=1);

namespace Spooled\Tests\Unit\Errors;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Spooled\Errors\AuthenticationError;
use Spooled\Errors\AuthorizationError;
use Spooled\Errors\ConflictError;
use Spooled\Errors\NetworkError;
use Spooled\Errors\NotFoundError;
use Spooled\Errors\PayloadTooLargeError;
use Spooled\Errors\RateLimitError;
use Spooled\Errors\ServerError;
use Spooled\Errors\SpooledError;
use Spooled\Errors\ValidationError;

#[CoversClass(SpooledError::class)]
final class SpooledErrorTest extends TestCase
{
    #[Test]
    public function it_creates_base_error_with_all_properties(): void
    {
        $error = new SpooledError(
            message: 'Test error',
            statusCode: 500,
            errorCode: 'TEST_ERROR',
            details: ['field' => 'value'],
            requestId: 'req-123',
            rawBody: '{"error": "test"}',
        );

        $this->assertSame('Test error', $error->getMessage());
        $this->assertSame(500, $error->statusCode);
        $this->assertSame('TEST_ERROR', $error->errorCode);
        $this->assertSame(['field' => 'value'], $error->details);
        $this->assertSame('req-123', $error->requestId);
        $this->assertSame('{"error": "test"}', $error->rawBody);
    }

    #[Test]
    #[DataProvider('statusCodeMappingProvider')]
    public function it_maps_status_code_to_correct_error_type(int $statusCode, string $expectedClass): void
    {
        $error = SpooledError::fromResponse($statusCode, '{"message": "test"}');

        $this->assertInstanceOf($expectedClass, $error);
        $this->assertSame($statusCode, $error->statusCode);
    }

    public static function statusCodeMappingProvider(): array
    {
        return [
            '401 -> AuthenticationError' => [401, AuthenticationError::class],
            '403 -> AuthorizationError' => [403, AuthorizationError::class],
            '404 -> NotFoundError' => [404, NotFoundError::class],
            '409 -> ConflictError' => [409, ConflictError::class],
            '413 -> PayloadTooLargeError' => [413, PayloadTooLargeError::class],
            '422 -> ValidationError' => [422, ValidationError::class],
            '429 -> RateLimitError' => [429, RateLimitError::class],
            '500 -> ServerError' => [500, ServerError::class],
            '502 -> ServerError' => [502, ServerError::class],
            '503 -> ServerError' => [503, ServerError::class],
            // The production backend returns 400 (not 422) for job/queue
            // validation failures, so 400 maps to ValidationError.
            '400 -> ValidationError' => [400, ValidationError::class],
            '418 -> SpooledError (generic)' => [418, SpooledError::class],
        ];
    }

    #[Test]
    public function it_maps_http_400_validation_error_to_validation_error(): void
    {
        // Production backend returns 400 with {"code":"VALIDATION_ERROR"} for
        // job/queue validation failures. A catch (ValidationError) must fire.
        $body = json_encode([
            'code' => 'VALIDATION_ERROR',
            'message' => 'queue name is invalid',
        ]);

        $caught = null;

        try {
            throw SpooledError::fromResponse(400, $body);
        } catch (ValidationError $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(ValidationError::class, $caught);
        $this->assertSame(400, $caught->statusCode);
        $this->assertSame('VALIDATION_ERROR', $caught->errorCode);
        $this->assertSame('queue name is invalid', $caught->getMessage());
    }

    #[Test]
    public function it_parses_json_response_body(): void
    {
        $body = json_encode([
            'message' => 'Resource not found',
            'code' => 'NOT_FOUND',
            'details' => ['resource' => 'job', 'id' => '123'],
        ]);

        $error = SpooledError::fromResponse(404, $body);

        $this->assertInstanceOf(NotFoundError::class, $error);
        $this->assertSame('Resource not found', $error->getMessage());
        $this->assertSame('NOT_FOUND', $error->errorCode);
        $this->assertSame(['resource' => 'job', 'id' => '123'], $error->details);
    }

    #[Test]
    public function it_handles_invalid_json_body(): void
    {
        $error = SpooledError::fromResponse(500, 'Invalid JSON response');

        $this->assertInstanceOf(ServerError::class, $error);
        $this->assertSame('Invalid JSON response', $error->getMessage());
    }

    #[Test]
    public function it_handles_empty_body(): void
    {
        $error = SpooledError::fromResponse(500, '');

        $this->assertInstanceOf(ServerError::class, $error);
        $this->assertStringContainsString('500', $error->getMessage());
    }

    #[Test]
    public function it_extracts_request_id_from_headers(): void
    {
        $headers = [
            'X-Request-Id' => 'req-abc-123',
        ];

        $error = SpooledError::fromResponse(500, '{}', $headers);

        $this->assertSame('req-abc-123', $error->requestId);
    }

    #[Test]
    public function it_extracts_request_id_case_insensitively(): void
    {
        $headers = [
            'x-request-id' => 'req-lowercase',
        ];

        $error = SpooledError::fromResponse(500, '{}', $headers);

        $this->assertSame('req-lowercase', $error->requestId);
    }

    #[Test]
    public function it_parses_rate_limit_headers(): void
    {
        $headers = [
            'Retry-After' => '30',
            'X-RateLimit-Limit' => '100',
            'X-RateLimit-Remaining' => '0',
            'X-RateLimit-Reset' => (string) (time() + 60),
        ];

        $error = SpooledError::fromResponse(429, '{"message": "Rate limited"}', $headers);

        $this->assertInstanceOf(RateLimitError::class, $error);
        $this->assertSame(30.0, $error->retryAfter);
        $this->assertSame(100, $error->limit);
        $this->assertSame(0, $error->remaining);
    }

    #[Test]
    public function it_converts_error_to_array(): void
    {
        $error = new SpooledError(
            message: 'Test error',
            statusCode: 400,
            errorCode: 'TEST_CODE',
            details: ['field' => 'error'],
            requestId: 'req-123',
        );

        $array = $error->toArray();

        $this->assertSame('Test error', $array['message']);
        $this->assertSame(400, $array['statusCode']);
        $this->assertSame('TEST_CODE', $array['errorCode']);
        $this->assertSame(['field' => 'error'], $array['details']);
        $this->assertSame('req-123', $array['requestId']);
    }

    #[Test]
    public function validation_error_provides_field_errors(): void
    {
        $body = json_encode([
            'message' => 'Validation failed',
            'details' => [
                'fields' => [
                    'email' => ['Email is required', 'Email is invalid'],
                    'name' => ['Name is too short'],
                ],
            ],
        ]);

        $error = SpooledError::fromResponse(422, $body);

        $this->assertInstanceOf(ValidationError::class, $error);
        $fieldErrors = $error->getFieldErrors();

        $this->assertArrayHasKey('email', $fieldErrors);
        $this->assertArrayHasKey('name', $fieldErrors);
    }

    #[Test]
    public function validation_error_groups_api_detail_list_by_field(): void
    {
        $details = [
            ['field' => 'queue_name', 'message' => 'Field `queue_name` is required', 'code' => 'missing_field'],
            ['field' => 'priority', 'message' => 'expected an integer', 'code' => 'invalid_type'],
            ['field' => 'queue_name', 'message' => 'must not be empty'],
            ['message' => 'Request body is invalid'],
        ];
        $body = json_encode([
            'error' => 'validation_error',
            'code' => 'VALIDATION_ERROR',
            'message' => 'Field `queue_name` is required',
            'details' => $details,
        ]);

        $error = SpooledError::fromResponse(400, $body);

        $this->assertInstanceOf(ValidationError::class, $error);
        $this->assertSame([
            'queue_name' => ['Field `queue_name` is required', 'must not be empty'],
            'priority' => ['expected an integer'],
            '' => ['Request body is invalid'],
        ], $error->getFieldErrors());
        $this->assertSame($details, $error->getDetails());

        // The README pattern works on the result.
        $lines = [];
        foreach ($error->getFieldErrors() as $field => $errors) {
            $lines[] = "{$field}: " . implode(', ', $errors);
        }
        $this->assertSame('queue_name: Field `queue_name` is required, must not be empty', $lines[0]);
    }

    #[Test]
    public function validation_error_accepts_field_maps(): void
    {
        $error = new ValidationError(details: ['fields' => ['email' => ['required', 'invalid'], 'name' => 'too short']]);
        $this->assertSame(['email' => ['required', 'invalid'], 'name' => ['too short']], $error->getFieldErrors());

        $plain = new ValidationError(details: ['email' => 'required']);
        $this->assertSame(['email' => ['required']], $plain->getFieldErrors());

        $this->assertSame([], (new ValidationError())->getFieldErrors());
    }

    #[Test]
    public function rate_limit_error_calculates_retry_time(): void
    {
        $error = new RateLimitError(
            message: 'Rate limited',
            retryAfter: 30.0,
        );

        $this->assertSame(30.0, $error->getRetryAfterSeconds());
    }

    #[Test]
    public function rate_limit_error_falls_back_to_reset_time(): void
    {
        $resetTime = time() + 45;
        $error = new RateLimitError(
            message: 'Rate limited',
            retryAfter: null,
            reset: $resetTime,
        );

        $retryAfter = $error->getRetryAfterSeconds();
        $this->assertGreaterThan(40, $retryAfter);
        $this->assertLessThanOrEqual(45, $retryAfter);
    }

    #[Test]
    public function rate_limit_error_has_default_retry_time(): void
    {
        $error = new RateLimitError(
            message: 'Rate limited',
        );

        $this->assertSame(60.0, $error->getRetryAfterSeconds());
    }

    #[Test]
    public function an_answer_of_another_shape_keeps_its_status(): void
    {
        foreach ([
            '{"error":{"message":"upstream is down","code":1033}}' => ['upstream is down', '1033', []],
            '{"error":{"reason":"x"},"code":502}' => ['HTTP error 502', '502', []],
            '{"message":"no","details":"plain text"}' => ['no', null, ['details' => 'plain text']],
            '{"message":["a","b"]}' => ['HTTP error 502', null, []],
        ] as $body => [$message, $code, $details]) {
            $error = SpooledError::fromResponse(502, $body);

            $this->assertInstanceOf(ServerError::class, $error);
            $this->assertSame([$message, $code, $details], [$error->getMessage(), $error->errorCode, $error->details]);
        }
    }

    #[Test]
    public function a_server_error_carries_the_wait_the_server_asked_for(): void
    {
        $error = SpooledError::fromResponse(503, '{}', ['Retry-After' => '5']);
        $this->assertInstanceOf(ServerError::class, $error);
        $this->assertSame(5.0, $error->retryAfter);

        $dated = SpooledError::fromResponse(503, '{}', ['retry-after' => gmdate('D, d M Y H:i:s \G\M\T', time() + 60)]);
        $this->assertInstanceOf(ServerError::class, $dated);
        $this->assertEqualsWithDelta(60.0, $dated->retryAfter, 2.0);
    }

    /** @return array<string, array{int, string, array<string, string>, bool}> */
    public static function answers(): array
    {
        return [
            'the API' => [404, '{"code":"NOT_FOUND","message":"Resource not found"}', [], false],
            'the API, with details' => [400, '{"error":"Validation failed","code":"VALIDATION_ERROR","message":"m","details":[]}', [], false],
            // Servers from before the uniform body, and a WebSocket refusal whose body has not arrived.
            'the API, as text' => [404, 'Schedule not found', ['x-api-version' => '1'], false],
            'the API, without a body' => [401, '', ['X-Api-Version' => '1'], false],
            'a router without the backend' => [404, "404 page not found\n", [], true],
            'a login page' => [403, '<html>Sign in</html>', ['Content-Type' => 'text/html'], true],
            'a gateway in JSON' => [404, '{"message":"no Route matched with those values"}', [], true],
            'a cloud load balancer' => [404, '{"error":{"code":404,"message":"not found"}}', [], true],
            'a status as the code' => [503, '{"code":503,"message":"unavailable"}', [], true],
            'nothing' => [502, '', [], true],
        ];
    }

    #[Test]
    #[DataProvider('answers')]
    public function anAnswerThatTheApiDidNotSendIsRecognised(int $status, string $body, array $headers, bool $foreign): void
    {
        $error = SpooledError::fromResponse($status, $body, $headers);

        $this->assertSame($foreign, $error->isForeignAnswer());
        $this->assertSame($foreign, $error->isTemporary());
        // The class still follows the status, so code that catches it goes on working.
        $this->assertSame($status, $error->statusCode);
    }

    #[Test]
    public function aForeignAnswerAboutTheRequestItselfIsFinal(): void
    {
        foreach ([413, 414, 431] as $status) {
            $error = SpooledError::fromResponse($status, '<html>too large</html>');

            $this->assertTrue($error->isForeignAnswer());
            $this->assertFalse($error->isTemporary(true), "HTTP {$status}");
        }
    }

    #[Test]
    public function aRedirectIsAWrongAddressUntilTheApiHasAnsweredThere(): void
    {
        $error = SpooledError::redirect(302, '/maintenance', 'https://api.test/api/v1/jobs');

        $this->assertTrue($error->isForeignAnswer());
        $this->assertFalse($error->isTemporary());
        $this->assertTrue($error->isTemporary(true));
    }

    #[Test]
    public function anErrorMadeByHandIsNotForeign(): void
    {
        $this->assertFalse((new NotFoundError('gone'))->isForeignAnswer());
        $this->assertFalse((new NotFoundError('gone'))->isTemporary());
        $this->assertFalse((new NetworkError('refused'))->isForeignAnswer());
        $this->assertTrue((new NetworkError('refused'))->isTemporary());
        $this->assertTrue(SpooledError::invalidResponse(200, 'x')->isForeignAnswer());
    }
}
