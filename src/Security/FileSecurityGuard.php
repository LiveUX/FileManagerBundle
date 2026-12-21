<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Security;

use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Exception\InvalidPathException;
use LiveUX\FileManagerBundle\Exception\UploadValidationException;
use LiveUX\FileManagerBundle\Util\UnicodeHelper;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Contracts\Service\ResetInterface;
use WeakMap;

/**
 * Centralized security guard blocking dangerous filenames, executable/double extensions,
 * Windows reserved device names, and unauthorized access to hidden/excluded paths (e.g. .trash, .env).
 */
final class FileSecurityGuard implements ResetInterface
{
    /** @var array<string, string> */
    private array $trashDirCache = [];

    /** @var array<string, string> */
    private array $trashSkeletonCache = [];

    /** @var WeakMap<ProfileConfig, array{trashDir: string, trashSlashes: int, ignoreDotFiles: bool, exactLower: array<string, true>, regexes: list<string>, hasInvalidExclude: bool}> */
    private WeakMap $compiledPolicyCache;

    public function __construct()
    {
        $this->compiledPolicyCache = new WeakMap();
    }

    public function reset(): void
    {
        $this->trashDirCache = [];
        $this->trashSkeletonCache = [];
        $this->compiledPolicyCache = new WeakMap();
    }
    public const array BLOCKED_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'phps',
        'pht', 'pgif', 'shtml', 'cgi', 'pl', 'py', 'rb', 'jsp', 'jspx', 'asp',
        'aspx', 'ashx', 'asmx', 'sh', 'bash', 'zsh', 'exe', 'bat', 'cmd', 'com',
        'msi', 'vbs', 'vbe', 'ps1', 'psm1', 'dll', 'scr', 'htaccess', 'htpasswd',
        'html', 'htm', 'xhtml', 'xhtm', 'jhtml', 'mhtml', 'mht', 'wml', 'svgz', 'svg2', 'ini', 'env',
        'php2', 'php6', 'phtm', 'phpt', 'inc', 'xht', 'shtm', 'stm', 'hta', 'jar', 'swf', 'wasm', 'xsl', 'xslt',
        'xml', 'rdf', 'js', 'mjs', 'cjs',
        'pif', 'lnk', 'url', 'scf', 'wsf', 'wsh', 'jse', 'reg', 'cpl', 'war', 'ear', 'cfm', 'cfc',
        'mml', 'mathml', 'atom', 'rss', 'xul', 'xbl', 'owl', 'smil', 'smi', 'xspf', 'vxml', 'x3d', 'csh', 'tcl',
        'ocx', 'sys', 'drv', 'efi', 'tk', 'awk', 'class',
    ];

    private const array BLOCKED_EXTENSIONS_MAP = [
        'php' => true, 'php3' => true, 'php4' => true, 'php5' => true, 'php7' => true, 'php8' => true,
        'phtml' => true, 'phar' => true, 'phps' => true, 'pht' => true, 'pgif' => true, 'shtml' => true,
        'cgi' => true, 'pl' => true, 'py' => true, 'rb' => true, 'jsp' => true, 'jspx' => true,
        'asp' => true, 'aspx' => true, 'ashx' => true, 'asmx' => true, 'sh' => true, 'bash' => true,
        'zsh' => true, 'exe' => true, 'bat' => true, 'cmd' => true, 'com' => true, 'msi' => true,
        'vbs' => true, 'vbe' => true, 'ps1' => true, 'psm1' => true, 'dll' => true, 'scr' => true,
        'htaccess' => true, 'htpasswd' => true, 'html' => true, 'htm' => true, 'xhtml' => true,
        'xhtm' => true, 'jhtml' => true, 'mhtml' => true, 'mht' => true, 'wml' => true, 'svgz' => true,
        'svg2' => true, 'ini' => true, 'env' => true, 'php2' => true, 'php6' => true, 'phtm' => true,
        'phpt' => true, 'inc' => true, 'xht' => true, 'shtm' => true, 'stm' => true, 'hta' => true,
        'jar' => true, 'swf' => true, 'wasm' => true, 'xsl' => true, 'xslt' => true, 'xml' => true,
        'rdf' => true, 'js' => true, 'mjs' => true, 'cjs' => true,
        'pif' => true, 'lnk' => true, 'url' => true, 'scf' => true, 'wsf' => true, 'wsh' => true,
        'jse' => true, 'reg' => true, 'cpl' => true, 'war' => true, 'ear' => true, 'cfm' => true, 'cfc' => true,
        'mml' => true, 'mathml' => true, 'atom' => true, 'rss' => true, 'xul' => true, 'xbl' => true,
        'owl' => true, 'smil' => true, 'smi' => true, 'xspf' => true, 'vxml' => true, 'x3d' => true,
        'csh' => true, 'tcl' => true,
        'ocx' => true, 'sys' => true, 'drv' => true, 'efi' => true, 'tk' => true, 'awk' => true, 'class' => true,
    ];

    public const array BLOCKED_ACTIVE_MIMES = [
        'text/html',
        'application/xhtml+xml',
        'application/vnd.pwg-xhtml-print+xml',
        'application/x-mimearchive',
        'text/vnd.wap.wml',
        'text/xml',
        'application/xml',
        'text/javascript',
        'application/javascript',
        'application/x-javascript',
        'text/ecmascript',
        'application/ecmascript',
        'application/x-httpd-php',
        'application/x-httpd-php-source',
        'application/x-php',
        'text/x-php',
        'application/x-sh',
        'text/x-shellscript',
        'application/x-bash',
        'text/x-script.python',
        'text/x-python',
        'text/x-perl',
        'text/x-ruby',
        'text/x-jsp',
        'application/x-msdownload',
        'application/x-dosexec',
        'application/x-msdos-program',
        'application/x-executable',
        'application/x-pie-executable',
        'application/x-sharedlib',
        'application/x-mach-binary',
        'application/wasm',
        'application/java-archive',
        'image/svg',
        'text/xsl',
        'application/xslt+xml',
        'application/vnd.wap.xhtml+xml',
        'multipart/related',
        'application/rdf+xml',
        'application/x-shockwave-flash',
        'application/hta',
        'text/vbscript',
        'image/svg+xml-compressed',
        'application/x-csh',
        'application/x-perl',
        'application/x-ruby',
        'application/x-tcl',
        'application/vnd.microsoft.portable-executable',
        'text/x-msdos-batch',
        'text/x-tcl',
        'text/x-awk',
        'application/x-java-applet',
        'application/x-ms-shortcut',
        'application/x-elf',
        'application/x-msi',
    ];

    private const array BLOCKED_ACTIVE_MIME_MAP = [
        'text/html' => true,
        'application/xhtml+xml' => true,
        'application/vnd.pwg-xhtml-print+xml' => true,
        'application/x-mimearchive' => true,
        'text/vnd.wap.wml' => true,
        'text/xml' => true,
        'application/xml' => true,
        'text/javascript' => true,
        'application/javascript' => true,
        'application/x-javascript' => true,
        'text/ecmascript' => true,
        'application/ecmascript' => true,
        'application/x-httpd-php' => true,
        'application/x-httpd-php-source' => true,
        'application/x-php' => true,
        'text/x-php' => true,
        'application/x-sh' => true,
        'text/x-shellscript' => true,
        'application/x-bash' => true,
        'text/x-script.python' => true,
        'text/x-python' => true,
        'text/x-perl' => true,
        'text/x-ruby' => true,
        'text/x-jsp' => true,
        'application/x-msdownload' => true,
        'application/x-dosexec' => true,
        'application/x-msdos-program' => true,
        'application/x-executable' => true,
        'application/x-pie-executable' => true,
        'application/x-sharedlib' => true,
        'application/x-mach-binary' => true,
        'application/wasm' => true,
        'application/java-archive' => true,
        'image/svg' => true,
        'text/xsl' => true,
        'application/xslt+xml' => true,
        'application/vnd.wap.xhtml+xml' => true,
        'multipart/related' => true,
        'application/rdf+xml' => true,
        'application/x-shockwave-flash' => true,
        'application/hta' => true,
        'text/vbscript' => true,
        'image/svg+xml-compressed' => true,
        'application/x-csh' => true,
        'application/x-perl' => true,
        'application/x-ruby' => true,
        'application/x-tcl' => true,
        'application/vnd.microsoft.portable-executable' => true,
        'text/x-msdos-batch' => true,
        'text/x-tcl' => true,
        'text/x-awk' => true,
        'application/x-java-applet' => true,
        'application/x-ms-shortcut' => true,
        'application/x-elf' => true,
        'application/x-msi' => true,
    ];

    private const array STRICT_BINARY_EXTENSION_MAP = [
        'jpg' => true, 'jpeg' => true, 'png' => true, 'gif' => true, 'webp' => true,
        'bmp' => true, 'avif' => true, 'ico' => true, 'pdf' => true, 'zip' => true,
    ];

    private const array ZIP_CONTAINER_EXTENSIONS = [
        'zip', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'epub',
    ];

    public const array BLOCKED_FILENAMES = [
        '.htaccess', '.htpasswd', '.user.ini', '.env', '.meta.json', 'web.config', '.git', '.svn',
    ];

    private const array BLOCKED_FILENAMES_MAP = [
        '.htaccess' => true, '.htpasswd' => true, '.user.ini' => true, '.env' => true,
        '.meta.json' => true, 'web.config' => true, '.git' => true, '.svn' => true,
    ];

    public const array SAFE_RASTER_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif', 'ico',
    ];

    public const array SAFE_THUMBNAIL_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif', 'ico', 'svg',
    ];

    private const array WINDOWS_RESERVED_NAME_MAP = [
        'con' => true, 'prn' => true, 'aux' => true, 'nul' => true, 'conin$' => true, 'conout$' => true,
        'com1' => true, 'com2' => true, 'com3' => true, 'com4' => true, 'com5' => true, 'com6' => true, 'com7' => true, 'com8' => true, 'com9' => true,
        'lpt1' => true, 'lpt2' => true, 'lpt3' => true, 'lpt4' => true, 'lpt5' => true, 'lpt6' => true, 'lpt7' => true, 'lpt8' => true, 'lpt9' => true,
    ];

    public function assertSafeFilename(string $filename, bool $strictOsChars = true): void
    {
        if (UnicodeHelper::isPrintableAscii($filename)) {
            $this->assertSafeAsciiFilename($filename, $strictOsChars);

            return;
        }

        if (!mb_check_encoding($filename, 'UTF-8') || UnicodeHelper::hasForbiddenControls($filename)) {
            throw new UploadValidationException('Filename is invalid.', 'errors.invalid_filename');
        }

        $rawBase = PathNormalizer::basenameUtf8($filename);
        if (strlen($rawBase) > 255) {
            throw new UploadValidationException('Filename exceeds maximum filesystem length (255 bytes).', 'errors.path_too_long');
        }
        $this->assertNoUnsafeOsChars($rawBase, $strictOsChars);

        if (str_ends_with($rawBase, ' ') || UnicodeHelper::hasEdgeInvisibleOrTrailingDot($rawBase)) {
            throw new UploadValidationException('Filenames ending with a dot or space are blocked.', 'errors.filename_trailing_dot_space');
        }

        $nfcBase = UnicodeHelper::toNfc(UnicodeHelper::trimSpaces($rawBase));
        $nfkcBase = UnicodeHelper::toNfkc($nfcBase);
        $foldedNfc = UnicodeHelper::foldDotEquivalents($nfcBase);
        $foldedNfkc = UnicodeHelper::foldDotEquivalents($nfkcBase);
        $skeleton = UnicodeHelper::foldDotEquivalents(UnicodeHelper::visibleSkeleton($nfkcBase));
        $stemSkeleton = UnicodeHelper::visibleSkeleton(PathNormalizer::stemUtf8($foldedNfkc));

        if (
            $nfcBase === ''
            || $skeleton === ''
            || $skeleton === '.'
            || $skeleton === '..'
            || $stemSkeleton === ''
            || preg_match('/^\.{2,}$/', $skeleton) === 1
        ) {
            throw new UploadValidationException('Filename is invalid.', 'errors.invalid_filename');
        }

        foreach (array_unique([
            PathNormalizer::extensionUtf8($nfcBase),
            PathNormalizer::extensionUtf8($foldedNfc),
            PathNormalizer::extensionUtf8($foldedNfkc),
        ]) as $rawExt) {
            if ($rawExt !== '' && (UnicodeHelper::visibleSkeleton($rawExt) !== $rawExt || preg_match('/^[\p{L}\p{M}\p{N}_+-]+$/u', $rawExt) !== 1)) {
                throw new UploadValidationException('Filename extension contains invalid characters.', 'errors.invalid_filename');
            }
        }

        foreach (array_unique([
            mb_strtolower($nfcBase, 'UTF-8'),
            mb_strtolower($nfkcBase, 'UTF-8'),
            mb_strtolower($foldedNfc, 'UTF-8'),
            mb_strtolower($foldedNfkc, 'UTF-8'),
            mb_strtolower($skeleton, 'UTF-8'),
            PathNormalizer::foldCaseInsensitivePath($nfcBase),
            PathNormalizer::foldCaseInsensitivePath($nfkcBase),
            PathNormalizer::foldCaseInsensitivePath($foldedNfc),
            PathNormalizer::foldCaseInsensitivePath($foldedNfkc),
            PathNormalizer::foldCaseInsensitivePath($skeleton),
        ]) as $candidateLower) {
            $this->assertNotBlockedCandidate($candidateLower, $nfcBase);
        }
    }

    private function assertSafeAsciiFilename(string $filename, bool $strictOsChars): void
    {
        $rawBase = strpbrk($filename, '/\\') !== false ? PathNormalizer::basenameUtf8($filename) : $filename;
        if (strlen($rawBase) > 255) {
            throw new UploadValidationException('Filename exceeds maximum filesystem length (255 bytes).', 'errors.path_too_long');
        }
        $this->assertNoUnsafeOsChars($rawBase, $strictOsChars);

        if (str_starts_with($rawBase, ' ') || str_ends_with($rawBase, ' ') || str_ends_with($rawBase, '.')) {
            throw new UploadValidationException('Filenames ending with a dot or space are blocked.', 'errors.filename_trailing_dot_space');
        }

        $trimmed = trim($rawBase, ' ');
        $hasSpace = str_contains($trimmed, ' ');
        $skeleton = $hasSpace ? str_replace(' ', '', $trimmed) : $trimmed;
        $dotPos = strrpos($trimmed, '.');
        $stem = ($dotPos === false || $dotPos === 0) ? $trimmed : substr($trimmed, 0, $dotPos);
        $stemSkeleton = $hasSpace ? str_replace(' ', '', $stem) : $stem;

        if (
            $trimmed === ''
            || $skeleton === ''
            || $skeleton === '.'
            || $skeleton === '..'
            || $stemSkeleton === ''
            || preg_match('/^\.{2,}$/', $skeleton) === 1
        ) {
            throw new UploadValidationException('Filename is invalid.', 'errors.invalid_filename');
        }

        if ($dotPos !== false && $dotPos > 0) {
            $rawExt = substr($trimmed, $dotPos + 1);
            if ($rawExt !== '' && preg_match('/^[a-zA-Z0-9_+-]+$/', $rawExt) !== 1) {
                throw new UploadValidationException('Filename extension contains invalid characters.', 'errors.invalid_filename');
            }
        }

        $lower = strtolower($trimmed);
        $this->assertNotBlockedCandidate($lower, $trimmed);
        if ($skeleton !== $trimmed) {
            $this->assertNotBlockedCandidate(strtolower($skeleton), $trimmed);
        }
    }

    public function assertSafeFolderName(string $folderName, bool $strictOsChars = true): void
    {
        if (!mb_check_encoding($folderName, 'UTF-8') || UnicodeHelper::hasForbiddenControls($folderName)) {
            throw new UploadValidationException('Folder name is invalid.', 'errors.invalid_filename');
        }

        $rawBase = PathNormalizer::basenameUtf8($folderName);
        if (strlen($rawBase) > 255) {
            throw new UploadValidationException('Folder name exceeds maximum filesystem length (255 bytes).', 'errors.path_too_long');
        }
        $this->assertNoUnsafeOsChars($rawBase, $strictOsChars);

        if (str_ends_with($rawBase, ' ') || UnicodeHelper::hasEdgeInvisibleOrTrailingDot($rawBase)) {
            throw new UploadValidationException('Folder names ending with a dot or space are blocked.', 'errors.filename_trailing_dot_space');
        }

        $nfcBase = UnicodeHelper::toNfc(UnicodeHelper::trimSpaces($rawBase));
        $nfkcBase = UnicodeHelper::toNfkc($nfcBase);
        $foldedNfc = UnicodeHelper::foldDotEquivalents($nfcBase);
        $foldedNfkc = UnicodeHelper::foldDotEquivalents($nfkcBase);
        $skeleton = UnicodeHelper::foldDotEquivalents(UnicodeHelper::visibleSkeleton($nfkcBase));

        if (
            $nfcBase === ''
            || $skeleton === ''
            || $skeleton === '.'
            || $skeleton === '..'
            || preg_match('/^\.{2,}$/', $skeleton) === 1
        ) {
            throw new UploadValidationException('Folder name is invalid.', 'errors.invalid_filename');
        }

        foreach (array_unique([
            mb_strtolower($nfcBase, 'UTF-8'),
            mb_strtolower($nfkcBase, 'UTF-8'),
            mb_strtolower($foldedNfc, 'UTF-8'),
            mb_strtolower($foldedNfkc, 'UTF-8'),
            mb_strtolower($skeleton, 'UTF-8'),
            PathNormalizer::foldCaseInsensitivePath($nfcBase),
            PathNormalizer::foldCaseInsensitivePath($nfkcBase),
            PathNormalizer::foldCaseInsensitivePath($foldedNfc),
            PathNormalizer::foldCaseInsensitivePath($foldedNfkc),
            PathNormalizer::foldCaseInsensitivePath($skeleton),
        ]) as $candidateLower) {
            $this->assertNotBlockedFolderCandidate($candidateLower, $nfcBase);
        }
    }

    private function assertNotBlockedFolderCandidate(string $baseLower, string $displayBase): void
    {
        if ($baseLower === '' || $baseLower === '.' || $baseLower === '..') {
            throw new UploadValidationException('Folder name is invalid.', 'errors.invalid_filename');
        }

        if (
            isset(self::BLOCKED_FILENAMES_MAP[$baseLower])
            || str_starts_with($baseLower, '.ht')
            || str_starts_with($baseLower, '.env.')
        ) {
            throw new UploadValidationException(sprintf('Folder name "%s" is blocked for security reasons.', $baseLower), 'errors.blocked_filename', ['%name%' => $baseLower]);
        }

        $firstPart = strtolower(explode('.', $baseLower, 2)[0]);
        if (isset(self::WINDOWS_RESERVED_NAME_MAP[$firstPart])) {
            throw new UploadValidationException(sprintf('Reserved system folder name "%s" is blocked.', $displayBase), 'errors.reserved_filename', ['%name%' => $displayBase]);
        }
    }

    private function assertNotBlockedCandidate(string $baseLower, string $displayBase): void
    {
        if ($baseLower === '' || $baseLower === '.' || $baseLower === '..') {
            throw new UploadValidationException('Filename is invalid.', 'errors.invalid_filename');
        }

        if (
            isset(self::BLOCKED_FILENAMES_MAP[$baseLower])
            || str_starts_with($baseLower, '.ht')
            || str_starts_with($baseLower, '.env.')
        ) {
            throw new UploadValidationException(sprintf('Filename "%s" is blocked for security reasons.', $baseLower), 'errors.blocked_filename', ['%name%' => $baseLower]);
        }

        $firstPart = strtolower(explode('.', $baseLower, 2)[0]);
        if (isset(self::WINDOWS_RESERVED_NAME_MAP[$firstPart])) {
            throw new UploadValidationException(sprintf('Reserved system filename "%s" is blocked.', $displayBase), 'errors.reserved_filename', ['%name%' => $displayBase]);
        }

        $ext = PathNormalizer::extensionUtf8($baseLower);
        if ($ext !== '' && isset(self::BLOCKED_EXTENSIONS_MAP[$ext])) {
            throw new UploadValidationException(sprintf('File extension ".%s" is blocked for security reasons.', $ext), 'errors.blocked_extension', ['%ext%' => $ext]);
        }

        $leadingDotBlockedExt = self::findLeadingDotBlockedExtension($baseLower);
        if ($leadingDotBlockedExt !== null) {
            throw new UploadValidationException(sprintf('File extension ".%s" is blocked for security reasons.', $leadingDotBlockedExt), 'errors.blocked_extension', ['%ext%' => $leadingDotBlockedExt]);
        }

        $firstDot = strpos($baseLower, '.');
        if ($firstDot !== false && strpos($baseLower, '.', $firstDot + 1) !== false && preg_match(self::getDoubleExtensionPattern(), $baseLower) === 1) {
            throw new UploadValidationException('Double executable extensions are blocked for security reasons.', 'errors.double_extension');
        }
    }

    public static function isBlockedExtension(string $ext): bool
    {
        $lower = strtolower(trim($ext));

        return $lower !== '' && isset(self::BLOCKED_EXTENSIONS_MAP[$lower]);
    }

    /**
     * Returns true for SVG/SVGZ filenames including extensionless leading-dot variants (`.svg`, `.svgz`, `..svg`).
     */
    public static function isSvgFilename(string $filename): bool
    {
        $ext = PathNormalizer::extensionUtf8($filename);
        if ($ext === 'svg' || $ext === 'svgz') {
            return true;
        }

        $baseLower = strtolower(PathNormalizer::basenameUtf8($filename));
        if ($baseLower !== '' && $baseLower[0] === '.') {
            $dotExt = ltrim(substr($baseLower, 1), '.');

            return $dotExt === 'svg' || $dotExt === 'svgz';
        }

        return false;
    }

    public static function hasDoubleActiveExtension(string $filename): bool
    {
        $baseLower = strtolower(PathNormalizer::basenameUtf8($filename));
        if ($baseLower === '') {
            return false;
        }

        $firstDot = strpos($baseLower, '.');

        return $firstDot !== false
            && strpos($baseLower, '.', $firstDot + 1) !== false
            && preg_match(self::getDoubleExtensionPattern(), $baseLower) === 1;
    }

    public static function isBlockedFilenameSegment(string $segmentLower): bool
    {
        return isset(self::BLOCKED_FILENAMES_MAP[$segmentLower])
            || str_starts_with($segmentLower, '.ht')
            || str_starts_with($segmentLower, '.env.');
    }

    public static function findLeadingDotBlockedExtension(string $baseLower): ?string
    {
        if ($baseLower === '' || $baseLower[0] !== '.') {
            return null;
        }

        $dotExt = ltrim(substr($baseLower, 1), '.');
        if ($dotExt !== '' && !str_contains($dotExt, '.') && isset(self::BLOCKED_EXTENSIONS_MAP[$dotExt])) {
            return $dotExt;
        }

        return null;
    }

    private static function getDoubleExtensionPattern(): string
    {
        static $pattern = null;
        if ($pattern !== null) {
            return $pattern;
        }

        $middle = array_values(array_unique(array_merge(self::BLOCKED_EXTENSIONS, ['svg'])));
        $quoted = array_map(static fn (string $e): string => preg_quote($e, '/'), $middle);
        $pattern = '/\.(?:' . implode('|', $quoted) . ')\./i';

        return $pattern;
    }

    /**
     * Prevents polyglot / MIME-spoofed uploads where magic bytes pass `upload_allow` (e.g. `GIF89a`)
     * while the filename carries an unrelated or active extension, or active content is disguised as an image.
     */
    public function assertMimeMatchesExtension(string $filename, string $detectedMime): void
    {
        $mime = strtolower(trim(explode(';', $detectedMime, 2)[0]));
        $ext = PathNormalizer::extensionUtf8($filename);
        if ($ext === '' && self::isSvgFilename($filename)) {
            $ext = 'svg';
        }

        if ($ext === 'svg') {
            if (!in_array($mime, ['image/svg+xml', 'text/xml', 'application/xml', 'text/plain'], true)) {
                throw new UploadValidationException(sprintf('File extension ".%s" does not match detected content type "%s".', $ext, $mime), 'errors.extension_mime_mismatch', ['%ext%' => $ext, '%mime%' => $mime]);
            }

            return;
        }

        if ($mime === 'image/svg+xml') {
            throw new UploadValidationException(sprintf('SVG content cannot be uploaded with ".%s" extension.', $ext), 'errors.extension_mime_mismatch', ['%ext%' => $ext, '%mime%' => $mime]);
        }

        if (isset(self::BLOCKED_ACTIVE_MIME_MAP[$mime]) || str_ends_with($mime, '+xml')) {
            throw new UploadValidationException(sprintf('MIME type "%s" is denied by security policy.', $mime), 'errors.upload_mime_denied', ['%mime%' => $mime]);
        }

        $effectiveExt = $ext !== '' ? $ext : self::resolveLeadingDotExtension($filename);
        $this->assertExtensionNotActiveMime($effectiveExt);

        if ($mime === '' || $mime === 'application/octet-stream') {
            if ($mime === 'application/octet-stream' && isset(self::STRICT_BINARY_EXTENSION_MAP[$effectiveExt])) {
                throw new UploadValidationException(sprintf('File extension ".%s" does not match detected content type "%s".', $effectiveExt, $mime), 'errors.extension_mime_mismatch', ['%ext%' => $effectiveExt, '%mime%' => $mime]);
            }

            return;
        }

        if ($mime === 'text/plain') {
            if (isset(self::STRICT_BINARY_EXTENSION_MAP[$effectiveExt])) {
                throw new UploadValidationException(sprintf('File extension ".%s" does not match detected content type "%s".', $effectiveExt, $mime), 'errors.extension_mime_mismatch', ['%ext%' => $effectiveExt, '%mime%' => $mime]);
            }

            return;
        }

        $expectedExts = array_map('strtolower', MimeTypes::getDefault()->getExtensions($mime));
        if ($mime === 'application/zip') {
            $expectedExts = array_values(array_unique(array_merge($expectedExts, self::ZIP_CONTAINER_EXTENSIONS)));
        }

        if (isset(self::STRICT_BINARY_EXTENSION_MAP[$effectiveExt]) && ($expectedExts === [] || str_starts_with($mime, 'text/'))) {
            throw new UploadValidationException(sprintf('File extension ".%s" does not match detected content type "%s".', $effectiveExt, $mime), 'errors.extension_mime_mismatch', ['%ext%' => $effectiveExt, '%mime%' => $mime]);
        }

        if ($expectedExts !== [] && ($ext === '' || !in_array($ext, $expectedExts, true))) {
            throw new UploadValidationException(sprintf('File extension ".%s" does not match detected content type "%s".', $ext, $mime), 'errors.extension_mime_mismatch', ['%ext%' => $ext !== '' ? $ext : '(none)', '%mime%' => $mime]);
        }
    }

    /**
     * Allows OOXML/ODF/EPUB ZIP containers when `finfo` detects generic `application/zip`
     * while the extension's canonical MIME satisfies `upload_allow` (and neither is denied).
     */
    public function isZipContainerFallbackAllowed(string $filename, string $sniffedMime, ProfileConfig $profile): bool
    {
        if ($sniffedMime !== 'application/zip') {
            return false;
        }

        $ext = PathNormalizer::extensionUtf8($filename);
        if ($ext === '' || $ext === 'zip' || !in_array($ext, self::ZIP_CONTAINER_EXTENSIONS, true)) {
            return false;
        }

        if ($profile->uploadDeny !== [] && $this->matchesMimeList('application/zip', $profile->uploadDeny)) {
            return false;
        }

        foreach (MimeTypes::getDefault()->getMimeTypes($ext) as $mappedMime) {
            $cleanMapped = strtolower(trim(explode(';', $mappedMime, 2)[0]));
            if ($cleanMapped === '') {
                continue;
            }
            if ($profile->uploadDeny !== [] && $this->matchesMimeList($cleanMapped, $profile->uploadDeny)) {
                continue;
            }
            if ($this->matchesMimeList($cleanMapped, $profile->uploadAllow)) {
                return true;
            }
        }

        return false;
    }

    public static function resolveLeadingDotExtension(string $filename): string
    {
        $base = mb_strtolower(PathNormalizer::basenameUtf8($filename), 'UTF-8');
        if (!str_starts_with($base, '.')) {
            return '';
        }

        $dotExt = ltrim(substr($base, 1), '.');

        return ($dotExt !== '' && !str_contains($dotExt, '.')) ? $dotExt : '';
    }

    /**
     * Blocks `upload_deny` bypasses when libmagic or an HTTP client supplies a generic, empty, or
     * unmapped fallback MIME, or when a concrete sibling MIME matches an exact (non-wildcard) entry
     * in `upload_deny` for multi-MIME extensions.
     */
    public function assertNotDeniedByExtensionFallback(string $filename, string $normalizedMime, ProfileConfig $profile): void
    {
        if ($profile->uploadDeny === []) {
            return;
        }

        $ext = PathNormalizer::extensionUtf8($filename);
        if ($ext === '') {
            $ext = self::resolveLeadingDotExtension($filename);
        }
        if ($ext === '') {
            return;
        }

        $mapped = MimeTypes::getDefault()->getMimeTypes($ext);
        if ($mapped === []) {
            return;
        }

        $genericFallbacks = ['application/zip', 'application/octet-stream', 'text/plain', 'application/x-empty', 'inode/x-empty'];
        $cleanNormalized = strtolower(trim(explode(';', $normalizedMime, 2)[0]));
        $isGenericFallback = ($cleanNormalized === '' || in_array($cleanNormalized, $genericFallbacks, true) || MimeTypes::getDefault()->getExtensions($cleanNormalized) === [])
            && !($cleanNormalized === 'application/zip' && $ext === 'zip');

        $exactDenyPatterns = array_values(array_filter(
            $profile->uploadDeny,
            static fn (string $pattern): bool => !str_contains($pattern, '*'),
        ));
        if (!$isGenericFallback && $exactDenyPatterns === []) {
            return;
        }

        foreach ($mapped as $rawMapped) {
            $cleanMapped = strtolower(trim(explode(';', $rawMapped, 2)[0]));
            if ($cleanMapped === '') {
                continue;
            }
            if ($isGenericFallback) {
                if ($this->matchesMimeList($cleanMapped, $profile->uploadDeny)) {
                    throw new UploadValidationException(sprintf('MIME type "%s" is denied by upload_deny policy.', $cleanMapped), 'errors.upload_mime_denied', ['%mime%' => $cleanMapped]);
                }

                continue;
            }
            if ($this->matchesMimeList($cleanMapped, $exactDenyPatterns)) {
                throw new UploadValidationException(sprintf('MIME type "%s" is denied by upload_deny policy.', $cleanMapped), 'errors.upload_mime_denied', ['%mime%' => $cleanMapped]);
            }
        }
    }

    private function assertExtensionNotActiveMime(string $ext): void
    {
        if ($ext === '') {
            return;
        }

        foreach (MimeTypes::getDefault()->getMimeTypes($ext) as $mappedMime) {
            $cleanMapped = strtolower(trim(explode(';', $mappedMime, 2)[0]));
            if (isset(self::BLOCKED_ACTIVE_MIME_MAP[$cleanMapped]) || str_ends_with($cleanMapped, '+xml')) {
                throw new UploadValidationException(sprintf('MIME type "%s" is denied by security policy.', $cleanMapped), 'errors.upload_mime_denied', ['%mime%' => $cleanMapped]);
            }
        }
    }

    /**
     * Matches a MIME type against exact entries or `type/*` wildcards (case-insensitive).
     *
     * @param list<string> $patterns
     */
    public function matchesMimeList(string $mime, array $patterns): bool
    {
        $cleanMime = strtolower(trim(explode(';', $mime, 2)[0]));
        if ($cleanMime === '') {
            return false;
        }

        $parts = explode('/', $cleanMime, 2);
        $type = $parts[0];
        foreach ($patterns as $pattern) {
            $cleanPattern = strtolower(trim($pattern));
            if ($cleanPattern === '') {
                continue;
            }
            if ($cleanPattern === '*/*' || $cleanPattern === $cleanMime) {
                return true;
            }
            if (str_ends_with($cleanPattern, '/*')) {
                $patternType = substr($cleanPattern, 0, -2);
                if ($patternType !== '' && $patternType === $type) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Prevents renaming, moving, or deleting a parent folder that contains a nested trash directory
     * (e.g. `system` when `trash.directory` is configured as `system/trash`).
     */
    public function assertNotTrashAncestor(string $cleanPath, ProfileConfig $profile): void
    {
        if ($cleanPath === '') {
            return;
        }

        $trashDir = $this->resolveTrashDirectory($profile);
        if ($trashDir === '') {
            return;
        }

        $isAscii = UnicodeHelper::isPrintableAscii($cleanPath);
        $lowerPath = $isAscii ? strtolower($cleanPath) : str_replace("i\u{0307}", 'i', PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($cleanPath)));
        if (str_starts_with($trashDir, $lowerPath . '/')) {
            throw new InvalidPathException('Cannot modify or delete an ancestor folder of the trash directory.', 'errors.trash_access_forbidden');
        }

        $trashSkeleton = $this->resolveTrashSkeleton($trashDir);
        if ($trashSkeleton !== '') {
            $skeletonPath = $isAscii ? str_replace(' ', '', $lowerPath) : $this->buildTrashComparisonPath($cleanPath);
            if ($skeletonPath !== '' && str_starts_with($trashSkeleton, $skeletonPath . '/')) {
                throw new InvalidPathException('Cannot modify or delete an ancestor folder of the trash directory.', 'errors.trash_access_forbidden');
            }
        }
    }

    /**
     * Centralized check for whether a normalized relative path is hidden, inside trash,
     * or matches any exclude_patterns rule (case-insensitive trash + fail-closed regex).
     */
    public function isPathIgnored(string $cleanPath, ProfileConfig $profile): bool
    {
        if ($cleanPath === '') {
            return false;
        }

        $isAscii = UnicodeHelper::isPrintableAscii($cleanPath);
        if ($this->isPathInsideTrash($cleanPath, $profile, $isAscii)) {
            return true;
        }

        $knownSegmentAscii = $isAscii ? true : null;
        foreach (explode('/', $cleanPath) as $segment) {
            if ($segment === '') {
                continue;
            }
            if (!$this->isSegmentAccessible($segment, $profile, $knownSegmentAscii)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fast path used while walking subdirectories whose parent path was already validated.
     */
    public function isChildSegmentIgnored(string $cleanFullPath, string $leafSegment, ProfileConfig $profile): bool
    {
        if ($cleanFullPath === '' || $leafSegment === '') {
            return false;
        }

        if ($this->isPathInsideTrash($cleanFullPath, $profile, null)) {
            return true;
        }

        return $this->isLeafSegmentIgnored($leafSegment, $profile);
    }

    /**
     * Ultra-fast path for tree/directory consumers that have already verified `$parentPath` is accessible
     * and outside the trash directory, safely eliding redundant ancestor trash checks when depth allows.
     */
    public function isChildSegmentIgnoredWithVerifiedParent(
        string $cleanFullPath,
        string $parentPath,
        string $leafSegment,
        ProfileConfig $profile,
    ): bool {
        if ($cleanFullPath === '' || $leafSegment === '') {
            return false;
        }

        $policy = $this->compileProfilePolicy($profile);
        if ($policy['hasInvalidExclude']) {
            return true;
        }

        $canSkipTrash = $policy['trashDir'] === ''
            || (
                $parentPath !== ''
                && str_starts_with($cleanFullPath, $parentPath . '/')
                && substr_count($parentPath, '/') >= $policy['trashSlashes']
            );

        if (!$canSkipTrash && $this->isPathInsideTrash($cleanFullPath, $profile, null)) {
            return true;
        }

        return $this->isLeafSegmentIgnored($leafSegment, $profile);
    }

    public function hasInvalidExcludePattern(ProfileConfig $profile): bool
    {
        return $this->compileProfilePolicy($profile)['hasInvalidExclude'];
    }

    public function isLeafSegmentIgnored(string $leafSegment, ProfileConfig $profile): bool
    {
        if ($leafSegment === '') {
            return false;
        }

        $policy = $this->compileProfilePolicy($profile);
        if ($policy['hasInvalidExclude']) {
            return true;
        }

        if (UnicodeHelper::isPrintableAsciiNoSpace($leafSegment)) {
            if ($policy['ignoreDotFiles'] && $leafSegment[0] === '.') {
                return true;
            }

            return $this->matchesPolicyPatterns($policy, $leafSegment, null, true);
        }

        if (UnicodeHelper::isPrintableAscii($leafSegment)) {
            $skeletonSeg = str_replace(' ', '', $leafSegment);
            if (
                $policy['ignoreDotFiles']
                && ($leafSegment[0] === '.' || ($skeletonSeg !== '' && $skeletonSeg[0] === '.'))
            ) {
                return true;
            }

            return $this->matchesPolicyPatterns($policy, $leafSegment, $skeletonSeg !== $leafSegment ? $skeletonSeg : null, true);
        }

        if (UnicodeHelper::isSafePrecomposedUtf8($leafSegment)) {
            $hasSpace = str_contains($leafSegment, ' ');
            $skeletonSeg = $hasSpace ? str_replace(' ', '', $leafSegment) : $leafSegment;
            if (
                $policy['ignoreDotFiles']
                && ($leafSegment[0] === '.' || ($skeletonSeg !== '' && $skeletonSeg[0] === '.'))
            ) {
                return true;
            }

            return $this->matchesPolicyPatterns($policy, $leafSegment, $hasSpace && $skeletonSeg !== $leafSegment ? $skeletonSeg : null, false);
        }

        return $this->findSegmentViolation($leafSegment, $profile, false) !== null;
    }

    public function assertSafeDirectoryPath(string $cleanDir, ProfileConfig $profile): void
    {
        $this->assertAccessiblePath($cleanDir, $profile);
        if ($cleanDir === '') {
            return;
        }

        foreach (explode('/', $cleanDir) as $segment) {
            if ($segment === '') {
                continue;
            }
            $this->assertSafeFolderName($segment);
        }
    }

    public function assertAccessiblePath(string $cleanPath, ProfileConfig $profile): void
    {
        if ($cleanPath === '') {
            return;
        }

        $isAscii = UnicodeHelper::isPrintableAscii($cleanPath);
        // Case-insensitive + NFC-normalized + skeleton comparison anchored at volume root
        // (TrashManager always anchors trash at the volume root, so nested `projects/trash/` is legitimate).
        if ($this->isPathInsideTrash($cleanPath, $profile, $isAscii)) {
            throw new InvalidPathException('Direct access to the trash directory is forbidden.', 'errors.trash_access_forbidden');
        }

        $knownSegmentAscii = $isAscii ? true : null;
        foreach (explode('/', $cleanPath) as $segment) {
            if ($segment === '') {
                continue;
            }
            $this->assertSegmentAccessible($segment, $profile, $knownSegmentAscii);
        }
    }

    private function isPathInsideTrash(string $cleanPath, ProfileConfig $profile, ?bool $isAscii): bool
    {
        $trashDir = $this->resolveTrashDirectory($profile);
        if ($trashDir === '') {
            return false;
        }

        $trashSlashes = substr_count($trashDir, '/');
        $prefix = $this->extractLeadingSegments($cleanPath, $trashSlashes + 1);
        $prefixAscii = $isAscii === true ? true : UnicodeHelper::isPrintableAscii($prefix);

        $lowerPrefix = $prefixAscii ? strtolower($prefix) : str_replace("i\u{0307}", 'i', PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($prefix)));
        if ($lowerPrefix === $trashDir) {
            return true;
        }
        $trashSkeleton = $this->resolveTrashSkeleton($trashDir);
        if ($trashSkeleton !== $trashDir || !$prefixAscii || str_contains($lowerPrefix, ' ')) {
            if ($trashSkeleton !== '') {
                $skeletonPrefix = $prefixAscii
                    ? str_replace(' ', '', $lowerPrefix)
                    : $this->buildTrashComparisonPath($prefix, $trashSlashes + 1);
                if ($skeletonPrefix !== '' && $skeletonPrefix === $trashSkeleton) {
                    return true;
                }
            }
        }

        return false;
    }

    private function extractLeadingSegments(string $cleanPath, int $segmentCount): string
    {
        $offset = 0;
        for ($i = 0; $i < $segmentCount; ++$i) {
            $pos = strpos($cleanPath, '/', $offset);
            if ($pos === false) {
                return $cleanPath;
            }
            $offset = $pos + 1;
        }

        return substr($cleanPath, 0, $offset - 1);
    }

    private function assertSegmentAccessible(string $segment, ProfileConfig $profile, ?bool $knownAscii = null): void
    {
        $violation = $this->findSegmentViolation($segment, $profile, $knownAscii);
        if ($violation !== null) {
            throw new InvalidPathException($violation['message'], $violation['key']);
        }
    }

    private function isSegmentAccessible(string $segment, ProfileConfig $profile, ?bool $knownAscii = null): bool
    {
        return $this->findSegmentViolation($segment, $profile, $knownAscii) === null;
    }

    /**
     * @return array{message: string, key: string}|null
     */
    private function findSegmentViolation(string $segment, ProfileConfig $profile, ?bool $knownAscii = null): ?array
    {
        $isAscii = $knownAscii ?? UnicodeHelper::isPrintableAscii($segment);
        if ($isAscii) {
            $hasSpace = str_contains($segment, ' ');
            $skeletonSeg = $hasSpace ? str_replace(' ', '', $segment) : $segment;
            if (
                $profile->ignoreDotFiles
                && ($segment[0] === '.' || ($skeletonSeg !== '' && $skeletonSeg[0] === '.'))
            ) {
                return ['message' => 'Direct access to hidden dot-files or dot-folders is forbidden.', 'key' => 'errors.hidden_access_forbidden'];
            }
            if ($profile->excludePatterns !== [] && $this->matchesCompiledExcludePatterns($profile, $segment, $hasSpace && $skeletonSeg !== $segment ? $skeletonSeg : null)) {
                return ['message' => 'Access to excluded path is forbidden.', 'key' => 'errors.excluded_access_forbidden'];
            }

            return null;
        }

        if (!$profile->ignoreDotFiles && $profile->excludePatterns === []) {
            return null;
        }

        $nfkcSegment = UnicodeHelper::toNfkc($segment);
        $foldedSeg = UnicodeHelper::foldDotEquivalents($nfkcSegment);
        $skeletonSeg = UnicodeHelper::visibleSkeleton($foldedSeg);

        if (
            $profile->ignoreDotFiles
            && (
                str_starts_with($segment, '.')
                || str_starts_with($nfkcSegment, '.')
                || str_starts_with($foldedSeg, '.')
                || str_starts_with($skeletonSeg, '.')
            )
        ) {
            return ['message' => 'Direct access to hidden dot-files or dot-folders is forbidden.', 'key' => 'errors.hidden_access_forbidden'];
        }

        if ($profile->excludePatterns !== []) {
            $nfcSegment = $nfkcSegment === $segment ? $segment : UnicodeHelper::toNfc($segment);
            // Fail closed on raw, NFC, NFKC, and visible-skeleton forms so macOS NFD / HFS+ zero-width fillers cannot bypass exclude_patterns.
            $variants = array_unique([$segment, $nfcSegment, $nfkcSegment, $skeletonSeg]);
            foreach ($variants as $variant) {
                if ($this->matchesCompiledExcludePatterns($profile, $variant, null)) {
                    return ['message' => 'Access to excluded path is forbidden.', 'key' => 'errors.excluded_access_forbidden'];
                }
            }
        }

        return null;
    }

    private function matchesCompiledExcludePatterns(ProfileConfig $profile, string $candidate, ?string $skeletonCandidate): bool
    {
        $policy = $this->compileProfilePolicy($profile);

        return $this->matchesPolicyPatterns($policy, $candidate, $skeletonCandidate, UnicodeHelper::isPrintableAscii($candidate));
    }

    /**
     * @param array{trashDir: string, trashSlashes: int, ignoreDotFiles: bool, exactLower: array<string, true>, regexes: list<string>, hasInvalidExclude: bool} $policy
     */
    private function matchesPolicyPatterns(array $policy, string $candidate, ?string $skeletonCandidate, bool $isAsciiCandidate): bool
    {
        if ($policy['hasInvalidExclude']) {
            return true;
        }

        $exactLower = $policy['exactLower'];
        if ($exactLower !== [] && $isAsciiCandidate) {
            if (isset($exactLower[strtolower($candidate)])) {
                return true;
            }
            if ($skeletonCandidate !== null && isset($exactLower[strtolower($skeletonCandidate)])) {
                return true;
            }
        }

        foreach ($policy['regexes'] as $pattern) {
            if (preg_match($pattern, $candidate) !== 0) {
                return true;
            }
            if ($skeletonCandidate !== null && preg_match($pattern, $skeletonCandidate) !== 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{trashDir: string, trashSlashes: int, ignoreDotFiles: bool, exactLower: array<string, true>, regexes: list<string>, hasInvalidExclude: bool}
     */
    private function compileProfilePolicy(ProfileConfig $profile): array
    {
        if (isset($this->compiledPolicyCache[$profile])) {
            return $this->compiledPolicyCache[$profile];
        }

        $exactLower = [];
        $regexes = [];
        $hasInvalidExclude = false;

        foreach ($profile->excludePatterns as $pattern) {
            if (preg_match('/^\/\^((?:[a-zA-Z0-9_-]|\\\\\.)+)\$\/i$/', $pattern, $m) === 1) {
                $literal = str_replace('\\.', '.', $m[1]);
                $exactLower[strtolower($literal)] = true;
                continue;
            }
            if (@preg_match($pattern, '') === false) {
                $hasInvalidExclude = true;
                break;
            }
            $regexes[] = $pattern;
        }

        $trashDir = $this->resolveTrashDirectory($profile);

        return $this->compiledPolicyCache[$profile] = [
            'trashDir' => $trashDir,
            'trashSlashes' => $trashDir !== '' ? substr_count($trashDir, '/') : 0,
            'ignoreDotFiles' => $profile->ignoreDotFiles,
            'exactLower' => $exactLower,
            'regexes' => $regexes,
            'hasInvalidExclude' => $hasInvalidExclude,
        ];
    }

    /**
     * Linear-time, ReDoS-safe check for whether a local file begins with an SVG root element
     * (including namespaced <prefix:svg>) after optional BOM, whitespace, XML PIs, DOCTYPE, and comments.
     */
    public static function looksLikeSvgDocument(string $localTempPath): bool
    {
        if (!is_file($localTempPath)) {
            return false;
        }
        $head = @file_get_contents($localTempPath, false, null, 0, 262_144);
        if (!is_string($head) || $head === '') {
            return false;
        }

        return self::looksLikeSvgBuffer($head, $localTempPath);
    }

    /**
     * Linear-time, ReDoS-safe check for whether an in-memory buffer begins with an SVG root element
     * (including namespaced <prefix:svg> or Unicode XML namespace prefixes) after optional BOM,
     * whitespace, XML PIs, DOCTYPE, and comments.
     */
    public static function looksLikeSvgBuffer(string $head, ?string $localTempPath = null): bool
    {
        if ($head === '') {
            return false;
        }

        $bomOffset = 0;
        if (str_starts_with($head, "\xEF\xBB\xBF")) {
            $head = substr($head, 3);
            $bomOffset = 3;
        }

        $offset = 0;
        $len = strlen($head);
        while ($offset < $len) {
            $offset += strspn($head, " \t\r\n\f", $offset);
            if ($offset >= $len) {
                return $len >= 262_141;
            }
            if (substr_compare($head, '<!--', $offset, 4) === 0) {
                $end = strpos($head, '-->', $offset + 4);
                if ($end === false) {
                    return $len >= 262_141;
                }
                $offset = $end + 3;
                continue;
            }
            if (substr_compare($head, '<?', $offset, 2) === 0) {
                $end = strpos($head, '?>', $offset + 2);
                if ($end === false) {
                    return $len >= 262_141;
                }
                $offset = $end + 2;
                continue;
            }
            if (substr_compare($head, '<!DOCTYPE', $offset, 9, true) === 0) {
                $doctypeEnd = self::findDoctypeEndOffset($head, $offset + 9, $len);
                if ($doctypeEnd === null) {
                    return true;
                }
                $offset = $doctypeEnd;
                continue;
            }
            if ($len >= 262_141 && ($len - $offset) < 9 && $head[$offset] === '<') {
                return true;
            }
            break;
        }

        $tail = substr($head, $offset, 4096);
        if ($len >= 262_141 && ($len - $offset) < 4096 && str_starts_with($tail, '<')) {
            if ($localTempPath === null) {
                return true;
            }
            $extended = @file_get_contents($localTempPath, false, null, $bomOffset + $offset, 4096);
            if (!is_string($extended) || $extended === '') {
                return true;
            }
            $tail = $extended;
        }

        if (strlen($tail) >= 4096 && $tail[0] === '<' && preg_match('/[\s>\/]/', $tail) !== 1) {
            return true;
        }

        $match = @preg_match('/^<(?:[\p{L}_][\p{L}\p{N}._-]*:)?svg(?:\s|>|\/)/iu', $tail);
        if ($match === 1) {
            return true;
        }
        if ($match === false) {
            $scrubbedTail = mb_scrub($tail, 'UTF-8');

            return preg_match('/^<(?:[\p{L}_][\p{L}\p{N}._-]*:)?svg(?:\s|>|\/)/iu', $scrubbedTail) === 1;
        }

        return false;
    }

    /**
     * Scans past a `<!DOCTYPE ...>` declaration including bracketed internal DTD subsets `[...]`
     * and quoted public/system identifiers so `>` inside `[<!ELEMENT ...>]` cannot terminate early.
     */
    private static function findDoctypeEndOffset(string $head, int $pos, int $len): ?int
    {
        $bracketDepth = 0;
        $quote = '';
        for ($i = $pos; $i < $len; ++$i) {
            $ch = $head[$i];
            if ($quote !== '') {
                if ($ch === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($bracketDepth > 0 && substr_compare($head, '<!--', $i, 4) === 0) {
                $commentEnd = strpos($head, '-->', $i + 4);
                if ($commentEnd === false) {
                    return null;
                }
                $i = $commentEnd + 2;
                continue;
            }
            if ($bracketDepth > 0 && substr_compare($head, '<?', $i, 2) === 0) {
                $piEnd = strpos($head, '?>', $i + 2);
                if ($piEnd === false) {
                    return null;
                }
                $i = $piEnd + 1;
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                continue;
            }
            if ($ch === '[') {
                ++$bracketDepth;
                continue;
            }
            if ($ch === ']' && $bracketDepth > 0) {
                --$bracketDepth;
                continue;
            }
            if ($ch === '>' && $bracketDepth === 0) {
                return $i + 1;
            }
        }

        return null;
    }

    private function resolveTrashDirectory(ProfileConfig $profile): string
    {
        $rawTrash = is_string($profile->trash['directory'] ?? null) ? $profile->trash['directory'] : '.trash';
        if (isset($this->trashDirCache[$rawTrash])) {
            return $this->trashDirCache[$rawTrash];
        }

        $normalized = trim(str_replace('\\', '/', UnicodeHelper::trimSpaces($rawTrash)), '/');
        if ($normalized === '') {
            $resolved = '.trash';
        } else {
            $segments = [];
            $hasParentTraversal = false;
            foreach (explode('/', $normalized) as $seg) {
                $trimmedSeg = UnicodeHelper::trimSpaces($seg);
                if ($trimmedSeg === '..') {
                    $hasParentTraversal = true;
                    break;
                }
                if ($trimmedSeg !== '' && $trimmedSeg !== '.') {
                    $segments[] = $trimmedSeg;
                }
            }
            $joined = $hasParentTraversal ? '' : implode('/', $segments);
            if ($joined === '') {
                $resolved = '.trash';
            } else {
                $resolved = UnicodeHelper::isPrintableAscii($joined)
                    ? strtolower($joined)
                    : str_replace("i\u{0307}", 'i', PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($joined)));
            }
        }

        if (count($this->trashDirCache) >= 256) {
            $this->trashDirCache = array_slice($this->trashDirCache, -128, null, true);
        }

        return $this->trashDirCache[$rawTrash] = $resolved;
    }

    private function resolveTrashSkeleton(string $trashDir): string
    {
        if (isset($this->trashSkeletonCache[$trashDir])) {
            return $this->trashSkeletonCache[$trashDir];
        }

        $skeleton = $this->buildTrashComparisonPath($trashDir);
        if (count($this->trashSkeletonCache) >= 256) {
            $this->trashSkeletonCache = array_slice($this->trashSkeletonCache, -128, null, true);
        }

        return $this->trashSkeletonCache[$trashDir] = $skeleton;
    }

    private function assertNoUnsafeOsChars(string $rawBase, bool $strictOsChars): void
    {
        if (str_contains($rawBase, '::') || preg_match('/:\$[A-Z]+/i', $rawBase) === 1) {
            throw new UploadValidationException('Filename is invalid.', 'errors.invalid_filename');
        }

        if ($strictOsChars && (preg_match('/[:<>"|?*]/', $rawBase) === 1 || preg_match('/[:<>"|?*]/', UnicodeHelper::toNfkc($rawBase)) === 1)) {
            throw new UploadValidationException('Filename is invalid.', 'errors.invalid_filename');
        }
    }

    private function buildTrashComparisonPath(string $cleanPath, ?int $maxSegments = null): string
    {
        $parts = [];
        foreach (explode('/', $cleanPath) as $segment) {
            if ($segment === '') {
                continue;
            }
            $folded = UnicodeHelper::foldDotEquivalents(UnicodeHelper::visibleSkeleton(UnicodeHelper::toNfkc($segment)));
            $parts[] = str_replace("i\u{0307}", 'i', PathNormalizer::foldCaseInsensitivePath($folded));
            if ($maxSegments !== null && count($parts) >= $maxSegments) {
                break;
            }
        }

        return implode('/', $parts);
    }
}
