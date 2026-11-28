<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Service;

use League\Flysystem\UnableToListContents;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

final class CloudErrorClassifierTest extends TestCase
{
    public function testClassifiesSupabaseInvalidMimeType(): void
    {
        $prev = new RuntimeException('AWS HTTP error: InvalidMimeType (client): mime type image/png is not supported');
        $e = UnableToListContents::atLocation('', false, $prev);

        $classifier = new CloudErrorClassifier();
        $result = $classifier->classify($e);

        self::assertSame('errors.cloud_mime_rejected', $result['translationKey']);
        self::assertSame(415, $result['httpStatus']);
        self::assertNull($result['debugHint']);
    }

    public function testClassifiesAuthBucketAccessQuotaRateAndConnectionErrors(): void
    {
        $classifier = new CloudErrorClassifier();

        $cases = [
            ['InvalidAccessKeyId: The AWS Access Key Id you provided does not exist', 'errors.cloud_auth_failed', 502],
            ['SignatureDoesNotMatch: The request signature we calculated does not match', 'errors.cloud_auth_failed', 502],
            ['ExpiredToken: The provided token has expired', 'errors.cloud_auth_failed', 502],
            ['AuthorizationFailure: Server failed to authenticate the request', 'errors.cloud_auth_failed', 502],
            ['FTP login incorrect for user', 'errors.cloud_auth_failed', 502],
            ['NoSuchBucket: The specified bucket does not exist', 'errors.cloud_bucket_not_found', 502],
            ['ContainerNotFound: The specified container does not exist', 'errors.cloud_bucket_not_found', 502],
            ['{"error":{"code":404,"message":"Not Found","errors":[{"domain":"global","reason":"notFound","message":"Not Found"}]}}', 'errors.cloud_bucket_not_found', 502],
            ['AccessDenied: Access denied. No license is installed.', 'errors.cloud_access_denied', 403],
            ['EntityTooLarge: Your proposed upload exceeds the maximum allowed size', 'errors.cloud_quota_exceeded', 413],
            ['SlowDown: Please reduce your request rate', 'errors.cloud_rate_limited', 429],
            ['cURL error 28: Operation timed out after 30001 milliseconds', 'errors.cloud_connection_failed', 502],
            ['cURL error 6: Could not resolve host: invalid.endpoint.local', 'errors.cloud_connection_failed', 502],
            ['Something completely unexpected happened', 'errors.cloud_storage_error', 502],
        ];

        foreach ($cases as [$message, $expectedKey, $expectedStatus]) {
            $res = $classifier->classify(new RuntimeException($message));
            self::assertSame($expectedKey, $res['translationKey'], 'Failed for: ' . $message);
            self::assertSame($expectedStatus, $res['httpStatus'], 'Wrong status for: ' . $message);
        }
    }

    public function testLogsSanitizedDiagnosticsAndRedactsSecretsInDebugMode(): void
    {
        $records = [];
        $logger = new class($records) extends AbstractLogger {
            /**
             * @param list<array{level: mixed, message: string, context: array<mixed>}> $records
             */
            public function __construct(public array &$records)
            {
            }

            /**
             * @param array<mixed> $context
             */
            public function log($level, Stringable|string $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        $classifier = new CloudErrorClassifier($logger, debug: true);
        $raw = new RuntimeException(
            'Error on https://s3.example.com/b/f?X-Amz-Signature=supersecret123&X-Amz-Credential=AKIASECRET/2026&secret=mySecretPass <Code>SignatureDoesNotMatch</Code>',
        );

        $res = $classifier->classifyAndLog($raw, 'api_list', 'backblaze_b2', 'AwsS3');

        self::assertSame('errors.cloud_auth_failed', $res['translationKey']);
        self::assertSame('SignatureDoesNotMatch', $res['providerCode']);
        self::assertNotNull($res['debugHint']);
        self::assertStringNotContainsString('supersecret123', $res['debugHint']);
        self::assertStringNotContainsString('AKIASECRET', $res['debugHint']);
        self::assertStringNotContainsString('mySecretPass', $res['debugHint']);
        self::assertStringContainsString('[REDACTED]', $res['debugHint']);

        self::assertCount(1, $records);
        self::assertSame('error', $records[0]['level']);
        self::assertSame('backblaze_b2', $records[0]['context']['volume']);
        self::assertStringNotContainsString('supersecret123', (string) $records[0]['context']['summary']);
    }
}
