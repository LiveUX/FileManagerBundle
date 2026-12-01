<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\AI;

use LiveUX\FileManagerBundle\Metadata\FolderMetadata;

/**
 * Immutable DTO representing AI-generated editorial metadata for a file asset.
 */
final readonly class AssetEnrichmentResult
{
    public ?string $alt;
    public ?string $title;
    public ?string $caption;

    /** @var list<string> */
    public array $tags;

    /**
     * @param list<string> $tags
     */
    public function __construct(
        ?string $alt = null,
        ?string $title = null,
        ?string $caption = null,
        array $tags = [],
        public ?string $provider = null,
        public ?string $model = null,
    ) {
        $this->alt = self::sanitizeText($alt, 255);
        $this->title = self::sanitizeText($title, 255);
        $this->caption = self::sanitizeText($caption, 1000);
        $this->tags = FolderMetadata::sanitizeTags($tags);
    }

    public function isEmpty(): bool
    {
        return $this->alt === null
            && $this->title === null
            && $this->caption === null
            && $this->tags === [];
    }

    /**
     * @return array{alt: ?string, title: ?string, caption: ?string, tags: list<string>, provider: ?string, model: ?string}
     */
    public function toArray(): array
    {
        return [
            'alt' => $this->alt,
            'title' => $this->title,
            'caption' => $this->caption,
            'tags' => $this->tags,
            'provider' => $this->provider,
            'model' => $this->model,
        ];
    }

    private static function sanitizeText(?string $value, int $maxLen): ?string
    {
        return FolderMetadata::sanitizeText($value, $maxLen);
    }
}
