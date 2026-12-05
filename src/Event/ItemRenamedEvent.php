<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Event;

use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;

final class ItemRenamedEvent extends AbstractFileManagerEvent
{
    /**
     * @param list<string> $childPaths
     */
    public function __construct(
        ProfileConfig $profile,
        VolumeConfig $volume,
        public readonly string $oldPath,
        public readonly string $oldCanonicalPath,
        public readonly string $newPath,
        public readonly string $newCanonicalPath,
        public readonly bool $isFolder,
        public readonly array $childPaths = [],
        public readonly bool $childPathsScanned = false,
    ) {
        parent::__construct($profile, $volume, $oldPath, $oldCanonicalPath);
    }
}
