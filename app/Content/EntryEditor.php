<?php

declare(strict_types=1);

namespace App\Content;

use App\Content\Reading\Languages;
use App\Content\Rules\EntryValidator;
use App\Content\Rules\Placement;
use App\Content\Rules\Slug;
use App\Models\Entry;
use App\Models\EntryVersion;
use App\Packages\PackageRegistry;
use Gll\Hub\Contracts\Content\ContentTypeDefinition;
use Gll\Hub\Contracts\Content\FieldType;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * The one way a person writes a content: a new one by hand, or changes to one of its versions and to what they share.
 *
 * What the person may change follows who owns it. What is hand-written is theirs entirely. Of a version from a source
 * they own the curated values, and the language, which a source can get wrong: the title, the body and every other
 * field belong to the source, so here they are not written whatever the caller sends.
 */
final class EntryEditor
{
    public function __construct(
        private readonly PackageRegistry $registry,
        private readonly SlugAllocator $slugs,
        private readonly ReferenceStore $references,
        private readonly OriginalVersion $originals,
        private readonly Languages $languages,
    ) {
    }

    /** @throws InvalidEntry */
    public function create(string $type, EntryInput $input, ?int $authorId): EntryVersion
    {
        $definition = $this->definition($type);
        $this->check($definition, $input, null);

        return $this->slugs->claim(
            $definition->key,
            $input->language,
            Slug::from($input->slug ?? $input->title),
            fn (string $slug): EntryVersion => DB::transaction(function () use ($definition, $input, $authorId, $slug): EntryVersion {
                $entry = new Entry(['type' => $definition->key, 'author_id' => $authorId]);
                $this->saveHeader($entry, $definition, $input, true);

                return $this->saveVersion(
                    new EntryVersion(['entry_id' => $entry->id, 'type' => $definition->key, 'is_original' => true, 'published' => true]),
                    $definition,
                    $input,
                    $slug,
                );
            }),
        );
    }

    /** @throws InvalidEntry */
    public function update(EntryVersion $version, EntryInput $input): EntryVersion
    {
        $definition = $this->definition($version->type);
        $this->check($definition, $input, $version);

        $write = fn (string $slug): EntryVersion => DB::transaction(function () use ($version, $definition, $input, $slug): EntryVersion {
            // Whoever writes this content waits here, so the languages read next are the ones there will be.
            $entry = Entry::withTrashed()->lockForUpdate()->findOrFail($version->entry_id);
            if ($entry->versions()->where('language', $input->language)->whereKeyNot($version->id)->exists()) {
                throw new InvalidEntry(["language \"{$input->language}\" already has a version of this content"]);
            }

            $this->saveHeader($entry, $definition, $input, $entry->isHandWritten());
            $this->saveVersion($version, $definition, $input, $slug);
            $this->originals->settle($entry->id);

            return $version->refresh();
        });

        // A URL is chosen once: it moves only when the person says so, or when the new language already has it.
        $slug = $input->slug === null || ! $version->isHandWritten() ? $version->slug : Slug::from($input->slug);

        return $slug === $version->slug && $input->language === $version->language
            ? $write($slug)
            : $this->slugs->claim($version->type, $input->language, $slug, $write);
    }

    private function definition(string $type): ContentTypeDefinition
    {
        return $this->registry->contentType($type) ?? throw new InvalidEntry(["content type \"{$type}\" is not installed"]);
    }

    /** @param EntryVersion|null $version null = a content that does not exist yet */
    private function check(ContentTypeDefinition $type, EntryInput $input, ?EntryVersion $version): void
    {
        $languages = $this->languages->available();
        if ($version === null || $version->isHandWritten()) {
            // What a source gives to the whole content is not the person's to write, nor to forget.
            $fields = $version === null || $version->entry->isHandWritten()
                ? $input->fields
                : Placement::translatable($type, $input->fields) + $version->entry->fields;
            $violations = [...EntryValidator::handWritten($type, $input->title, $fields, $input->curated), ...EntryValidator::columns($input->title, $input->language, $languages)];
            $references = $fields + $input->curated;
        } else {
            $violations = [...EntryValidator::curated($type, $input->curated), ...EntryValidator::language($input->language, $languages)];
            $references = $input->curated;
        }
        array_push($violations, ...$this->referenceViolations($type, $references, $version?->entry_id));

        if ($violations !== []) {
            throw new InvalidEntry($violations);
        }
    }

    /**
     * FieldRules only knows a reference is an id; whether an entry has that id, and is of a type the field allows,
     * needs the store.
     *
     * @param array<string, mixed> $values
     * @return list<string>
     */
    private function referenceViolations(ContentTypeDefinition $type, array $values, ?int $self): array
    {
        $violations = [];
        foreach ($type->fields as $field) {
            if ($field->type !== FieldType::Reference) {
                continue;
            }
            $ids = array_values(array_filter(Arr::wrap($values[$field->key] ?? null), 'is_int'));
            if ($ids === []) {
                continue;
            }

            $types = Entry::whereIn('id', $ids)->pluck('type', 'id');
            foreach ($ids as $id) {
                if ($id === $self) {
                    $violations[] = "field \"{$field->key}\" cannot point at the entry itself";
                } elseif (! $types->has($id)) {
                    $violations[] = "field \"{$field->key}\" points at entry {$id}, which does not exist";
                } elseif ($field->references !== [] && ! in_array($types[$id], $field->references, true)) {
                    $violations[] = "field \"{$field->key}\" points at entry {$id}, a {$types[$id]}, but only " . implode(', ', $field->references) . ' can be linked';
                }
            }
        }

        return $violations;
    }

    private function saveHeader(Entry $entry, ContentTypeDefinition $type, EntryInput $input, bool $handWritten): void
    {
        $columns = ['curated' => $this->values($type, $entry->curated, $input->curated, true, false)];
        if ($handWritten) {
            $columns += [
                'published_at' => $input->publishedAt?->copy()->utc(),
                'fields' => $this->values($type, $entry->fields, $input->fields, false, false),
            ];
        }
        $entry->forceFill($columns)->save();
        $this->link($entry, $type, $input, $handWritten);
    }

    private function saveVersion(EntryVersion $version, ContentTypeDefinition $type, EntryInput $input, string $slug): EntryVersion
    {
        $handWritten = $version->isHandWritten();
        $columns = [
            'slug' => $slug,
            'language' => $input->language,
            'curated' => $this->values($type, $version->curated, $input->curated, true, true),
            // From here on a sync leaves the language alone.
            'language_corrected' => $version->language_corrected || (! $handWritten && $input->language !== $version->language),
        ];
        if ($handWritten) {
            $columns += [
                'title' => $input->title,
                'summary' => $input->summary,
                'body' => $input->body,
                'fields' => $this->values($type, $version->fields, $input->fields, false, true),
            ];
        }
        $version->forceFill($columns);
        // Readers see one date for the version and what it shares with the others.
        $version->updateTimestamps();
        $version->save();

        return $version;
    }

    /**
     * What one of the JSON columns holds after a save: the values of the fields the person edits, over whatever
     * the column held for keys that are not declared there (a field a package dropped keeps its value).
     * References and images are not values, they live in their own tables.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $new
     * @return array<string, mixed>
     */
    private function values(ContentTypeDefinition $type, array $stored, array $new, bool $curated, bool $translatable): array
    {
        $declared = [];
        foreach ($type->fields as $field) {
            if ($field->curated === $curated && $field->translatable === $translatable && $field->type !== FieldType::Reference && $field->type !== FieldType::Media) {
                $declared[$field->key] = true;
            }
        }

        return array_diff_key($stored, $declared) + array_intersect_key($new, $declared);
    }

    private function link(Entry $entry, ContentTypeDefinition $type, EntryInput $input, bool $handWritten): void
    {
        foreach ($type->fields as $field) {
            // A source owns its references; the person's only to the extent they curate the field.
            if ($field->type !== FieldType::Reference || (! $handWritten && ! $field->curated)) {
                continue;
            }
            $given = ($field->curated ? $input->curated : $input->fields)[$field->key] ?? null;

            $this->references->link($entry->id, $field->key, array_values(array_filter(Arr::wrap($given), 'is_int')));
        }
    }
}
