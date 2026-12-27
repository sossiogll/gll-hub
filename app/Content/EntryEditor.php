<?php

declare(strict_types=1);

namespace App\Content;

use App\Content\Reading\Languages;
use App\Content\Rules\EntryValidator;
use App\Content\Rules\Placement;
use App\Content\Rules\Slug;
use App\Models\Draft;
use App\Models\Entry;
use App\Models\EntryVersion;
use App\Packages\PackageRegistry;
use Closure;
use Gll\Hub\Contracts\Content\ContentTypeDefinition;
use Gll\Hub\Contracts\Content\Field;
use Gll\Hub\Contracts\Content\FieldType;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * The one way a content is written by hand: a new one, a translation, or changes to one of its versions and to what
 * they share. A program writes through here too, but only a draft that is still its own (see Draft).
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

    /**
     * @param Draft|null $draft what a program is writing; null = a person writes
     * @throws InvalidEntry
     */
    public function create(string $type, EntryInput $input, ?int $authorId, ?Draft $draft = null): EntryVersion
    {
        $definition = $this->definition($type);
        $this->check($definition, $input, null, true);

        return $this->slugs->claim(
            $definition->key,
            $input->language,
            Slug::from($input->slug ?? $input->title),
            fn (string $slug): EntryVersion => DB::transaction(function () use ($definition, $input, $authorId, $draft, $slug): EntryVersion {
                $entry = new Entry(['type' => $definition->key, 'author_id' => $authorId]);
                $this->saveHeader($entry, $definition, $input, true);

                $version = $this->saveVersion(
                    new EntryVersion(['entry_id' => $entry->id, 'type' => $definition->key, 'is_original' => true, 'published' => true]),
                    $definition,
                    $input,
                    $slug,
                );
                $draft?->fill(['entry_version_id' => $version->id])->save();

                return $version;
            }),
        );
    }

    /**
     * Where a translation into a language the content lacks is written: the one a person put in the bin, else an empty
     * one. Nothing is stored until translate().
     */
    public function draft(Entry $entry, string $language): EntryVersion
    {
        return $entry->versions()->onlyTrashed()->whereNull('source_instance_id')->where('language', $language)->latest('deleted_at')->first()
            ?? new EntryVersion(['entry_id' => $entry->id, 'type' => $entry->type, 'language' => $language]);
    }

    /**
     * @param EntryVersion $draft from draft()
     * @param string $original the hash of the original's text the person had before them
     * @throws InvalidEntry
     */
    public function translate(EntryVersion $draft, EntryInput $input, string $original): EntryVersion
    {
        return $this->update($draft->forceFill(['translated_from' => $original, 'deleted_at' => null]), $input);
    }

    /**
     * The person has read the original again and the translation, changed or not, still says the same.
     *
     * @param string $original the hash of the original's text the person had before them
     * @throws InvalidEntry
     */
    public function confirm(EntryVersion $translation, string $original): void
    {
        $this->refuseUnlessTranslation($translation);
        $this->alone($translation, static fn (): bool => $translation->forceFill(['translated_from' => $original])->save());
    }

    /**
     * Puts a translation in the bin. From then on a source that has the language may give its own.
     *
     * @throws InvalidEntry
     */
    public function discard(EntryVersion $translation): void
    {
        $this->refuseUnlessTranslation($translation);
        $this->alone($translation, static fn (): ?bool => $translation->delete());
    }

    /**
     * @param Draft|null $draft what a program is writing; null = a person writes, and what a program wrote becomes theirs
     * @throws InvalidEntry
     * @throws DraftRefused
     */
    public function update(EntryVersion $version, EntryInput $input, ?Draft $draft = null): EntryVersion
    {
        $definition = $this->definition($version->type);
        // A program that translates writes a language, not what the whole content shares.
        $shared = $draft === null || $version->is_original;
        $this->check($definition, $input, $version, $shared);

        $write = fn (string $slug): EntryVersion => $this->alone($version, function (Entry $entry) use ($version, $definition, $input, $draft, $shared, $slug): EntryVersion {
            $this->refuseTakenLanguage($entry, $version, $input->language, $draft);
            if ($shared) {
                $this->saveHeader($entry, $definition, $input, $entry->isHandWritten());
            }
            $this->saveVersion($version, $definition, $input, $slug);
            $draft?->fill(['entry_version_id' => $version->id])->touch();
            $this->originals->settle($entry->id);

            return $version->refresh();
        }, $draft);

        // A URL is chosen once: it moves only when the person says so, or when the new language already has it.
        $slug = $input->slug === null || ! $version->isHandWritten() ? $version->slug ?? Slug::from($input->title) : Slug::from($input->slug);

        return $slug === $version->slug && $input->language === $version->language
            ? $write($slug)
            : $this->slugs->claim($version->type, $input->language, $slug, $write);
    }

    /**
     * Whoever writes this content waits here, a sync included, so what is read next is what there will be.
     *
     * @template T
     * @param Closure(Entry): T $write
     * @return T
     * @throws InvalidEntry when the version went to the bin, or came back from it, while the person had it open
     * @throws DraftRefused when a person got to the program's draft first
     */
    private function alone(EntryVersion $version, Closure $write, ?Draft $draft = null): mixed
    {
        return DB::transaction(static function () use ($version, $write, $draft): mixed {
            $entry = Entry::withTrashed()->lockForUpdate()->findOrFail($version->entry_id);
            if ($draft?->exists) {
                DraftRefused::unlessOpen($draft->refresh());
            }
            $wasInBin = $version->getOriginal('deleted_at') !== null;
            if ($version->exists && EntryVersion::whereKey($version->id)->doesntExist() !== $wasInBin) {
                throw new InvalidEntry(["the \"{$version->language}\" version was changed meanwhile: open it again"]);
            }
            if ($draft === null && $version->exists) {
                Draft::where('entry_version_id', $version->id)->whereNull('taken_over_at')->update(['taken_over_at' => now()]);
            }

            return $write($entry);
        });
    }

    private function refuseTakenLanguage(Entry $entry, EntryVersion $version, string $language, ?Draft $draft): void
    {
        $others = $entry->versions()->where('language', $language)->where('id', '!=', $version->id ?? 0);
        if ((clone $others)->exists()) {
            throw $draft === null ? new InvalidEntry(["language \"{$language}\" already has a version of this content"]) : DraftRefused::languageTaken($language);
        }
        // A person opens it again and finds what they wrote; a program would write over a refusal.
        if ($draft !== null && $others->onlyTrashed()->whereNull('source_instance_id')->exists()) {
            throw DraftRefused::discarded();
        }
    }

    private function definition(string $type): ContentTypeDefinition
    {
        return $this->registry->contentType($type) ?? throw new InvalidEntry(["content type \"{$type}\" is not installed"]);
    }

    private function refuseUnlessTranslation(EntryVersion $version): void
    {
        if (! $version->isTranslationByHand()) {
            throw new InvalidEntry(["the \"{$version->language}\" version is not a translation written here"]);
        }
    }

    /** @throws InvalidEntry */
    private function check(ContentTypeDefinition $type, EntryInput $input, ?EntryVersion $version, bool $shared): void
    {
        $violations = $this->violations($type, $input, $version, $shared);
        if ($violations !== []) {
            throw new InvalidEntry($violations);
        }
    }

    /**
     * What is wrong with a text, before anything is written.
     *
     * @param EntryVersion|null $version null = a content that does not exist yet
     * @param bool $shared whether it also gives the values the whole content shares
     * @return list<string>
     */
    public function violations(ContentTypeDefinition $type, EntryInput $input, ?EntryVersion $version, bool $shared): array
    {
        $languages = $this->languages->available();
        if ($version === null || $version->isHandWritten()) {
            // What a source gives to the whole content is not the person's to write, nor to forget.
            $ownsContent = $version === null || $version->entry->isHandWritten();
            $mine = match (true) {
                ! $shared => $this->only($type, static fn (Field $f): bool => $f->translatable),
                $ownsContent => $type,
                // The values of a language, and the curated ones.
                default => $this->only($type, static fn (Field $f): bool => $f->translatable || $f->curated),
            };
            $fields = $ownsContent ? $input->fields : Placement::translatable($type, $input->fields);
            $original = $version?->isTranslationByHand() ? $version->entry->originalVersion : null;
            $violations = [
                // What a translation leaves empty shows the original's, so it is not missing.
                ...EntryValidator::handWritten($mine, $input->title, $fields + ($original->fields ?? []), $input->curated + ($original->curated ?? [])),
                ...EntryValidator::columns($input->title, $input->language, $languages),
            ];
            if ($input->published && $input->body === null && ($original->body ?? '') !== '') {
                $violations[] = 'the body is empty and the original has one: keep it a draft, or write it';
            }
        } else {
            $fields = [];
            $violations = [...EntryValidator::curated($type, $input->curated), ...EntryValidator::language($input->language, $languages)];
        }

        return [...$violations, ...$this->referenceViolations($type, $fields + $input->curated, $version?->entry_id)];
    }

    /**
     * The type as who writes sees it, without the fields that are not theirs.
     *
     * @param Closure(Field): bool $mine
     */
    private function only(ContentTypeDefinition $type, Closure $mine): ContentTypeDefinition
    {
        return new ContentTypeDefinition(key: $type->key, label: $type->label, pluralLabel: $type->pluralLabel, fields: array_values(array_filter($type->fields, $mine)));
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
                'published' => $version->is_original || $input->published,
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
