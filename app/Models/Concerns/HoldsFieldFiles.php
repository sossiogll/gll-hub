<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Packages\PackageRegistry;
use Gll\Hub\Contracts\Content\FieldType;
use Spatie\MediaLibrary\InteractsWithMedia;

/** One media collection per Media field of the type that lives here: with the content, or with one of its languages. */
trait HoldsFieldFiles
{
    use InteractsWithMedia;

    protected function addFieldCollections(bool $translatable): void
    {
        // The media library also asks a blank model for its collections.
        $type = $this->type === null ? null : app(PackageRegistry::class)->contentType($this->type);
        foreach ($type?->fields ?? [] as $field) {
            if ($field->type === FieldType::Media && $field->translatable === $translatable) {
                $collection = $this->addMediaCollection($field->key);
                if (! $field->multiple) {
                    $collection->singleFile();
                }
            }
        }
    }
}
