<?php

declare(strict_types=1);

namespace App\Content;

use App\Content\Reading\EntryReader;
use App\Models\Draft;
use App\Models\EntryVersion;
use App\Packages\PackageRegistry;
use Gll\Hub\Contracts\Content\ContentTypeDefinition;
use Gll\Hub\Contracts\Content\Field;
use Gll\Hub\Contracts\Content\FieldType;
use Illuminate\Support\Facades\Cache;

/**
 * How a program writes: a text nobody sees until a person publishes it. It decides whether the program may, and turns
 * what it sent into what EntryEditor takes; the rules of the text are the ones a person is held to.
 */
final class DraftWriter
{
    /** Longer than any write; the wait is shorter than the time a request has. */
    private const LOCK_SECONDS = 30;

    private const WAIT_SECONDS = 10;

    public function __construct(
        private readonly PackageRegistry $registry,
        private readonly EntryReader $reader,
        private readonly EntryEditor $editor,
    ) {
    }

    /** @throws DraftRefused */
    public function find(string $id, string $program): Draft
    {
        return Draft::where('program', $program)->find($id) ?? throw DraftRefused::notFound('There is no such draft.');
    }

    /**
     * @return Draft wasRecentlyCreated tells a new one from one replaced
     * @throws DraftRefused
     * @throws InvalidEntry
     */
    public function put(string $id, string $program, DraftText $text): Draft
    {
        // One write at a time for each program, or two could both be the last one allowed.
        return Cache::lock('drafts:' . sha1($program), self::LOCK_SECONDS)
            ->block(self::WAIT_SECONDS, fn (): Draft => $this->write($id, $program, $text));
    }

    private function write(string $id, string $program, DraftText $text): Draft
    {
        $draft = Draft::whereKey($id)->exists() ? $this->find($id, $program) : null;
        if ($draft !== null) {
            DraftRefused::unlessOpen($draft);
        }
        $type = $this->registry->contentType($text->type) ?? throw DraftRefused::notFound("There is no content type \"{$text->type}\".");
        $original = $text->translates === null ? null : $this->reader->entryId($type->key, $text->translates->slug, $text->language)
            ?? throw DraftRefused::notFound("There is no {$type->key} with this slug to translate.");

        if ($draft === null) {
            $this->refuseAboveTheLimit($program);
            $draft = new Draft(['id' => $id, 'program' => $program]);
            $version = $original === null ? null : new EntryVersion(['entry_id' => $original, 'type' => $type->key, 'language' => $text->language]);
        } else {
            $version = $draft->version;
            if ($version->type !== $type->key || $version->language !== $text->language || ($version->is_original ? null : $version->entry_id) !== $original) {
                throw DraftRefused::another();
            }
        }

        $input = $this->input($type, $text, $version);
        $version === null
            ? $this->editor->create($type->key, $input, null, $draft)
            : $this->editor->update($version->forceFill(['translated_from' => $text->translates?->revision]), $input, $draft);

        return $draft;
    }

    private function refuseAboveTheLimit(string $program): void
    {
        $open = Draft::open()->where('program', $program)->count();
        if ($open >= (int) config('gllhub.drafts.max_open')) {
            throw DraftRefused::tooMany($open);
        }
    }

    /** @throws InvalidEntry with every violation, those of the text included */
    private function input(ContentTypeDefinition $type, DraftText $text, ?EntryVersion $version): EntryInput
    {
        $violations = [];
        $fields = [];
        $curated = [];
        foreach ($text->fields as $key => $value) {
            $field = $type->field((string) $key);
            if ($value === null) {
                continue;
            }
            if ($field === null) {
                $violations[] = "field \"{$key}\" is not in type {$type->key}";
            } elseif ($field->type === FieldType::Media) {
                $violations[] = "field \"{$key}\" holds files, and a person adds them";
            } elseif (! $field->translatable && $text->translates !== null) {
                $violations[] = "field \"{$key}\" belongs to the whole content, not to one language";
            } elseif ($field->curated) {
                $curated[$key] = $this->value($field, $value, $text->language, $violations);
            } else {
                $fields[$key] = $this->value($field, $value, $text->language, $violations);
            }
        }

        $input = new EntryInput(
            title: $text->title,
            slug: $text->slug,
            summary: $text->summary,
            body: $text->body,
            language: $text->language,
            publishedAt: null,
            fields: $fields,
            curated: $curated,
            published: false,
        );
        if ($violations !== []) {
            throw new InvalidEntry([...$violations, ...$this->editor->violations($type, $input, $version, $text->translates === null)]);
        }

        return $input;
    }

    /**
     * @param list<string> $violations
     * @return mixed the value; for a reference, the ids of the contents behind the addresses
     */
    private function value(Field $field, mixed $value, string $language, array &$violations): mixed
    {
        if ($field->type !== FieldType::Reference) {
            return $value;
        }

        $addresses = $field->multiple ? $value : [$value];
        if (! is_array($addresses) || ! array_is_list($addresses)) {
            $violations[] = "field \"{$field->key}\" takes a list of addresses";

            return null;
        }

        $ids = [];
        foreach ($addresses as $address) {
            $type = is_array($address) ? $address['type'] ?? null : null;
            $slug = is_array($address) ? $address['slug'] ?? null : null;
            $id = is_string($type) && is_string($slug) ? $this->reader->entryId($type, $slug, $language) : null;
            if ($id === null) {
                $violations[] = "field \"{$field->key}\" needs the type and the slug of a content readers can see" . (is_string($type) && is_string($slug) ? ", and \"{$type}/{$slug}\" is not one" : '');
            } else {
                $ids[] = $id;
            }
        }

        return $field->multiple ? $ids : ($ids[0] ?? null);
    }
}
