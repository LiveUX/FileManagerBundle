<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Controller;

use DateTimeImmutable;
use League\Flysystem\FilesystemException;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\EventListener\CacheInvalidationListener;
use LiveUX\FileManagerBundle\EventListener\MetadataSyncListener;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\UploadManager;
use LiveUX\FileManagerBundle\Service\UploadRollbackService;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\ByteSizeParser;
use LiveUX\FileManagerBundle\Util\SessionLockReleaser;
use RuntimeException;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Throwable;

final readonly class UploadController
{
    private const int MAX_ROLLBACK_JSON_BYTES = 262_144;
    private const int MAX_ROLLBACK_BATCH_TOKENS = 50;

    public function __construct(
        private ConfigProviderInterface $configProvider,
        private UploadManager $uploadManager,
        private CsrfRequestValidator $csrfValidator,
        private MessageTranslator $messageTranslator = new MessageTranslator(),
        private CloudErrorClassifier $cloudErrorClassifier = new CloudErrorClassifier(),
        private ?TokenStorageInterface $tokenStorage = null,
        private ?UploadRollbackService $rollbackService = null,
        private ?VolumeRegistry $volumeRegistry = null,
        private ?CacheInvalidationListener $cacheInvalidationListener = null,
        private ?MetadataSyncListener $metadataSyncListener = null,
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $post = $request->request->all();
        $files = $request->files->all();
        $file = $files['file'] ?? null;
        $profile = null;

        // Detect PHP post_max_size overflow BEFORE profile/CSRF checks because PHP empties $_POST & $_FILES on overflow.
        if (!$file instanceof UploadedFile && $this->isPostMaxSizeExceeded($request)) {
            return $this->buildPostMaxSizeResponse($request);
        }

        try {
            $rawProfile = $this->scalarPostString($post, 'profile', 'default');
            $profileName = $rawProfile !== '' ? $rawProfile : 'default';
            $volumeName = $this->optionalPostString($post, 'volume');
            $directory = $this->scalarPostString($post, 'path', '');
            $uploadId = $this->optionalPostString($post, 'uploadId');
            $chunkIndex = $this->parseNonNegativePostInt($post, 'chunkIndex', 0);
            $totalChunks = $this->parseNonNegativePostInt($post, 'totalChunks', 1);
            if ($chunkIndex === null || $totalChunks === null || $totalChunks < 1) {
                return $this->privateJsonResponse([
                    'ok' => false,
                    'error' => $this->messageTranslator->trans('errors.invalid_json', [], $this->messageTranslator->resolveLocale($request), 'Invalid request parameter.'),
                    'code' => 'errors.invalid_json',
                ], Response::HTTP_BAD_REQUEST);
            }
            $originalName = $this->optionalPostString($post, 'filename');

            try {
                $profile = $this->configProvider->getProfile($profileName);
            } catch (FileManagerException $e) {
                $this->csrfValidator->assertValid($request, null);

                throw $e;
            }
            $locale = $this->messageTranslator->resolveLocale($request, $profile);
            $this->csrfValidator->assertValid($request, $profile);

            if (!$file instanceof UploadedFile) {
                return $this->privateJsonResponse([
                    'ok' => false,
                    'error' => $this->messageTranslator->trans('errors.no_file_uploaded', [], $locale, 'No file uploaded.'),
                    'code' => 'errors.no_file_uploaded',
                ], Response::HTTP_BAD_REQUEST);
            }

            if (!$file->isValid()) {
                return $this->buildPhpUploadErrorResponse($file, $locale);
            }

            // Release PHP session lock after CSRF validation (warming lazy security token first) so parallel_uploads run concurrently.
            SessionLockReleaser::release($request, $this->tokenStorage);

            $uploadedAt = new DateTimeImmutable();
            $resolvedVolumeName = $volumeName !== null && $volumeName !== '' ? $volumeName : null;
            $result = $this->uploadManager->handleUpload(
                profile: $profile,
                uploadedFile: $file,
                targetDirectory: $directory,
                volumeName: $resolvedVolumeName,
                uploadId: $uploadId,
                chunkIndex: $chunkIndex,
                totalChunks: $totalChunks,
                originalFilename: $originalName !== null && $originalName !== '' ? $originalName : null,
                fixedDate: $uploadedAt,
            );

            return $this->privateJsonResponse($this->buildSuccessPayload($result, $locale, $profile, $resolvedVolumeName, $uploadedAt));
        } catch (AccessDeniedException $e) {
            return $this->buildExceptionResponse($e, Response::HTTP_FORBIDDEN, $request, $profile);
        } catch (FileManagerException $e) {
            $status = $e->getCode() === Response::HTTP_REQUEST_ENTITY_TOO_LARGE
                ? Response::HTTP_REQUEST_ENTITY_TOO_LARGE
                : Response::HTTP_UNPROCESSABLE_ENTITY;

            return $this->buildExceptionResponse($e, $status, $request, $profile);
        } catch (FileException $e) {
            return $this->buildUploadFailureResponse($e, $request, $profile);
        } catch (FilesystemException|RuntimeException $e) {
            return $this->buildUploadFailureResponse($e, $request, $profile);
        }
    }

    public function rollback(Request $request): JsonResponse
    {
        $profile = null;
        $requestedVolume = null;
        try {
            $payload = $this->decodeRollbackJsonBody($request);
            $rawProfile = $this->scalarPostString($payload, 'profile', 'default');
            $profileName = $rawProfile !== '' ? $rawProfile : 'default';
            $rawVol = $payload['volume'] ?? null;
            if ($rawVol !== null && !is_string($rawVol)) {
                throw new FileManagerException('Parameter "volume" must be a string.', 'errors.invalid_json');
            }
            $requestedVolume = is_string($rawVol) && $rawVol !== '' ? $rawVol : null;

            try {
                $profile = $this->configProvider->getProfile($profileName);
            } catch (FileManagerException $e) {
                $this->csrfValidator->assertValid($request, null);

                throw $e;
            }
            $this->csrfValidator->assertValid($request, $profile);

            if ($this->rollbackService === null) {
                throw new FileManagerException('Upload rollback service is not configured.', 'errors.action_failed');
            }

            $tokens = $this->extractRollbackTokens($payload);
            SessionLockReleaser::release($request, $this->tokenStorage);

            if (count($tokens) === 1 && !array_key_exists('rollbackTokens', $payload)) {
                $outcome = $this->rollbackService->rollbackByToken($tokens[0], $profile->name);

                return $this->privateJsonResponse([
                    'ok' => true,
                    'deleted' => $outcome['deleted'] ? 1 : 0,
                    'results' => [['ok' => true, ...$outcome]],
                ]);
            }

            $results = [];
            $deletedCount = 0;
            $allOk = true;
            $allAccessDenied = true;
            $locale = $this->messageTranslator->resolveLocale($request, $profile);
            $executeBatch = function () use ($tokens, $profile, $locale, $requestedVolume, &$results, &$deletedCount, &$allOk, &$allAccessDenied): void {
                foreach ($tokens as $tok) {
                    try {
                        $outcome = $this->rollbackService->rollbackByToken($tok, $profile->name);
                        if ($outcome['deleted']) {
                            ++$deletedCount;
                        }
                        $allAccessDenied = false;
                        $results[] = ['ok' => true, ...$outcome];
                    } catch (AccessDeniedException $e) {
                        $allOk = false;
                        $results[] = [
                            'ok' => false,
                            'deleted' => false,
                            'error' => $this->messageTranslator->translateException($e, $locale),
                            'code' => $e->getTranslationKey(),
                        ];
                    } catch (FileManagerException $e) {
                        $allOk = false;
                        $allAccessDenied = false;
                        $results[] = [
                            'ok' => false,
                            'deleted' => false,
                            'error' => $this->messageTranslator->translateException($e, $locale),
                            'code' => $e->getTranslationKey(),
                        ];
                    } catch (FilesystemException|RuntimeException $e) {
                        $allOk = false;
                        $allAccessDenied = false;
                        $classified = $this->cloudErrorClassifier->classifyAndLog($e, 'upload_rollback', $requestedVolume);
                        $results[] = [
                            'ok' => false,
                            'deleted' => false,
                            'error' => $this->messageTranslator->trans($classified['translationKey'], [], $locale, $classified['fallbackMessage']),
                            'code' => $classified['translationKey'],
                        ];
                    }
                }
            };

            $this->runRollbackInBatch($executeBatch);

            $statusCode = (!$allOk && $deletedCount === 0 && $allAccessDenied)
                ? Response::HTTP_FORBIDDEN
                : Response::HTTP_OK;

            return $this->privateJsonResponse([
                'ok' => $allOk,
                'deleted' => $deletedCount,
                'results' => $results,
            ], $statusCode);
        } catch (AccessDeniedException $e) {
            return $this->buildExceptionResponse($e, Response::HTTP_FORBIDDEN, $request, $profile);
        } catch (FileManagerException $e) {
            $status = $e->getCode() === Response::HTTP_REQUEST_ENTITY_TOO_LARGE
                ? Response::HTTP_REQUEST_ENTITY_TOO_LARGE
                : Response::HTTP_UNPROCESSABLE_ENTITY;

            return $this->buildExceptionResponse($e, $status, $request, $profile);
        } catch (FilesystemException|RuntimeException $e) {
            return $this->buildUploadFailureResponse($e, $request, $profile, 'upload_rollback', $requestedVolume);
        }
    }

    private function runRollbackInBatch(callable $callback): void
    {
        $runner = $callback;
        if ($this->metadataSyncListener !== null) {
            $next = $runner;
            $runner = fn (): mixed => $this->metadataSyncListener->runInBatch($next);
        }
        if ($this->cacheInvalidationListener !== null) {
            $next = $runner;
            $runner = fn (): mixed => $this->cacheInvalidationListener->runInBatch($next);
        }
        $runner();
    }

    /**
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>
     */
    private function buildSuccessPayload(
        array $result,
        string $locale,
        ?ProfileConfig $profile = null,
        ?string $volumeName = null,
        ?DateTimeImmutable $uploadedAt = null,
    ): array {
        $payload = ['ok' => true, ...$result];
        if (is_string($result['duplicateOf'] ?? null) && $result['duplicateOf'] !== '') {
            $existing = '/' . ltrim($result['duplicateOf'], '/');
            $payload['warning'] = ($result['reused'] ?? false) === true
                ? $this->messageTranslator->trans('messages.duplicate_reused', ['%existing%' => $existing], $locale, 'Duplicate detected — reused existing file: %existing%')
                : $this->messageTranslator->trans('messages.duplicate_warning', ['%existing%' => $existing], $locale, 'Duplicate file notice: identical content already exists at %existing%');
        }

        if (
            $this->rollbackService !== null
            && $this->volumeRegistry !== null
            && $profile !== null
            && ($result['completed'] ?? true) === true
            && ($result['reused'] ?? false) !== true
            && ($result['overwritten'] ?? false) !== true
            && is_string($result['path'] ?? null)
            && $result['path'] !== ''
        ) {
            try {
                $vol = $uploadedAt !== null
                    ? $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $uploadedAt)
                    : $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
                $payload['rollbackToken'] = $this->rollbackService->issueToken($profile, $vol, $result['path'], null, $uploadedAt);
            } catch (Throwable) {
                // Never fail a completed upload if signing secret is unconfigured in minimal tests.
            }
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeRollbackJsonBody(Request $request): array
    {
        $declaredLength = trim((string) ($request->headers->get('Content-Length') ?? ''));
        if ($declaredLength !== '' && ctype_digit($declaredLength)) {
            $lengthDigits = ltrim($declaredLength, '0');
            if ($lengthDigits !== '' && (strlen($lengthDigits) > 18 || (int) $lengthDigits > self::MAX_ROLLBACK_JSON_BYTES)) {
                throw new FileManagerException('JSON request payload exceeds maximum allowed size.', 'errors.invalid_json', [], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
            }
        }

        $stream = $request->getContent(true);
        try {
            $rawBody = stream_get_contents($stream, self::MAX_ROLLBACK_JSON_BYTES + 1);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        if ($rawBody === false || strlen($rawBody) > self::MAX_ROLLBACK_JSON_BYTES) {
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
     *
     * @return list<string>
     */
    private function extractRollbackTokens(array $payload): array
    {
        $tokens = [];
        if (array_key_exists('rollbackTokens', $payload)) {
            if (!is_array($payload['rollbackTokens'])) {
                throw new FileManagerException('Parameter "rollbackTokens" must be an array of strings.', 'errors.invalid_json');
            }
            if (count($payload['rollbackTokens']) > self::MAX_ROLLBACK_BATCH_TOKENS) {
                throw new FileManagerException('Too many rollback tokens in a single request.', 'errors.invalid_json');
            }
            foreach ($payload['rollbackTokens'] as $raw) {
                if (!is_string($raw) || trim($raw) === '') {
                    throw new FileManagerException('Each rollback token must be a non-empty string.', 'errors.invalid_json');
                }
                $tokens[] = trim($raw);
            }
        } elseif (array_key_exists('rollbackToken', $payload)) {
            if (!is_string($payload['rollbackToken']) || trim($payload['rollbackToken']) === '') {
                throw new FileManagerException('Parameter "rollbackToken" must be a non-empty string.', 'errors.invalid_json');
            }
            $tokens[] = trim($payload['rollbackToken']);
        }

        if ($tokens === []) {
            throw new FileManagerException('Missing rollback token.', 'errors.invalid_json');
        }

        return $tokens;
    }

    private function buildPostMaxSizeResponse(Request $request): JsonResponse
    {
        $locale = $this->messageTranslator->resolveLocale($request);
        $postMax = (string) ini_get('post_max_size');

        return $this->privateJsonResponse([
            'ok' => false,
            'error' => $this->messageTranslator->trans(
                'errors.php_post_max_size',
                ['%limit%' => $postMax !== '' ? $postMax : 'post_max_size'],
                $locale,
                'Upload request exceeds PHP post_max_size (%limit%).',
            ),
            'code' => 'errors.php_post_max_size',
        ], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
    }

    private function buildExceptionResponse(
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

    private function buildUploadFailureResponse(
        Throwable $exception,
        Request $request,
        ?ProfileConfig $profile,
        string $operation = 'upload',
        ?string $overrideVolumeName = null,
    ): JsonResponse {
        $locale = $this->messageTranslator->resolveLocale($request, $profile);
        $rawVolume = $overrideVolumeName ?? ($request->request->all()['volume'] ?? null);
        $volumeName = is_string($rawVolume) && $rawVolume !== '' ? $rawVolume : null;
        $classified = $this->cloudErrorClassifier->classifyAndLog(
            $exception,
            $operation,
            $volumeName,
        );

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

    /**
     * @param array<string, mixed> $post
     */
    private function scalarPostString(array $post, string $key, string $default = ''): string
    {
        if (!array_key_exists($key, $post) || $post[$key] === null) {
            return $default;
        }
        $val = $post[$key];
        if (!is_string($val)) {
            throw new FileManagerException(sprintf('Parameter "%s" must be a string.', $key), 'errors.invalid_json');
        }

        return $val;
    }

    /**
     * @param array<string, mixed> $post
     */
    private function optionalPostString(array $post, string $key): ?string
    {
        if (!array_key_exists($key, $post) || $post[$key] === null) {
            return null;
        }
        if (!is_string($post[$key])) {
            throw new FileManagerException(sprintf('Parameter "%s" must be a string.', $key), 'errors.invalid_json');
        }

        return $post[$key];
    }

    private function buildPhpUploadErrorResponse(UploadedFile $file, string $locale): JsonResponse
    {
        if ($file->getError() === UPLOAD_ERR_INI_SIZE || $file->getError() === UPLOAD_ERR_FORM_SIZE) {
            $iniMax = (string) ini_get('upload_max_filesize');

            return $this->privateJsonResponse([
                'ok' => false,
                'error' => $this->messageTranslator->trans(
                    'errors.php_upload_max_filesize',
                    ['%limit%' => $iniMax !== '' ? $iniMax : 'upload_max_filesize'],
                    $locale,
                    'Upload chunk exceeds PHP upload_max_filesize (%limit%).',
                ),
                'code' => 'errors.php_upload_max_filesize',
            ], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        // Never echo PHP's raw upload error (untranslated, embeds the client-supplied filename).
        return $this->privateJsonResponse([
            'ok' => false,
            'error' => $this->messageTranslator->trans('errors.upload_failed', [], $locale, 'Upload failed.'),
            'code' => 'errors.upload_failed',
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function parseNonNegativePostInt(array $post, string $key, int $default): ?int
    {
        if (!array_key_exists($key, $post)) {
            return $default;
        }
        $raw = $post[$key];
        if (is_int($raw)) {
            return ($raw >= 0 && $raw <= 999_999_999) ? $raw : null;
        }
        if (!is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return $default;
        }
        if (!ctype_digit($trimmed)) {
            return null;
        }
        $digits = ltrim($trimmed, '0');
        if ($digits === '') {
            return 0;
        }

        return strlen($digits) > 9 ? null : (int) $digits;
    }

    private function isPostMaxSizeExceeded(Request $request): bool
    {
        $rawLength = trim((string) $request->headers->get('Content-Length', ''));
        if ($rawLength === '' || !ctype_digit($rawLength)) {
            return false;
        }
        $digits = ltrim($rawLength, '0');
        $contentLength = $digits === '' ? 0 : (strlen($digits) > 18 ? PHP_INT_MAX : (int) $digits);
        if ($contentLength <= 0 || $request->request->count() > 0 || $request->files->count() > 0) {
            return false;
        }

        $postMaxBytes = ByteSizeParser::parse((string) ini_get('post_max_size'));

        return $postMaxBytes > 0 && $contentLength > $postMaxBytes;
    }
}
