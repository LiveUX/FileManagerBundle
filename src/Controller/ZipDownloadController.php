<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Controller;

use DateTimeImmutable;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\ZipArchiveService;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\SessionLockReleaser;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Throwable;

final readonly class ZipDownloadController
{
    private const int MAX_SELECTED_PATHS = 500;
    private const int MAX_JSON_BODY_BYTES = 1_048_576;

    private FileManagerAuthorizer $authorizer;

    public function __construct(
        private ConfigProviderInterface $configProvider,
        private ZipArchiveService $zipArchiveService,
        private CsrfRequestValidator $csrfValidator,
        ?AuthorizationCheckerInterface $authChecker = null,
        private MessageTranslator $messageTranslator = new MessageTranslator(),
        private PathNormalizer $pathNormalizer = new PathNormalizer(),
        private FileSecurityGuard $fileSecurityGuard = new FileSecurityGuard(),
        private ?VolumeRegistry $volumeRegistry = null,
        private CloudErrorClassifier $cloudErrorClassifier = new CloudErrorClassifier(),
        private ?TokenStorageInterface $tokenStorage = null,
        ?FileManagerAuthorizer $authorizer = null,
    ) {
        $this->authorizer = $authorizer ?? new FileManagerAuthorizer($authChecker);
    }

    public function __invoke(Request $request): Response
    {
        $rawBody = $this->readBoundedRequestBody($request, self::MAX_JSON_BODY_BYTES);
        if ($rawBody === null) {
            $locale = $this->messageTranslator->resolveLocale($request);

            return $this->privateJsonResponse([
                'ok' => false,
                'error' => $this->messageTranslator->trans('errors.invalid_json', [], $locale, 'Invalid JSON payload.'),
                'code' => 'errors.invalid_json',
            ], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $payload = json_decode($rawBody, true, 16);
        if (!is_array($payload)) {
            $locale = $this->messageTranslator->resolveLocale($request);

            return $this->privateJsonResponse([
                'ok' => false,
                'error' => $this->messageTranslator->trans('errors.invalid_json', [], $locale, 'Invalid JSON payload.'),
                'code' => 'errors.invalid_json',
            ], Response::HTTP_BAD_REQUEST);
        }

        if (
            (array_key_exists('profile', $payload) && $payload['profile'] !== null && !is_string($payload['profile']))
            || (array_key_exists('volume', $payload) && $payload['volume'] !== null && !is_string($payload['volume']))
        ) {
            $locale = $this->messageTranslator->resolveLocale($request);

            return $this->privateJsonResponse([
                'ok' => false,
                'error' => $this->messageTranslator->trans('errors.invalid_json', [], $locale, 'Invalid JSON payload.'),
                'code' => 'errors.invalid_json',
            ], Response::HTTP_BAD_REQUEST);
        }

        $profileName = is_string($payload['profile'] ?? null) && $payload['profile'] !== '' ? $payload['profile'] : 'default';
        $volumeName = is_string($payload['volume'] ?? null) && $payload['volume'] !== '' ? $payload['volume'] : null;
        $rawPaths = $payload['paths'] ?? [];
        if (!is_array($rawPaths)) {
            $locale = $this->messageTranslator->resolveLocale($request);

            return $this->privateJsonResponse([
                'ok' => false,
                'error' => $this->messageTranslator->trans('errors.invalid_json', [], $locale, 'Invalid JSON payload.'),
                'code' => 'errors.invalid_json',
            ], Response::HTTP_BAD_REQUEST);
        }
        $paths = [];
        foreach ($rawPaths as $rawPath) {
            if (!is_string($rawPath)) {
                $locale = $this->messageTranslator->resolveLocale($request);

                return $this->privateJsonResponse([
                    'ok' => false,
                    'error' => $this->messageTranslator->trans('errors.invalid_json', [], $locale, 'Invalid JSON payload.'),
                    'code' => 'errors.invalid_json',
                ], Response::HTTP_BAD_REQUEST);
            }
            $paths[] = $rawPath;
        }

        try {
            $profile = $this->configProvider->getProfile($profileName);
        } catch (FileManagerException $e) {
            $locale = $this->messageTranslator->resolveLocale($request, null, $payload);
            try {
                $this->csrfValidator->assertValid($request, null);
            } catch (AccessDeniedException $csrfError) {
                return $this->privateJsonResponse(['ok' => false, 'error' => $this->messageTranslator->translateException($csrfError, $locale), 'code' => $csrfError->getTranslationKey()], Response::HTTP_FORBIDDEN);
            }

            return $this->privateJsonResponse(['ok' => false, 'error' => $this->messageTranslator->translateException($e, $locale), 'code' => $e->getTranslationKey()], Response::HTTP_BAD_REQUEST);
        }

        $locale = $this->messageTranslator->resolveLocale($request, $profile, $payload);

        try {
            $this->csrfValidator->assertValid($request, $profile);
        } catch (AccessDeniedException $e) {
            return $this->privateJsonResponse(['ok' => false, 'error' => $this->messageTranslator->translateException($e, $locale), 'code' => $e->getTranslationKey()], Response::HTTP_FORBIDDEN);
        }

        if ($paths === []) {
            return $this->privateJsonResponse([
                'ok' => false,
                'error' => $this->messageTranslator->trans('errors.zip_no_selection', [], $locale, 'No files selected.'),
                'code' => 'errors.zip_no_selection',
            ], Response::HTTP_BAD_REQUEST);
        }

        if (count($paths) > self::MAX_SELECTED_PATHS) {
            return $this->privateJsonResponse([
                'ok' => false,
                'error' => $this->messageTranslator->trans(
                    'errors.zip_max_files',
                    ['%max%' => self::MAX_SELECTED_PATHS],
                    $locale,
                    sprintf('Maximum %d items can be zipped at once.', self::MAX_SELECTED_PATHS),
                ),
                'code' => 'errors.zip_max_files',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $requestDate = new DateTimeImmutable();
        try {
            $this->assertAuthorizedForPaths($profile, $paths, $volumeName, $requestDate);
        } catch (AccessDeniedException $e) {
            return $this->privateJsonResponse(['ok' => false, 'error' => $this->messageTranslator->translateException($e, $locale), 'code' => $e->getTranslationKey()], Response::HTTP_FORBIDDEN);
        } catch (FileManagerException $e) {
            return $this->privateJsonResponse(['ok' => false, 'error' => $this->messageTranslator->translateException($e, $locale), 'code' => $e->getTranslationKey()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Release PHP session lock after CSRF & path authorization so multi-file ZIP building/streaming never blocks navigation.
        SessionLockReleaser::release($request, $this->tokenStorage);

        try {
            $zipPath = $this->zipArchiveService->createTempZip($profile, $paths, $volumeName, $requestDate);
        } catch (AccessDeniedException $e) {
            return $this->privateJsonResponse(['ok' => false, 'error' => $this->messageTranslator->translateException($e, $locale), 'code' => $e->getTranslationKey()], Response::HTTP_FORBIDDEN);
        } catch (FileManagerException $e) {
            return $this->privateJsonResponse(['ok' => false, 'error' => $this->messageTranslator->translateException($e, $locale), 'code' => $e->getTranslationKey()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (Throwable $e) {
            $classified = $this->cloudErrorClassifier->classifyAndLog($e, 'zip_download', $volumeName);
            $key = $classified['translationKey'] === 'errors.cloud_storage_error' ? 'errors.zip_failed' : $classified['translationKey'];
            $fallback = $key === 'errors.zip_failed' ? 'ZIP download failed.' : $classified['fallbackMessage'];

            $status = $classified['translationKey'] === 'errors.cloud_storage_error'
                ? Response::HTTP_UNPROCESSABLE_ENTITY
                : $classified['httpStatus'];

            return $this->privateJsonResponse([
                'ok' => false,
                'error' => $this->messageTranslator->trans($key, [], $locale, $fallback),
                'code' => $key,
            ], $status);
        }

        $response = new BinaryFileResponse($zipPath, Response::HTTP_OK, [], false, null, false, false);
        $response->deleteFileAfterSend(true);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'files-' . date('Ymd-His') . '.zip');
        $response->headers->set('Content-Type', 'application/zip');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    /**
     * @param list<string> $paths
     */
    private function assertAuthorizedForPaths(ProfileConfig $profile, array $paths, ?string $volumeName, ?DateTimeImmutable $requestDate = null): void
    {
        $resolvedVol = $this->volumeRegistry !== null
            ? ($requestDate !== null
                ? $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $requestDate)->name
                : $this->volumeRegistry->getVolumeForProfile($profile, $volumeName)->name)
            : $volumeName;

        foreach ($paths as $rawPath) {
            $cleanPath = $this->pathNormalizer->normalize($rawPath);
            $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $resolvedVol);
            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::DOWNLOAD_ZIP, $cleanPath, $resolvedVol);
        }
    }

    private function readBoundedRequestBody(Request $request, int $maxBytes): ?string
    {
        $declaredLength = trim((string) ($request->headers->get('Content-Length') ?? ''));
        if ($declaredLength !== '' && ctype_digit($declaredLength)) {
            $lengthDigits = ltrim($declaredLength, '0');
            if ($lengthDigits !== '' && (strlen($lengthDigits) > 18 || (int) $lengthDigits > $maxBytes)) {
                return null;
            }
        }

        $stream = $request->getContent(true);
        try {
            $rawBody = stream_get_contents($stream, $maxBytes + 1);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if ($rawBody === false || strlen($rawBody) > $maxBytes) {
            return null;
        }

        return $rawBody;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function privateJsonResponse(array $data, int $statusCode = Response::HTTP_OK): JsonResponse
    {
        $response = new JsonResponse($data, $statusCode);
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
