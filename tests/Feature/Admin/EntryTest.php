<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Content\ReferenceStore;
use App\Filament\Resources\Entries\EntryResource;
use App\Filament\Resources\Entries\Pages\CreateEntry;
use App\Filament\Resources\Entries\Pages\EditEntry;
use App\Filament\Resources\Entries\Pages\ListEntries;
use App\Filament\Resources\Entries\RelationManagers\ReferencedByRelationManager;
use App\Models\Entry;
use App\Models\EntryVersion;
use App\Models\SourceInstance;
use Filament\Forms\Components\Field;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\Entries;

final class EntryTest extends AdminTestCase
{
    public function test_a_hand_written_entry_is_created_with_the_fields_of_its_type(): void
    {
        Livewire::withQueryParams(['type' => 'book'])->test(CreateEntry::class)
            ->fillForm([
                'title' => 'Dune',
                'language' => 'en',
                'summary' => 'Sand.',
                'fields' => ['isbn' => '978', 'pages' => '412', 'tags' => ['sf'], 'stage' => 'draft', 'chapters' => [['title' => 'One']]],
                'curated' => ['featured' => true],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $entry = Entry::sole();
        $this->assertSame('dune', $entry->originalVersion->slug);
        $this->assertTrue($entry->isHandWritten());
        $this->assertSame(['isbn' => '978', 'pages' => 412, 'tags' => ['sf'], 'stage' => 'draft', 'chapters' => [['title' => 'One']]], $entry->fields);
        $this->assertSame(['featured' => true], $entry->curated);
    }

    public function test_a_group_is_filled_inside_its_fieldset_and_stored_as_one_object(): void
    {
        Livewire::withQueryParams(['type' => 'book'])->test(CreateEntry::class)
            ->fillForm([
                'title' => 'Dune',
                'language' => 'en',
                'fields' => ['isbn' => '978', 'timeline' => ['place' => 'Arrakis', 'since' => '', 'rows' => [['message' => 'One']]]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(['rows' => [['message' => 'One']], 'place' => 'Arrakis'], Entry::sole()->fields['timeline']);
    }

    public function test_a_group_that_breaks_the_rules_is_refused_where_it_is(): void
    {
        Livewire::withQueryParams(['type' => 'book'])->test(CreateEntry::class)
            ->fillForm(['title' => 'Dune', 'language' => 'en', 'fields' => ['isbn' => '978', 'timeline' => ['rows' => [['message' => 'One']]]]])
            ->call('create')
            ->assertHasErrors(['data.fields.timeline']);

        $this->assertSame(0, Entry::count());
    }

    public function test_the_cores_rules_refuse_what_does_not_fit_and_say_where(): void
    {
        Livewire::withQueryParams(['type' => 'book'])->test(CreateEntry::class)
            ->fillForm(['title' => 'Dune', 'language' => 'en', 'fields' => ['pages' => 'many'], 'curated' => ['blurb' => str_repeat('x', 21)]])
            ->call('create')
            ->assertHasErrors(['data.fields.isbn', 'data.fields.pages', 'data.curated.blurb']);

        $this->assertSame(0, Entry::count());
    }

    public function test_only_a_declared_language_can_be_chosen(): void
    {
        Livewire::withQueryParams(['type' => 'book'])->test(CreateEntry::class)
            ->assertFormSet(['language' => 'en'])
            ->fillForm(['title' => 'Dune', 'language' => 'fr', 'fields' => ['isbn' => '978']])
            ->call('create')
            ->assertHasErrors(['data.language']);

        $this->assertSame(0, Entry::count());
    }

    public function test_an_unknown_type_is_not_found(): void
    {
        $this->get('/admin/entries/create?type=nope')->assertNotFound();
    }

    public function test_a_hand_written_entry_can_be_edited_entirely(): void
    {
        $entry = $this->handWritten('Dune');

        Livewire::test(EditEntry::class, ['record' => $entry->getKey()])
            ->fillForm(['title' => 'Dune Messiah', 'fields' => ['isbn' => '2'], 'curated' => ['position' => '3']])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $entry->fresh();
        $this->assertSame('Dune Messiah', $fresh->originalVersion->title);
        $this->assertSame('dune', $fresh->originalVersion->slug);
        $this->assertSame(['isbn' => '2'], $fresh->fields);
        $this->assertSame(['featured' => false, 'position' => 3], $fresh->curated);
    }

    public function test_a_synced_entry_shows_what_the_source_owns_but_only_takes_curated_values(): void
    {
        $this->script->entries['catalog'] = [Entries::book('1', 'Synced', ['summary' => 'From the source'])];
        $this->sync($this->makeInstance());
        $entry = Entry::sole();

        Livewire::test(EditEntry::class, ['record' => $entry->getKey()])
            ->assertSee('Synced')
            ->assertFormFieldIsDisabled('title')
            ->assertFormFieldIsDisabled('fields.isbn')
            ->assertFormFieldIsDisabled('fields.timeline.place')
            ->assertFormFieldIsEnabled('curated.featured')
            ->fillForm(['title' => 'Hijacked', 'summary' => 'Hijacked', 'fields' => ['isbn' => 'hijacked'], 'curated' => ['featured' => true, 'blurb' => 'Read it']])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $entry->fresh();
        $this->assertSame('Synced', $fresh->originalVersion->title);
        $this->assertSame('From the source', $fresh->originalVersion->summary);
        $this->assertSame(['isbn' => 'isbn-1'], $fresh->fields);
        $this->assertSame(['featured' => true], $fresh->curated);
        $this->assertSame(['blurb' => 'Read it'], $fresh->originalVersion->curated);
    }

    public function test_curated_values_of_a_synced_entry_are_validated_too(): void
    {
        $this->script->entries['catalog'] = [Entries::book('1')];
        $this->sync($this->makeInstance());

        Livewire::test(EditEntry::class, ['record' => Entry::sole()->getKey()])
            ->fillForm(['curated' => ['blurb' => str_repeat('x', 21)]])
            ->call('save')
            ->assertHasErrors(['data.curated.blurb']);
    }

    public function test_the_list_shows_origin_and_dates_and_can_show_trashed_entries(): void
    {
        $this->script->entries['catalog'] = [Entries::book('1', 'Synced')];
        $instance = $this->makeInstance(attributes: ['label' => 'Main shelf']);
        $this->sync($instance);
        $synced = Entry::sole();
        $mine = $this->handWritten('Mine');
        $gone = $this->handWritten('Gone');
        $gone->delete();

        Livewire::test(ListEntries::class)
            ->set('activeTab', 'book')
            ->assertCanSeeTableRecords([$synced, $mine])
            ->assertCanNotSeeTableRecords([$gone])
            ->assertSee('Main shelf')
            ->assertSee('Written by hand')
            ->filterTable('trashed', false)
            ->assertCanSeeTableRecords([$gone])
            ->assertCanNotSeeTableRecords([$mine]);
    }

    public function test_the_entries_of_one_instance_can_be_listed(): void
    {
        $this->script->entries['catalog'] = [Entries::book('1', 'Synced')];
        $instance = $this->makeInstance();
        $this->sync($instance);
        $mine = $this->handWritten('Mine');

        Livewire::test(ListEntries::class)
            ->filterTable('origin', $instance->id)
            ->assertCanSeeTableRecords([Entry::whereRelation('versions', 'title', 'Synced')->sole()])
            ->assertCanNotSeeTableRecords([$mine]);
    }

    /** A content of the source, in English, with the page that shows a language of it. */
    private function syncedPage(?string $language, string $body = 'Spice'): Testable
    {
        $this->script->entries['catalog'] = [Entries::book('1', 'Dune', ['body' => $body, 'fields' => ['isbn' => 'source', 'claim' => 'Who controls it']])];
        $this->sync(SourceInstance::first() ?? $this->makeInstance());

        return Livewire::withQueryParams(['language' => $language])->test(EditEntry::class, ['record' => Entry::sole()->getKey()]);
    }

    public function test_a_missing_language_opens_empty_beside_the_original_and_is_stored_as_a_draft(): void
    {
        $this->syncedPage('it')
            ->assertSee('Translation: it')
            ->assertSee('Original: en')
            ->assertFormSet(['title' => null, 'body' => null, 'published' => false, 'language' => 'it', 'original.title' => 'Dune', 'original.body' => 'Spice', 'original.fields.claim' => 'Who controls it'])
            ->assertFormFieldIsEnabled('title')
            ->assertFormFieldIsDisabled('original.title')
            ->assertFormFieldIsDisabled('fields.isbn')
            ->assertFormFieldIsEnabled('fields.claim')
            ->assertFormFieldExists('fields.claim', fn (Field $field): bool => ! $field->isMarkedAsRequired())
            ->fillForm(['title' => 'Duna', 'fields' => ['claim' => 'Chi la controlla']])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(EntryResource::getUrl('edit', ['record' => Entry::sole(), 'language' => 'it']));

        $version = EntryVersion::where('language', 'it')->sole();
        $this->assertSame(['Duna', 'duna', false, ['claim' => 'Chi la controlla']], [$version->title, $version->slug, $version->published, $version->fields]);
        $this->assertSame('Dune', Entry::sole()->originalVersion->title);
    }

    public function test_a_translation_cannot_be_published_without_the_body_the_original_has(): void
    {
        $this->syncedPage('it')
            ->fillForm(['title' => 'Duna', 'published' => true])
            ->call('save')
            ->assertHasErrors(['data.body']);
        $this->assertSame(1, EntryVersion::count());
    }

    public function test_a_translation_whose_original_changed_is_listed_and_confirmed(): void
    {
        $this->syncedPage('it')->fillForm(['title' => 'Duna', 'body' => 'Spezia', 'published' => true])->call('save')->assertHasNoFormErrors();
        $entry = Entry::sole();
        $this->syncedPage('it')->assertActionHidden('confirm');
        Livewire::test(ListEntries::class)->filterTable('review')->assertCanNotSeeTableRecords([$entry]);

        $page = $this->syncedPage('it', 'Spice and sand')->assertSee('to review')->assertActionVisible('confirm');
        Livewire::test(ListEntries::class)->filterTable('review')->assertCanSeeTableRecords([$entry]);

        $page->callAction('confirm');
        Livewire::test(ListEntries::class)->filterTable('review')->assertCanNotSeeTableRecords([$entry]);
    }

    public function test_a_translation_goes_to_the_bin_alone_and_the_list_shows_what_is_missing(): void
    {
        $this->syncedPage('it')->fillForm(['title' => 'Duna'])->call('save')->assertHasNoFormErrors();
        $entry = Entry::sole();
        Livewire::test(ListEntries::class)->filterTable('missing', 'it')->assertCanNotSeeTableRecords([$entry]);

        $this->syncedPage('it')->callAction('discard');

        $this->assertFalse($entry->fresh()->trashed());
        Livewire::test(ListEntries::class)->filterTable('missing', 'it')->assertCanSeeTableRecords([$entry]);
        $this->syncedPage('it')->assertFormSet(['title' => 'Duna']);
        $this->syncedPage('en')->assertActionHidden('discard');
    }

    public function test_the_language_of_a_synced_version_can_be_corrected(): void
    {
        $this->syncedPage(null)->fillForm(['language' => 'it'])->call('save')->assertHasNoFormErrors()->assertSet('language', 'it');

        $this->assertSame(['it', true], [EntryVersion::sole()->language, EntryVersion::sole()->language_corrected]);
    }

    public function test_a_language_that_is_not_declared_is_not_found(): void
    {
        $this->handWritten('Dune');

        $this->get('/admin/entries/' . Entry::sole()->id . '/edit?language=fr')->assertNotFound();
        $this->get('/admin/entries/' . Entry::sole()->id . '/edit?language=it')->assertOk()->assertSee('Translate into it');
    }

    public function test_a_content_shows_what_links_to_it(): void
    {
        $target = $this->handWritten('Dune');
        $this->app->make(ReferenceStore::class)->link($this->handWritten('Messiah')->id, 'related', [$target->id]);

        Livewire::test(ReferencedByRelationManager::class, ['ownerRecord' => $target, 'pageClass' => EditEntry::class])
            ->assertCanSeeTableRecords($target->referencedBy)
            ->assertSee('Messiah')
            ->assertSee('Related');
    }
}
