<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Content\DraftText;
use App\Content\DraftWriter;
use App\Content\Translates;
use App\Filament\Pages\Programs;
use App\Filament\Resources\Entries\EntryResource;
use App\Filament\Resources\Entries\Pages\EditEntry;
use App\Filament\Resources\Entries\Pages\ListEntries;
use App\Models\Draft;
use App\Models\Entry;
use App\Models\EntryVersion;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Livewire;

/** What a person sees and decides about the programs that write here. */
final class ProgramsTest extends AdminTestCase
{
    private function draft(string $id, ?Translates $translates = null): Draft
    {
        return $this->app->make(DraftWriter::class)->put("00000000-0000-4000-8000-00000000000{$id}", 'scribe', new DraftText(
            'book', $translates, $translates === null ? 'en' : 'it', "Text {$id}", null, null, 'body', $translates === null ? ['isbn' => $id] : [],
        ));
    }

    public function test_a_token_is_made_shown_once_and_revoked(): void
    {
        $page = Livewire::test(Programs::class)
            ->assertSee('No program can write here')
            ->callAction('create', ['program' => 'scribe', 'days' => 30])
            ->assertHasNoFormErrors()
            ->assertActionMounted('show');

        $token = PersonalAccessToken::sole();
        $plain = $page->instance()->mountedActions[0]['arguments']['token'];
        $this->assertTrue(PersonalAccessToken::findToken($plain)->is($token));
        $this->assertSame(['scribe', ['drafts'], 30], [$token->name, $token->abilities, (int) round(now()->diffInDays($token->expires_at))]);
        $this->assertStringNotContainsString(explode('|', $plain)[1], $this->get(Programs::getUrl())->assertSee('scribe')->content());

        Livewire::test(Programs::class)->callTableAction('revoke', $token);
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_a_token_cannot_outlive_the_limit(): void
    {
        Livewire::test(Programs::class)->callAction('create', ['program' => 'scribe', 'days' => 91])->assertHasFormErrors(['days']);
        Livewire::test(Programs::class)->callAction('create', ['program' => '', 'days' => 1])->assertHasFormErrors(['program']);
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_the_list_tells_what_a_program_wrote_and_can_show_only_that(): void
    {
        $mine = $this->handWritten('Mine');
        $theirs = $this->draft('1')->version->entry;

        Livewire::test(ListEntries::class)
            ->assertSee('Written by scribe')
            ->filterTable('programs')
            ->assertCanSeeTableRecords([$theirs])
            ->assertCanNotSeeTableRecords([$mine]);
    }

    public function test_a_draft_says_who_wrote_it_until_a_person_saves_it(): void
    {
        $dune = $this->handWritten('Dune', ['published_at' => now()->subDay()]);
        $draft = $this->draft('1', new Translates('dune', $dune->originalVersion->text_hash));
        $open = fn () => Livewire::withQueryParams(['language' => 'it'])->test(EditEntry::class, ['record' => $dune->id]);

        $open()->assertSee('Written by scribe')->assertSee('from scribe')->fillForm(['published' => true])->call('save')->assertHasNoFormErrors();

        $this->assertNotNull($draft->fresh()->taken_over_at);
        $this->assertTrue(EntryVersion::firstWhere('language', 'it')->published);
        $open()->assertDontSee('Written by scribe');
        $this->assertSame(['label' => null, 'color' => 'success'], EntryResource::stateOf(EntryVersion::firstWhere('language', 'it'), $dune->originalVersion));
    }

    public function test_a_new_content_from_a_program_is_published_by_giving_it_a_date(): void
    {
        $this->draft('1');

        Livewire::test(EditEntry::class, ['record' => Entry::sole()->id])
            ->assertSee('until you give it a date')
            ->fillForm(['published_at' => now()->subMinute()->format('Y-m-d H:i:s')])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->getJson('/api/v2/entries/book/text-1?language=en')->assertOk();
        $this->assertSame('published', Draft::sole()->state()->value);
    }
}
