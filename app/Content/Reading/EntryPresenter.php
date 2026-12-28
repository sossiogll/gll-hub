<?php

declare(strict_types=1);

namespace App\Content\Reading;

use App\Models\Entry;
use App\Models\EntryVersion;
use Closure;
use Gll\Hub\Contracts\Content\ContentTypeDefinition;
use Gll\Hub\Contracts\Content\Field;
use Gll\Hub\Contracts\Content\FieldType;
use Gll\Hub\Contracts\Source\BodyFormat;
use Illuminate\Database\Eloquent\Collection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Contents as the API serves them, each in one language. What a translation leaves empty is the original's, unless that
 * is a draft. What several contents need is read once for the whole page.
 */
final class EntryPresenter
{
    public function __construct(private readonly ReferenceReader $references)
    {
    }

    /**
     * @param Collection<int, EntryVersion> $versions one per content
     * @param list<string>|null $only the fields to serve; null = all of them
     * @return list<array<string, mixed>>
     */
    public function present(Collection $versions, ContentTypeDefinition $type, string $language, bool $full, ?array $only): array
    {
        $versions->load(['media', 'entry.media', 'entry.originalVersion.media']);
        $entryIds = $versions->pluck('entry_id')->all();
        $translations = $this->translations($entryIds);
        $references = $this->references->of($entryIds, $language);

        return $versions->map(fn (EntryVersion $version): array => [
            'type' => $version->type,
            'slug' => $version->slug,
            'title' => $version->title,
            'summary' => self::orOriginal($version, static fn (EntryVersion $v): ?string => $v->summary),
            'language' => $version->language,
            'requested_language' => $language,
            'translation_key' => (string) $version->entry_id,
            'translations' => $translations[$version->entry_id],
            'canonical_url' => $version->canonical_url,
            'published_at' => FieldValue::time($version->entry->published_at),
            'updated_at' => FieldValue::time($version->source_updated_at ?? $version->updated_at),
            'fields' => (object) $this->fields($version, $type, $references[$version->entry_id] ?? [], $full, $only),
            ...($full ? $this->body($version) + ['original_revision' => $this->revision($version->entry->originalVersion)] : []),
        ])->values()->all();
    }

    /**
     * @param list<int> $entryIds
     * @return array<int, list<array{language: string, slug: string}>> the languages a reader can ask for, by content
     */
    private function translations(array $entryIds): array
    {
        $translations = [];
        foreach (EntryVersion::visible()->whereIn('entry_versions.entry_id', $entryIds)->orderBy('entry_versions.language')->get(['entry_versions.entry_id', 'entry_versions.language', 'entry_versions.slug']) as $version) {
            $translations[$version->entry_id][] = ['language' => $version->language, 'slug' => $version->slug];
        }

        return $translations;
    }

    /**
     * @param array<string, list<array<string, string>>> $references
     * @param list<string>|null $only
     * @return array<string, mixed>
     */
    private function fields(EntryVersion $version, ContentTypeDefinition $type, array $references, bool $full, ?array $only): array
    {
        $copies = $this->copies($version);
        $values = [];

        foreach ($type->fields as $field) {
            if ($only !== null && ! in_array($field->key, $only, true)) {
                continue;
            }

            $read = fn (Entry|EntryVersion $holder): mixed => match ($field->type) {
                FieldType::Media => $this->media($holder, $field),
                FieldType::Reference => $field->multiple ? ($references[$field->key] ?? []) : ($references[$field->key][0] ?? null),
                default => FieldValue::shape($field, ($field->curated ? $holder->curated : $holder->fields)[$field->key] ?? null, $full, $copies),
            };
            $value = $field->translatable ? self::orOriginal($version, $read) : $read($version->entry);

            $hasEmptyForm = $field->type === FieldType::Media || $field->type === FieldType::Reference;
            if ($value !== null || $hasEmptyForm) {
                $values[$field->key] = $value;
            }
        }

        return $values;
    }

    /** What a translation made now says it was made from. A draft is not a reader's to know. */
    private function revision(?EntryVersion $original): ?string
    {
        return $original?->published ? $original->text_hash : null;
    }

    /** @return array<string, mixed> */
    private function body(EntryVersion $version): array
    {
        [$body, $format] = self::orOriginal($version, static fn (EntryVersion $v): ?array => blank($v->body) ? null : [$v->body, $v->body_format]) ?? [null, $version->body_format];

        return [
            'body' => $body === null ? null : strtr($body, $this->copies($version)),
            'body_format' => ($format ?? BodyFormat::Markdown)->value,
        ];
    }

    /**
     * @template T
     * @param Closure(EntryVersion): T $read
     * @return T
     */
    private static function orOriginal(EntryVersion $version, Closure $read): mixed
    {
        $value = $read($version);
        $original = $version->is_original ? null : $version->entry->originalVersion;

        return ($value === null || $value === '' || $value === []) && $original?->published ? $read($original) : $value;
    }

    /** @return array<string, mixed>|list<array<string, mixed>>|null one file or none, or a list when the field holds several */
    private function media(Entry|EntryVersion $holder, Field $field): ?array
    {
        $files = $holder->media
            ->where('collection_name', $field->key)
            ->sortBy('order_column')
            ->map(self::file(...))
            ->values()
            ->all();

        return $field->multiple ? $files : ($files[0] ?? null);
    }

    /** @return array<string, mixed> */
    private static function file(Media $file): array
    {
        return [
            'url' => $file->getFullUrl(),
            'alt' => $file->getCustomProperty('alt') ?: null,
            'width' => $file->getCustomProperty('width'),
            'height' => $file->getCustomProperty('height'),
            'mime' => $file->mime_type ?: 'application/octet-stream',
        ];
    }

    /**
     * Text points at the source's URL until its copy is imported, then at the copy. The copy of an image may be with
     * the version, with the content, or with the original, whose text a translation may take its images from.
     *
     * @return array<string, string>
     */
    private function copies(EntryVersion $version): array
    {
        $copies = [];
        foreach ([$version, $version->entry, $version->entry->originalVersion] as $holder) {
            foreach ($holder->media as $file) {
                $source = $file->getCustomProperty('source_url');
                if (is_string($source) && $source !== '') {
                    $copies[$source] ??= $file->getFullUrl();
                }
            }
        }

        return $copies;
    }
}
