<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Content\EntryEditor;
use App\Content\EntryInput;
use App\Content\InvalidEntry;
use App\Models\Entry;
use App\Models\EntryVersion;
use App\Models\SourceInstance;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\Entries;
use Tests\HubTestCase;

/** What a person writes in a language a content lacks. */
final class TranslationsTest extends HubTestCase
{
    private EntryEditor $editor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editor = $this->app->make(EntryEditor::class);
    }

    /** @param array<string, mixed> $overrides */
    private function input(array $overrides = []): EntryInput
    {
        return new EntryInput(...$overrides + [
            'title' => 'Duna', 'slug' => null, 'summary' => null, 'body' => null, 'language' => 'it',
            'publishedAt' => null, 'fields' => [], 'curated' => [], 'published' => false,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function translate(Entry $entry, array $overrides = []): EntryVersion
    {
        return $this->editor->translate($this->editor->draft($entry, 'it'), $this->input($overrides), $entry->originalVersion->text_hash);
    }

    /** @param array<string, mixed> $overrides */
    private function synced(array $overrides = []): Entry
    {
        $this->script->entries['catalog'] = [Entries::book('1', 'Dune', $overrides + [
            'summary' => 'A desert', 'body' => 'Spice', 'publishedAt' => new DateTimeImmutable('2026-01-01'), 'fields' => ['isbn' => 'source', 'claim' => 'Who controls it'],
        ])];
        $this->sync(SourceInstance::first() ?? $this->makeInstance());

        return Entry::sole();
    }

    /** @return array<string, mixed> */
    private function read(string $slug, string $language = 'it'): array
    {
        return $this->getJson("/api/v2/entries/book/{$slug}?language={$language}")->assertOk()->json();
    }

    public function test_a_translation_starts_as_a_draft_nobody_sees_and_belongs_to_the_person(): void
    {
        $entry = $this->synced();

        $version = $this->translate($entry);

        $this->assertSame(['duna', 'it', false, false, null], [$version->slug, $version->language, $version->published, $version->is_original, $version->source_instance_id]);
        $this->assertSame('en', $this->read('dune')['language']);

        $this->editor->update($version, $this->input(['title' => 'Duna!', 'body' => 'Spezia', 'published' => true]));
        $this->assertSame(['Duna!', 'Spezia'], [$this->read('dune')['title'], $this->read('dune')['body']]);
    }

    public function test_a_sync_leaves_a_translation_alone_and_the_person_leaves_the_sources_values_alone(): void
    {
        $entry = $this->synced();
        $version = $this->translate($entry, ['publishedAt' => Carbon::parse('2030-01-01'), 'fields' => ['isbn' => 'hijacked', 'claim' => 'Chi la controlla'], 'curated' => ['featured' => true, 'blurb' => 'Leggilo']]);

        $this->assertSame(['isbn' => 'source'], $entry->fresh()->fields);
        $this->assertSame('2026-01-01', $entry->fresh()->published_at->format('Y-m-d'));
        $this->assertSame(['featured' => true], $entry->fresh()->curated);
        $this->assertSame([['claim' => 'Chi la controlla'], ['blurb' => 'Leggilo']], [$version->fields, $version->curated]);

        $this->synced(['title' => 'Dune, revised']);
        $this->assertSame('Duna', $version->fresh()->title);
    }

    public function test_what_a_translation_leaves_empty_shows_the_originals(): void
    {
        Storage::fake('public');
        $entry = $this->synced();
        $entry->originalVersion->addMediaFromString('scan')->usingFileName('scan.txt')->toMediaCollection('scans');
        $this->translate($entry, ['body' => 'Spezia', 'published' => true]);

        $read = $this->read('dune');

        $this->assertSame(['Duna', 'A desert', 'Spezia', 'Who controls it'], [$read['title'], $read['summary'], $read['body'], $read['fields']['claim']]);
        $this->assertCount(1, $read['fields']['scans']);
    }

    public function test_the_text_of_an_original_that_is_a_draft_is_not_shown_through_its_translation(): void
    {
        $this->makeVersion(['slug' => 'dune', 'translation_key' => 'k', 'summary' => 'Not yet', 'published_at' => '2026-01-01 00:00:00'])->update(['published' => false]);
        $this->makeVersion(['slug' => 'duna', 'translation_key' => 'k', 'language' => 'it', 'published_at' => '2026-01-01 00:00:00']);

        $this->assertNull($this->read('duna')['summary']);
    }

    public function test_a_translation_needs_a_title_and_to_be_published_the_body_the_original_has(): void
    {
        $entry = $this->synced();
        try {
            $this->translate($entry, ['title' => ' ']);
            $this->fail('a title is always required');
        } catch (InvalidEntry $refused) {
            $this->assertSame(['the title is empty'], $refused->violations);
        }
        $this->assertSame(1, EntryVersion::count());

        $draft = $this->translate($entry);
        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('the body is empty and the original has one');
        $this->editor->update($draft, $this->input(['published' => true]));
    }

    public function test_a_language_the_content_has_cannot_be_translated_into(): void
    {
        $entry = $this->synced();
        $draft = $this->editor->draft($entry, 'it');
        $this->translate($entry);

        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('already has a version');
        $this->editor->translate($draft, $this->input(), 'x');
    }

    public function test_a_translation_is_to_review_when_the_originals_text_changes_and_only_then(): void
    {
        $entry = $this->synced();
        $version = $this->translate($entry, ['body' => 'Spezia', 'published' => true]);
        $toReview = function () use ($version): bool {
            $inList = EntryVersion::toReview()->exists();
            $this->assertSame($inList, $version->fresh()->isToReview(Entry::sole()->originalVersion));

            return $inList;
        };
        $this->assertFalse($toReview());

        $this->synced(['fingerprint' => 'a new star', 'fields' => ['isbn' => 'other', 'claim' => 'Who controls it']]);
        $this->assertFalse($toReview(), 'a value that is not text is not a reason');

        $this->synced(['body' => 'Spice and sand']);
        $this->assertTrue($toReview());
        $this->assertSame('Spezia', $this->read('dune')['body'], 'it stays online');

        $this->editor->update($version->fresh(), $this->input(['title' => 'Duna', 'body' => 'Spezia e sabbia', 'published' => true]));
        $this->assertTrue($toReview(), 'saving is not confirming');

        $seen = Entry::sole()->originalVersion->text_hash;
        $this->synced(['body' => 'Spice, sand and worms']);
        $this->editor->confirm($version->fresh(), $seen);
        $this->assertTrue($toReview(), 'the original changed again after the person read it');

        $this->editor->confirm($version->fresh(), Entry::sole()->originalVersion->text_hash);
        $this->assertFalse($toReview());
    }

    public function test_a_translation_put_in_the_bin_comes_back_as_it_was_when_its_language_is_opened_again(): void
    {
        $entry = $this->synced();
        $version = $this->translate($entry, ['body' => 'Spezia']);
        $this->editor->discard($version);
        $this->assertSame(1, $entry->versions()->count());

        $draft = $this->editor->draft($entry, 'it');
        $this->assertSame('Spezia', $draft->body);
        $back = $this->editor->translate($draft, $this->input(['body' => 'Spezia']), 'x');

        $this->assertSame([$version->id, 'duna', false], [$back->id, $back->slug, $back->trashed()]);
    }

    public function test_what_went_to_the_bin_or_came_back_meanwhile_is_not_written_over(): void
    {
        $entry = $this->synced();
        $open = EntryVersion::findOrFail($this->translate($entry)->id);
        $this->editor->discard(EntryVersion::findOrFail($open->id));
        $draft = $this->editor->draft($entry, 'it');

        $refused = function (Closure $write): void {
            try {
                $write();
                $this->fail('Written over what changed meanwhile.');
            } catch (InvalidEntry $e) {
                $this->assertStringContainsString('open it again', $e->getMessage());
            }
        };
        $refused(fn () => $this->editor->update($open, $this->input(['title' => 'Late'])));
        $refused(fn () => $this->editor->confirm($open, 'hash'));

        $this->translate($entry, ['title' => 'First']);
        $refused(fn () => $this->editor->translate($draft, $this->input(['title' => 'Second']), 'hash'));
        $this->assertSame('First', EntryVersion::where('language', 'it')->sole()->title);
    }

    public function test_only_a_translation_written_here_can_be_put_in_the_bin_or_confirmed(): void
    {
        $original = $this->synced()->originalVersion;

        foreach (['discard' => [], 'confirm' => ['x']] as $what => $arguments) {
            try {
                $this->editor->{$what}($original, ...$arguments);
                $this->fail($what);
            } catch (InvalidEntry $refused) {
                $this->assertStringContainsString('not a translation written here', $refused->getMessage());
            }
        }
        $this->assertFalse($original->fresh()->trashed());
    }
}
