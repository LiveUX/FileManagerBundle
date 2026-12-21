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
        $signals = $this->extractSignals($exception);
        $classified = $this->classifyFromSignals($signals);

        if ($this->logger !== null) {
            $this->logger->error(
                'LiveUX FileManager cloud storage error [{operation}] on volume "{volume}" ({driver}): {translationKey}',
                [
                    'operation' => $operation,
                    'volume' => $this->sanitizeVolumeLabel($volumeName),
                    'driver' => $driver ?? 'unknown',
                    'translationKey' => $classified['translationKey'],
                    'providerCode' => $classified['providerCode'],
                    'httpStatus' => $classified['httpStatus'],
                    'exceptionClass' => $exception::class,
                    'summary' => $this->sanitizeDiagnosticText($signals['logSummary']),
                ],
            );
        }

        return $classified;
    }

    private function sanitizeVolumeLabel(?string $volumeName): string
    {
        if ($volumeName === null || $volumeName === '') {
            return 'default';
        }
        $clean = preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', '', $volumeName) ?? '';
        $clean = trim($clean);
        if ($clean === '') {
            return 'default';
        }

        return strlen($clean) > 64 ? substr($clean, 0, 64) : $clean;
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
        return $this->classifyFromSignals($this->extractSignals($exception));
    }

    /**
     * @param array{providerCode: ?string, statusCode: ?int, combinedMessage: string, logSummary: string, leafMessage: string} $signals
     *
     * @return array{
     *     translationKey: string,
     *     fallbackMessage: string,
     *     httpStatus: int,
     *     providerCode: ?string,
     *     debugHint: ?string
     * }
     */
    private function classifyFromSignals(array $signals): array
    {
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
     * @return array{providerCode: ?string, statusCode: ?int, combinedMessage: string, logSummary: string, leafMessage: string}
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
                if (is_string($rawCode)) {
                    $trimmedCode = trim($rawCode);
                    if ($trimmedCode !== '' && preg_match('/^[A-Za-z0-9_.-]{2,64}$/', $trimmedCode) === 1) {
                        $providerCode = $trimmedCode;
                    }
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
            'logSummary' => implode(' -> ', $messages),
            'leafMessage' => $leafMessage,
        ];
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
        $hint = $prefixParts !== []
            ? '[' . implode(' / ', $prefixParts) . '] ' . $cleanLeaf
            : $cleanLeaf;

        if (strlen($hint) > self::MAX_DEBUG_HINT_LENGTH) {
            return mb_strcut($hint, 0, self::MAX_DEBUG_HINT_LENGTH - 3, 'UTF-8') . '...';
        }

        return $hint;
    }

    public function sanitizeDiagnosticText(string $raw): string
    {
        return $this->sanitizeDiagnosticTextInternal($raw, 0);
    }

    private function sanitizeDiagnosticTextInternal(string $raw, int $depth): string
    {
        $clean = preg_replace(
            '/([a-z][a-z0-9+.-]*:\/\/)([^\/\s]+@)/i',
            '$1[REDACTED]@',
            $raw,
        );
        if (!is_string($clean)) {
            return '[DIAGNOSTIC REDACTED]';
        }
        $clean = preg_replace(
            '/(^|[\s"\'(,;])(?!(?:mailto|email|from|to|cc|bcc|reply-to|contact|owner|account|sender|recipient):)([^\s:@\/"\'()]+):([^\s@\/"\'()]+)@([a-z0-9.-]+)/i',
            '$1$2:[REDACTED]@$4',
            $clean,
        );
        if (!is_string($clean)) {
            return '[DIAGNOSTIC REDACTED]';
        }
        $clean = preg_replace(
            '/\b(Proxy-Authorization|X-Amz-Security-Token|X-Amz-Signature|X-Api-Key|Set-Cookie|Cookie)\s*:\s*(?:\\\\.|"(?:\\\\.|[^"\\\\])*(?:"|$)|[^\r\n"\\\\])+(?:\\\\)?/i',
            '$1: [REDACTED]',
            $clean,
        );
        if (!is_string($clean)) {
            return '[DIAGNOSTIC REDACTED]';
        }
        $clean = preg_replace('/\b(Authorization\s*:\s*)(?:\\\\.|"(?:\\\\.|[^"\\\\])*(?:"|$)|[^\r\n"\\\\])+(?:\\\\)?/i', '$1[REDACTED]', $clean);
        if (!is_string($clean)) {
            return '[DIAGNOSTIC REDACTED]';
        }
        $clean = preg_replace_callback(
            '/\b(Bearer)[\s:]+([a-z0-9_.-]+=(?:\\\\"(?:\\\\[^"]|[^"\\\\])*(?:\\\\"|$)|"(?:\\\\.|[^"\\\\])*(?:"|$)|\'(?:\\\\.|[^\'\\\\])*(?:\'|$))|\\\\"(?:\\\\[^"]|[^"\\\\])*(?:\\\\"|$)|"(?:\\\\.|[^"\\\\])*(?:"|$)|\'(?:\\\\.|[^\'\\\\])*(?:\'|$)|[^\s"\'<>\\\\]+)/i',
            static function (array $m): string {
                $lowerVal = strtolower($m[2]);
                if ($lowerVal === 'token' || $lowerVal === '[redacted]') {
                    return $m[0];
                }

                return $m[1] . ' [REDACTED]';
            },
            $clean,
        );
        if (!is_string($clean)) {
            return '[DIAGNOSTIC REDACTED]';
        }
        $clean = preg_replace_callback(
            '/(?<![a-z0-9_.-])([a-z0-9_.-]+)=(\\\\"(?:\\\\[^"]|[^"\\\\])*(?:\\\\"|$)|"(?:\\\\.|[^"\\\\])*(?:"|$)|\'(?:\\\\.|[^\'\\\\])*(?:\'|$)|[^?&\s"\'<>\\\\]+)/i',
            function (array $m) use ($depth): string {
                if ($this->isSensitiveKey($m[1])) {
                    return $m[1] . '=[REDACTED]';
                }
                if ($depth < 2 && strlen($m[2]) >= 4 && str_starts_with($m[2], '\\"') && str_ends_with($m[2], '\\"')) {
                    return $m[1] . '=\\"' . $this->sanitizeNestedValue(substr($m[2], 2, -2), $depth + 1) . '\\"';
                }
                if ($depth < 2 && strlen($m[2]) >= 2 && ($m[2][0] === '"' || $m[2][0] === "'")) {
                    $q = $m[2][0];
                    $inner = str_ends_with($m[2], $q) ? substr($m[2], 1, -1) : substr($m[2], 1);
                    $sanitizedInner = $this->sanitizeNestedValue($inner, $depth + 1);

                    return $m[1] . '=' . $q . $sanitizedInner . (str_ends_with($m[2], $q) ? $q : '');
                }
                if ($depth < 2 && preg_match('/%(?:25){0,4}3d/i', $m[2]) === 1) {
                    return $m[1] . '=' . $this->redactPercentEncodedSecrets($m[2]);
                }

                return $m[0];
            },
            $clean,
        );
        if (!is_string($clean)) {
            return '[DIAGNOSTIC REDACTED]';
        }
        $clean = preg_replace_callback(
            '/(?<![a-z0-9_.-])([a-z0-9_.-]+)\s*:\s*(\\\\"(?:\\\\[^"]|[^"\\\\])*(?:\\\\"|$)|"(?:\\\\.|[^"\\\\])*(?:"|$)|\'(?:\\\\.|[^\'\\\\])*(?:\'|$)|[^\s,;}"\'<>\\\\]+)/i',
            function (array $m) use ($depth): string {
                if ($this->isSensitiveKey($m[1])) {
                    return $m[1] . ': [REDACTED]';
                }
                if ($depth < 2 && strlen($m[2]) >= 4 && str_starts_with($m[2], '\\"') && str_ends_with($m[2], '\\"')) {
                    return $m[1] . ': \\"' . $this->sanitizeNestedValue(substr($m[2], 2, -2), $depth + 1) . '\\"';
                }
                if ($depth < 2 && strlen($m[2]) >= 2 && ($m[2][0] === '"' || $m[2][0] === "'")) {
                    $q = $m[2][0];
                    $inner = str_ends_with($m[2], $q) ? substr($m[2], 1, -1) : substr($m[2], 1);

                    return $m[1] . ': ' . $q . $this->sanitizeNestedValue($inner, $depth + 1) . (str_ends_with($m[2], $q) ? $q : '');
                }

                return $m[0];
            },
            $clean,
        );
        if (!is_string($clean)) {
            return '[DIAGNOSTIC REDACTED]';
        }
        $clean = preg_replace_callback(
            '/"([a-z0-9_.-]+)"\s*:\s*("(?:\\\\.|[^"\\\\])*(?:"|$)|true|false|null|-?\d+(?:\.\d+)?)/i',
            function (array $m) use ($depth): string {
                $isQuoted = $m[2][0] === '"';
                if ($this->isSensitiveKey($m[1])) {
                    return '"' . $m[1] . '":"[REDACTED]"';
                }
                if ($depth < 2 && $isQuoted && strlen($m[2]) > 2) {
                    $closed = str_ends_with($m[2], '"');
                    $inner = $closed ? substr($m[2], 1, -1) : substr($m[2], 1);

                    return '"' . $m[1] . '":"' . $this->sanitizeNestedValue($inner, $depth + 1) . ($closed ? '"' : '');
                }

                return $m[0];
            },
            $clean,
        );
        if (!is_string($clean)) {
            return '[DIAGNOSTIC REDACTED]';
        }
        $clean = $this->redactPercentEncodedSecrets($clean);
        $clean = preg_replace('/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/', '[REDACTED]', $clean);
        if (!is_string($clean)) {
            return '[DIAGNOSTIC REDACTED]';
        }
        $xmlSlice = strlen($clean) > 4096 ? mb_strcut($clean, 0, 4096, 'UTF-8') : $clean;
        $xmlTags = 'AWSAccessKeyId|SecretAccessKey|SessionToken|SignatureProvided|Signature|AccessKeyId|AccessKey|SecretKey|ApiKey|ClientSecret|PrivateKey|SecurityToken|SessionId|Passphrase|Password|Secret|Token|Authorization';
        $cleanXml = preg_replace(
            '/<((?:[A-Za-z0-9_.-]+:)?(?:' . $xmlTags . '))(?:\s[^>]*?)?(?:\/>|>(?:(?!<\/\1\s*>)[\s\S])*?(?:<\/\1\s*>|$))/i',
            '<$1>[REDACTED]</$1>',
            $xmlSlice,
        );
        if (!is_string($cleanXml)) {
            return '[DIAGNOSTIC REDACTED]';
        }
        $cleanXml = preg_replace(
            '/&lt;((?:[A-Za-z0-9_.-]+:)?(?:' . $xmlTags . '))(?:\s(?:(?!&gt;)[\s\S])*?)?(?:\/&gt;|&gt;(?:(?!&lt;\/\1\s*&gt;)[\s\S])*?(?:&lt;\/\1\s*&gt;|$))/i',
            '&lt;$1&gt;[REDACTED]&lt;/$1&gt;',
            $cleanXml,
        );
        if (!is_string($cleanXml)) {
            return '[DIAGNOSTIC REDACTED]';
        }
        $clean = $cleanXml;
        if ($depth > 0) {
            return $clean;
        }
        $clean = mb_scrub($clean, 'UTF-8');
        $clean = preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\s]+/u', ' ', trim($clean));
        if (!is_string($clean)) {
            return '[DIAGNOSTIC REDACTED]';
        }

        if (strlen($clean) > self::MAX_DEBUG_HINT_LENGTH) {
            return mb_strcut($clean, 0, self::MAX_DEBUG_HINT_LENGTH - 3, 'UTF-8') . '...';
        }

        return $clean;
    }

    private function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);
        $compact = str_replace(['_', '-', '.'], '', $lower);
        $exactKeys = [
            'sig',
            'signature',
            'signatureprovided',
            'xamzsignature',
            'xamzcredential',
            'xamzsecuritytoken',
            'xapikey',
            'awsaccesskeyid',
            'secretaccesskey',
            'sessiontoken',
            'securitytoken',
            'accesskey',
            'accesskeyid',
            'secretkey',
            'privatekey',
            'apikey',
            'clientsecret',
            'password',
            'passwd',
            'userpwd',
            'urlsig',
            'googleaccessid',
            'sessionid',
            'jsessionid',
            'phpsessid',
            'secret',
            'token',
            'authorization',
            'proxyauthorization',
            'cookie',
            'setcookie',
            'jwt',
            'hmac',
            'otp',
        ];
        if (in_array($compact, $exactKeys, true)) {
            return true;
        }

        if (
            in_array($compact, [
                'continuationtoken',
                'nextcontinuationtoken',
                'pagetoken',
                'nexttoken',
                'resumptiontoken',
                'cancellationtoken',
                'scrolltoken',
                'cursortoken',
                'synctoken',
            ], true)
        ) {
            return false;
        }

        if (
            str_contains($compact, 'secret')
            || str_contains($compact, 'password')
            || str_contains($compact, 'passwd')
            || str_contains($compact, 'passphrase')
            || str_contains($compact, 'credential')
            || str_contains($compact, 'signingkey')
            || str_contains($compact, 'encryptionkey')
            || str_contains($compact, 'customerkey')
            || str_contains($compact, 'privatekey')
            || str_contains($compact, 'apikey')
            || str_contains($compact, 'accesskey')
            || str_contains($compact, 'sessiontoken')
            || str_contains($compact, 'securitytoken')
            || str_contains($compact, 'signature')
            || str_ends_with($compact, 'token')
        ) {
            return true;
        }

        return preg_match('/(?:^|[_.-])(token|sig|pwd|jwt|hmac|otp)(?:$|[_.-])/', $lower) === 1;
    }

    private function sanitizeNestedValue(string $inner, int $nextDepth): string
    {
        if (str_contains($inner, '\\"')) {
            $unescaped = preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)\\\\"/', '$1"', $inner);
            if (!is_string($unescaped)) {
                return '[DIAGNOSTIC REDACTED]';
            }
            $sanitized = $this->sanitizeDiagnosticTextInternal($unescaped, $nextDepth);
            $reEscaped = preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)"/', '$1\\"', $sanitized);

            return is_string($reEscaped) ? $reEscaped : '[DIAGNOSTIC REDACTED]';
        }

        return $this->sanitizeDiagnosticTextInternal($inner, $nextDepth);
    }

    private function redactPercentEncodedSecrets(string $value): string
    {
        if (preg_match('/%(?:25){0,4}3d/i', $value) !== 1) {
            return $value;
        }

        $redacted = preg_replace_callback(
            '/(?<![a-z0-9_.-])([a-z0-9_.-]+)(%(?:25){0,4}3d)((?:(?!%(?:25){0,4}26|&|\s|["\'<>]).)*)/i',
            fn (array $m): string => $this->isSensitiveKey($m[1]) ? ($m[1] . $m[2] . '[REDACTED]') : $m[0],
            $value,
        );

        return is_string($redacted) ? $redacted : '[DIAGNOSTIC REDACTED]';
    }
}
