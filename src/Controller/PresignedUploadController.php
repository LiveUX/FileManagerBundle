<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Controller;

use DateTimeImmutable;
use DateTimeZone;
use League\Flysystem\FilesystemException;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\PresignedUploadService;
use LiveUX\FileManagerBundle\Service\UploadRollbackService;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\SessionLockReleaser;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Throwable;

final readonly class PresignedUploadController
{
    private const int MAX_JSON_BODY_BYTES = 2_097_152; // 2 MiB DoS guard

    public function __construct(
        private ConfigProviderInterface $configProvider,
        private PresignedUploadService $presignedUploadService,
        private CsrfRequestValidator $csrfValidator,
        private MessageTranslator $messageTranslator = new MessageTranslator(),
        private CloudErrorClassifier $cloudErrorClassifier = new CloudErrorClassifier(),
        private ?TokenStorageInterface $tokenStorage = null,
        private ?UploadRollbackService $rollbackService = null,
        private ?VolumeRegistry $volumeRegistry = null,
    ) {
    }

    public function initiate(Request $request): JsonResponse
    {
        $profile = null;
        $volume = null;
        try {
            $payload = $this->decodeJsonBody($request);
            $rawProfile = $this->requireString($payload, 'profile', 'default');
            $profileName = $rawProfile !== '' ? $rawProfile : 'default';
            $profile = $this->resolveProfileWithCsrf($request, $profileName);
            SessionLockReleaser::release($request, $this->tokenStorage);

            $volume = $this->optionalNonEmptyString($payload, 'volume');
            $directory = $this->requireString($payload, 'path', '');
            $filename = $this->requireString($payload, 'filename', '');
            $mime = $this->optionalNonEmptyString($payload, 'mime');
            $rawSize = $payload['size'] ?? null;
            $fileSize = 0;
            if ($rawSize === null) {
                $fileSize = 0;
            } elseif (is_int($rawSize)) {
                if ($rawSize < 0) {
                    throw new FileManagerException('Parameter "size" must be a non-negative integer.', 'errors.invalid_json');
                }
                $fileSize = $rawSize;
            } elseif (is_string($rawSize)) {
                $trimmedSize = trim($rawSize);
                if ($trimmedSize === '' || !ctype_digit($trimmedSize)) {
                    throw new FileManagerException('Parameter "size" must be a non-negative integer.', 'errors.invalid_json');
                }
                $digits = ltrim($trimmedSize, '0');
                $fileSize = $digits === '' ? 0 : (strlen($digits) > 18 ? PHP_INT_MAX : (int) $digits);
            } else {
                throw new FileManagerException('Parameter "size" must be a non-negative integer.', 'errors.invalid_json');
            }

            $result = $this->presignedUploadService->initiate(
                profile: $profile,
                targetDirectory: $directory,
                filename: $filename,
                fileSize: $fileSize,
                clientMime: $mime,
                volumeName: $volume,
            );

            return $this->privateJsonResponse(['ok' => true, ...$result]);
        } catch (AccessDeniedException $e) {
            return $this->errorResponse($e, Response::HTTP_FORBIDDEN, $request, $profile);
        } catch (FileManagerException $e) {
            $status = $e->getCode() === Response::HTTP_REQUEST_ENTITY_TOO_LARGE
                ? Response::HTTP_REQUEST_ENTITY_TOO_LARGE
                : Response::HTTP_UNPROCESSABLE_ENTITY;

            return $this->errorResponse($e, $status, $request, $profile);
        } catch (FilesystemException|RuntimeException $e) {
            return $this->cloudUploadError($e, 'presign_initiate', $request, $profile, $volume);
        }
    }

    public function complete(Request $request): JsonResponse
    {
        $profile = null;
        $volume = null;
        try {
            $payload = $this->decodeJsonBody($request);
            $rawProfile = $this->requireString($payload, 'profile', 'default');
            $profileName = $rawProfile !== '' ? $rawProfile : 'default';
            $profile = $this->resolveProfileWithCsrf($request, $profileName);
            SessionLockReleaser::release($request, $this->tokenStorage);

            $volume = $this->optionalNonEmptyString($payload, 'volume');
            $completionToken = $this->requireString($payload, 'completionToken', '');
            $rawParts = $payload['parts'] ?? null;
            $parts = null;
            if (is_array($rawParts)) {
                $parts = [];
                foreach ($rawParts as $item) {
                    if (is_array($item)) {
                        /** @var array<string, mixed> $item */
                        $parts[] = $item;
                    }
                }
            }

            $result = $this->presignedUploadService->complete(
                profile: $profile,
                completionToken: $completionToken,
                volumeName: $volume,
                parts: $parts,
            );

            $issuedAt = is_int($result['issuedAt'] ?? null) ? $result['issuedAt'] : null;
            unset($result['issuedAt']);
            $responsePayload = ['ok' => true, ...$result];
            if (
                $this->rollbackService !== null
                && $this->volumeRegistry !== null
                && ($result['overwritten'] ?? false) !== true
                && is_string($result['path'] ?? null)
                && $result['path'] !== ''
            ) {
                try {
                    $resolvedVolName = is_string($result['volume'] ?? null) && $result['volume'] !== '' ? $result['volume'] : $volume;
                    $issuedAtDate = $issuedAt !== null
                        ? (new DateTimeImmutable('@' . $issuedAt))->setTimezone(new DateTimeZone(date_default_timezone_get()))
                        : null;
                    $resolvedVol = $issuedAtDate !== null
                        ? $this->volumeRegistry->getVolumeForProfileWithContext($profile, $resolvedVolName, $issuedAtDate)
                        : $this->volumeRegistry->getVolumeForProfile($profile, $resolvedVolName);
                    $responsePayload['rollbackToken'] = $this->rollbackService->issueToken($profile, $resolvedVol, $result['path'], null, $issuedAtDate);
                } catch (Throwable) {
                    // Never fail a completed direct upload if signing secret is unconfigured in minimal tests.
                }
            }

            return $this->privateJsonResponse($responsePayload);
        } catch (AccessDeniedException $e) {
            return $this->errorResponse($e, Response::HTTP_FORBIDDEN, $request, $profile);
        } catch (FileManagerException $e) {
            $status = $e->getCode() === Response::HTTP_REQUEST_ENTITY_TOO_LARGE
                ? Response::HTTP_REQUEST_ENTITY_TOO_LARGE
                : Response::HTTP_UNPROCESSABLE_ENTITY;

            return $this->errorResponse($e, $status, $request, $profile);
        } catch (FilesystemException|RuntimeException $e) {
            return $this->cloudUploadError($e, 'presign_complete', $request, $profile, $volume);
        }
    }

    public function abort(Request $request): JsonResponse
    {
        $profile = null;
        $volume = null;
        try {
            $payload = $this->decodeJsonBody($request);
            $rawProfile = $this->requireString($payload, 'profile', 'default');
            $profileName = $rawProfile !== '' ? $rawProfile : 'default';
            $profile = $this->resolveProfileWithCsrf($request, $profileName);
            SessionLockReleaser::release($request, $this->tokenStorage);

            $volume = $this->optionalNonEmptyString($payload, 'volume');
            $completionToken = $this->requireString($payload, 'completionToken', '');

            $this->presignedUploadService->abort(
                profile: $profile,
                completionToken: $completionToken,
                volumeName: $volume,
            );

            return $this->privateJsonResponse(['ok' => true, 'aborted' => true]);
        } catch (AccessDeniedException $e) {
            return $this->errorResponse($e, Response::HTTP_FORBIDDEN, $request, $profile);
        } catch (FileManagerException $e) {
            $status = $e->getCode() === Response::HTTP_REQUEST_ENTITY_TOO_LARGE
                ? Response::HTTP_REQUEST_ENTITY_TOO_LARGE
                : Response::HTTP_UNPROCESSABLE_ENTITY;

            return $this->errorResponse($e, $status, $request, $profile);
        } catch (FilesystemException|RuntimeException $e) {
            return $this->cloudUploadError($e, 'presign_abort', $request, $profile, $volume);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonBody(Request $request): array
    {
        $declaredLength = trim((string) ($request->headers->get('Content-Length') ?? ''));
        if ($declaredLength !== '' && ctype_digit($declaredLength)) {
            $lengthDigits = ltrim($declaredLength, '0');
            if ($lengthDigits !== '' && (strlen($lengthDigits) > 18 || (int) $lengthDigits > self::MAX_JSON_BODY_BYTES)) {
                throw new FileManagerException('JSON request payload exceeds maximum allowed size.', 'errors.invalid_json', [], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
            }
        }

        $stream = $request->getContent(true);
        try {
            $rawBody = stream_get_contents($stream, self::MAX_JSON_BODY_BYTES + 1);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        if ($rawBody === false || strlen($rawBody) > self::MAX_JSON_BODY_BYTES) {
            throw new FileManagerException('JSON request payload exceeds maximum allowed size.', 'errors.invalid_json', [], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $decoded = json_decode($rawBody, true, 16);
        if (!is_array($decoded)) {
            throw new FileManagerException('Invalid JSON request payload.', 'errors.invalid_json');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function optionalNonEmptyString(array $payload, string $key): ?string
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === null) {
            return null;
        }
        if (!is_string($payload[$key])) {
            throw new FileManagerException(sprintf('Parameter "%s" must be a string.', $key), 'errors.invalid_json');
        }

        return $payload[$key] !== '' ? $payload[$key] : null;
    }

    private function resolveProfileWithCsrf(Request $request, string $profileName): ProfileConfig
    {
        try {
            $profile = $this->configProvider->getProfile($profileName);
        } catch (FileManagerException $e) {
            $this->csrfValidator->assertValid($request, null);

            throw $e;
        }

        $this->csrfValidator->assertValid($request, $profile);

        return $profile;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function requireString(array $payload, string $key, string $default): string
    {
        $val = $payload[$key] ?? null;
        if (is_string($val)) {
            return $val;
        }
        if ($val === null) {
            return $default;
        }

        throw new FileManagerException(sprintf('Parameter "%s" must be a string.', $key), 'errors.invalid_json');
    }

    private function errorResponse(
        FileManagerException $exception,
        int $statusCode,
        Request $request,
        ?ProfileConfig $profile,
    ): JsonResponse {
        $locale = $this->messageTranslator->resolveLocale($request, $profile);

        return $this->privateJsonResponse([
            'ok' => false,
            'error' => $this->messageTranslator->translateException($exception, $locale),
            'code' => $exception->getTranslationKey(),
        ], $statusCode);
    }

    private function cloudUploadError(
        Throwable $exception,
        string $operation,
        Request $request,
        ?ProfileConfig $profile,
        ?string $volume = null,
    ): JsonResponse {
        $locale = $this->messageTranslator->resolveLocale($request, $profile);
        $classified = $this->cloudErrorClassifier->classifyAndLog($exception, $operation, $volume, 'AwsS3');

        $body = [
            'ok' => false,
            'error' => $this->messageTranslator->trans($classified['translationKey'], [], $locale, $classified['fallbackMessage']),
            'code' => $classified['translationKey'],
        ];
        if ($classified['debugHint'] !== null) {
            $body['debug'] = $classified['debugHint'];
        }

        $status = $classified['translationKey'] === 'errors.cloud_storage_error'
            ? Response::HTTP_UNPROCESSABLE_ENTITY
            : $classified['httpStatus'];

        return $this->privateJsonResponse($body, $status);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function privateJsonResponse(array $data, int $statusCode = Response::HTTP_OK): JsonResponse
    {
        $response = new JsonResponse($data, $statusCode);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
