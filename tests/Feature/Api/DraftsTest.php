<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Content\DraftTokens;
use App\Content\EntryEditor;
use App\Content\EntryInput;
use App\Models\Draft;
use App\Models\Entry;
use App\Models\EntryVersion;
use App\Models\SourceInstance;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\Entries;
use Tests\HubTestCase;

/** What a program may write, and what only a person may. */
final class DraftsTest extends HubTestCase
{
    private const ID = '0b7f7b0e-3a52-4c1c-9d5e-2f6f0d1c8a11';

    private const OTHER = '0b7f7b0e-3a52-4c1c-9d5e-2f6f0d1c8a12';

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = DraftTokens::issue(User::factory()->create(), 'scribe', 30);
    }

    /** @param array<string, mixed> $body */
    private function send(array $body, string $id = self::ID, ?string $token = null): TestResponse
    {
        // The guard keeps who it found, and a test is one process for many requests.
        $this->app['auth']->forgetGuards();

        return $this->withToken($token ?? $this->token)->putJson("/api/v2/drafts/{$id}", $body);
    }

    private function state(string $id = self::ID, ?string $token = null): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token ?? $this->token)->getJson("/api/v2/drafts/{$id}");
    }

    /** @param array<string, mixed> $overrides */
    private function newBook(array $overrides = []): array
    {
        return $overrides + ['type' => 'book', 'language' => 'en', 'title' => 'Emma', 'body' => 'Handsome, clever, and rich', 'fields' => ['isbn' => '1']];
    }

    /** @param array<string, mixed> $overrides */
    private function translation(array $overrides = []): array
    {
        return $overrides + [
            'translates' => ['type' => 'book', 'slug' => 'dune', 'revision' => $this->revision()],
            'language' => 'it', 'title' => 'Duna', 'body' => 'Spezia', 'fields' => ['claim' => 'Chi la controlla', 'blurb' => 'Leggilo'],
        ];
    }

    private function revision(): string
    {
        return $this->getJson('/api/v2/entries/book/dune?language=en')->assertOk()->json('original_revision');
    }

    /** @param array<string, mixed> $overrides */
    private function synced(array $overrides = []): Entry
    {
        $this->script->entries['catalog'] = [Entries::book('1', 'Dune', $overrides + [
            'body' => 'Spice', 'publishedAt' => new DateTimeImmutable('2026-01-01'), 'fields' => ['isbn' => 'source', 'claim' => 'Who controls it'],
        ])];
        $this->sync(SourceInstance::first() ?? $this->makeInstance());

        return Entry::sole();
    }

    /** @param array<string, mixed> $overrides */
    private function save(EntryVersion $version, array $overrides = []): EntryVersion
    {
        return $this->app->make(EntryEditor::class)->update($version, new EntryInput(...$overrides + [
            'title' => $version->title, 'slug' => null, 'summary' => null, 'body' => $version->body, 'language' => $version->language,
            'publishedAt' => null, 'fields' => $version->entry->fields + $version->fields, 'curated' => $version->curated, 'published' => false,
        ]));
    }

    public function test_a_new_content_is_stored_and_nobody_sees_it(): void
    {
        $this->send($this->newBook(['fields' => ['isbn' => '1', 'featured' => true, 'claim' => 'A comedy']]))->assertCreated()
            ->assertExactJsonStructure(['id', 'state', 'type', 'language', 'slug', 'updated_at'])
            ->assertJson(['id' => self::ID, 'state' => 'draft', 'type' => 'book', 'language' => 'en', 'slug' => 'emma']);

        $entry = Entry::sole();
        $this->assertNull($entry->published_at);
        $this->assertSame([['isbn' => '1'], ['featured' => true], ['claim' => 'A comedy']], [$entry->fields, $entry->curated, $entry->originalVersion->fields]);
        $this->getJson('/api/v2/entries/book/emma?language=en')->assertNotFound();
        $this->getJson('/api/v2/entries/book?language=en')->assertJsonPath('meta.total', 0);
    }

    public function test_the_same_request_twice_is_one_draft_and_a_new_text_takes_its_place(): void
    {
        $this->send($this->newBook())->assertCreated();
        $this->send($this->newBook())->assertOk();
        $this->send($this->newBook(['title' => 'Emma, again', 'body' => null]))->assertOk()->assertJsonPath('slug', 'emma');

        $version = EntryVersion::sole();
        $this->assertSame(['Emma, again', null], [$version->title, $version->body]);
        $this->assertSame([1, 1], [Entry::count(), Draft::count()]);
    }

    public function test_a_translation_is_a_draft_that_leaves_the_content_alone(): void
    {
        $entry = $this->synced();
        $entry->forceFill(['curated' => ['featured' => true, 'position' => 3]])->save();
        $before = $entry->fresh()->only(['fields', 'curated', 'published_at', 'updated_at']);

        $this->send($this->translation())->assertCreated()->assertJson(['state' => 'draft', 'language' => 'it', 'slug' => 'duna']);
        $this->send($this->translation(['title' => 'Duna!']))->assertOk();

        $version = EntryVersion::firstWhere('language', 'it');
        $this->assertSame([false, false, 'Duna!', ['claim' => 'Chi la controlla'], ['blurb' => 'Leggilo']], [$version->published, $version->is_original, $version->title, $version->fields, $version->curated]);
        $this->assertFalse($version->isToReview($entry->originalVersion));
        $this->assertEquals($before, $entry->fresh()->only(['fields', 'curated', 'published_at', 'updated_at']));
        $this->getJson('/api/v2/entries/book/dune?language=it')->assertJsonPath('language', 'en');
        $this->getJson('/api/v2/entries/book/duna?language=it')->assertNotFound();
    }

    public function test_a_translation_of_a_text_that_changed_meanwhile_is_to_review(): void
    {
        $this->synced();
        $translation = $this->translation();
        $entry = $this->synced(['body' => 'More spice']);

        $this->send($translation)->assertCreated();

        $this->assertTrue(EntryVersion::firstWhere('language', 'it')->isToReview($entry->originalVersion));
    }

    public function test_a_translation_of_a_content_written_by_hand_does_not_need_its_shared_values(): void
    {
        $this->makeVersion(['slug' => 'dune', 'published_at' => now()->subDay(), 'fields' => ['isbn' => '1']]);

        $this->send($this->translation())->assertCreated();
        $this->assertSame(['isbn' => '1'], Entry::sole()->fields);
    }

    public function test_from_the_first_save_of_a_person_the_draft_is_theirs(): void
    {
        $this->send($this->newBook())->assertCreated();
        $this->save(EntryVersion::sole(), ['title' => 'Emma, mine']);

        $this->state()->assertJsonPath('state', 'taken_over');
        $this->send($this->newBook(['title' => 'Emma, the program\'s']))->assertConflict()->assertJsonPath('code', 'draft_taken_over');
        $this->assertSame('Emma, mine', EntryVersion::sole()->title);

        $this->save(EntryVersion::sole(), ['publishedAt' => now()->subMinute()]);
        $this->state()->assertJsonPath('state', 'published');
        $this->send($this->newBook())->assertConflict()->assertJsonPath('code', 'draft_taken_over');
    }

    public function test_confirming_a_translation_is_taking_it_over(): void
    {
        $this->synced();
        $this->send($this->translation())->assertCreated();
        $version = EntryVersion::firstWhere('language', 'it');

        $this->app->make(EntryEditor::class)->confirm($version, $this->revision());

        $this->send($this->translation())->assertConflict()->assertJsonPath('code', 'draft_taken_over');
    }

    public function test_what_a_person_put_in_the_bin_stays_there(): void
    {
        $this->synced();
        $this->send($this->translation())->assertCreated();
        $this->app->make(EntryEditor::class)->discard(EntryVersion::firstWhere('language', 'it'));

        $this->state()->assertJsonPath('state', 'discarded');
        $this->send($this->translation())->assertConflict()->assertJsonPath('code', 'discarded');
        $this->send($this->translation(), self::OTHER)->assertConflict()->assertJsonPath('code', 'discarded');
        $this->assertNull(EntryVersion::firstWhere('language', 'it'));
    }

    public function test_a_draft_whose_content_is_in_the_bin_is_discarded(): void
    {
        $this->send($this->newBook())->assertCreated();
        Entry::sole()->delete();

        $this->state()->assertJsonPath('state', 'discarded');
        $this->send($this->newBook())->assertConflict()->assertJsonPath('code', 'discarded');
    }

    public function test_a_language_that_is_there_is_not_replaced_whoever_wrote_it(): void
    {
        $this->synced();

        $this->send($this->translation(['language' => 'en']))->assertConflict()->assertJsonPath('code', 'language_taken');
        $this->send($this->translation())->assertCreated();
        $this->send($this->translation(), self::OTHER)->assertConflict()->assertJsonPath('code', 'language_taken');
        $this->assertSame(1, Draft::count());
    }

    public function test_an_id_stays_with_its_content_and_language(): void
    {
        $this->synced();
        $this->send($this->translation())->assertCreated();

        $this->send($this->newBook())->assertConflict()->assertJsonPath('code', 'draft_is_another');
        $this->send($this->newBook(['language' => 'it']))->assertConflict()->assertJsonPath('code', 'draft_is_another');
        $this->assertSame(1, Entry::count());
    }

    public function test_only_what_readers_see_can_be_translated(): void
    {
        $this->makeVersion(['slug' => 'hidden']);

        $this->send(['translates' => ['type' => 'book', 'slug' => 'hidden', 'revision' => 'x'], 'language' => 'it', 'title' => 'T'])->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->send(['translates' => ['type' => 'film', 'slug' => 'hidden', 'revision' => 'x'], 'language' => 'it', 'title' => 'T'])->assertNotFound();
        $this->send($this->newBook(['type' => 'film']))->assertNotFound();
    }

    public function test_a_program_sees_its_own_drafts_and_a_new_token_with_its_name_goes_on_with_them(): void
    {
        $this->send($this->newBook())->assertCreated();
        $another = DraftTokens::issue(User::sole(), 'printer', 1);
        $renewed = DraftTokens::issue(User::sole(), 'scribe', 1);

        $this->state(token: $another)->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->send($this->newBook(['title' => 'Stolen']), token: $another)->assertNotFound();
        $this->send($this->newBook(['title' => 'Emma II']), token: $renewed)->assertOk();
        $this->assertSame('Emma II', EntryVersion::sole()->title);
    }

    public function test_all_that_is_wrong_is_said_together(): void
    {
        $this->synced();
        $violations = $this->send($this->translation(['language' => 'fr', 'fields' => [
            'isbn' => 'mine', 'scans' => 'a.png', 'nonsense' => 1, 'blurb' => 'far longer than twenty characters',
        ]]))->assertUnprocessable()->assertJsonPath('code', 'invalid_draft')->json('violations');

        $all = implode("\n", $violations);
        foreach (['"isbn" belongs to the whole content', '"scans" holds files', '"nonsense" is not in type', '"blurb"', 'language "fr"'] as $expected) {
            $this->assertStringContainsString($expected, $all);
        }
        $this->assertCount(5, $violations);
        $this->assertSame(0, Draft::count());
    }

    public function test_a_reference_is_an_address_readers_can_follow(): void
    {
        $dune = $this->synced();
        $this->makeVersion(['slug' => 'hidden']);

        $this->send($this->newBook(['fields' => ['isbn' => '1', 'sequel' => ['type' => 'book', 'slug' => 'dune', 'title' => 'Dune'], 'related' => [['type' => 'book', 'slug' => 'dune']]]]))->assertCreated();
        $entry = Draft::sole()->version->entry;
        $this->assertSame([$dune->id, $dune->id], $entry->references()->pluck('target_entry_id')->all());

        foreach ([['sequel' => ['type' => 'book', 'slug' => 'hidden']], ['sequel' => 7], ['related' => 'dune'], ['related' => ['type' => 'book', 'slug' => 'dune']]] as $wrong) {
            $this->send($this->newBook(['fields' => ['isbn' => '1'] + $wrong]), self::OTHER)->assertUnprocessable()->assertJsonPath('code', 'invalid_draft');
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function outsideTheContract(): iterable
    {
        yield 'a date' => [['published_at' => '2026-01-01T00:00:00+00:00']];
        yield 'published' => [['published' => true]];
        yield 'no title' => [['title' => ' ']];
        yield 'a title that is a list' => [['title' => ['a']]];
        yield 'no language' => [['language' => null]];
        yield 'not a language' => [['language' => 'English']];
        yield 'a slug that is an address' => [['slug' => '../admin']];
        yield 'fields in a list' => [['fields' => ['a']]];
        yield 'both a type and an original' => [['translates' => ['type' => 'book', 'slug' => 'dune', 'revision' => 'x']]];
        yield 'an original that is a text' => [['type' => null, 'translates' => 'dune']];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('outsideTheContract')]
    public function test_what_is_not_in_the_contract_is_refused_not_adjusted(array $overrides): void
    {
        $this->send($this->newBook($overrides))->assertUnprocessable()->assertJsonPath('code', 'invalid_request');
        $this->assertSame(0, Entry::count());
    }

    public function test_what_is_not_json_or_not_a_uuid_is_refused(): void
    {
        $this->call('PUT', '/api/v2/drafts/' . self::ID, server: ['HTTP_AUTHORIZATION' => "Bearer {$this->token}"], content: '{"title":')
            ->assertUnprocessable()->assertJsonPath('code', 'invalid_request');
        $this->send($this->newBook(), 'emma')->assertUnprocessable();
        $this->state('emma')->assertUnprocessable();
    }

    public function test_the_limits_refuse_and_never_cut(): void
    {
        config(['gllhub.drafts.max_open' => 1, 'gllhub.drafts.max_bytes' => 500]);

        $this->send($this->newBook(['body' => str_repeat('a', 500)]))->assertStatus(413)->assertJsonPath('code', 'too_large');
        $this->send($this->newBook())->assertCreated();
        $this->send($this->newBook(['title' => 'Emma II']))->assertOk();
        $this->send($this->newBook(), self::OTHER)->assertConflict()->assertJsonPath('code', 'too_many_drafts');

        $this->save(EntryVersion::sole());
        $this->send($this->newBook(), self::OTHER)->assertCreated();
    }

    public function test_a_token_has_a_rate_of_its_own(): void
    {
        config(['gllhub.drafts.per_minute' => 1]);

        $this->send($this->newBook())->assertCreated();
        $this->send($this->newBook())->assertTooManyRequests()->assertJsonPath('code', 'rate_limited');
        $this->state(token: DraftTokens::issue(User::sole(), 'printer', 1))->assertNotFound();
    }

    public function test_without_a_valid_token_nothing_is_written_or_told(): void
    {
        $user = User::sole();
        $expired = $user->createToken('scribe', [DraftTokens::ABILITY], now()->subMinute())->plainTextToken;
        $powerless = $user->createToken('scribe', [])->plainTextToken;
        $this->send($this->newBook())->assertCreated();

        foreach (['nonsense', $expired, $powerless] as $token) {
            $this->send($this->newBook(['title' => 'No']), token: $token)->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
            $this->state(token: $token)->assertUnauthorized();
        }
        $this->app['auth']->forgetGuards();
        // Not even from a browser, with no word about JSON, and signed in to the panel.
        $this->flushHeaders()->actingAs($user, 'web')->get('/api/v2/drafts/' . self::ID)->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
        $this->assertSame('Emma', EntryVersion::sole()->title);
    }

    public function test_a_token_does_not_open_the_panel(): void
    {
        $this->withToken($this->token)->get('/admin')->assertRedirect('/admin/login');
    }

    public function test_asking_where_a_draft_is_writes_nothing(): void
    {
        $this->send($this->newBook())->assertCreated();
        DB::enableQueryLog();

        $this->state()->assertOk();

        $writes = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => preg_match('/^\s*(insert|update|delete)/i', $query) === 1);
        $this->assertNotSame([], DB::getQueryLog());
        $this->assertSame([], $writes);
    }

    public function test_the_api_writes_drafts_and_nothing_else(): void
    {
        $writing = [];
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/') && array_diff($route->methods(), ['GET', 'HEAD']) !== []) {
                $writing[] = implode('|', $route->methods()) . ' ' . $route->uri();
                $this->assertContains('auth:sanctum', $route->gatherMiddleware());
            }
        }

        $this->assertSame(['PUT api/v2/drafts/{id}'], $writing);
    }

    public function test_a_token_has_a_name_and_an_end(): void
    {
        foreach ([['', 1], ['scribe', 0], ['scribe', 91], [str_repeat('a', 101), 1]] as [$name, $days]) {
            try {
                DraftTokens::issue(User::sole(), $name, $days);
                $this->fail("\"{$name}\" for {$days} days was accepted");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
