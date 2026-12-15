<?php

declare(strict_types=1);

namespace Sigmie\Mappings\Types;

use Sigmie\Helpers\ImageHelper;

class Image extends Text
{
    public function configure(): void
    {
        // Images are stored as text (HTTP(S) URL or base64)
        $this->unstructuredText();
    }

    /**
     * Override to identify this as an image field for DocumentProcessor
     */
    public function embeddingsType(): string
    {
        return 'image';
    }

    /**
     * Validation for image fields
     */
    public function validate(string $key, mixed $value): array
    {
        // Handle multiple images (array)
        if (is_array($value) && array_is_list($value)) {
            foreach ($value as $imageSource) {
                if (! is_string($imageSource)) {
                    return [false, sprintf('The field %s contains a non-string value in the array', $key)];
                }

                if ($this->isSemantic() && ! $this->isValidImageSource($imageSource)) {
                    return [false, sprintf('The field %s contains an invalid image source: %s. Must be an HTTP(S) URL or base64 string.', $key, $imageSource)];
                }
            }

            return [true, ''];
        }

        if (! is_string($value)) {
            return [false, sprintf('The field %s mapped as image must be a string (HTTP(S) URL or base64)', $key)];
        }

        // Validate it's a valid image source when semantic is enabled
        if ($this->isSemantic() && ! $this->isValidImageSource($value)) {
            return [false, sprintf('The field %s contains an invalid image source: %s. Must be an HTTP(S) URL or base64 string.', $key, $value)];
        }

        return [true, ''];
    }

    /**
     * Check if a string is a valid image source (HTTP(S) URL or base64 image).
     */
    protected function isValidImageSource(string $value): bool
    {
        if (ImageHelper::isUrl($value)) {
            return true;
        }

        return ImageHelper::isBase64($value);
    }

    /**
     * No text-based queries for image fields (unless they have semantic embeddings)
     */
    public function queries(array|string $queryString): array
    {
        // Image fields don't support text queries unless they have semantic embeddings
        return [];
    }
}
