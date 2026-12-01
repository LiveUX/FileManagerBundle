<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Service;

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Classifies cloud and remote storage exceptions (AWS S3, Cloudflare R2, Backblaze B2,
 * Supabase Storage, MinIO, GCS, Azure Blob, FTP, SFTP) into localized translation keys,
 * logs sanitized diagnostics via PSR-3, and never leaks credentials or raw stack traces.
 */
final readonly class CloudErrorClassifier
{
    private const int MAX_CHAIN_DEPTH = 10;
    private const int MAX_DEBUG_HINT_LENGTH = 240;

    public function __construct(
        private ?LoggerInterface $logger = null,
        private bool $debug = false,
    ) {
    }

    /**
     * Classifies an exception chain and logs a sanitized diagnostic entry.
     *
     * @return array{
     *     translationKey: string,
     *     fallbackMessage: string,
     *     httpStatus: int,
     *     providerCode: ?string,
     *     debugHint: ?string
     * }
     */
    public function classifyAndLog(
        Throwable $exception,
        string $operation,
        ?string $volumeName = null,
        ?string $driver = null,
    ): array {
        $classified = $this->classify($exception);

        if ($this->logger !== null) {
            $this->logger->error(
                'LiveUX FileManager cloud storage error [{operation}] on volume "{volume}" ({driver}): {translationKey}',
                [
                    'operation' => $operation,
                    'volume' => $volumeName ?? 'default',
                    'driver' => $driver ?? 'unknown',
                    'translationKey' => $classified['translationKey'],
                    'providerCode' => $classified['providerCode'],
                    'httpStatus' => $classified['httpStatus'],
                    'exceptionClass' => $exception::class,
                    'summary' => $this->sanitizeDiagnosticText($this->collectCombinedMessage($exception)),
                ],
            );
        }

        return $classified;
    }

    /**
     * Classifies an exception chain without logging.
     *
     * @return array{
     *     translationKey: string,
     *     fallbackMessage: string,
     *     httpStatus: int,
     *     providerCode: ?string,
     *     debugHint: ?string
     * }
     */
    public function classify(Throwable $exception): array
    {
        $signals = $this->extractSignals($exception);
        $providerCode = $signals['providerCode'];
        $status = $signals['statusCode'];
        $haystack = strtolower($signals['combinedMessage']);
        $codeLower = strtolower($providerCode ?? '');

        $match = $this->matchCategory($codeLower, $status, $haystack);

        return [
            'translationKey' => $match['translationKey'],
            'fallbackMessage' => $match['fallbackMessage'],
            'httpStatus' => $match['httpStatus'],
            'providerCode' => $providerCode,
            'debugHint' => $this->debug ? $this->buildDebugHint($providerCode, $status, $signals['leafMessage']) : null,
        ];
    }

    /**
     * @return array{translationKey: string, fallbackMessage: string, httpStatus: int}
     */
    private function matchCategory(string $codeLower, ?int $status, string $haystack): array
    {
        if ($this->isMimeRejected($codeLower, $status, $haystack)) {
            return [
                'translationKey' => 'errors.cloud_mime_rejected',
                'fallbackMessage' => 'The cloud storage bucket rejected this file type (MIME type not allowed).',
                'httpStatus' => 415,
            ];
        }

        if ($this->isAuthFailed($codeLower, $status, $haystack)) {
            return [
                'translationKey' => 'errors.cloud_auth_failed',
                'fallbackMessage' => 'Cloud storage authentication failed. Check that the access key and secret are valid and not expired.',
                'httpStatus' => 502,
            ];
        }

        if ($this->isBucketNotFound($codeLower, $haystack)) {
            return [
                'translationKey' => 'errors.cloud_bucket_not_found',
                'fallbackMessage' => 'The configured cloud storage bucket or container could not be found.',
                'httpStatus' => 502,
            ];
        }

        if ($this->isAccessDenied($codeLower, $status, $haystack)) {
            return [
                'translationKey' => 'errors.cloud_access_denied',
                'fallbackMessage' => 'Cloud storage access was denied. Verify bucket permissions and read/write capabilities.',
                'httpStatus' => 403,
            ];
        }

        if ($this->isQuotaExceeded($codeLower, $status, $haystack)) {
            return [
                'translationKey' => 'errors.cloud_quota_exceeded',
                'fallbackMessage' => 'Cloud storage quota or maximum object size limit was exceeded.',
                'httpStatus' => 413,
            ];
        }

        if ($this->isRateLimited($codeLower, $status, $haystack)) {
            return [
                'translationKey' => 'errors.cloud_rate_limited',
                'fallbackMessage' => 'Cloud storage service is temporarily busy or rate-limited. Please try again shortly.',
                'httpStatus' => 429,
            ];
        }

        if ($this->isConnectionFailed($haystack)) {
            return [
                'translationKey' => 'errors.cloud_connection_failed',
                'fallbackMessage' => 'Unable to connect to the cloud storage server. Check endpoint URL, network, and SSL settings.',
                'httpStatus' => 502,
            ];
        }

        return [
            'translationKey' => 'errors.cloud_storage_error',
            'fallbackMessage' => 'Cloud storage operation failed.',
            'httpStatus' => 502,
        ];
    }

    private function isMimeRejected(string $codeLower, ?int $status, string $haystack): bool
    {
        if ($status === 415 || $codeLower === 'invalidmimetype' || $codeLower === 'unsupportedmediatype') {
            return true;
        }

        return str_contains($haystack, 'invalidmimetype')
            || (str_contains($haystack, 'mime type') && str_contains($haystack, 'not supported'));
    }

    private function isAuthFailed(string $codeLower, ?int $status, string $haystack): bool
    {
        $authCodes = [
            'invalidaccesskeyid',
            'signaturedoesnotmatch',
            'expiredtoken',
            'invalidtoken',
            'invalidclienttokenid',
            'authfailure',
            'authenticationfailed',
            'authorizationfailure',
            'unauthorized',
            'invalidsecurity',
        ];
        if ($status === 401 || in_array($codeLower, $authCodes, true)) {
            return true;
        }

        return str_contains($haystack, 'invalidaccesskeyid')
            || str_contains($haystack, 'signaturedoesnotmatch')
            || str_contains($haystack, 'expiredtoken')
            || str_contains($haystack, 'authentication failed')
            || str_contains($haystack, 'server failed to authenticate')
            || str_contains($haystack, 'unable to authenticate')
            || str_contains($haystack, 'login incorrect')
            || str_contains($haystack, 'invalid credentials')
            || str_contains($haystack, 'invalid_grant');
    }

    private function isBucketNotFound(string $codeLower, string $haystack): bool
    {
        $bucketCodes = ['nosuchbucket', 'containernotfound', 'bucketnotfound'];
        if (in_array($codeLower, $bucketCodes, true)) {
            return true;
        }

        return str_contains($haystack, 'nosuchbucket')
            || str_contains($haystack, 'containernotfound')
            || str_contains($haystack, 'specified bucket does not exist')
            || str_contains($haystack, 'bucket does not exist')
            || str_contains($haystack, 'container does not exist')
            || (str_contains($haystack, '"reason":"notfound"') && str_contains($haystack, '"code":404'));
    }

    private function isAccessDenied(string $codeLower, ?int $status, string $haystack): bool
    {
        $deniedCodes = [
            'accessdenied',
            'forbidden',
            'accountproblem',
            'allaccessdisabled',
            'authorizationpermissionmismatch',
            'insufficientpermissions',
        ];
        if ($status === 403 || in_array($codeLower, $deniedCodes, true)) {
            return true;
        }

        return str_contains($haystack, 'accessdenied')
            || str_contains($haystack, 'access denied')
            || str_contains($haystack, 'permission denied')
            || str_contains($haystack, 'no license is installed');
    }

    private function isQuotaExceeded(string $codeLower, ?int $status, string $haystack): bool
    {
        $quotaCodes = ['entitytoolarge', 'quotaexceeded', 'insufficientstorage', 'maxmessagelengthexceeded'];
        if ($status === 413 || $status === 507 || in_array($codeLower, $quotaCodes, true)) {
            return true;
        }

        return str_contains($haystack, 'entitytoolarge')
            || str_contains($haystack, 'quota exceeded')
            || str_contains($haystack, 'no space left')
            || str_contains($haystack, 'exceeded the maximum allowed size');
    }

    private function isRateLimited(string $codeLower, ?int $status, string $haystack): bool
    {
        $rateCodes = ['slowdown', 'toomanyrequests', 'requestlimitexceeded', 'throttling', 'serverbusy', 'serviceunavailable'];
        if ($status === 429 || $status === 503 || in_array($codeLower, $rateCodes, true)) {
            return true;
        }

        return str_contains($haystack, 'slowdown')
            || str_contains($haystack, 'too many requests')
            || str_contains($haystack, 'rate limit');
    }

    private function isConnectionFailed(string $haystack): bool
    {
        $patterns = [
            'curl error 6',
            'curl error 7',
            'curl error 28',
            'curl error 35',
            'curl error 52',
            'curl error 56',
            'curl error 60',
            'could not resolve host',
            'failed to connect',
            'connection refused',
            'connection timed out',
            'operation timed out',
            'ssl certificate',
            'unable to connect',
            'name or service not known',
            'getaddrinfo',
        ];

        foreach ($patterns as $pattern) {
            if (str_contains($haystack, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{providerCode: ?string, statusCode: ?int, combinedMessage: string, leafMessage: string}
     */
    private function extractSignals(Throwable $exception): array
    {
        $providerCode = null;
        $statusCode = null;
        $messages = [];
        $leafMessage = $exception->getMessage();

        $cursor = $exception;
        $depth = 0;
        while ($cursor !== null && $depth < self::MAX_CHAIN_DEPTH) {
            ++$depth;
            $msg = trim($cursor->getMessage());
            if ($msg !== '') {
                $messages[] = $msg;
                $leafMessage = $msg;
            }

            if ($providerCode === null && method_exists($cursor, 'getAwsErrorCode')) {
                $rawCode = $cursor->getAwsErrorCode();
                if (is_string($rawCode) && trim($rawCode) !== '') {
                    $providerCode = trim($rawCode);
                }
            }

            if ($statusCode === null && method_exists($cursor, 'getStatusCode')) {
                $rawStatus = $cursor->getStatusCode();
                if (is_int($rawStatus) && $rawStatus >= 100 && $rawStatus <= 599) {
                    $statusCode = $rawStatus;
                }
            }

            if ($statusCode === null && method_exists($cursor, 'getResponse')) {
                $response = $cursor->getResponse();
                if (is_object($response) && method_exists($response, 'getStatusCode')) {
                    $rawStatus = $response->getStatusCode();
                    if (is_int($rawStatus) && $rawStatus >= 100 && $rawStatus <= 599) {
                        $statusCode = $rawStatus;
                    }
                }
            }

            $cursor = $cursor->getPrevious();
        }

        $combined = implode(' | ', $messages);
        if ($providerCode === null && preg_match('/<Code>([A-Za-z0-9_.-]{2,64})<\/Code>/', $combined, $m) === 1) {
            $providerCode = $m[1];
        }

        return [
            'providerCode' => $providerCode,
            'statusCode' => $statusCode,
            'combinedMessage' => $combined,
            'leafMessage' => $leafMessage,
        ];
    }

    private function collectCombinedMessage(Throwable $exception): string
    {
        $parts = [];
        $cursor = $exception;
        $depth = 0;
        while ($cursor !== null && $depth < self::MAX_CHAIN_DEPTH) {
            ++$depth;
            $msg = trim($cursor->getMessage());
            if ($msg !== '') {
                $parts[] = $msg;
            }
            $cursor = $cursor->getPrevious();
        }

        return implode(' -> ', $parts);
    }

    private function buildDebugHint(?string $providerCode, ?int $statusCode, string $leafMessage): string
    {
        $prefixParts = [];
        if ($providerCode !== null && $providerCode !== '') {
            $prefixParts[] = $providerCode;
        }
        if ($statusCode !== null) {
            $prefixParts[] = 'HTTP ' . $statusCode;
        }
        $cleanLeaf = $this->sanitizeDiagnosticText($leafMessage);

        return $prefixParts !== []
            ? '[' . implode(' / ', $prefixParts) . '] ' . $cleanLeaf
            : $cleanLeaf;
    }

    public function sanitizeDiagnosticText(string $raw): string
    {
        $clean = preg_replace(
            '/([a-z][a-z0-9+.-]*:\/\/)([^@\/\s]+@)/i',
            '$1[REDACTED]@',
            $raw,
        ) ?? $raw;
        $clean = preg_replace(
            '/(X-Amz-Signature|X-Amz-Credential|X-Amz-Security-Token|AWSAccessKeyId|Signature|sig|secret|password|token|key)=([^&\s"\'<>]+)/i',
            '$1=[REDACTED]',
            $clean,
        ) ?? $clean;
        $clean = preg_replace(
            '/\b(Proxy-Authorization|X-Amz-Security-Token|X-Api-Key)\s*:\s*[^\r\n]+/i',
            '$1: [REDACTED]',
            $clean,
        ) ?? $clean;
        $clean = preg_replace('/(Authorization:\s*)([^\r\n]+)/i', '$1[REDACTED]', $clean) ?? $clean;
        $clean = preg_replace(
            '/"([a-z0-9_.-]*(?:secret|password|token|private_key|access_key|api_key)[a-z0-9_.-]*)"\s*:\s*"[^"]*"/i',
            '"$1":"[REDACTED]"',
            $clean,
        ) ?? $clean;
        $clean = preg_replace('/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/', '[REDACTED]', $clean) ?? $clean;
        $clean = preg_replace('/\s+/', ' ', trim($clean)) ?? trim($clean);
        $clean = mb_scrub($clean, 'UTF-8');

        if (strlen($clean) > self::MAX_DEBUG_HINT_LENGTH) {
            return mb_strcut($clean, 0, self::MAX_DEBUG_HINT_LENGTH - 3, 'UTF-8') . '...';
        }

        return $clean;
    }
}
