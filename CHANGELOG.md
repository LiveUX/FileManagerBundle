CHANGELOG
=========

All notable changes to `liveux/file-manager-bundle` are documented in this file.

This project adheres to [Semantic Versioning](https://semver.org/) and follows [Symfony UX](https://symfony.com/doc/current/contributing/code/bc.html) changelog conventions:
- Releases in the `0.x` series are pre-`1.0` releases where minor versions (`0.1` → `0.2`) may introduce configuration or API refinements before the `1.0.0` Backward Compatibility (BC) promise is frozen.
- Patch versions (`0.1.0` → `0.1.1`) contain bug fixes and security patches only.

## [Unreleased]

## [0.3.10] - 2026-12-21

### Fixed
- Updated `Sweep140HardeningTest` source guard to match the simplified `TrashManager::planTrashEvictions()` bounds check introduced in `v0.3.9`.

## [0.3.9] - 2026-12-21

### Fixed
- Removed redundant `$incomingBytes <= $maxBytes` / `$incomingBytes > $maxBytes` comparisons in `TrashManager::planTrashEvictions()` after the early oversized-item guard (resolves PHPStan `smallerOrEqual.alwaysTrue` and `greater.alwaysFalse` CI errors on `v0.3.8`).

## [0.3.8] - 2026-12-21

### Security
- **Diagnostic Secret Redaction Hardening (`CloudErrorClassifier`):** Added bounded nested-secret redaction for escaped JSON (`\"...\"`), unquoted numeric JSON scalars (`otp`, `token`), multi-part `Cookie`/`Authorization: Digest` headers, unclosed/truncated quotes, schemeless `user:pass@host` (excluding benign email/header prefixes), XML self-closing/escaped tags, bounded multi-level percent-encoding (`%3D` / `%253D` / `%25253D`), and non-backtracking `(?<![a-z0-9_.-])` / `Bearer[\s:]+` patterns while allowing benign pagination tokens.
- **Query Parameter `+` & NFKC Filename Bypass Fixes (`FileManagerPickerType`, `PathNormalizer`, `FileSecurityGuard`):** Normalized form-urlencoded `+` → `' '` and enforced `assertSafeFilename()` on query candidates (`?path=shell.php+`, `+.htaccess`, `+..`, `con+`), and blocked NFKC fullwidth illegal OS characters (`：＜＞＂｜？＊`).
- **HTML5 Foreign-Content & Rawtext Parsing (`AutoInjectDialogHostSubscriber`):** Replaced flat depth tracking with a full element mode stack covering `<svg>`, `<math>`, `<foreignObject>`, MathML `<annotation-xml encoding="text/html|application/xhtml+xml">`, nested `<template>`, and attribute-state `isTagSelfClosing()` scanning.
- **Fail-Closed Cache Epochs, Cloud Reservations & Client Guards (`DirectoryCacheManager`, `ImageEditorController`, `ZipArchiveService`, `PresignedUploadService`, `dialog_runtime_module.js`, `dropzone_controller.js`):** Returned an unmatchable `__read_error__` sentinel on cache-pool exceptions; replaced silent `'ok'` fallthrough on already-reserved cloud overwrite targets with `'busy'` (while allowing self-held zip reservations); checked `$dirLeases` in presign `reject`/`rename` modes and validated random-suffix fallbacks; enforced fail-closed `AwsS3` driver checks and rawtext/URI attribute sanitization in dialog fragments.

### Performance
- **Targeted Per-Key Metadata `evict()` (`AssetEnrichmentService`, `DoctrineDbalMetadataStorage`, `JsonFileMetadataStorage`):** Added `evict(string $canonicalKey)` so AI enrichment no longer wipes up to 16,384 cached entries and `$tableVerified` on every item (while clearing `$memoryCache` in DBAL storage so `all()` + `evict()` never returns stale empty rows).
- **Avoided Lock-Held S3 Probe Storms (`PresignedUploadService`, `FileOperationsService`, `TrashManager`):** Skipped redundant 500×2 sequential S3 fallback probes when `listContents()` is complete (capping unavailable/incomplete fallback at 16 probes), and switched rollback existence probes to batched `batchHeadS3Objects()`.
- **Midnight-Pinning & Per-Volume Tree Token Isolation (`VolumeRegistry`, `StorageQuotaChecker`, `BrowserComponent`, `browser_controller.js`, `sidebar_async_module.js`):** Added `?DateTimeImmutable $fixedDate` and optional `?VolumeConfig` forwarding across quota/trash/editor/zip/presign paths, overflow-free quota arithmetic (`$safeIncoming > ($maxBytes - $usage['bytes'])`), keyed `BrowserComponent::$cachedFullListing` by volume, and replaced scalar `_bgTreeLoadToken` with per-volume `_bgTreeLoadTokens` `Map`.

### Fixed
- **Partial S3 Trash Delete & Batch Rollback Safety (`TrashManager`, `FileOperationsService`):** Probed source existence on `batchDeleteS3Objects()` errors instead of blindly deleting sole trash backups; moved batch delete inside the outer `try ... finally` so FIFO eviction still runs; removed duplicate rollback call; isolated `invalidateQuotaCache()` errors from SVG renames and `ItemRenamedEvent`.
- **Frontend Stability & Bug Fixes (Sweeps 112–147):** Fixed `context_menu_module.js` undeclared `menuVolume` `ReferenceError`, `upload_engine_module.js` `resolvedJobProfile` `ReferenceError`, dead `data-fm-trash-back` button in `renderTrashError()`, warm dialog reopen `explicitPath` vs `rememberLastDirValue`, stale `pendingNativeColor` overwrites on color modal save, `openImageEditorModal` cross-volume cache matching, `loadMoreLibrary()` focus index, lightbox zoom resize & scrollbar oscillation, extension-based `upload_allow`/`upload_deny` rules with `'*'`/`'*/*'` wildcards, profile-scoped `_postUploadScopes` retention, and `Dropzone.html.twig` `data-model` / `aria-label` handling.
- **UI, Accessibility & Theme Polish (`core.css`, `dropzone.css`, `picker.html.twig`, `keyboard_module.js`):** Added `forced-colors: active` outlines for dropzone active states, `.liveux-fm-focal-dot`, and active color swatches; isolated explicit dark DaisyUI from light-host `--color-primary`; tightened `trapFocusInOverlay()` (`:not(:disabled)`, `[inert]`, `[aria-hidden="true"]`, `fieldset[disabled]`); stripped `#hash` before `?path=` in `picker.html.twig`.
- **Minor CLI & Thumbnail Safety (`DoctorCommand`, `ThumbnailManager`, `DirectoryLister`):** Removed the 16-level ancestor cap and unified `isLocalFilesystem()` in `DoctorCommand`; ordered `!$file->isLink()` before `$file->isFile()` in `collectCacheStats()` and wrapped iterator loops in `try/catch (Throwable)`; saturated `$quotaBytes` at `PHP_INT_MAX`.

### Documentation & Playground
- **Integrated Interactive Playground (`playground/`, `.github/workflows/pages.yml`, `.gitattributes`, `README.md`):** Moved the zero-backend IndexedDB playground into `/playground` (excluded from Packagist dist via `export-ignore`) with an automated GitHub Pages deployment workflow targeting `https://liveux.github.io/FileManagerBundle/`.

## [0.3.7] - 2026-12-19

### Performance
- **Eliminated Double Batch Authorization (`FileOperationsService`):** Added `$alreadyAuthorized` flag to `validateTransferCandidate()` and `validateDeleteCandidate()` so `moveOrCopyBatch()` and `deleteBatch()` skip redundant path-normalization, security, and voter assertions already performed by `assertTransferBatchAuthorized()` / `assertDeleteBatchAuthorized()`.
- **Avoided Redundant Trash Voter Checks (`TrashManager`):** Skipped duplicate per-entry `VIEW`/`TRASH_PURGE` voter checks in `batchDeleteS3SingleFileTrashEntries()` when called from `purgeExpired()` on candidates already authorized by `listTrash()` + `isPathAndAncestorsGranted()`.
- **Bounded Memoization in `VolumeRegistry::getAllResolvedVolumes()` (`VolumeRegistry`):** Cached resolved volumes per `(userId, date, user_scope bypass flags)` signature (capped at 64 entries and cleared on `reset()`) so `StorageQuotaChecker::withQuotaLock()` avoids re-hydrating every profile and volume on every write.
- **Early `</body>` Exit in `AutoInjectDialogHostSubscriber`:** Moved `findLastTopLevelBodyCloseOffset()` ahead of `resolveProfileName()` / `resolveAuthorizedProfileName()` so responses without a top-level `</body>` tag never trigger multi-profile voter lookups or picker markup scans.
- **Deduplicated Overwrite Format Validation (`ImageEditorController`):** Extracted `assertOverwriteFormatMatches()` shared by `assertOverwriteAllowedBeforeDecode()` and `resolveTargetPath()`.

### Fixed
- **1xx Informational Response `Content-Length` Guard (`RemoteUrlImporter`):** Reset `$sizeExceeded` on `1xx` status lines and skipped `Content-Length` size rejections on informational responses (e.g. `100 Continue`, `103 Early Hints`).
- **Turbo `before-cache` Leak & Abort Hygiene (`browser_controller.js`):** Added `'zipAbortController'` to the `onTurboBeforeCache()` abort loop and invoked `runActiveDragCleanup()` before clearing `this.dragging` so active drag/marquee/crop listeners and in-flight ZIP downloads never leak into cached snapshots.
- **ZIP ObjectURL Revocation Timer Hygiene (`clipboard_bulk_module.js`):** Stored the 30-second revocation timer handle and called `unref()` when available.

## [0.3.6] - 2026-12-19

### Security
- **Strict Input Validation on Bulk & Presign Endpoints (`PresignedUploadController`, `ZipDownloadController`, `ApiController`):** Rejected negative or non-digit `size` payloads in presigned upload initiation and rejected non-array / non-string `paths` elements (and checked raw array counts before filtering against `MAX_BULK_DELETE_ITEMS`) across `handleBulkMove()`, `handleCheckUsage()`, `handleDelete()`, and `ZipDownloadController`.
- **User-Scoped Volume Overlap Discovery (`VolumeRegistry`):** Included resolved `user_scope`-bound profile volumes (deduplicated by physical key) in `getAllResolvedVolumes()` so overlap checks cover multi-tenant scoped roots.
- **Dropzone Twig Attribute Escaping (`Dropzone.html.twig`):** Escaped dynamic attribute keys via `|e('html_attr')` and constrained forwarded `data-model*` attribute names to `/^data-model[a-zA-Z0-9_.:-]*$/`.

### Fixed
- **PDF Inline Preview with Fragments (`preview_lightbox_module.js`):** Inserted `inline=1` before any `#fragment` (e.g. `#page=2`) so fragmented PDF download URLs still render inline.
- **Dropzone Rollback Abort & Memory Safety (`dropzone_controller.js`):** Wired an `AbortController` (`_rollbackAbort`) through `rollbackSessionUploads()` batch loops and aborted it on `disconnect()` and `turbo:before-cache`.
- **Dialog Stale-Request & Image Dimension Guards (`dialog_runtime_module.js`, `upload_modal_module.js`):** Moved the stale-request guard ahead of the remembered-location retry/localStorage-clear block, and added a 5-second timeout + `settled` guard to `readClientImageDimensions()` so stalled/corrupt images never hang validation or leak `blob:` ObjectURLs.
- **Consistent `storage_quota: '0'` / `'0B'` Handling (`UploadManager`, `ImageEditorController`, `PresignedUploadService`):** Replaced string-emptiness checks with `ByteSizeParser::parse($profile->storageQuota) > 0` across upload, image editor, and presign flows.
- **Archive Dedup Hash & Rollback Logging (`ZipArchiveService`, `UploadController`):** Deferred `$seenArchiveHashes` recording until after final extracted file rename/extension resolution, and forwarded decoded JSON `volume` into `buildUploadFailureResponse()` on rollback failures.
- **Dropzone Reset, Error Patching & Picker A11y (`dropzone_controller.js`, `picker.html.twig`):** Preserved `_sessionUploadedItems` rollback tokens across `<form>.reset()`, patched failed queued rows in place via `_patchQueuedError()`, and added `role="button"` + keyboard handling to the single-file picker dropzone variant.

### Performance
- **Single-Scan Quota & Eliminated Double Sort (`DirectoryLister`, `StorageQuotaChecker`, `ZipArchiveService`):** Removed redundant `sortItems()` after `sortRawEntries()` (and deleted the dead 73-line `sortItems()` method), respected `cacheTtl: 0` before scanning cloud deep indexes, and added `assertAndGetQuotaSummary()` so uncached archive extractions scan once.
- **Metadata Sync, Progress Throttling, Lightbox & Quill (`MetadataSyncListener`, `RemoteUrlImporter`, `preview_lightbox_module.js`, `dropzone_controller.js`, `quill_adapter.js`):** Short-circuited ancestor walks in `collectExistingTargetPaths()`, removed redundant `rtrim()` and single-use `isPublicIp()` in `RemoteUrlImporter`, eliminated double reflow in lightbox zoom, memoized `filename|pct` progress DOM writes, and made Quill multi-image insertion `O(F + I)`.

## [0.3.5] - 2026-12-14

### Added
- **Deferred Atomic Upload on Form Submit (`:autoUpload="false"`):** Added `autoUpload` prop (default `true`, 100% backwards-compatible) to `DropzoneComponent`, `Dropzone.html.twig`, and `dropzone_controller.js`.
  - When `autoUpload` is `false`, file selection performs client-side validation with **0 bytes** uploaded, generates local `blob:` image previews with automatic `URL.revokeObjectURL()` cleanup on removal/reset/cache/disconnect, and dispatches `liveux-fm:dropzone-queue-change` (`{ pendingCount, uploadedCount, totalCount, canSubmit }`).
  - Automatic `<form>` `submit` interception uploads pending files sequentially via XHR, chunked, or presigned S3/R2 pipelines (chaining multiple Dropzones in the same form via `form.requestSubmit()`), while respecting `data-fm-manual-submit` and `event.defaultPrevented` for custom AJAX/Stimulus flows.
  - Programmatic `uploadPending()` (with idempotent partial-failure retry so already-uploaded files in a batch are never re-uploaded), `rollbackSessionUploads()` (automatically chunked into 50-token batches), and `clearSelection()` APIs.
- **Short-Lived Single-Use HMAC Rollback Tokens & Endpoint (`UploadRollbackService`, `POST /_liveux-file-manager/upload/rollback`):**
  - `UploadController` and `PresignedUploadController::complete()` now issue 15-minute single-use HMAC-SHA256 `rollbackToken`s bound to `(user, user_scope, profile, volume, canonical path, object size/etag/mtime)` for newly created uploads (never for duplicate-reused or overwritten pre-existing files).
  - Enables `ROLE_USER` without global `delete` permission to safely clean up uncommitted session uploads on form cancel or DB transaction failure.
- **Driver-Agnostic Host PHP Physical Delete API (`deleteByProfilePath()`):** Added `UploadRollbackService::deleteByProfilePath(string $profile, string $relativePath, ?string $volumeName = null, bool $forcePermanent = true): bool` (and facade on `FileOperationsService`) honoring `user_scope` across Local, AwsS3, R2, MinIO, and Backblaze B2 volumes.
- **12-Language Translations:** Added `dropzone_widget.queued`, `dropzone_widget.uploaded_pending_submit`, `dropzone_widget.upload_partial_error`, `dropzone_widget.uploading_before_submit`, and `errors.rollback_token_expired` across all 12 locale catalogs.

### Security
- **Rollback Token Hardening:** Blocked rollback token issuance on overwritten files (`overwrite_policy: overwrite`) to prevent Trash-Purge bypass, enforced `AssetUsageGuardService::assertDeletable()`, per-file `VIEW`/`UPLOAD` Voter checks, object fingerprinting (`sz`/`et`/`lm`), single-use JTI replay protection (non-releasable after irreversible deletion, shard-protected keys), and UTC midnight `{Y}/{m}/{d}` date context binding.
- **Multi-Tenant Confinement & Cache Hygiene:** Enforced non-empty path confinement in `PrefixedFilesystemOperator`, `AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER` on `no-store` responses in `ShareController`/`UploadController`/`PresignedUploadController`, fail-closed presigned replay locks, post-sanitization SVG `upload_max_size` enforcement, and ancestor-segment `LOCK_SH` locking during unscoped admin `dirScoped` writes.

### Fixed
- **LiveComponent `data-model*` Crash & Dynamic Unlock (`Dropzone.html.twig`, `DropzoneComponent`):** Fixed fatal `TypeError` from passing an array to variadic `ComponentAttributes::without()`, split `hasUploadPermission()` from `canUpload()` for dynamic JS unlock, exposed `getServerMaxUploadLabel()` so server rejections display the real server limit instead of `direct_upload.max_size`, and fixed broken chunk-upload abort route (`liveux_file_manager_api_action`).
- **Host Twig Override Precedence (`FileManagerBundle`, `RegisterTwigFallbackPathPass`):** Ensured `templates/bundles/FileManagerBundle/` and custom `config/packages/twig.yaml` paths always take precedence over built-in `@LiveUXFileManager` templates.
- **Recursive Library Sorting & Pagination (`DirectoryLister`, `ApiController`, `dropzone_controller.js`):** Sorted `searchRecursive()` raw entries before slicing to `maxResults`, added `filesOnly=1` / `typeFilter='file'` pre-pagination filtering, added `refresh=1` server-cache bypass on `refreshLibrary()`, queued in-flight self-uploads during initial `loadLibrary()`, and added `<form>.reset()` support.
- **Forms, EasyAdmin, CSS & UX Parity:** Normalized legacy scalar strings in `FileManagerPickerType` (`multiple: true`), prioritized `field.formTypeOptions` in EasyAdmin `field.html.twig`, isolated `dropzone.css` from Tailwind v3 raw-HSL `--background` tokens with `:where(.liveux-fm-dz)`, added CSP-safe broken-image fallbacks across all 3 controllers, and added RTL lightbox arrows.

### Performance
- **Multi-Tenant Cache & Quota Scalability:** Eliminated cross-tenant profile cache thrashing in `CacheInvalidationListener`, removed redundant `directoryExists()` probes in `PrefixedFilesystemOperator::listContents()`, switched `StorageQuotaChecker` to deadlock-free hierarchical `LOCK_SH`/`LOCK_EX` locking, and coalesced batch rollbacks into 1× S3 `HeadObject` + batched cache/metadata invalidation.

## [0.3.4] - 2026-12-11

### Security
- **Cross-Tenant Thumbnail & Presigned Upload Hardening:** Fixed `ApiController::clearProfileThumbnailsSafely()` to resolve scoped user volumes instead of raw unscoped CLI volumes on `user_scope` profiles; cryptographically bound resolved volume prefixes (`px` claim) into `PresignedUploadService` completion tokens and re-verified `$volume->driver === 'AwsS3'` in both `complete()` and `abort()`.
- **Multi-Tenant `user_scope` & `FlysystemService` Isolation:** Hardened `PathNormalizer::buildCanonicalKey()`, `PrefixedFilesystemOperator`, `ShareLinkService`, `ShareController`, `FileOperationsService`, `TrashManager`, and `FileManagerPickerType` across `LocalFileSystem`, `AwsS3`, and `FlysystemService` volumes.
- **Fail-Closed Dropzone Authorization & Traversal Guards:** Enforced strict path validation and fail-closed rendering in `DropzoneComponent` / `Dropzone.html.twig` (no Stimulus controller or CSRF token emitted when unauthorized), plus same-origin/scheme URL guards in `dropzone_controller.js`.
- **CLI Commands on `user_scope` Profiles:** Updated `DoctorCommand`, `DuplicatesCommand`, `OptimizeImagesCommand`, `ThumbnailClearCommand`, `TrashPurgeCommand`, and `ProfileFileScanner` to safely operate across user-scoped profiles in unauthenticated CLI contexts.
- **Explicit Non-Shared Twig Component DI Scope:** Marked `BrowserComponent` and `DropzoneComponent` `->share(false)` in `config/services.php` for FrankenPHP / RoadRunner worker isolation.

### Fixed
- **Dropzone Chunk & Direct Upload Parity (`DropzoneComponent`):** Prioritized `$volume->uploadMaxSize` in `getDirectUploadConfig()` (matching `PresignedUploadService`) and clamped `getChunkConfig()` to `80%` of PHP's `upload_max_filesize` / `post_max_size` (matching `BrowserComponent`).
- **Dropzone Multi-Instance & Async Race Fixes (`dropzone_controller.js`, `DropzoneComponent`):**
  - Replaced sequential instance IDs with cryptographically random per-instance DOM IDs to eliminate collisions on LiveComponent / Turbo Frame partial re-renders.
  - Added `liveux-fm:dropzone-uploaded` sibling library sync with buffering during in-flight `loadLibrary()` requests, guarded `_prependToLibrary()` when unloaded, and aborted stale in-flight fetches on `path`/`volume` scope changes.
  - Fixed `returnType="json"` with `multiple="true"` double-encoding, `publicUrlPrefix` resolution, `?`/`&` query-string URL builders, and `data-fm-readonly="true"` state sync.
- **Accessibility & CSS Polish:** Added `aria-label` to Dropzone `role="progressbar"` (WCAG 4.1.2) and `.liveux-fm-dz-lib-card:disabled` styling.

### Performance
- **Concurrent Dropzone Library Fetch Coalescing (`dropzone_controller.js`):** Deduplicated concurrent non-forced `GET /api/list` calls across multiple Dropzone instances sharing the same `(profile, volume, path, locale)` on a page.
- **Bounded Worker Generation Cache (`DirectoryCacheManager`):** Capped `$this->requestGenCache` at `MAX_MEMOIZED_GENS` inside `bumpGeneration()` and `bumpGenerationsBatch()` to prevent unbounded memory growth in long-running workers.
- **Batch Cache & Metadata Listeners:** Hardened `CacheInvalidationListener`, `MetadataSyncListener`, `ThumbnailCleanupListener`, `DirectoryLister`, and `StorageQuotaChecker` for scoped cache invalidation without redundant scans.

## [0.3.1] - 2026-12-08

### Added
- **5 Dropzone Layout Variants (`variant` prop):** Added `default`, `compact`, `minimal`, `card`, and `avatar` presets to `<twig:LiveUX:FileManager:Dropzone />` (`DropzoneComponent`, `Dropzone.html.twig`, `dropzone.css`) for tight form rows, table cells, media cards, and circular brand/avatar uploaders.
- **12-Language Dropzone & `user_scope` Guides + Variants Showcase:** Published beginner-friendly Chapter 15 guides across all 12 documentation languages (`en`, `tr`, `ar`, `de`, `es`, `fr`, `it`, `ja`, `nl`, `pl`, `pt`, `zh_CN`) with `docs/images/dropzone-variants.png` and a 3-level custom Dropzone styling guide (CSS `--dz-*` tokens, Twig template override, and headless Stimulus target contract).

## [0.3.0] - 2026-12-08

### Added
- **Multi-Tenant User Folder Isolation (`user_scope`):** Added per-profile `user_scope` configuration (`enabled`, `prefix`, `segment_prefix`, `strategy: 'id'|'identifier'|'hash'`, `bypass_roles`, `allow_anonymous`) across `Configuration`, `ProfileConfig`, `YamlConfigProvider`, `DynamicPathResolver`, `VolumeRegistry`, and `FlysystemStorageFactory`.
  - Automatically confines authenticated Symfony `Security` users to their own isolated subfolder (e.g. `uyeler/uye-42/`) across **LocalFileSystem, AwsS3 (MinIO/R2/Backblaze), and FlysystemService** (`PrefixedFilesystemOperator`), blocking path traversal and cross-tenant access (`403` fail-closed when unauthenticated and `allow_anonymous: false`).
  - Users with any role in `bypass_roles` (default `['ROLE_ADMIN']`) bypass isolation and see the full volume root via `<twig:LiveUX:FileManager:Browser />`, including HMAC-signed admin share links (`u=*`).
  - Enforced `private` HTTP cache headers on `DownloadController` and `ThumbnailController` whenever `user_scope` is active.
- **Modal-less `<twig:LiveUX:FileManager:Dropzone />` Component:** Added `DropzoneComponent`, `Dropzone.html.twig`, lazy Stimulus controller `dropzone_controller.js` (`6.4 KB` gzip), and standalone `shadcn`-tokenized light/dark/mobile stylesheet `dropzone.css` (`1.7 KB` gzip).
  - Embeds directly inside forms and Symfony UX LiveComponents without opening a folder tree or `<dialog>` modal.
  - Enforces 100% of profile rules: `volumes`, `direct_upload` (presigned S3 single-PUT & multipart + server/chunked fallback + `0–100%` progress bar + cancel/abort), `upload_allow`, `upload_deny`, `upload_max_size`, `storage_quota`, `naming.slugger`, `security.sanitize_svg`, `csrf_protection`, `voter_enabled`, and thumbnails.
  - Optional `showLibrary: true` tab displays the user's previously uploaded files as a compact thumbnail strip for 1-click selection without re-uploading.
  - Syncs selected/uploaded values to both the hidden `<input>` (`input` + `change` events for LiveComponent `data-model`) and a bubbling `liveux-fm:dropzone-select` custom event.
- **12-Language Dropzone Translations & Beginner Guides:** Added `dropzone_widget.*` keys across all 12 locale catalogs (`en`, `tr`, `ar`, `de`, `es`, `fr`, `it`, `ja`, `nl`, `pl`, `pt`, `zh_CN`) and published beginner-friendly guides ([EN](docs/en/15-dropzone-and-user-scope.md) & [TR](docs/tr/15-dropzone-ve-kullanici-izolasyonu.md)) with `docs/images/dropzone-showcase.png`.

### Security & Hardening
- **Cumulative Deep Audit (Sweeps 82–97):** Hardened cross-volume sidebar & recursive-search transitions, multi-instance inline focus/lightbox scoping, readonly `PickerController` locks, direct-S3 policy/retry/abort guards, Turbo Drive before-cache restoration, and 6 WYSIWYG adapter edge cases (`636` PHPUnit tests / `12,446` assertions, `124/124` JS tests, `0` PHPStan errors, `0` PHP-CS-Fixer violations).

## [0.2.6] - 2026-12-05

### Fixed
- **Symfony 6.4 LTS CI Test Compatibility (`DeepAuditHardening7Test`):** Guarded `UriSigner::sign()` in `testSweep65...` with `method_exists($uriSigner, 'verify')` so Symfony `6.4` (`symfony/http-foundation` 6.4.*, single-argument `sign()`) appends `&_expiration=` identically to `ShareLinkService` and all other share-link tests.

## [0.2.5] - 2026-12-05

### Added
- **Route-Scoped DialogHost Auto-Injection (`defaults.auto_inject_paths` & `defaults.auto_inject_exclude_paths`):** Added regex include/exclude path filtering to `AutoInjectDialogHostSubscriber` so host applications can restrict automatic DialogHost injection to admin/panel routes (e.g. `["^/panel"]`) while excluding specific subpaths (e.g. `["^/panel/departman"]`) with zero HTML scanning or FileManager asset overhead on public storefront pages (`0.081 ms`/request skip overhead).

### Security
- **Direct S3 Presigned Upload Hardening (`PresignedUploadService`):** Re-enforced `CREATE_FOLDER` authorization inside single-PUT `complete()` finalization with rollback of unauthorized newly created folders, preserved explicit S3 subfolder directory markers (`headS3Object`) under `upload_subfolder`, narrowed rollback catches to `FileManagerException` so transient storage errors remain safely retryable without burning single-use completion tokens, and aligned pre-normalization filename checks with `UploadManager` / `RemoteUrlImporter`.
- **`CLEAR_CACHE` Authorization & Service Boundary Enforcement (`ApiController`, `DirectoryLister`):** Re-gated `$forceRefresh` on missing-folder fallback to volume root `''` in `ApiController::list()`, added defense-in-depth `CLEAR_CACHE` enforcement at the `DirectoryLister::list()` service boundary, and derived `DirectoryLister` external voter/auth-checker detection directly from `FileManagerAuthorizer::hasAuthChecker()` for programmatic callers.
- **Atomic Sanitized SVG Rename Rollback (`FileOperationsService`):** Wrapped sanitized SVG renames in `withQuotaLock()` rollback handling so failed source deletion cleans up the orphan target and invalidates `__quota__` cache inside the lock on both success and failure paths.
- **Unicode & Filename Edge-Case Hardening:** Depth-first then byte-length sorting before Unicode case-insensitive ancestor pruning (`İ`, `ẞ`) in `ApiController::pruneNestedPaths()` and `FileOperationsService::deduplicateAndPruneBatchPaths()`; explicit 246-byte extension tail guard in `UploadManager::resolveOverwritePolicy()`; `'0'` filename/path handling and numeric YAML scalar preservation (`YamlConfigProvider`, `TrashManager`).

### Performance
- **Zero Duplicate `/api/list` & Parallel Cold Folder Navigation (`browser_controller.js`, `navigation_async_module.js`):** `navigateTo()` now cancels pending hover-prefetch timers, prefetches the target directory in parallel while downloading `navigation_async_module.js` on cold first-folder clicks, and prevents `prefetchDirectory()` from issuing duplicate requests while `fetchDirectory()` is already in flight for the same key.
- **Zero-Reflow Split-CSS Detection (`browser_controller.js`, `url_guard_module.js`):** Expanded split-stylesheet detection (`styles/browser`, `styles/picker`, `styles/dialog`) to avoid synchronous `getComputedStyle(document.documentElement)` forced reflows on cold split-CSS loads.
- **Live Benchmark Verified (`promosyon82`):** Warm reload LCP improved `-57.1%` (`3,103 ms` → `1,331 ms`) with `thumbnail.private_max_age`, `0` redundant `304` thumbnail requests, `0` network requests on warm folder revisits, and `0 ms` FileManager forced reflow.

### Fixed
- **Frontend Async Race, Hydration & Turbo Drive Cache Hygiene:**
  - Invalidated `HYDRATED_INITIAL_STATE` across `_commitDirectoryData()`, `invalidateScope()`, `invalidateClientCaches()`, `fetchServerPage()`, and `refreshFullTree()` so same-element Stimulus reconnects after mutations or server refreshes never resurrect stale SSR snapshots.
  - Cleaned up `selectedMap`, `.is-selected`/`.is-cut` card classes, clipboard, open Inspector media/DOM (`on_select` & `always`), and search/tree-search inputs across `onTurboBeforeCache()`, `onDialogOpened()`, and `connect()`.
  - Isolated concurrent non-silent `callActionJson()` loading spinners via per-request `action:<seq>` scopes and preserved per-worker server errors on concurrent `createFolder` drops via `options.returnError`.
  - Hardened server-pagination drift handling (`completeFetchDirectory`, `fetchServerPage`), chained pager rollback, recursive-search transitions, cold `_callFilterNav` UI sync, and `_cancelPendingTrashEnter` during committed trash mode.
  - Added per-instance unique `id` attributes (`lfm-...`) to all toolbar, sidebar, pagination, and file-card checkbox controls (zero outer `<form>` name leakage, zero FileManager DevTools form-field accessibility issues).
- **Capabilities & Config Parity:** Aligned `$config->share['enabled'] ?? true` between `BrowserComponent::resolveI18nCapabilities()` and `getCapabilities()`, preserved numeric YAML byte-size scalars in `YamlConfigProvider` and `TrashManager`, and verified 100% 12-locale translation key/placeholder parity (`499` keys) and `0 / 0 / 0` findings across 81 cumulative audit sweeps (`621` PHPUnit tests / `11,998` assertions, `118/118` JS tests, `0` PHPStan errors, `0` PHP-CS-Fixer violations).

## [0.2.4] - 2026-12-01

### Security
- **Authorization, Voter & Path Hardening:** Hardened `DirectoryLister` (voter-filtered per-file folder counts when external voters are active, `kind === 'folder'` parity on cached fallbacks), `PresignedUploadService` (full `BLOCKED_ACTIVE_MIMES` enforcement on all fallback paths, `UnicodeHelper::truncateStemBytes()` combining-mark-safe truncation, upload/target-directory authorization checks), `ZipArchiveService` (volume-wide lock scope `null` during extraction), `FileOperationsService` & `TrashManager` (`CloudPathReservationStore` race-free reservation snapshots for cloud move/copy/restore), `RemoteUrlImporter` (SSRF & redirect hardening), `SvgSanitizer`, `FileSecurityGuard`, and `TrashPurgeCommand` (Darwin case-folding & symlink safety).
- **Frontend & WYSIWYG Security:** Hardened percent-encoded BiDi/C1 URL guards across all 6 JS modules and 9 WYSIWYG/page-builder adapters, strict `FileManagerSubject` / `X-LiveUX-FM-Dialog` checks, and `dir="ltr"` isolation on share URL inputs.

### Performance
- **Compile-Time `CacheableVoterInterface` Detection (`DetectExternalVotersPass`):** Automatically excludes unrelated application voters (e.g. entity/domain voters implementing `supportsType()` / `supportsAttribute()` that never vote on `FileManagerSubject` or `FILE_MANAGER_*`) while remaining strictly fail-closed for unknown classes, default-valued properties, and `@anonymous` subclasses. Eliminates unnecessary per-node/per-file voter sweeps on warm cache (**~35× faster** on large trees).
- **Per-Token Role Memoization & Scoped Directory Counting:** Memoized `AccessDecisionManagerInterface::decide()` role checks per token in `FileManagerVoter` (`ResetInterface` + `WeakMap`), raised `FileManagerAuthorizer` per-profile memo cap (`4096` → `16384`), and scoped `DirectoryLister::getFolderCountMapForDirectory()` to only the visible subdirectory slice when external voters are active.

### Fixed
- **Frontend Async Race & State-Machine Guards:** Guarded `browser_controller.js` cold-load async races (`_loadDirectory`, `_loadTree`, `_restoreLastVisitedLocation`, lazy module loaders, modal/lightbox Escape & focus traps), keyboard/tree ARIA focus handling, RTL/mobile layout edge cases, and 12-locale translation parity across all 12 language packs.
- **Storage, DBAL, CLI & Thumbnail Reliability:** Fixed `FlysystemStorageFactory` / `VolumeRegistry` service-overlap edge cases, `DoctrineDbalMetadataStorage` transaction/savepoint handling, `ThumbnailManager` / `GdThumbnailDriver` / `ImagickThumbnailDriver` stats & cleanup edge cases, and CLI command robustness across `CacheClearCommand`, `DoctorCommand`, `DuplicatesCommand`, `OptimizeImagesCommand`, `StorageStatsCommand`, `ThumbnailClearCommand`, `ThumbnailWarmupCommand`, and `TrashPurgeCommand`.

## [0.2.3] - 2026-11-29

### Added
- **Per-Profile Folder Inspector Toggle (`ui.inspector_on_folder`, default `false`):** Selecting a folder no longer opens the right-hand Inspector panel by default (preventing layout shifts and skipping lazy `inspector_module.js` loads on folder clicks). Profiles can opt back in with `ui.inspector_on_folder: true`.
- **Per-Profile Context Menu Density (`ui.context_menu_size`, default `'compact'`):** Added `'compact'` (new crisp desktop default: `164px` min-width, tighter padding/icons/buttons), `'normal'` (`196px`), and `'comfortable'` (`216px`) presets via `data-ctx-size` with zero extra JS overhead.

### Fixed
- **Symfony 6.4 / 7.4 DI Test Compatibility (`DeepAuditHardening5Test`):** Switched `FileManagerBundle::loadExtension()` test setup to `ContainerConfigurator` with required kernel parameters so all 7 GitHub Actions CI matrix jobs (Symfony 6.4 LTS, 7.4, 8.0 on PHP 8.3 & 8.4) pass cleanly.

### Documentation
- Documented `ui.inspector_on_folder` and `ui.context_menu_size` in English (`docs/en/02-configuration-and-profiles.md`) and Turkish (`docs/tr/02-yapilandirma-ve-profiller.md`).

## [0.2.2] - 2026-11-29

### Security
 * **Early Authorization Guard in `DirectoryLister::listFullTree()`:** When no external Symfony voters are registered and root `VIEW` access is denied, `listFullTree()` now returns `[]` immediately before triggering any Flysystem/cloud `listContents()` tree scan.
 * **Atomic `@lstat()` Verification in `PrivateTempDirectory::resolve()`:** Hardened the cached directory fast-path to verify directory mode (`0040000`), POSIX UID ownership, and `0700` permissions in a single `@lstat()` call, eliminating TOCTOU windows against symlink/permission swaps.
 * **Presigned Upload & Path Hardening (Sweep 4):** Added over-depth path validation before S3 presigning with valid translation keys, hardened direct-upload replay/metadata checks, and tightened server-side authorization invariants.

### Fixed
 * **Compiler Pass & Autoconfiguration Ordering (`FileManagerBundle`):** Registered `DetectExternalVotersPass` at `PassConfig::TYPE_BEFORE_REMOVING` priority `10` (ahead of Symfony's `RegisterListenersPass` at priority `0`), disabled autoconfiguration (`setAutoconfigured(false)`) alongside `clearTag('kernel.event_subscriber')` when `defaults.auto_inject_dialog_host: false`, and evaluated the final `framework.asset_mapper.enabled` value across all config layers so environment overrides (e.g. `when@dev`) take effect properly.
 * **PostgreSQL Active-Transaction Savepoints (`DoctrineDbalMetadataStorage::ensureTable()`):** Wrapped `createTable()` and `CREATE INDEX` DDL inside DBAL savepoints when an outer PostgreSQL transaction is active so concurrent `TableExistsException` or index errors never poison the transaction (`SQLSTATE 25P02`).
 * **Locale-Isolated DialogHost Render Cache (`AutoInjectDialogHostSubscriber`):** Included `$request->getLocale()` in the rendered `DialogHost` cache key so requests in different locales never share stale HTML when `profile.locale` is pinned.
 * **Frontend, 12-Locale i18n & Documentation Polish:** Hardened client-side lazy modules, multipart upload/picker edge cases, 12-locale translation parity, and updated bundle version constant (`FileManagerBundle::VERSION = '0.2.2'`) and guides.

## [0.2.1] - 2026-11-29

### Documentation
 * Synchronized root `README.md` (`url_prefix` Quick Start fix) and English/Turkish documentation guides (`01`, `02`, `05`, `08`, `11`, `12`, and index READMEs) with the `0.2.x` architecture: 16 routes (including `/api/i18n` and `/upload/presign*`), lazy Stimulus controllers & split CSS autoimports (`dialog.css`, `browser.css`, `picker.css`) with passive `DialogHost`, `direct_download`, `direct_upload.multipart_enabled`, `thumbnail.private_max_age`, 9 WYSIWYG/page-builder adapters, 497 translation keys across 12 languages, `ext-mbstring` / `psr/log` requirements, and the 7-job CI matrix (Symfony 6.4 LTS, 7.4 & 8.0).

## [0.2.0] - 2026-11-28

### Added
 * **Presigned Direct-to-S3 & Parallel S3 Multipart Direct Upload (`direct_upload`):** Browser-to-cloud direct uploads for AWS S3, Cloudflare R2, Backblaze B2, MinIO/RustFS, GCS S3 Interop & Supabase Storage (`POST /_liveux-file-manager/upload/presign`, `/upload/presign/complete`, `/upload/presign/abort`). Files below `multipart_threshold` (`20M`) use single-shot AWS SigV4 `PutObject`; larger files automatically switch to parallel **S3 Multipart** (`multipart_enabled: true`, `CreateMultipartUpload` → 3 concurrent `UploadPart` PUTs with Pause/Resume, per-part retry, `ETag` verification, and `AbortMultipartUpload` on cancel). Verified live on Backblaze B2 (`eu-central-003`).
 * **Presigned Direct-to-S3 Downloads (`direct_download`):** Optional short-lived AWS SigV4 presigned `GetObject` redirect (`enabled`, `min_size`, `expires`, `inline_preview`) for offloading large S3/R2/B2 downloads and inline previews from PHP.
 * **Modular Lazy JS & Split CSS Architecture (0 KB Idle Footprint):** Switched all 3 Stimulus controllers (`dialog`, `browser`, `picker`) to `"fetch": "lazy"` with split CSS autoimports (`dialog.css`, `browser.css`, `picker.css`), passive `DialogHost` promotion, modular lazy ES chunks (`assets/dist/js/*_module.js`), and lazy UI translation hydration (`GET /_liveux-file-manager/api/i18n`).
 * **Configurable Private Thumbnail Cache (`thumbnail.private_max_age`):** Optional browser-only `Cache-Control: private, max-age=<N>` (`0..86400`, default `0`) for private/authenticated thumbnail responses.
 * **`remember_last_dir` Restoring Indicator (12 Languages, 497 Keys, Desktop & Mobile):** Displays a subtle localized loading pill (`messages.restoring_last_dir`) with spinner when restoring a saved remote cloud volume/folder on connect.
 * **November 2026 Cloud & Admin Panel DB-Config Docs:** Added complete 2026 cloud provider limits/CORS matrix and a step-by-step Admin Panel dynamic cloud configuration guide (`ConfigProviderInterface` + `sodium_crypto_secretbox` without `.env`).

### Security
 * **Fail-Closed Authorizer Without Symfony Security (`FileManagerAuthorizer`):** When `security.voter_enabled` is `true` (default) and `AuthorizationCheckerInterface` is absent (`null`), all operations now strictly fail closed (`false`) instead of allowing boolean `true` rules anonymously; explicit `security.voter_enabled: false` is required to opt out.
 * **Share Link `max_ttl` Hard Ceiling (`ShareLinkService`):** Enforced `max_ttl` as a strict upper bound even when configured smaller than `default_ttl`.
 * **Presigned Completion Token User Binding (`PresignedUploadService`):** Bound current user identity (`u`) into HMAC-SHA256 completion/abort tokens and verified via `hash_equals()` to prevent cross-user token replay.

0.1.2 (2026-11-26)
------------------

### Fixed
 * **Flaky Test Elimination:** Guarded `mkdir($orphanDir)` in `MaintenanceCommandsTest` when the `ff` thumbnail shard directory already exists.

### Documentation & Packagist
 * Enriched root `README.md` with CI/Packagist/Symfony/PHP/MIT badges, absolute GitHub raw image URLs (full Packagist rendering), 10-category Feature Matrix, and 4-step Quick Start.
 * Shortened `composer.json` description to 190 characters (preventing Packagist truncation) and expanded Packagist discovery keywords (`symfony-bundle`, `live-component`, `easyadmin`, `ckeditor`, `tiptap`, `rtl`).

0.1.1 (2026-11-26)
------------------

### Fixed
 * **CI & Dependency Compatibility:** Added `"psr/log": "^3.0"` to `require` (fixing `--prefer-lowest` installs on Symfony 6.4 LTS & 7.2), added `"doctrine/dbal": "^3.9|^4.0"` to `require-dev`, enabled `pdo_sqlite` in GitHub Actions CI, and achieved **7/7 green CI** (PHP 8.3/8.4 × Symfony 6.4/7.2/7.4/8.0, PHPStan Level 8, PHP-CS-Fixer, Node 20/22).
 * **Test Portability:** Fixed Linux case-sensitive folder assertion in `TwelfthPassGlobalSecurityAuditTest` and Symfony 6.4 LTS `UriSigner` compatibility in `ShareLinkServiceTest` & `TenthPassGlobalSecurityAuditTest`.
 * **TOCTOU Hardening:** Added `clearstatcache(true, $lockDir)` before the post-`mkdir` symlink re-check in `UploadManager`.

### Documentation
 * Embedded the full 14-chapter 1080p YouTube showcase video across root `README.md` and all 12 documentation languages (`docs/{en,tr,fr,de,es,ar,it,pt,nl,pl,ja,zh_CN}/README.md`).

### Included Since 0.1.0 Preview
 * **Symfony 6.4 LTS Compatibility (`^6.4 | ^7.2 | ^8.0`, PHP `>= 8.3`):** Added dual `UriSigner` support in `ShareLinkService` (`verify()` on Symfony 7.1+/8.x and HMAC-signed `_expiration` + `checkRequest()` fallback on Symfony 6.4 LTS) and added `PHP 8.3 + Symfony 6.4.*` to GitHub Actions CI.
 * **6 New Hardened WYSIWYG, Block & Page Builder Adapters (9 Editors Total):** Added zero-dependency `quill_adapter.js` (Quill 1/2), `trix_adapter.js` (Trix / EasyAdmin `TextEditorField`), `summernote_adapter.js` (Summernote), `editorjs_adapter.js` (Editor.js), `grapesjs_adapter.js` (GrapesJS custom Asset Manager & canvas insertion), and `lexical_adapter.js` (Meta Lexical `INSERT_IMAGE_COMMAND` / `TOGGLE_LINK_COMMAND`) backed by shared fail-closed `_url_guard.js` XSS/path validation and unit tests.
 * **Compact JSON Wire Format (`compact=1`) & Smart Hybrid Pagination (`hybridLimit=500`):** Reduces `/api/list` JSON payloads by ~55–68% via shared `urlBases` and omitted default/null fields; directories with `<= 500` items keep 0ms client-side search/sort/pagination while larger directories automatically switch to server-side pagination in both `ApiController::list()` and SSR `BrowserComponent`.
 * **Pre-Minified Production Asset Pipeline (`assets/dist/` via `esbuild`):** Reduced AssetMapper & Encore asset footprint by 45.3% minified (`764.8 KB → 418.2 KB`, `~80.3 KB` Brotli total) with zero-config `autoimport` in `assets/package.json`, automatic `assets/dist/` mapping in `FileManagerBundle::prependAssetMapper()`, `composer assets:build` / `assets:check`, and CI drift enforcement.
 * **EasyAdmin 5 Compatibility:** Widened `FileManagerField::new()` `$label` parameter type to `TranslatableInterface|string|bool|null` (contravariant — compatible with both EasyAdmin 4 and EasyAdmin 5).
 * **LiveUX Branded About Modal & Locked Attribution:** Embedded optimized `liveux-logo.webp` into the About modal and made the About modal & GitHub repository link always visible (non-configurable).
 * **12 Built-in Native UI Languages + Native Arabic RTL (`493/493` Keys & `%placeholder%` Parity):** Expanded UI translations from 3 (`en`, `tr`, `fr`) to 12 native-quality global languages (`en`, `tr`, `fr`, `de`, `es`, `ar` RTL, `it`, `pt`, `nl`, `pl`, `ja`, `zh_CN`), enforced by `TranslationParityTest` for exact key, non-empty value, and `%placeholder%` parity, plus RTL toolbar/select/folder-badge/BiDi polish in `core.css`.
 * **Complete 12-Language Documentation (`docs/{en,tr,fr,de,es,ar,it,pt,nl,pl,ja,zh_CN}/`, 253 Guides):** Full 21-guide documentation parity across all 12 languages (including all 7 cloud storage guides, 7 WYSIWYG editors, EasyAdmin 4/5, `CollectionType`/`LiveCollectionType`, Doctrine, Symfony AI, Asset Usage Guard, and AI Agent Skills) with a unified 12-language switcher bar.
 * **Packagist Optimization:** Added `/docs export-ignore` to `.gitattributes` (and removed accidental `/assets/package.json export-ignore`) so Composer installs stay ultra-lightweight while keeping Symfony UX metadata intact.

### Security
 * Comprehensive security & hardening across audits 2–18: fail-closed authorization for anonymous users (boolean `true` permissions apply only to authenticated users), expanded active/executable MIME blocking across `FileSecurityGuard` & `Configuration`, SVG `<style>` CDATA sanitization & CSS escape fail-closed guards, SIIT/ORCHID/SRv6 SSRF IPv6 & strict RFC 1123 host canonicalization, ZIP bomb/slip ancestor-file collision & post-optimization bounds, EXIF orientation 5/7 fixes, cache tag/generation group invalidation, `.trash` canonical segment checks, DBAL NFC/NFD relocation deduplication, `league/flysystem` >= `3.35.3` CVE floor, picker/adapter relative-path & encoded-slash guards, and global multilingual search/grapheme/RTL hardening.

0.1.0 (2026-11-23)
------------------

Initial public preview release of **LiveUX FileManagerBundle** — a zero-CSS-framework-dependency Symfony UX File Manager & Digital Asset Manager (DAM).

### Compatibility
 * PHP `>= 8.3`
 * Symfony `^7.2 | ^8.0`
 * `symfony/ux-twig-component` `^2.20 | ^3.0`, `symfony/stimulus-bundle` `^2.20 | ^3.0`
 * `league/flysystem` `^3.28` (Local filesystem, AWS S3, Cloudflare R2, MinIO, custom Flysystem services)

### Added

#### Core Browser & Zero-Latency UX
 * Hybrid 0ms SSR `LiveUX:FileManager:Browser` TwigComponent paired with an in-memory Stimulus controller (`browser_controller.js`) for instant client-side search, type filtering, sorting, pagination, Grid/List toggling, and deep folder tree navigation.
 * Native HTML5 `<dialog>` Top-Layer host (`dialog_controller.js`) supporting `modal` and `offcanvas` (`start`, `end`, `top`, `bottom`) modes with zero page-load overhead (lazy-loaded on first open).
 * Automatic zero-config `DialogHost` injection via `AutoInjectDialogHostSubscriber` (`KernelEvents::RESPONSE`, priority `-128`) controlled by `defaults.auto_inject_dialog_host` (default `true`) with automatic deduplication and JSON/XHR/Turbo-Frame exclusion.
 * Double-click folder navigation (`ui.folder_open_on: 'dblclick' | 'click'`), single-click folder selection with Folder Inspector actions, 50-step navigation history (`Back`, `Forward`, `Parent`, `Refresh`), `remember_last_dir` auto-restore, and scoped keyboard shortcuts (`Ctrl+F`, `Alt+←`, `Alt+→`, `Alt+↑`, `Backspace`, `F2`, `Enter`, `Delete`, `Space`, `F`, `Ctrl+A`, `Ctrl+C`, `Ctrl+X`, `Ctrl+V`, `?`, `Esc`).
 * Desktop-grade multi-selection & clipboard: **Marquee / Lasso rectangular drag selection** on empty canvas (with `Ctrl`/`Cmd` additive mode), `Shift+Click` range selection, `Ctrl+A` select all, `Ctrl+C` / `Ctrl+X` / `Ctrl+V` cut/copy/paste across folders & volumes, and Bulk Move/Copy (`bulkMove` action capped at 200 items).
 * Profile-configurable UI sizing, live zoom slider & sortable List header: per-profile `ui.item_size` (`xs`/`sm`/`md`/`lg`/`xl` or custom `96`–`320`px), `ui.card_aspect_ratio` (`1/1`, `4/3`, `16/9`, `3/4`), `ui.folder_style` (`tile` compact strips or `card` large Finder/Drive folder cards), `ui.density` (`comfortable`/`compact`), live **Item Size range slider (`96–320 px`)** in the Settings popover (`ui.show_size_slider`) with proportional List-view thumbnails, and sticky clickable **List View column headers** (`Name`, `Type`, `Size`, `Date`) synced with topbar sorting.
 * Pinned Quick Access folders (`FolderMetadata::$pinned` + `togglePin` action) rendered at the top of the sidebar with one-click pin/unpin in Context Menu & Folder Inspector.
 * Recursive deep search (`list?recursive=1&search=...`) with toolbar toggle, relative parent path badges, and 5,000-entry security-filtered traversal cap.
 * Universal Lightbox v2 + Live Inspector Video Preview supporting Image Gallery (`←`/`→` navigation + zoom `-`/`100%`/`+`), inline PDF (`<iframe>` in Lightbox with Chromium/Firefox-compatible `script-src 'none'` CSP), Video (`<video>` in Lightbox & Right Inspector with HTTP `206 Partial Content` / `Accept-Ranges: bytes` seeking in `DownloadController`), Audio (`<audio>`), safe UTF-8 Text/Code preview (`GET /api/preview-text`, 64 KB cap), inline double-click preview, and per-profile config toggles (`ui.allow_pdf_preview`, `ui.allow_video_preview` — enforced in both UI and `DownloadController`).
 * Compact Airy/Compact UI redesign (`Ferah` / `Kompakt` persisted view density toggle): Finder/Drive-style two-row top chrome with unified Spotlight search+filter bar, horizontal compact folder tiles, borderless media cards without duplicate badges, drag-to-move onto Breadcrumb segments, floating bottom selection pill (zero layout shift), actionable empty folder state, auto-deduplicated sidebar/toolbar controls, slim combined status/pagination bar, and single-row SVG quick-action bar in the Right Inspector.
 * Clean unified-SVG item Context Menu: Windows 11-style single-row SVG Quick Action Bar (`Cut`, `Copy`, `Rename`, `Download`/`Pin`, `Delete`) paired with direct 1-click grouped rows (zero nested hover submenus on items, natural idiomatic TR/EN/FR phrasing, hover-gap-free empty-area submenus, and live bounding-box viewport clamping).
 * Optional Symfony AI Integration (`AssetEnricherInterface`, `AssetEnrichmentResult`, `NullAssetEnricher`, `AssetEnrichmentService`, and zero-lock-in `src/Bridge/SymfonyAI/SymfonyAiAssetEnricher.php` auto-registered only when `symfony/ai-platform` is installed; `symfony/ai-bundle` is optional and only registers the platform services): supports OpenAI, Gemini, Anthropic Claude, Mistral, VertexAI, and local Ollama via `PlatformInterface`, adds one-click **✨ Suggest with AI** button inside the File Metadata modal, `FILE_MANAGER_AI_ENRICH` RBAC permission, `max_image_dimension` auto-downscaling (~80% token savings), `block_private_volumes` cloud privacy guard, and `file-manager:ai:enrich [profile]` batch CLI command.
 * Opt-in Pre-Delete Usage Guard (`AssetUsageCheckerInterface`, `AssetUsageReference`, `AssetUsageGuardService`, `checkUsage` action, and `usage_guard.{enabled,policy,max_references}` per-profile config): supports multiple autoconfigured Doctrine/CMS checkers (`#[AutoconfigureTag('liveux_file_manager.usage_checker')]`), displays active references with safe `editUrl` links in the Delete modal (`warn` vs `block`), and enforces server-side deletion blocking inside `FileOperationsService::delete()`.
 * Per-profile Folder Item Count badges (`ui.show_folder_item_count`, `ui.folder_count_mode: recursive_files|files|items`) with versioned tree cache schema (`__tree_v2__`) and automatic stale-cache self-healing.
 * Interactive Clickable Storage Quota Bar & Detailed Breakdown Modal (`quotaDetails` action + `StorageQuotaChecker::getDetailedBreakdown()`): segmented file-type bar (Images, Video/Audio, Documents, Archives, Other, Trash), remaining quota stats, clickable Top Folders & Largest Files navigation, sidebar-fallback topbar quota pill, and config visibility flags (`ui.show_quota`, `ui.show_quota_details` — hiding UI & API breakdown while keeping server-side `storage_quota` enforcement intact).
 * Full Server-Side & Client-Side Security Audit Hardening:
   * `ThumbnailController`: enforces `Cache-Control: private` (never `public` / `s-maxage`) and `Referrer-Policy: no-referrer` on private volumes and Voter-protected profiles to prevent shared CDN cache leaks.
   * `DownloadController`: enforces `FileSecurityGuard::assertSafeFilename()` (blocking `.env` / `.htaccess` even if `ignore_dot_files: false`), `Referrer-Policy: no-referrer`, and `Cache-Control: private, no-store, max-age=0` on private/Voter-protected downloads.
   * `ApiController::trash()`: verifies trash is enabled and caller has at least one of `DELETE`, `TRASH_RESTORE`, or `TRASH_PURGE` permissions (read-only viewers cannot list `.trash`).
   * `ImageEditorController` & `UploadController`: validate CSRF tokens before missing-file checks; `ImageEditorController` strictly enforces profile `upload_allow` / `upload_deny` against both MIME and decoded raster image type.
   * `ZipDownloadController`: validates `DOWNLOAD_ZIP` Voter permission and `assertAccessiblePath()` for every individual path in `paths`, plus sets `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`, and `Cache-Control: private, no-store, max-age=0`.
   * `UploadManager`: scopes chunk upload temp directories with authenticated user identity (`0750` permissions) to eliminate cross-user chunk collisions.
   * `browser_controller.js`: aligned `sanitizeInlineSvg()` blocked tags with PHP `SvgSanitizer` (`feimage`, `handler`, `listener`, `animatecolor`, `form`, `input`, `button`, `textarea`, `applet`) and guarded `copyUrl` actions with `caps.download`.
 * Unified 3-Tier SVG Icon System (`IconSetRegistry` + `liveux_fm_icon()` Twig function): all 9 file icons, all 49 UI & storage provider icons (`resources/icons/_ui/`, including `aws_s3`, `cloudflare_r2`, `supabase`, `backblaze_b2`, `minio`, `gcs`, `sftp` with endpoint auto-detection and `volumes.*.icon`), and 14+ folder badge icons (`resources/icons/_folder_badges/`) are overridable & extensible via custom icon set directories (`ui/*.svg` & `badges/*.svg`), with interactive Folder Icon Picker in the Customize Folder modal.
 * Modular Custom Theme Architecture: split `templates/base/layout.html.twig` into 7 `templates/base/parts/_*.html.twig` partials wrapped in 10 overridable Twig `{% block %}` slots (`fm_shell`, `fm_topbar`, `fm_settings_popover`, `fm_banners`, `fm_body`, `fm_sidebar`, `fm_main`, `fm_inspector`, `fm_footer`, `fm_overlays`), added direct CSS-only custom theme token support, and fixed `unstyled` theme contrast (replacing `currentColor` accent white-on-white bug).
 * Explicit Dark Mode Controls (`defaults.color_scheme` / `profiles.*.ui.color_scheme: auto|light|dark`, `[data-fm-color-scheme="dark"]` across all 9 themes including `unstyled`, and persisted 1-click Auto/Light/Dark switcher in Settings popover).
 * Complete Permission-Aware UI Tightening: strict hiding/disabling across Cache Management (`clearCache` + `cacheEnabled`), Trash visibility (`trashEnabled`), Drag-to-Move (`allowDragMove`), Dropzone (`allowDropzoneUpload`), Clipboard/Keyboard shortcuts, and `liveux:file-manager:picker-changed` CustomEvent for custom `FileManagerPickerType` designs.
 * Symfony-grade Open-Source PR & Contributor Governance: standalone `phpunit.xml.dist`, `phpstan.dist.neon`, `.php-cs-fixer.dist.php`, `composer qa` scripts, `.github/workflows/ci.yml` (PHP 8.3/8.4 × Symfony 7.2/8.0 + Node 20/22 + PHPStan + CS-Fixer), Symfony-style PR & Issue templates, `SECURITY.md`, `CONTRIBUTING.md`, `TranslationParityTest` (100% i18n parity + `strict_types` guard), and beginner-friendly Turkish guide (`docs/tr/11-katki-ve-pr-rehberi.md`).
 * Built-in AI Agent Skills Pack (`skills/` + `AGENTS.md` + `extra.ai-mate.skills` + `file-manager:skills:install` CLI): 6 progressive-disclosure Agent Skills (`setup`, `forms-and-editors`, `theming-and-icons`, `security-and-rbac`, `extensions-and-ai`, `contributing`) with verified reference sheets compatible with Antigravity, Claude Code, Cursor, GitHub Copilot, Codex, `npx skills`, and `symfony/ai-mate`, guarded by `SkillsPackageIntegrityTest` and `InstallSkillsCommandTest`, plus Turkish guide (`docs/tr/12-yapay-zeka-skills-rehberi.md`).
 * Compact top quick-navigation action bar (`[ ← | → | ↑ | ↻ ]`) inside the empty-area delegated context menu (`ui.showContextNav`).
 * Non-intrusive content-area OS file & folder Dropzone (`webkitGetAsEntry()` recursive folder upload with graceful `dataTransfer.files` fallback), preserving internal drag-and-drop move/copy and click selection.
 * Granular per-profile UI visibility flags (`show_perf_badge` off by default, `show_nav_buttons`, `show_history_buttons`, `show_up_button`, `show_refresh_button`, `show_breadcrumbs`, `show_search`, `show_type_filter`, `show_view_toggle`, `show_pagination`, `show_per_page_selector`, `per_page_options`, `show_sort`, `show_fullscreen_button`, `show_settings_button`, `show_footer`, `show_context_nav`).
 * Configurable base `z-index` layering (`defaults.z_index` / `ui.z_index`, default `1050`) propagating via `--liveux-fm-z-base` CSS custom property across all overlays.

#### Themes, Icon Sets & FormType
 * Self-contained core stylesheet (`assets/styles/core.css`) with zero Bootstrap/Tailwind runtime dependency, full Framework Compatibility Armor (neutralizing Tailwind v3/v4 Preflight, `@tailwindcss/forms`, Shadcn/UI, Flowbite, DaisyUI, Preline, Tabler, and Bootstrap 5 Reboot regardless of CSS import order), and automatic dark mode (`[data-bs-theme="dark"]`, `.dark`, `[data-theme="dark"]`).
 * 9 built-in themes: `bootstrap5`, `tailwind`, `shadcn`, `flowbite` (Flowbite 4), `daisyui` (DaisyUI 5 variable bridge), `tabler`, `preline`, `material` (Material Design 3), and `unstyled` (headless base).
 * 6 MIT-licensed SVG icon sets (`classic`, `windows11`, `macos`, `linux`, `minimal`, `vscode`) with dynamic folder color tinting.
 * `FileManagerPickerType` Symfony FormType supporting single & multi-file JSON gallery binding with native HTML5 Drag-to-Reorder, 5 built-in visual variants (`compact`, `card`, `dropzone`, `avatar`, `input`), per-field `theme` selection, `template` override for 100% custom markup, and full Symfony `CollectionType` + Symfony UX `LiveCollectionType` compatibility (Idiomorph `render:finished` + `MutationObserver` preview/gallery auto-resync, `input` + `change` event bubbling, and `PRE_SUBMIT` empty-array normalization).

#### Digital Asset Management & Integrations
 * Multi-volume storage architecture (Local + Cloud/Network volumes: AWS S3, Cloudflare R2, Backblaze B2, Supabase Storage, MinIO/RustFS with automatic `when_required` checksum compatibility for `aws/aws-sdk-php >= 3.337`, `retain_visibility: false` + `disable_acl` middleware, server-side S3 folder rename/move/trash, configurable `ui.volume_order` [`local_first` | `network_first` | `configured`], per-profile `cache` & per-volume `cache_ttl`, manual Refresh `?refresh=1` server cache bypass, and cloud-volume-aware `remember_last_dir`) with `DynamicPathResolver` (`{user_id}`, `{Y}`, `{m}`, `{d}`) and per-profile `upload_subfolder` routing.
 * Server-aware upload `ImageOptimizer` (`auto_orient`, `strip_exif`, `max_width`/`max_height`, `convert_to_webp`, `quality`) with 100% graceful degradation (`Imagick` → `GD` → no-op, checking `ext-exif` and WebP runtime availability), paired with per-profile **Image Resolution & Aspect Ratio Constraints** (`image_constraints`: `min_width`, `min_height`, `max_width`, `max_height`, `aspect_ratio`, `aspect_ratio_tolerance`) enforced both post-optimization on the server (`UploadManager`) and at 0ms pre-flight in the browser with live Upload Modal rule hints.
 * Per-profile storage quota enforcement (`storage_quota`, e.g. `500M`, `2GB`) via `StorageQuotaChecker` with cached usage summary and live sidebar usage progress bar.
 * Dual-layer upload pipeline: 0ms client-side pre-flight size & MIME check + controlled `parallel_uploads` worker queue + exponential-backoff `max_retries` + per-file & bulk **Pause / Resume / Cancel** controls with **confirmation modal**, in-place DOM progress patching (zero dropped clicks during fast chunks), `AbortController` live request abort, and server-side `abortUpload` partial chunk cleanup + server-side chunked upload (`UploadManager`, up to 2,000 chunks) with automatic PHP `upload_max_filesize`/`post_max_size` 80% chunk auto-bounding, live chunk counter (`2/5 • 40%`), and graceful JSON error reporting for PHP `UPLOAD_ERR_INI_SIZE` / `post_max_size` limits.
 * Automatic filename normalization (`FilenameNormalizer`: `AsciiSlugger` inheriting profile locale with Unicode-slug fallback when `ext-intl` is absent, OS-unsafe char & Japanese full-width space normalization when `slugger: false`, transformers, date/uniqid affixes, extension-change protection) + full multilingual UTF-8 / CJK / Arabic / Korean / Cyrillic / RTL support (`PathNormalizer::basenameUtf8/dirnameUtf8/stemUtf8/extensionUtf8` immune to Linux `C`-locale `basename()` corruption, BiDi `\u202E` Trojan Source blocking, invalid UTF-8 legacy file tolerance, RFC 3986 per-segment `rawurlencode()`, RFC 6266 `%`-safe `Content-Disposition`, and CSS `unicode-bidi: plaintext`).
 * SHA-256 content-based Duplicate File Detection (`DuplicateDetector`) with per-profile opt-in policies (`warn`, `reject`, `reuse`), cached volume hash index (`__sha256__`), and CLI `file-manager:duplicates` command.
 * Editorial File Metadata (`alt`, `title`, `caption`, `tags`) & Interactive Focal Point Picker (`[x, y]` normalized coordinates) editable in one click from the File Inspector / Context Menu, searchable via `#tag` / alt / caption, automatically synced across rename/move/copy/clone/delete, and forwarded to TinyMCE & Tiptap adapters.
 * Opt-in Hardened ZIP Archive Extraction (`ZipArchiveService::extractArchive()`, `zip.allow_extract: false` & `permissions.extract_zip: false` by default) with 7-layer protection against Zip-Slip, Zip-Bomb (streamed byte + compression ratio caps), Unix symlinks, and CVE-2026-81891 MIME/extension bypasses.
 * Optional structured PSR-3 Audit Trail listener (`AuditLogListener`, `defaults.audit_log.enabled: false` by default, per-profile `security.audit_log` override) recording `action`, `profile`, `volume`, `path`, `user`, and `ip` across all 9 domain events.
 * HMAC-Signed & Expiring Share Links (`ShareLinkService` + `ShareController` on `GET /_liveux-file-manager/share`) powered by Symfony's built-in `UriSigner` (zero extra dependencies) with configurable TTL clamping (`default_ttl` / `max_ttl`), `FILE_MANAGER_SHARE` voter permission, instant per-profile revocation (`share.enabled: false`), 410 Gone expiry / 403 tamper protection, and Active-MIME forced attachment + `no-store`/`noindex` headers.
 * Enhanced Inline Canvas Image Editor (`ImageEditorController`) supporting interactive drag-to-crop, aspect-ratio locks (`free`, `1:1`, `4:3`, `16:9`), pixel downscale (`Max W`/`Max H`), output format (`JPEG`/`PNG`/`WebP` with browser capability detection), quality slider, 90° rotation, H/V flip, and save-as-copy or safe raster overwrite.
 * Soft-delete Trash / Recycle Bin (`TrashManager`) with granular `trash_restore` and `trash_purge` RBAC voter enforcement, S3-compatible folder move/restore, automatic local sidecar metadata fallback (`var/file-manager/trash-meta.json`) + orphan entry recovery for MIME-restricted cloud buckets (e.g. Supabase Storage), multi-file ZIP download (`ZipArchiveService`), automatic WebP/JPEG/PNG thumbnail generation (`Imagick` / `GD` drivers with ETag + immutable caching), and pluggable folder/file metadata storage (`JsonFileMetadataStorage`, built-in zero-ORM-mapping `DoctrineDbalMetadataStorage` via `metadata.driver: 'doctrine'`, and `NullMetadataStorage`).
 * Ecosystem adapters: optional EasyAdmin `FileManagerField` (`src/Bridge/EasyAdmin/FileManagerField.php`, zero hard dependency), TinyMCE (`tinymce_adapter.js`), CKEditor 5 (`ckeditor5_adapter.js`), Tiptap (`tiptap_adapter.js`), and global Promise JS API (`window.LiveUXFileManager.open(...)`).
 * End-to-end backend & frontend internationalization (`en`, `tr`, `fr`) via `MessageTranslator`, the `|liveux_fm_trans` Twig filter/function, and `LiveUXFileManagerBundle.{en,tr,fr}.yaml` — with a guaranteed English (`en`) fallback chain independent of host `framework.translator.fallbacks` (including partial custom locale files and translator-less environments).
 * Symfony Profiler `FileManagerDataCollector` and profile-scoped CLI maintenance commands:
   * `file-manager:doctor [--check-remote]` — checks PHP limits, cURL CA Bundle status, Imagick/GD/EXIF/WebP/ZIP availability, configured profiles/volumes, and (with `--check-remote`) runs live `ListObjectsV2` probes on cloud/S3 volumes with actionable remediation hints for `cURL 60`, `InvalidAccessKeyId`, `NoSuchBucket`, `XAmzContentSHA256Mismatch`, and `403 AccessDenied`.
   * `file-manager:thumbs:warmup [profile]` (aliases `thumbs:generate`, `thumbs:rebuild`) — pre-generates or force-rebuilds thumbnails with `--volume`, `--path`, `--force`, `--limit`, and `--dry-run`.
   * `file-manager:thumbs:clear [profile]` — clears thumbnails globally, safely scoped to a single profile/volume/path (preserving other profiles sharing `cache_dir`), or `--orphans` / `--dry-run`.
   * `file-manager:images:optimize [profile]` — retroactively optimizes existing images with `--force`, `--allow-webp-rename`, `--limit`, and `--dry-run` (graceful no-op without Imagick/GD).
   * `file-manager:stats [profile]` — storage, quota, thumbnail cache, and trash usage report (`--json` supported).
   * `file-manager:duplicates [profile]` — SHA-256 duplicate file finder & reclaimable storage report (`--volume`, `--min-size`, `--json`).
   * `file-manager:cache:clear [profile]` & `file-manager:trash:purge [profile]` with `--volume`, `--path`/`--days`, and `--dry-run`.
   * `file-manager:ai:enrich [profile]` — batch AI metadata enrichment (`--force`, `--limit`, `--dry-run`).
   * `file-manager:skills:install` — installs the 6 bundled AI Agent Skills into `.agents/skills`, `.claude/skills`, `.cursor/skills`, or `.github/skills`.
 * Symfony domain events (`FileUploadedEvent`, `FileDeletedEvent`, `FolderCreatedEvent`, `FolderDeletedEvent`, `ItemRenamedEvent`, `ItemMovedEvent`, `ItemClonedEvent`, `TrashRestoredEvent`, `TrashPurgedEvent`).

### Security
 * Centralized `FileSecurityGuard` blocking executable extensions, double extensions, dotfiles (`.env`, `.htaccess`, `.meta.json`), Windows reserved device names (`CON`, `NUL`, `COM1`–`LPT9`, `LPT1`–`LPT9`), trailing dots/spaces, and direct `.trash`/excluded path access.
 * `PathNormalizer` blocking path traversal (`..`), null bytes/control characters, stream wrappers (`php://`, `phar://`), drive paths, and excessive nesting depth (`> 32`).
 * `FileManagerVoter` RBAC permissions per action and per profile + `CsrfRequestValidator` (`X-LiveUX-FM-CSRF`).
 * `SvgSanitizer` rejecting XXE/DTD (`<!DOCTYPE`, `<!ENTITY`), XML Processing Instructions, SMIL animation tags, dangerous CSS `@import`/URLs, `xml:base`, and event handler attributes.
 * SSRF-hardened `RemoteUrlImporter` using binary `inet_pton()` inspection blocking loopback, private, link-local, CGNAT (`100.64.0.0/10`), `0.0.0.0/8`, IPv4-mapped IPv6 (`::ffff:`), NAT64 (`64:ff9b::`), userinfo credentials, non-80/443 ports, and unsafe redirects.
 * Decompression-bomb and ImageTragick delegate guards in `GdThumbnailDriver`, `ImagickThumbnailDriver`, and `ImageEditorController` (`<= 8192×8192`, `<= 40MP`).
 * Generation-counter directory cache invalidation (`DirectoryCacheManager`) preventing full host-application cache wipes on non-taggable PSR-6 pools.
 * Active MIME download hardening (`X-Content-Type-Options: nosniff`, `Content-Security-Policy: default-src 'none'; sandbox`, forced attachment disposition for HTML/SVG/JS/XML; strict `object-src 'self'; frame-ancestors 'self'` CSP for verified inline PDFs).
 * Comprehensive DOM XSS & Strict CSP hardening: zero inline event handlers across all 33 Twig templates (`onclick`-free for `script-src 'self'` CSP), WHATWG `/\` backslash & control-char URL guard across `BrowserController`, `PickerController`, `DialogController`, and all 3 WYSIWYG adapters (`TinyMCE`, `CKEditor 5`, `Tiptap`), `X-LiveUX-FM-Dialog: 1` + DOMParser fragment scrubbing in `DialogController`, client-side defense-in-depth `sanitizeInlineSvg()`, prototype-lookup isolation, and `DownloadController`-routed PDF Lightbox preview with `referrerpolicy="no-referrer"`.
