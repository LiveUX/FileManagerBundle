<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Event;

use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;

final class ItemClonedEvent extends AbstractFileManagerEvent
{
    /**
     * @param list<string> $childPaths
     */
    public function __construct(
        ProfileConfig $profile,
        VolumeConfig $volume,
        public readonly string $sourcePath,
        public readonly string $sourceCanonicalPath,
        public readonly string $clonedPath,
        public readonly string $clonedCanonicalPath,
        public readonly bool $isFolder,
        public readonly array $childPaths = [],
        public readonly bool $childPathsScanned = false,
    ) {
        parent::__construct($profile, $volume, $sourcePath, $sourceCanonicalPath);
    }
}
