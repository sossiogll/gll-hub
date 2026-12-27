<?php

declare(strict_types=1);

namespace App\Content;

use App\Content\Reading\Languages;
use App\Content\Rules\BodySanitizer;
use App\Content\Rules\Placement;
use App\Content\Rules\Slug;
use App\Models\Entry;
use App\Models\EntryVersion;
use Gll\Hub\Contracts\Content\ContentTypeDefinition;
use Gll\Hub\Contracts\Source\BodyFormat;
use Gll\Hub\Contracts\Source\ExternalEntry;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Stores an entry that comes from a source as one version of a content, keyed by (instance, external id).
 *
 * Writers of a content that exists take turns on its header's row. Writers of a new one meet on the unique indexes:
 * the loser starts again and finds what the winner wrote. The reads before the transaction only pick the path.
 *
 * Only the source's columns are written. What a person curates, the author, a language they corrected and an existing
 * slug (a URL must not move when a title changes) are never touched.
 */
final class EntryWriter
{
    public function __construct(
        private readonly SlugAllocator $slugs,
        private readonly OriginalVersion $originals,
        private readonly Languages $languages,
        private readonly BodySanitizer $sanitizer,
    ) {
    }

    /** @throws VersionRefused */
    public function save(int $instanceId, ExternalEntry $entry, ContentTypeDefinition $type): StoredVersion
    {
        return LostRace::retry(
            fn (): StoredVersion => $this->write($instanceId, $entry, $type),
            "Entry {$entry->externalId} of instance {$instanceId} was not stored",
        );
    }

    private function write(int $instanceId, ExternalEntry $entry, ContentTypeDefinition $type): StoredVersion
    {
        $known = EntryVersion::withTrashed()
            ->where('source_instance_id', $instanceId)
            ->where('external_id', $entry->externalId)
            ->first(['entry_id', 'language', 'language_corrected']);
        $entryId = $known?->entry_id ?? $this->entryWithKey($entry);

        $language = $known?->language_corrected ? $known->language : $entry->language;
        if (! in_array($language, $this->languages->available(), true)) {
            throw new VersionRefused(VersionRefused::LANGUAGE_NOT_DECLARED, "this installation does not declare the language \"{$language}\"");
        }

        $texts = $this->texts($entry, $type);

        return DB::transaction(function () use ($instanceId, $entry, $type, $entryId, $language, $texts): StoredVersion {
            $header = $entryId === null
                ? new Entry(['type' => $entry->type, 'translation_key' => $entry->translationKey])
                : Entry::withTrashed()->lockForUpdate()->findOrFail($entryId);
            $versions = $entryId === null
                ? new Collection()
                : EntryVersion::withTrashed()->where('entry_id', $entryId)->get(['id', 'language', 'language_corrected', 'source_instance_id', 'external_id', 'fingerprint', 'is_original', 'original_at_source', 'slug', 'curated', 'deleted_at']);
            $version = $versions->first(static fn (EntryVersion $v): bool => $v->source_instance_id === $instanceId && $v->external_id === $entry->externalId);

            $this->refuseAnotherContent($header, $entry);
            // The person may have corrected it since the read above.
            $language = $version?->language_corrected ? $version->language : $language;
            $this->refuseTakenLanguage($versions, $version, $language);

            if ($version !== null && $this->isUnchanged($header, $version, $entry, $language)) {
                return new StoredVersion($header->id, $version->id, WriteOutcome::Unchanged, $version->is_original);
            }

            $header->forceFill(['deleted_at' => null, 'translation_key' => $header->translation_key ?? $entry->translationKey])->save();
            if ($entry->original) {
                // The source says it now: whatever it said of the others before is over.
                EntryVersion::withTrashed()->where('entry_id', $header->id)->toBase()->update(['original_at_source' => false]);
            }
            // Chosen last: the longer it waits to be written, the likelier another writer takes it.
            $slug = $version?->language === $language
                ? $version->slug
                : $this->slugs->free($entry->type, $language, $version->slug ?? Slug::from($entry->slug ?? $entry->title));
            $versionId = $this->store($version, [
                'entry_id' => $header->id,
                'source_instance_id' => $instanceId,
                'external_id' => $entry->externalId,
                'language' => $language,
                'slug' => $slug,
                'deleted_at' => null,
            ] + $texts);

            $original = $this->originals->settle($header->id, $versionId) === $versionId;
            if ($original) {
                $header->forceFill([
                    'fields' => Placement::shared($type, $entry->fields),
                    'published_at' => $entry->publishedAt === null ? null : Carbon::instance($entry->publishedAt)->utc(),
                ])->save();
            }

            return new StoredVersion($header->id, $versionId, $version === null ? WriteOutcome::Created : WriteOutcome::Updated, $original);
        });
    }

    private function entryWithKey(ExternalEntry $entry): ?int
    {
        return $entry->translationKey === null
            ? null
            : Entry::withTrashed()->where('type', $entry->type)->where('translation_key', $entry->translationKey)->value('id');
    }

    /** A sync never moves a version to another content. A content that had no key can only gain one that is free. */
    private function refuseAnotherContent(Entry $header, ExternalEntry $entry): void
    {
        if ($header->type !== $entry->type) {
            throw new VersionRefused(VersionRefused::CONTENT_CHANGED, "it is stored as a {$header->type} and the source now says it is a {$entry->type}");
        }

        $key = $entry->translationKey;
        if ($key === null || $key === $header->translation_key) {
            return;
        }
        if ($header->translation_key !== null || $this->entryWithKey($entry) !== null) {
            throw new VersionRefused(VersionRefused::CONTENT_CHANGED, "the source now gives it the translation key \"{$key}\", which is another content");
        }
    }

    /** @param Collection<int, EntryVersion> $versions */
    private function refuseTakenLanguage(Collection $versions, ?EntryVersion $version, string $language): void
    {
        $holder = $versions->first(static fn (EntryVersion $v): bool => $v->deleted_at === null && $v->language === $language && $v->id !== $version?->id);
        if ($holder !== null) {
            $whose = $holder->isHandWritten() ? 'written here' : "that comes from entry {$holder->external_id} of instance {$holder->source_instance_id}";
            throw new VersionRefused(VersionRefused::LANGUAGE_TAKEN, "the content already has a version in \"{$language}\", {$whose}");
        }
    }

    /** The fingerprint is the source's and may leave out the language, or which one is the original. */
    private function isUnchanged(Entry $header, EntryVersion $version, ExternalEntry $entry, string $language): bool
    {
        return $entry->fingerprint !== null
            && $version->fingerprint === $entry->fingerprint
            && $version->language === $language
            && $version->original_at_source === $entry->original
            && $version->deleted_at === null
            && $header->deleted_at === null
            && $header->translation_key === ($entry->translationKey ?? $header->translation_key);
    }

    /** @param array<string, mixed> $values */
    private function store(?EntryVersion $current, array $values): int
    {
        $version = $current ?? new EntryVersion();
        $version->forceFill($values);
        // The source may send again what is already there: the time of the write is recorded all the same.
        $version->updateTimestamps();
        $version->save();

        return $version->id;
    }

    /** @return array<string, mixed> what the source owns of a version: never `curated`, never the slug */
    private function texts(ExternalEntry $entry, ContentTypeDefinition $type): array
    {
        return [
            'type' => $entry->type,
            'title' => $entry->title,
            'summary' => $entry->summary,
            'body' => $entry->body !== null && $entry->bodyFormat === BodyFormat::Html
                ? $this->sanitizer->html($entry->body)
                : $entry->body,
            'body_format' => $entry->bodyFormat,
            'fields' => Placement::translatable($type, $entry->fields),
            'canonical_url' => $entry->canonicalUrl,
            'fingerprint' => $entry->fingerprint,
            'original_at_source' => $entry->original,
            'published' => $entry->publishedAt !== null,
            'source_updated_at' => $entry->updatedAt === null ? null : Carbon::instance($entry->updatedAt)->utc(),
            'synced_at' => Carbon::now('UTC'),
        ];
    }
}
