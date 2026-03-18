<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Aws\BedrockRuntime\BedrockRuntimeClient;

class AtsAnalyzerHandler
{
    private const CORS_HEADERS = [
        'Access-Control-Allow-Origin' => '*',
        'Content-Type' => 'application/json',
    ];

    private ?BedrockRuntimeClient $bedrockClient;

    public function __construct(?BedrockRuntimeClient $bedrockClient = null)
    {
        $this->bedrockClient = $bedrockClient;
    }

    public function handle(array $event): array
    {
        try {
            // 1) Check if this is a warmer ping from EventBridge
            if (($event['source'] ?? '') === 'aws.events'
                && ($event['detail-type'] ?? '') === 'Scheduled Event') {
                echo "Received ping from EventBridge... Warming Lambda!\n";
                return ['statusCode' => 200, 'body' => 'Warm'];
            }

            // 2) Parse input from API Gateway
            $bodyStr = $event['body'] ?? '{}';
            $body = json_decode($bodyStr, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                return $this->errorResponse(400, 'Invalid JSON in request body.');
            }

            $jobDescription = (string) ($body['job_description'] ?? '');
            $resumeText = (string) ($body['resume_text'] ?? '');

            if (empty(trim($jobDescription)) || empty(trim($resumeText))) {
                return $this->errorResponse(
                    400,
                    "Missing 'job_description' or 'resume_text' in the request body."
                );
            }

            // 3) Prepare Bedrock Request
            $client = $this->getBedrockClient();
            $modelId = $_ENV['BEDROCK_MODEL_ID'] ?? 'moonshotai.kimi-k2.5';

            $systemPrompt = "You are an expert Applicant Tracking System (ATS) and a strict, "
                . "professional Senior Technical Recruiter at a top-tier North American tech company. "
                . "Your task is to objectively evaluate a candidate's Resume against a Job Description (JD) "
                . "and provide a professional match analysis. Output ONLY valid JSON. Absolutely no other text. "
                . "Do NOT include markdown formatting. Do NOT wrap the JSON in ```json blocks. Just output the raw JSON object. "
                . "The JSON object MUST contain exactly the following keys: "
                . "'ats_score' (integer), 'matching_keywords' (array), 'missing_keywords' (array), "
                . "'actionable_feedback' (string).";

            $userPrompt = "Job Description:\n{$jobDescription}\n\nCandidate Resume:\n{$resumeText}";

            $response = $client->converse([
                'modelId' => $modelId,
                'messages' => [
                    [
                        'role' => 'user',
                        'content' => [['text' => $userPrompt]],
                    ],
                ],
                'system' => [['text' => $systemPrompt]],
            ]);

            // 4) Parse Response and Return
            $responseText = $response['output']['message']['content'][0]['text'];

            return [
                'statusCode' => 200,
                'headers' => self::CORS_HEADERS,
                'body' => $responseText,
            ];
        } catch (\Exception $e) {
            echo "Error invoking bedrock: " . $e->getMessage() . "\n";
            return $this->errorResponse(500, 'Internal server error during ATS analysis.', $e->getMessage());
        }
    }

    private function getBedrockClient(): BedrockRuntimeClient
    {
        if ($this->bedrockClient === null) {
            $this->bedrockClient = new BedrockRuntimeClient([
                'region' => $_ENV['AWS_REGION'] ?? 'us-west-2',
                'version' => 'latest',
            ]);
        }
        return $this->bedrockClient;
    }

    private function errorResponse(int $statusCode, string $error, string $details = ''): array
    {
        $body = ['error' => $error];
        if ($details !== '') {
            $body['details'] = $details;
        }

        return [
            'statusCode' => $statusCode,
            'headers' => self::CORS_HEADERS,
            'body' => json_encode($body),
        ];
    }
}

/**
 * Lambda handler for ATS Resume Analyzer.
 * Receives a job description and resume text, invokes AWS Bedrock to produce
 * an ATS match score, matching/missing keywords, and actionable feedback.
 */
function handler(array $event, $context): array
{
    return (new AtsAnalyzerHandler())->handle($event);
}

// Bref v3 requires the handler file to return a callable
return function (array $event, $context): array {
    return handler($event, $context);
};
