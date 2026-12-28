<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Content\EntryEditor;
use App\Content\EntryInput;
use App\Content\ImportRemoteMedia;
use App\Content\InvalidEntry;
use App\Models\Entry;
use App\Models\EntryReference;
use App\Models\EntryVersion;
use App\Models\SourceInstance;
use App\Sync\Refusal;
use App\Sync\SyncReport;
use DateTimeImmutable;
use Gll\Hub\Contracts\Source\ExternalEntry;
use Gll\Hub\Contracts\Source\ExternalRef;
use Gll\Hub\Contracts\Source\RemoteMedia;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\Entries;
use Tests\HubTestCase;

/** One content, several languages: what a sync and a person may each do to it. */
final class VersionsTest extends HubTestCase
{
    /** @param array<string, mixed> $overrides */
    private function dune(string $language, array $overrides = []): ExternalEntry
    {
        return Entries::book("dune-{$language}", "Dune {$language}", $overrides + [
            'language' => $language,
            'translationKey' => 'dune',
            'publishedAt' => new DateTimeImmutable('2026-01-01'),
            'fields' => ['isbn' => "isbn-{$language}", 'claim' => "claim-{$language}"],
        ]);
    }

    private function list(SourceInstance $instance, ExternalEntry ...$entries): SyncReport
    {
        $this->script->entries[$instance->source_key] = array_values($entries);

        return $this->sync($instance);
    }

    /** What a person writes in a language the content lacks. */
    private function translateByHand(Entry $entry, string $language, string $title = 'Mine', bool $published = true): EntryVersion
    {
        $editor = $this->app->make(EntryEditor::class);
        $input = new EntryInput(title: $title, slug: null, summary: null, body: null, language: $language, publishedAt: null, fields: [], curated: [], published: $published);

        return $editor->translate($editor->draft($entry, $language), $input, $entry->originalVersion->text_hash);
    }

    private function input(EntryVersion $version, string $language): EntryInput
    {
        return new EntryInput(title: $version->title, slug: null, summary: null, body: null, language: $language, publishedAt: null, fields: [], curated: []);
    }

    /** @return list<string> */
    private function codes(SyncReport $report): array
    {
        return array_map(static fn (Refusal $r): string => $r->code, $report->refusals);
    }

    public function test_the_languages_a_source_gives_are_versions_of_one_content(): void
    {
        $this->list($this->makeInstance(), $this->dune('it'), $this->dune('en'));

        $entry = Entry::sole();
        $this->assertSame('dune', $entry->translation_key);
        $this->assertSame(['en' => 'Dune en', 'it' => 'Dune it'], $entry->versions()->orderBy('language')->pluck('title', 'language')->all());
        $this->assertSame(['claim' => 'claim-it'], $this->versionOf('dune-it')->fields);
    }

    public function test_what_is_not_translatable_follows_the_main_language_whichever_comes_first(): void
    {
        $this->list($this->makeInstance(), $this->dune('en'), $this->dune('it'));
        $this->assertSame(['isbn' => 'isbn-en'], Entry::sole()->fields);
        $this->assertSame('dune-en', Entry::sole()->originalVersion->external_id);

        $this->list($this->makeInstance('latest'), ...array_map(
            fn (string $l): ExternalEntry => $this->dune($l, ['translationKey' => 'other']),
            ['it', 'en'],
        ));
        $this->assertSame(['isbn' => 'isbn-en'], Entry::where('translation_key', 'other')->sole()->fields);
    }

    public function test_the_original_is_the_one_its_source_says(): void
    {
        $instance = $this->makeInstance();
        $this->list($instance, $this->dune('en'), $this->dune('it', ['original' => true]));

        $this->assertSame('dune-it', Entry::sole()->originalVersion->external_id);
        $this->assertSame(['isbn' => 'isbn-it'], Entry::sole()->fields);

        // The same texts, and so the same fingerprints: only what the source says of them changed.
        $this->list($instance, $this->dune('en', ['original' => true]), $this->dune('it'));

        $this->assertSame('dune-en', Entry::sole()->originalVersion->external_id);
        $this->assertSame(['isbn' => 'isbn-en'], Entry::sole()->fields);
        $this->assertSame(1, EntryVersion::where('is_original', true)->count());
    }

    public function test_when_the_original_goes_another_language_takes_its_place(): void
    {
        $instance = $this->makeInstance();
        $this->list($instance, $this->dune('en'), $this->dune('it'));

        $this->list($instance, $this->dune('it'));
        $this->assertSame('dune-it', Entry::sole()->originalVersion->external_id);

        // Its values reach the content at the next run, though the source has nothing new to say.
        $this->list($instance, $this->dune('it'));
        $this->assertSame(['isbn' => 'isbn-it'], Entry::sole()->fields);
        $this->assertSame(0, $this->list($instance, $this->dune('it'))->updated);
    }

    public function test_a_language_the_installation_does_not_declare_is_refused(): void
    {
        $report = $this->list($this->makeInstance(), $this->dune('en'), $this->dune('fr'));

        $this->assertSame(['language_not_declared'], $this->codes($report));
        $this->assertSame(['en'], EntryVersion::pluck('language')->all());
    }

    public function test_a_language_the_person_already_wrote_is_theirs_and_the_sources_is_refused(): void
    {
        $instance = $this->makeInstance();
        $this->list($instance, $this->dune('en'));
        $mine = $this->translateByHand(Entry::sole(), 'it');

        $report = $this->list($instance, $this->dune('en'), $this->dune('it'));

        $this->assertSame(['language_taken'], $this->codes($report));
        $this->assertStringContainsString('written here', $report->refusals[0]->reasons[0]);
        $this->assertSame('Mine', $mine->fresh()->title);

        // Once the person puts theirs in the bin, the source's takes its place.
        $mine->delete();
        $this->assertSame([], $this->codes($this->list($instance, $this->dune('en'), $this->dune('it'))));
        $this->assertSame('Dune it', Entry::sole()->versions()->where('language', 'it')->sole()->title);
    }

    public function test_two_sources_cannot_both_give_a_language(): void
    {
        $this->list($this->makeInstance(), $this->dune('en'));

        $report = $this->list($this->makeInstance('latest'), $this->dune('en', ['title' => 'Another']));

        $this->assertSame(['language_taken'], $this->codes($report));
        $this->assertSame('Dune en', EntryVersion::sole()->title);
    }

    public function test_a_version_never_moves_to_another_content(): void
    {
        $instance = $this->makeInstance();
        $this->list($instance, $this->dune('en'));

        $report = $this->list($instance, $this->dune('en', ['translationKey' => 'arrakis', 'fingerprint' => 'new']));

        $this->assertSame(['content_changed'], $this->codes($report));
        $this->assertSame('dune', Entry::sole()->translation_key);
    }

    public function test_a_content_without_a_key_can_gain_a_free_one_and_then_other_languages(): void
    {
        $instance = $this->makeInstance();
        $this->list($instance, $this->dune('en', ['translationKey' => null]));
        $id = Entry::sole()->id;

        $report = $this->list($instance, $this->dune('en'), $this->dune('it'));

        $this->assertSame([], $this->codes($report));
        $this->assertSame($id, Entry::sole()->id);
        $this->assertSame(2, EntryVersion::count());
    }

    public function test_a_language_changed_at_the_source_is_a_change_whatever_the_fingerprint(): void
    {
        $instance = $this->makeInstance();
        $this->list($instance, Entries::book('1', 'Duna', ['fingerprint' => 'same']));

        $this->list($instance, Entries::book('1', 'Duna', ['fingerprint' => 'same', 'language' => 'it']));

        $this->assertSame(['it', 'duna'], [EntryVersion::sole()->language, EntryVersion::sole()->slug]);
    }

    public function test_a_language_the_person_corrected_survives_a_sync_that_changes_everything_else(): void
    {
        $instance = $this->makeInstance();
        $this->list($instance, Entries::book('1', 'Duna'));
        $editor = $this->app->make(EntryEditor::class);

        $editor->update(EntryVersion::sole(), $this->input(EntryVersion::sole(), 'it'));
        $this->assertSame(0, $this->list($instance, Entries::book('1', 'Duna'))->updated, 'the correction is not a change of the source');
        $this->list($instance, Entries::book('1', 'Duna, riveduto'));

        $version = EntryVersion::sole();
        $this->assertSame(['it', 'Duna, riveduto', true], [$version->language, $version->title, $version->language_corrected]);
    }

    public function test_a_correction_lets_in_an_entry_whose_language_is_not_declared(): void
    {
        $instance = $this->makeInstance();
        $this->list($instance, Entries::book('1', 'Duna'));
        $this->app->make(EntryEditor::class)->update(EntryVersion::sole(), $this->input(EntryVersion::sole(), 'it'));

        $this->assertSame([], $this->codes($this->list($instance, Entries::book('1', 'Duna', ['language' => 'fr', 'fingerprint' => 'new']))));
        $this->assertSame('it', EntryVersion::sole()->language);
    }

    public function test_a_language_cannot_be_corrected_to_one_the_content_has(): void
    {
        $this->list($this->makeInstance(), $this->dune('en'), $this->dune('it'));
        $english = $this->versionOf('dune-en');

        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('already has a version');
        $this->app->make(EntryEditor::class)->update($english, $this->input($english, 'it'));
    }

    public function test_a_content_goes_when_its_source_gives_none_of_its_languages_and_comes_back_whole(): void
    {
        $instance = $this->makeInstance();
        $this->list($instance, $this->dune('en'), Entries::book('other'));
        $entry = Entry::firstWhere('translation_key', 'dune');
        $mine = $this->translateByHand($entry, 'it');

        $this->list($instance, Entries::book('other'));
        $this->assertTrue($entry->fresh()->trashed());
        $this->assertFalse($mine->fresh()->trashed(), 'what the person wrote stays with its content, out of sight');
        $this->assertNull($this->getJson('/api/v2/entries/book/mine?language=it')->json('title'));

        $this->list($instance, $this->dune('en'), Entries::book('other'));
        $this->assertFalse($entry->fresh()->trashed());
        $this->assertSame('Mine', $this->getJson('/api/v2/entries/book/mine?language=it')->json('title'));
    }

    public function test_a_content_stays_while_its_source_gives_another_of_its_languages(): void
    {
        $instance = $this->makeInstance();
        $this->list($instance, $this->dune('en'), $this->dune('it'));

        $this->list($instance, $this->dune('en'));

        $this->assertFalse(Entry::sole()->trashed());
        $this->assertSame(['en'], EntryVersion::pluck('language')->all());
    }

    public function test_the_files_of_the_content_are_taken_from_the_original_only(): void
    {
        Queue::fake();
        $media = [
            new RemoteMedia('cover', 'https://source.test/cover.png'),
            new RemoteMedia('scans', 'https://source.test/scan.png'),
        ];

        $this->list($this->makeInstance(), $this->dune('en', ['media' => $media]), $this->dune('it', ['media' => $media]));

        $queued = Queue::pushed(ImportRemoteMedia::class)->map(static fn (ImportRemoteMedia $job): string => EntryVersion::find($job->versionId)->language . ' ' . $job->media->field)->sort()->values()->all();
        $this->assertSame(['en cover', 'en scans', 'it scans'], $queued);
    }

    public function test_the_links_of_the_content_are_those_of_the_original(): void
    {
        $instance = $this->makeInstance();
        $link = static fn (string $to): array => ['references' => [new ExternalRef('related', $to)]];

        $this->list($instance, $this->dune('en', $link('a')), $this->dune('it', $link('b')), Entries::book('a'), Entries::book('b'));

        $this->assertSame([$this->versionOf('a')->entry_id], EntryReference::pluck('target_entry_id')->all());
    }
}
