<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\Result;
use Aws\Exception\AwsException;
use Aws\CommandInterface;
use Aws\MockHandler;

require_once __DIR__ . '/../handler.php';

class AtsAnalyzerHandlerTest extends TestCase
{
    // =========================================================================
    // Helper Methods
    // =========================================================================

    private function createBedrockClientWithResponse(string $responseText): BedrockRuntimeClient
    {
        $mock = new MockHandler();
        $mock->append(new Result([
            'output' => [
                'message' => [
                    'content' => [
                        ['text' => $responseText],
                    ],
                ],
            ],
        ]));

        return new BedrockRuntimeClient([
            'region' => 'us-west-2',
            'version' => 'latest',
            'handler' => $mock,
            'credentials' => [
                'key' => 'fake-key',
                'secret' => 'fake-secret',
            ],
        ]);
    }

    private function createBedrockClientWithException(string $message, string $code = 'ThrottlingException'): BedrockRuntimeClient
    {
        $mock = new MockHandler();
        $mock->append(function (CommandInterface $cmd) use ($message, $code) {
            return new AwsException($message, $cmd, [
                'code' => $code,
            ]);
        });

        return new BedrockRuntimeClient([
            'region' => 'us-west-2',
            'version' => 'latest',
            'handler' => $mock,
            'credentials' => [
                'key' => 'fake-key',
                'secret' => 'fake-secret',
            ],
        ]);
    }

    /**
     * Create a client with a capturing callback to inspect the command sent.
     * @param string $responseText The AI response to return
     * @param array|null &$capturedArgs Reference to store captured command args
     */
    private function createCapturingClient(string $responseText, ?array &$capturedArgs): BedrockRuntimeClient
    {
        $mock = new MockHandler();
        $mock->append(function (CommandInterface $cmd) use ($responseText, &$capturedArgs) {
            $capturedArgs = $cmd->toArray();
            return new Result([
                'output' => [
                    'message' => [
                        'content' => [['text' => $responseText]],
                    ],
                ],
            ]);
        });

        return new BedrockRuntimeClient([
            'region' => 'us-west-2',
            'version' => 'latest',
            'handler' => $mock,
            'credentials' => ['key' => 'fake-key', 'secret' => 'fake-secret'],
        ]);
    }

    private function createHandler(?BedrockRuntimeClient $client = null): \AtsAnalyzerHandler
    {
        return new \AtsAnalyzerHandler($client);
    }

    private function makeAnalysisEvent(string $jobDescription, string $resumeText): array
    {
        return [
            'body' => json_encode([
                'job_description' => $jobDescription,
                'resume_text' => $resumeText,
            ]),
        ];
    }

    private function standardAiResponse(int $score = 75, array $matching = ['PHP'], array $missing = [], string $feedback = 'Good match.'): string
    {
        return json_encode([
            'ats_score' => $score,
            'matching_keywords' => $matching,
            'missing_keywords' => $missing,
            'actionable_feedback' => $feedback,
        ]);
    }

    // =========================================================================
    // 1. EventBridge Warmer Tests
    // =========================================================================

    #[Test]
    public function warmerPingReturns200(): void
    {
        $handler = $this->createHandler();
        $event = [
            'source' => 'aws.events',
            'detail-type' => 'Scheduled Event',
        ];

        $result = $handler->handle($event);

        $this->assertEquals(200, $result['statusCode']);
        $this->assertEquals('Warm', $result['body']);
    }

    #[Test]
    public function warmerPingDoesNotCallBedrock(): void
    {
        $mock = new MockHandler();
        $mock->append(function (CommandInterface $cmd) {
            throw new \RuntimeException('Bedrock should not be called for warmer');
        });

        $client = new BedrockRuntimeClient([
            'region' => 'us-west-2',
            'version' => 'latest',
            'handler' => $mock,
            'credentials' => ['key' => 'fake-key', 'secret' => 'fake-secret'],
        ]);

        $handler = $this->createHandler($client);
        $event = [
            'source' => 'aws.events',
            'detail-type' => 'Scheduled Event',
        ];

        $result = $handler->handle($event);
        $this->assertEquals(200, $result['statusCode']);
    }

    #[Test]
    public function warmerResponseHasNoHeaders(): void
    {
        $handler = $this->createHandler();
        $event = [
            'source' => 'aws.events',
            'detail-type' => 'Scheduled Event',
        ];

        $result = $handler->handle($event);

        $this->assertArrayNotHasKey('headers', $result);
    }

    #[Test]
    public function warmerWithExtraFieldsStillWorks(): void
    {
        $handler = $this->createHandler();
        $event = [
            'source' => 'aws.events',
            'detail-type' => 'Scheduled Event',
            'detail' => ['foo' => 'bar'],
            'resources' => ['arn:aws:events:us-west-2:123456789:rule/warmer'],
            'account' => '123456789',
            'region' => 'us-west-2',
            'time' => '2026-03-18T00:00:00Z',
            'id' => 'abc-123',
        ];

        $result = $handler->handle($event);

        $this->assertEquals(200, $result['statusCode']);
        $this->assertEquals('Warm', $result['body']);
    }

    #[Test]
    public function warmerWithBodyFieldStillTreatedAsWarmer(): void
    {
        // EventBridge event might also have a body key — warmer check should take priority
        $handler = $this->createHandler();
        $event = [
            'source' => 'aws.events',
            'detail-type' => 'Scheduled Event',
            'body' => json_encode([
                'job_description' => 'PHP dev',
                'resume_text' => 'I know PHP',
            ]),
        ];

        $result = $handler->handle($event);

        $this->assertEquals(200, $result['statusCode']);
        $this->assertEquals('Warm', $result['body']);
    }

    #[Test]
    public function nonEventBridgeSourceIsNotWarmer(): void
    {
        $handler = $this->createHandler();
        $event = [
            'source' => 'custom.source',
            'detail-type' => 'Scheduled Event',
            'body' => '{}',
        ];

        $result = $handler->handle($event);

        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function correctSourceButWrongDetailTypeIsNotWarmer(): void
    {
        $handler = $this->createHandler();
        $event = [
            'source' => 'aws.events',
            'detail-type' => 'Custom Event',
            'body' => '{}',
        ];

        $result = $handler->handle($event);

        // Not a warmer — falls through to body parsing → 400
        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function wrongSourceCorrectDetailTypeIsNotWarmer(): void
    {
        $handler = $this->createHandler();
        $event = [
            'source' => 'aws.scheduler',
            'detail-type' => 'Scheduled Event',
            'body' => '{}',
        ];

        $result = $handler->handle($event);

        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function emptySourceAndDetailTypeIsNotWarmer(): void
    {
        $handler = $this->createHandler();
        $event = [
            'source' => '',
            'detail-type' => '',
            'body' => '{}',
        ];

        $result = $handler->handle($event);

        $this->assertEquals(400, $result['statusCode']);
    }

    // =========================================================================
    // 2. Input Validation — Missing / Empty Body
    // =========================================================================

    #[Test]
    public function missingBodyReturns400(): void
    {
        $handler = $this->createHandler();
        $result = $handler->handle([]);

        $this->assertEquals(400, $result['statusCode']);
        $body = json_decode($result['body'], true);
        $this->assertStringContainsString('Missing', $body['error']);
    }

    #[Test]
    public function emptyBodyJsonReturns400(): void
    {
        $handler = $this->createHandler();
        $result = $handler->handle(['body' => '{}']);

        $this->assertEquals(400, $result['statusCode']);
        $body = json_decode($result['body'], true);
        $this->assertStringContainsString('Missing', $body['error']);
    }

    #[Test]
    public function nullBodyDefaultsToEmptyObject(): void
    {
        $handler = $this->createHandler();
        // body key exists but value is not set — handler defaults to '{}'
        $result = $handler->handle(['body' => null]);

        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function emptyStringBodyReturns400(): void
    {
        $handler = $this->createHandler();
        // empty string is not valid JSON (or is it?)
        // json_decode('', true) returns null, json_last_error() = JSON_ERROR_SYNTAX in PHP 8.3+
        $result = $handler->handle(['body' => '']);

        $this->assertEquals(400, $result['statusCode']);
    }

    // =========================================================================
    // 3. Input Validation — Invalid JSON
    // =========================================================================

    #[Test]
    public function invalidJsonBodyReturns400(): void
    {
        $handler = $this->createHandler();
        $result = $handler->handle(['body' => '{invalid json!!!']);

        $this->assertEquals(400, $result['statusCode']);
        $body = json_decode($result['body'], true);
        $this->assertStringContainsString('Invalid JSON', $body['error']);
    }

    #[Test]
    public function truncatedJsonReturns400(): void
    {
        $handler = $this->createHandler();
        $result = $handler->handle(['body' => '{"job_description": "PHP dev", "resume_text":']);

        $this->assertEquals(400, $result['statusCode']);
        $body = json_decode($result['body'], true);
        $this->assertStringContainsString('Invalid JSON', $body['error']);
    }

    #[Test]
    public function plainTextBodyReturns400(): void
    {
        $handler = $this->createHandler();
        $result = $handler->handle(['body' => 'this is not json at all']);

        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function xmlBodyReturns400(): void
    {
        $handler = $this->createHandler();
        $result = $handler->handle(['body' => '<xml><job>PHP</job></xml>']);

        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function jsonArrayBodyReturns400(): void
    {
        // A JSON array instead of object — fields won't exist
        $handler = $this->createHandler();
        $result = $handler->handle(['body' => '["job_description", "resume_text"]']);

        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function jsonScalarStringBodyReturns400(): void
    {
        // json_decode('"hello"') returns "hello" — not an array, so keys won't exist
        $handler = $this->createHandler();
        $result = $handler->handle(['body' => '"just a string"']);

        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function jsonNumberBodyReturns400(): void
    {
        $handler = $this->createHandler();
        $result = $handler->handle(['body' => '42']);

        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function jsonBooleanBodyReturns400(): void
    {
        $handler = $this->createHandler();
        $result = $handler->handle(['body' => 'true']);

        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function jsonNullBodyReturns400(): void
    {
        $handler = $this->createHandler();
        $result = $handler->handle(['body' => 'null']);

        $this->assertEquals(400, $result['statusCode']);
    }

    // =========================================================================
    // 4. Input Validation — Missing / Empty Fields
    // =========================================================================

    #[Test]
    public function missingJobDescriptionReturns400(): void
    {
        $handler = $this->createHandler();
        $event = [
            'body' => json_encode(['resume_text' => 'I am a senior developer.']),
        ];

        $result = $handler->handle($event);

        $this->assertEquals(400, $result['statusCode']);
        $body = json_decode($result['body'], true);
        $this->assertStringContainsString('Missing', $body['error']);
    }

    #[Test]
    public function missingResumeTextReturns400(): void
    {
        $handler = $this->createHandler();
        $event = [
            'body' => json_encode(['job_description' => 'PHP dev needed.']),
        ];

        $result = $handler->handle($event);

        $this->assertEquals(400, $result['statusCode']);
        $body = json_decode($result['body'], true);
        $this->assertStringContainsString('Missing', $body['error']);
    }

    #[Test]
    public function bothFieldsMissingReturns400(): void
    {
        $handler = $this->createHandler();
        $result = $handler->handle(['body' => json_encode(['other_key' => 'value'])]);

        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function emptyStringJobDescriptionReturns400(): void
    {
        $handler = $this->createHandler();
        $event = [
            'body' => json_encode([
                'job_description' => '',
                'resume_text' => 'Some resume content.',
            ]),
        ];

        $result = $handler->handle($event);
        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function emptyStringResumeTextReturns400(): void
    {
        $handler = $this->createHandler();
        $event = [
            'body' => json_encode([
                'job_description' => 'PHP dev needed.',
                'resume_text' => '',
            ]),
        ];

        $result = $handler->handle($event);
        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function bothFieldsEmptyReturns400(): void
    {
        $handler = $this->createHandler();
        $event = [
            'body' => json_encode([
                'job_description' => '',
                'resume_text' => '',
            ]),
        ];

        $result = $handler->handle($event);
        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function whitespaceOnlyJobDescriptionReturns400(): void
    {
        $handler = $this->createHandler();
        $event = [
            'body' => json_encode([
                'job_description' => '   ',
                'resume_text' => 'Valid resume.',
            ]),
        ];

        $result = $handler->handle($event);
        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function whitespaceOnlyResumeTextReturns400(): void
    {
        $handler = $this->createHandler();
        $event = [
            'body' => json_encode([
                'job_description' => 'Valid JD.',
                'resume_text' => '   ',
            ]),
        ];

        $result = $handler->handle($event);
        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function whitespaceOnlyBothFieldsReturns400(): void
    {
        $handler = $this->createHandler();
        $event = [
            'body' => json_encode([
                'job_description' => '   ',
                'resume_text' => '   ',
            ]),
        ];

        $result = $handler->handle($event);
        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function tabsAndNewlinesOnlyReturns400(): void
    {
        $handler = $this->createHandler();
        $event = [
            'body' => json_encode([
                'job_description' => "\t\n\r\n",
                'resume_text' => "\n\t  \r",
            ]),
        ];

        $result = $handler->handle($event);
        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function nullFieldValuesReturns400(): void
    {
        $handler = $this->createHandler();
        $event = [
            'body' => json_encode([
                'job_description' => null,
                'resume_text' => null,
            ]),
        ];

        $result = $handler->handle($event);
        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function numericFieldValuesAreAccepted(): void
    {
        // Numeric values like 12345 get coerced to string "12345" → trim("12345") is non-empty
        // The ?? '' fallback won't trigger since the key exists, but trim() on an int...
        // Actually, $body['job_description'] = 12345 (int), trim(12345) would work in PHP (implicit cast)
        $client = $this->createBedrockClientWithResponse($this->standardAiResponse(50));
        $handler = $this->createHandler($client);
        $event = [
            'body' => '{"job_description": 12345, "resume_text": 67890}',
        ];

        $result = $handler->handle($event);
        // PHP trim() accepts int via implicit string cast → passes validation → calls Bedrock
        $this->assertEquals(200, $result['statusCode']);
    }

    #[Test]
    public function extraFieldsAreIgnored(): void
    {
        $client = $this->createBedrockClientWithResponse($this->standardAiResponse());
        $handler = $this->createHandler($client);
        $event = [
            'body' => json_encode([
                'job_description' => 'PHP dev',
                'resume_text' => 'I know PHP',
                'extra_field' => 'should be ignored',
                'another' => 42,
                'nested' => ['foo' => 'bar'],
            ]),
        ];

        $result = $handler->handle($event);
        $this->assertEquals(200, $result['statusCode']);
    }

    #[Test]
    public function fieldNamesAreCaseSensitive(): void
    {
        $handler = $this->createHandler();
        // Wrong case — should not be found
        $event = [
            'body' => json_encode([
                'Job_Description' => 'PHP dev',
                'Resume_Text' => 'I know PHP',
            ]),
        ];

        $result = $handler->handle($event);
        $this->assertEquals(400, $result['statusCode']);
    }

    // =========================================================================
    // 5. Successful Analysis Tests
    // =========================================================================

    #[Test]
    public function successfulAnalysisReturns200(): void
    {
        $aiResponse = $this->standardAiResponse(82, ['PHP', 'AWS', 'Docker'], ['Kubernetes'], 'Strong candidate.');

        $client = $this->createBedrockClientWithResponse($aiResponse);
        $handler = $this->createHandler($client);

        $event = $this->makeAnalysisEvent(
            'Senior PHP Developer needed with AWS experience.',
            'I am a PHP developer with 5 years of AWS and Docker experience.'
        );

        $result = $handler->handle($event);

        $this->assertEquals(200, $result['statusCode']);
        $this->assertEquals('*', $result['headers']['Access-Control-Allow-Origin']);
        $this->assertEquals('application/json', $result['headers']['Content-Type']);

        $body = json_decode($result['body'], true);
        $this->assertEquals(82, $body['ats_score']);
        $this->assertIsArray($body['matching_keywords']);
        $this->assertIsArray($body['missing_keywords']);
        $this->assertIsString($body['actionable_feedback']);
    }

    #[Test]
    public function successfulAnalysisPassesCorrectPromptToBedrock(): void
    {
        $aiResponse = $this->standardAiResponse(50, [], [], 'Needs improvement.');

        $capturedArgs = null;
        $client = $this->createCapturingClient($aiResponse, $capturedArgs);

        $handler = $this->createHandler($client);
        $event = $this->makeAnalysisEvent(
            'Looking for a Go developer',
            'I know Python'
        );

        $result = $handler->handle($event);
        $this->assertEquals(200, $result['statusCode']);
        $this->assertNotNull($capturedArgs, 'Bedrock converse was not called');

        // Verify model ID
        $this->assertStringContainsString('kimi', $capturedArgs['modelId']);

        // Verify system prompt references ATS
        $systemText = $capturedArgs['system'][0]['text'];
        $this->assertStringContainsString('ATS', $systemText);

        // Verify user message contains JD and resume
        $userText = $capturedArgs['messages'][0]['content'][0]['text'];
        $this->assertStringContainsString('Job Description:', $userText);
        $this->assertStringContainsString('Candidate Resume:', $userText);
        $this->assertStringContainsString('Looking for a Go developer', $userText);
        $this->assertStringContainsString('I know Python', $userText);
    }

    #[Test]
    public function systemPromptRequiresJsonOutput(): void
    {
        $capturedArgs = null;
        $client = $this->createCapturingClient($this->standardAiResponse(), $capturedArgs);

        $handler = $this->createHandler($client);
        $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $systemText = $capturedArgs['system'][0]['text'];
        $this->assertStringContainsString('JSON', $systemText);
        $this->assertStringContainsString('ats_score', $systemText);
        $this->assertStringContainsString('matching_keywords', $systemText);
        $this->assertStringContainsString('missing_keywords', $systemText);
        $this->assertStringContainsString('actionable_feedback', $systemText);
    }

    #[Test]
    public function bedrockRequestHasCorrectMessageStructure(): void
    {
        $capturedArgs = null;
        $client = $this->createCapturingClient($this->standardAiResponse(), $capturedArgs);

        $handler = $this->createHandler($client);
        $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        // Verify message structure
        $this->assertCount(1, $capturedArgs['messages']);
        $this->assertEquals('user', $capturedArgs['messages'][0]['role']);
        $this->assertCount(1, $capturedArgs['messages'][0]['content']);
        $this->assertArrayHasKey('text', $capturedArgs['messages'][0]['content'][0]);
    }

    #[Test]
    public function responseBodyIsRawBedrockOutput(): void
    {
        $rawAiOutput = '{"ats_score":95,"matching_keywords":["PHP","MySQL"],"missing_keywords":[],"actionable_feedback":"Excellent match."}';

        $client = $this->createBedrockClientWithResponse($rawAiOutput);
        $handler = $this->createHandler($client);

        $event = $this->makeAnalysisEvent('PHP developer', 'PHP and MySQL expert');

        $result = $handler->handle($event);

        // The body should be the exact string returned by Bedrock, not re-encoded
        $this->assertEquals($rawAiOutput, $result['body']);
    }

    #[Test]
    public function responsePreservesBedrockWhitespace(): void
    {
        // Bedrock might return pretty-printed JSON with whitespace
        $prettyJson = "{\n  \"ats_score\": 80,\n  \"matching_keywords\": [\"PHP\"],\n  \"missing_keywords\": [],\n  \"actionable_feedback\": \"Good.\"\n}";

        $client = $this->createBedrockClientWithResponse($prettyJson);
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertEquals($prettyJson, $result['body']);
    }

    #[Test]
    public function bedrockReturnsNonJsonStringStillPasses(): void
    {
        // Handler passes through raw Bedrock output — it does NOT validate the AI response
        $nonJson = 'Sorry, I cannot process this request.';

        $client = $this->createBedrockClientWithResponse($nonJson);
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertEquals(200, $result['statusCode']);
        $this->assertEquals($nonJson, $result['body']);
    }

    #[Test]
    public function bedrockReturnsEmptyStringStillPasses(): void
    {
        $client = $this->createBedrockClientWithResponse('');
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertEquals(200, $result['statusCode']);
        $this->assertEquals('', $result['body']);
    }

    // =========================================================================
    // 6. Error Handling Tests
    // =========================================================================

    #[Test]
    public function bedrockThrottlingExceptionReturns500(): void
    {
        $client = $this->createBedrockClientWithException('Rate exceeded', 'ThrottlingException');
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertEquals(500, $result['statusCode']);
        $body = json_decode($result['body'], true);
        $this->assertStringContainsString('Internal server error', $body['error']);
        $this->assertArrayHasKey('details', $body);
    }

    #[Test]
    public function bedrockAccessDeniedExceptionReturns500(): void
    {
        $client = $this->createBedrockClientWithException('Access denied', 'AccessDeniedException');
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertEquals(500, $result['statusCode']);
        $body = json_decode($result['body'], true);
        $this->assertStringContainsString('Internal server error', $body['error']);
    }

    #[Test]
    public function bedrockModelNotFoundExceptionReturns500(): void
    {
        $client = $this->createBedrockClientWithException('Model not found', 'ResourceNotFoundException');
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertEquals(500, $result['statusCode']);
    }

    #[Test]
    public function bedrockValidationExceptionReturns500(): void
    {
        $client = $this->createBedrockClientWithException('Validation error', 'ValidationException');
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertEquals(500, $result['statusCode']);
    }

    #[Test]
    public function bedrockServiceUnavailableExceptionReturns500(): void
    {
        $client = $this->createBedrockClientWithException('Service unavailable', 'ServiceUnavailableException');
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertEquals(500, $result['statusCode']);
    }

    #[Test]
    public function genericExceptionReturns500(): void
    {
        $mock = new MockHandler();
        $mock->append(function () {
            throw new \RuntimeException('Something went wrong');
        });

        $client = new BedrockRuntimeClient([
            'region' => 'us-west-2',
            'version' => 'latest',
            'handler' => $mock,
            'credentials' => ['key' => 'fake-key', 'secret' => 'fake-secret'],
        ]);

        $handler = $this->createHandler($client);
        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertEquals(500, $result['statusCode']);
        $body = json_decode($result['body'], true);
        $this->assertStringContainsString('Internal server error', $body['error']);
        $this->assertStringContainsString('Something went wrong', $body['details']);
    }

    #[Test]
    public function errorResponseBodyIsValidJson(): void
    {
        $client = $this->createBedrockClientWithException('Oops');
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $decoded = json_decode($result['body'], true);
        $this->assertNotNull($decoded, 'Error response body should be valid JSON');
        $this->assertArrayHasKey('error', $decoded);
    }

    #[Test]
    public function errorResponseDoesNotLeakStackTrace(): void
    {
        $client = $this->createBedrockClientWithException('Oops');
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $body = json_decode($result['body'], true);
        // details should contain the message, not a full stack trace with file paths
        $this->assertStringNotContainsString('.php', $body['details'] ?? '');
        $this->assertStringNotContainsString('Stack trace', $body['details'] ?? '');
    }

    #[Test]
    public function validationErrorDoesNotHaveDetailsField(): void
    {
        $handler = $this->createHandler();
        $result = $handler->handle(['body' => '{}']);

        $body = json_decode($result['body'], true);
        $this->assertArrayHasKey('error', $body);
        $this->assertArrayNotHasKey('details', $body);
    }

    // =========================================================================
    // 7. CORS Headers Tests
    // =========================================================================

    #[Test]
    public function successResponseHasCorsHeaders(): void
    {
        $client = $this->createBedrockClientWithResponse($this->standardAiResponse());
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertArrayHasKey('headers', $result);
        $this->assertEquals('*', $result['headers']['Access-Control-Allow-Origin']);
        $this->assertEquals('application/json', $result['headers']['Content-Type']);
    }

    #[Test]
    public function validationErrorHasCorsHeaders(): void
    {
        $handler = $this->createHandler();
        $result = $handler->handle(['body' => '{}']);

        $this->assertArrayHasKey('headers', $result);
        $this->assertEquals('*', $result['headers']['Access-Control-Allow-Origin']);
        $this->assertEquals('application/json', $result['headers']['Content-Type']);
    }

    #[Test]
    public function invalidJsonErrorHasCorsHeaders(): void
    {
        $handler = $this->createHandler();
        $result = $handler->handle(['body' => 'not json']);

        $this->assertArrayHasKey('headers', $result);
        $this->assertEquals('*', $result['headers']['Access-Control-Allow-Origin']);
    }

    #[Test]
    public function bedrockErrorHasCorsHeaders(): void
    {
        $client = $this->createBedrockClientWithException('Error');
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertArrayHasKey('headers', $result);
        $this->assertEquals('*', $result['headers']['Access-Control-Allow-Origin']);
    }

    // =========================================================================
    // 8. Environment Variable Tests
    // =========================================================================

    #[Test]
    public function modelIdDefaultsWhenEnvNotSet(): void
    {
        $originalEnv = $_ENV['BEDROCK_MODEL_ID'] ?? null;
        unset($_ENV['BEDROCK_MODEL_ID']);

        $capturedArgs = null;
        $client = $this->createCapturingClient($this->standardAiResponse(), $capturedArgs);

        $handler = $this->createHandler($client);
        $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertEquals('moonshotai.kimi-k2.5', $capturedArgs['modelId']);

        if ($originalEnv !== null) {
            $_ENV['BEDROCK_MODEL_ID'] = $originalEnv;
        }
    }

    #[Test]
    public function modelIdUsesEnvWhenSet(): void
    {
        $originalEnv = $_ENV['BEDROCK_MODEL_ID'] ?? null;
        $_ENV['BEDROCK_MODEL_ID'] = 'anthropic.claude-3-haiku-20240307-v1:0';

        $capturedArgs = null;
        $client = $this->createCapturingClient($this->standardAiResponse(), $capturedArgs);

        $handler = $this->createHandler($client);
        $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertEquals('anthropic.claude-3-haiku-20240307-v1:0', $capturedArgs['modelId']);

        if ($originalEnv !== null) {
            $_ENV['BEDROCK_MODEL_ID'] = $originalEnv;
        } else {
            unset($_ENV['BEDROCK_MODEL_ID']);
        }
    }

    // =========================================================================
    // 9. Edge Cases — Special Characters & Encoding
    // =========================================================================

    #[Test]
    public function specialCharactersInInputAreHandled(): void
    {
        $client = $this->createBedrockClientWithResponse($this->standardAiResponse(60));
        $handler = $this->createHandler($client);

        $event = $this->makeAnalysisEvent(
            'C++ developer needed. Salary: $150,000+. Must know <HTML> & "JSON".',
            "Name: O'Brien. Skills: C++, HTML & CSS. Salary: \$140k."
        );

        $result = $handler->handle($event);
        $this->assertEquals(200, $result['statusCode']);
    }

    #[Test]
    public function unicodeInputIsHandled(): void
    {
        $client = $this->createBedrockClientWithResponse($this->standardAiResponse(55));
        $handler = $this->createHandler($client);

        $event = $this->makeAnalysisEvent(
            'Développeur senior cherché. Expérience en développement logiciel.',
            'Ich bin ein erfahrener Softwareentwickler mit Kenntnissen.'
        );

        $result = $handler->handle($event);
        $this->assertEquals(200, $result['statusCode']);
    }

    #[Test]
    public function cjkCharactersAreHandled(): void
    {
        $client = $this->createBedrockClientWithResponse($this->standardAiResponse(60));
        $handler = $this->createHandler($client);

        $event = $this->makeAnalysisEvent(
            '高级PHP开发工程师 — 需要有AWS经验和Docker容器化部署经验',
            '私はPHP開発者です。5年間のAWSとDockerの経験があります。'
        );

        $result = $handler->handle($event);
        $this->assertEquals(200, $result['statusCode']);
    }

    #[Test]
    public function emojiInInputIsHandled(): void
    {
        $client = $this->createBedrockClientWithResponse($this->standardAiResponse(70));
        $handler = $this->createHandler($client);

        $event = $this->makeAnalysisEvent(
            '🚀 Senior Developer needed! Must be a 💻 wizard with 🐘 PHP skills.',
            '👨‍💻 Full-stack developer with ❤️ for clean code. 10+ years ⭐'
        );

        $result = $handler->handle($event);
        $this->assertEquals(200, $result['statusCode']);
    }

    #[Test]
    public function inputWithNewlinesAndTabsIsHandled(): void
    {
        $client = $this->createBedrockClientWithResponse($this->standardAiResponse());
        $handler = $this->createHandler($client);

        $event = $this->makeAnalysisEvent(
            "Job Title: PHP Developer\n\nRequirements:\n- PHP 8.x\n- MySQL\n- Docker\n\tNice to have:\n\t- Kubernetes",
            "John Doe\n123 Main St\n\nExperience:\n\t- PHP Developer at ACME Corp\n\t  - Built REST APIs\n\t  - Managed CI/CD"
        );

        $result = $handler->handle($event);
        $this->assertEquals(200, $result['statusCode']);
    }

    #[Test]
    public function inputWithBackslashesIsHandled(): void
    {
        $client = $this->createBedrockClientWithResponse($this->standardAiResponse());
        $handler = $this->createHandler($client);

        $event = $this->makeAnalysisEvent(
            'Knowledge of Windows paths like C:\\Users\\dev\\project and regex patterns like \\d+\\.\\d+',
            'Worked with file paths C:\\Projects\\php-app and namespaces App\\Models\\User'
        );

        $result = $handler->handle($event);
        $this->assertEquals(200, $result['statusCode']);
    }

    #[Test]
    public function inputWithHtmlEntitiesIsHandled(): void
    {
        $client = $this->createBedrockClientWithResponse($this->standardAiResponse());
        $handler = $this->createHandler($client);

        $event = $this->makeAnalysisEvent(
            'Must know &lt;script&gt; security, &amp; SQL injection prevention',
            'Expert in XSS prevention, &copy; 2026 Resume'
        );

        $result = $handler->handle($event);
        $this->assertEquals(200, $result['statusCode']);
    }

    #[Test]
    public function inputWithJsonLikeContentIsHandled(): void
    {
        $client = $this->createBedrockClientWithResponse($this->standardAiResponse());
        $handler = $this->createHandler($client);

        $event = $this->makeAnalysisEvent(
            'Must understand JSON structures like {"key": "value"} and arrays [1, 2, 3]',
            'Built APIs returning {"status": "ok", "data": []} responses'
        );

        $result = $handler->handle($event);
        $this->assertEquals(200, $result['statusCode']);
    }

    #[Test]
    public function inputWithSqlStatementsIsNotInjectable(): void
    {
        $client = $this->createBedrockClientWithResponse($this->standardAiResponse());
        $handler = $this->createHandler($client);

        $event = $this->makeAnalysisEvent(
            "Experience with SQL: SELECT * FROM jobs WHERE title = 'PHP'; DROP TABLE users; --",
            "Wrote queries like: INSERT INTO users VALUES ('admin', 'password'); DELETE FROM logs"
        );

        $result = $handler->handle($event);
        $this->assertEquals(200, $result['statusCode']);
    }

    // =========================================================================
    // 10. Edge Cases — Input Size
    // =========================================================================

    #[Test]
    public function veryLargeInputIsPassedToBedrock(): void
    {
        $largeJd = str_repeat('Senior PHP Developer with extensive AWS experience. ', 500);
        $largeResume = str_repeat('Experienced developer with multiple certifications. ', 500);

        $client = $this->createBedrockClientWithResponse($this->standardAiResponse(70));
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent($largeJd, $largeResume));
        $this->assertEquals(200, $result['statusCode']);
    }

    #[Test]
    public function minimumValidInputOneCharEach(): void
    {
        $client = $this->createBedrockClientWithResponse($this->standardAiResponse(10));
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('a', 'b'));
        $this->assertEquals(200, $result['statusCode']);
    }

    #[Test]
    public function inputWithLeadingTrailingWhitespaceIsAccepted(): void
    {
        // Should pass validation because trim() reveals non-empty content
        $client = $this->createBedrockClientWithResponse($this->standardAiResponse());
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent(
            '   PHP developer needed   ',
            '   I know PHP   '
        ));

        $this->assertEquals(200, $result['statusCode']);
    }

    // =========================================================================
    // 11. Edge Cases — Bedrock Response Variations
    // =========================================================================

    #[Test]
    public function bedrockReturnsVeryLargeResponse(): void
    {
        $largeResponse = json_encode([
            'ats_score' => 90,
            'matching_keywords' => array_map(fn($i) => "keyword_$i", range(1, 200)),
            'missing_keywords' => array_map(fn($i) => "missing_$i", range(1, 100)),
            'actionable_feedback' => str_repeat('This is detailed feedback. ', 500),
        ]);

        $client = $this->createBedrockClientWithResponse($largeResponse);
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertEquals(200, $result['statusCode']);
        $this->assertEquals($largeResponse, $result['body']);
    }

    #[Test]
    public function bedrockReturnsZeroScore(): void
    {
        $response = $this->standardAiResponse(0, [], ['PHP', 'AWS', 'Docker'], 'No match at all.');

        $client = $this->createBedrockClientWithResponse($response);
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertEquals(200, $result['statusCode']);
        $body = json_decode($result['body'], true);
        $this->assertEquals(0, $body['ats_score']);
    }

    #[Test]
    public function bedrockReturnsPerfectScore(): void
    {
        $response = $this->standardAiResponse(100, ['PHP', 'AWS', 'Docker'], [], 'Perfect match!');

        $client = $this->createBedrockClientWithResponse($response);
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertEquals(200, $result['statusCode']);
        $body = json_decode($result['body'], true);
        $this->assertEquals(100, $body['ats_score']);
    }

    #[Test]
    public function bedrockReturnsUnicodeResponse(): void
    {
        $response = json_encode([
            'ats_score' => 65,
            'matching_keywords' => ['PHP', '开发'],
            'missing_keywords' => ['Kubernetes'],
            'actionable_feedback' => 'Buen candidato. 経験は十分です。 مرشح جيد',
        ], JSON_UNESCAPED_UNICODE);

        $client = $this->createBedrockClientWithResponse($response);
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertEquals(200, $result['statusCode']);
        $this->assertEquals($response, $result['body']);
    }

    // =========================================================================
    // 12. Handler Reusability
    // =========================================================================

    #[Test]
    public function handlerCanProcessMultipleRequests(): void
    {
        $mock = new MockHandler();
        // Queue up two successful responses
        for ($i = 0; $i < 2; $i++) {
            $mock->append(new Result([
                'output' => [
                    'message' => [
                        'content' => [['text' => $this->standardAiResponse(50 + $i * 25)]],
                    ],
                ],
            ]));
        }

        $client = new BedrockRuntimeClient([
            'region' => 'us-west-2',
            'version' => 'latest',
            'handler' => $mock,
            'credentials' => ['key' => 'fake-key', 'secret' => 'fake-secret'],
        ]);

        $handler = $this->createHandler($client);

        $result1 = $handler->handle($this->makeAnalysisEvent('JD 1', 'Resume 1'));
        $this->assertEquals(200, $result1['statusCode']);

        $result2 = $handler->handle($this->makeAnalysisEvent('JD 2', 'Resume 2'));
        $this->assertEquals(200, $result2['statusCode']);

        // Verify different responses
        $this->assertNotEquals($result1['body'], $result2['body']);
    }

    #[Test]
    public function handlerCanMixWarmerAndAnalysis(): void
    {
        $mock = new MockHandler();
        $mock->append(new Result([
            'output' => [
                'message' => [
                    'content' => [['text' => $this->standardAiResponse()]],
                ],
            ],
        ]));

        $client = new BedrockRuntimeClient([
            'region' => 'us-west-2',
            'version' => 'latest',
            'handler' => $mock,
            'credentials' => ['key' => 'fake-key', 'secret' => 'fake-secret'],
        ]);

        $handler = $this->createHandler($client);

        // Warmer first
        $warmerResult = $handler->handle([
            'source' => 'aws.events',
            'detail-type' => 'Scheduled Event',
        ]);
        $this->assertEquals(200, $warmerResult['statusCode']);
        $this->assertEquals('Warm', $warmerResult['body']);

        // Then analysis
        $analysisResult = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));
        $this->assertEquals(200, $analysisResult['statusCode']);
        $this->assertNotEquals('Warm', $analysisResult['body']);
    }

    #[Test]
    public function handlerCanRecoverFromErrorThenSucceed(): void
    {
        $mock = new MockHandler();
        // First call fails
        $mock->append(function (CommandInterface $cmd) {
            return new AwsException('Temporary failure', $cmd, ['code' => 'ServiceException']);
        });
        // Second call succeeds
        $mock->append(new Result([
            'output' => [
                'message' => [
                    'content' => [['text' => $this->standardAiResponse()]],
                ],
            ],
        ]));

        $client = new BedrockRuntimeClient([
            'region' => 'us-west-2',
            'version' => 'latest',
            'handler' => $mock,
            'credentials' => ['key' => 'fake-key', 'secret' => 'fake-secret'],
        ]);

        $handler = $this->createHandler($client);

        $result1 = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));
        $this->assertEquals(500, $result1['statusCode']);

        $result2 = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));
        $this->assertEquals(200, $result2['statusCode']);
    }

    // =========================================================================
    // 13. Response Structure Integrity
    // =========================================================================

    #[Test]
    public function successResponseHasExactKeys(): void
    {
        $client = $this->createBedrockClientWithResponse($this->standardAiResponse());
        $handler = $this->createHandler($client);

        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        $this->assertArrayHasKey('statusCode', $result);
        $this->assertArrayHasKey('headers', $result);
        $this->assertArrayHasKey('body', $result);
        $this->assertCount(3, $result);
    }

    #[Test]
    public function errorResponseHasExactKeys(): void
    {
        $handler = $this->createHandler();
        $result = $handler->handle(['body' => '{}']);

        $this->assertArrayHasKey('statusCode', $result);
        $this->assertArrayHasKey('headers', $result);
        $this->assertArrayHasKey('body', $result);
        $this->assertCount(3, $result);
    }

    #[Test]
    public function warmerResponseHasExactKeys(): void
    {
        $handler = $this->createHandler();
        $result = $handler->handle([
            'source' => 'aws.events',
            'detail-type' => 'Scheduled Event',
        ]);

        $this->assertArrayHasKey('statusCode', $result);
        $this->assertArrayHasKey('body', $result);
        $this->assertCount(2, $result);
    }

    #[Test]
    public function statusCodeIsAlwaysInteger(): void
    {
        $client = $this->createBedrockClientWithResponse($this->standardAiResponse());
        $handler = $this->createHandler($client);

        // Success
        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));
        $this->assertIsInt($result['statusCode']);

        // Validation error
        $result = $handler->handle(['body' => '{}']);
        $this->assertIsInt($result['statusCode']);

        // Warmer
        $result = $handler->handle(['source' => 'aws.events', 'detail-type' => 'Scheduled Event']);
        $this->assertIsInt($result['statusCode']);
    }

    #[Test]
    public function bodyIsAlwaysString(): void
    {
        $client = $this->createBedrockClientWithResponse($this->standardAiResponse());
        $handler = $this->createHandler($client);

        // Success
        $result = $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));
        $this->assertIsString($result['body']);

        // Validation error
        $result = $handler->handle(['body' => '{}']);
        $this->assertIsString($result['body']);

        // Warmer
        $result = $handler->handle(['source' => 'aws.events', 'detail-type' => 'Scheduled Event']);
        $this->assertIsString($result['body']);
    }

    // =========================================================================
    // 14. Dependency Injection / Constructor
    // =========================================================================

    #[Test]
    public function constructorAcceptsNull(): void
    {
        $handler = new \AtsAnalyzerHandler(null);

        // Should work for warmer (no Bedrock needed)
        $result = $handler->handle([
            'source' => 'aws.events',
            'detail-type' => 'Scheduled Event',
        ]);
        $this->assertEquals(200, $result['statusCode']);
    }

    #[Test]
    public function constructorAcceptsNoArgument(): void
    {
        $handler = new \AtsAnalyzerHandler();

        // Should work for validation (no Bedrock needed)
        $result = $handler->handle(['body' => '{}']);
        $this->assertEquals(400, $result['statusCode']);
    }

    #[Test]
    public function injectedClientIsUsed(): void
    {
        $capturedArgs = null;
        $client = $this->createCapturingClient($this->standardAiResponse(), $capturedArgs);

        $handler = $this->createHandler($client);
        $handler->handle($this->makeAnalysisEvent('Dev', 'Resume'));

        // If injected client was used, capturedArgs should be populated
        $this->assertNotNull($capturedArgs);
    }

    // =========================================================================
    // 15. Top-level handler() Function
    // =========================================================================

    #[Test]
    public function topLevelHandlerFunctionReturnsWarmerResponse(): void
    {
        $result = handler([
            'source' => 'aws.events',
            'detail-type' => 'Scheduled Event',
        ], null);

        $this->assertEquals(200, $result['statusCode']);
        $this->assertEquals('Warm', $result['body']);
    }

    #[Test]
    public function topLevelHandlerFunctionReturnsValidationError(): void
    {
        $result = handler(['body' => '{}'], null);

        $this->assertEquals(400, $result['statusCode']);
    }
}
