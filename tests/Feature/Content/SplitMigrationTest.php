<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Models\EntryVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\HubTestCase;

/** The move to one header per content, over a database as it was before. */
final class SplitMigrationTest extends HubTestCase
{
    private const MIGRATION = 'migrations/2026_12_27_100000_split_entries_into_headers_and_versions.php';

    private string $connection;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->connection = config('database.default');
        config(['database.connections.before' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true], 'database.default' => 'before']);
        $before = array_filter(glob(database_path('migrations/*.php')), static fn (string $path): bool => basename($path) < basename(self::MIGRATION));
        Artisan::call('migrate', ['--path' => array_values($before), '--realpath' => true]);
    }

    protected function tearDown(): void
    {
        DB::purge('before');
        config(['database.default' => $this->connection]);
        parent::tearDown();
    }

    /** @param array<string, mixed> $columns */
    private function row(string $slug, array $columns = []): int
    {
        foreach (['fields', 'curated'] as $json) {
            $columns[$json] = json_encode($columns[$json] ?? []);
        }

        return DB::table('entries')->insertGetId($columns + [
            'type' => 'book', 'slug' => $slug, 'title' => ucfirst($slug), 'language' => 'en', 'published_at' => '2026-01-01 00:00:00',
            'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-02-01 00:00:00',
        ]);
    }

    private function link(int $from, string $field, int $position, int $to): void
    {
        DB::table('entry_references')->insert(['entry_id' => $from, 'field' => $field, 'position' => $position, 'target_entry_id' => $to]);
    }

    private function file(int $row, string $collection, ?string $sourceUrl): int
    {
        return DB::table('media')->insertGetId([
            'model_type' => 'App\Models\Entry', 'model_id' => $row, 'uuid' => fake()->uuid(), 'collection_name' => $collection, 'name' => 'a', 'file_name' => 'a.png',
            'disk' => 'public', 'conversions_disk' => 'public', 'size' => 1, 'manipulations' => '[]', 'generated_conversions' => '[]', 'responsive_images' => '[]',
            'custom_properties' => json_encode($sourceUrl === null ? [] : ['source_url' => $sourceUrl]),
        ]);
    }

    private function migrate(): void
    {
        /** @var Migration $migration */
        $migration = require database_path(self::MIGRATION);
        $migration->up();
    }

    private function assertRefused(string $why): void
    {
        $rows = DB::table('entries')->get()->all();
        try {
            $this->migrate();
            $this->fail('the migration should have stopped');
        } catch (RuntimeException $refused) {
            $this->assertStringContainsString('nothing was changed', $refused->getMessage());
            $this->assertStringContainsString($why, $refused->getMessage());
        }
        $this->assertFalse(Schema::hasTable('entry_versions'));
        $this->assertEquals($rows, DB::table('entries')->get()->all());
    }

    public function test_the_rows_of_a_content_become_its_versions_and_the_originals_keeps_the_id(): void
    {
        $it = $this->row('duna', ['language' => 'it', 'translation_key' => 'dune', 'fields' => ['isbn' => 'it', 'claim' => 'Chi la controlla'], 'curated' => ['featured' => true, 'blurb' => 'Leggilo']]);
        $en = $this->row('dune', ['translation_key' => 'dune', 'fields' => ['isbn' => 'en', 'claim' => 'Who controls it', 'dropped' => 1], 'curated' => ['featured' => true, 'blurb' => 'Read it'], 'fingerprint' => 'f']);
        $alone = $this->row('alone');

        $this->migrate();

        $this->assertSame([$en, $alone], DB::table('entries')->orderBy('id')->pluck('id')->all());
        $header = DB::table('entries')->find($en);
        $this->assertSame(['dune', '{"isbn":"en","dropped":1}', '{"featured":true}', '2026-01-01 00:00:00'], [$header->translation_key, $header->fields, $header->curated, $header->published_at]);
        $this->assertSame(['id', 'type', 'translation_key', 'fields', 'curated', 'published_at', 'author_id', 'created_at', 'updated_at', 'deleted_at'], Schema::getColumnListing('entries'));

        $versions = DB::table('entry_versions')->where('entry_id', $en)->get()->keyBy('language');
        $this->assertSame(['dune', '{"claim":"Who controls it"}', '{"blurb":"Read it"}', 'f', 1, 1], [$versions['en']->slug, $versions['en']->fields, $versions['en']->curated, $versions['en']->fingerprint, $versions['en']->is_original, $versions['en']->published]);
        $this->assertSame(['duna', '{"claim":"Chi la controlla"}', '{"blurb":"Leggilo"}', 0], [$versions['it']->slug, $versions['it']->fields, $versions['it']->curated, $versions['it']->is_original]);
        $this->assertSame('2026-02-01 00:00:00', $versions['it']->updated_at);
        $this->assertSame($versions['en']->text_hash, tap(EntryVersion::where('language', 'en')->first())->touch()->text_hash, 'a version saved again with the same text has the same hash');
        $this->assertNotSame($it, $en);
    }

    public function test_the_api_answers_the_same_content_after_the_move(): void
    {
        $en = $this->row('dune', ['translation_key' => 'k', 'body' => 'Text', 'fields' => ['isbn' => '1']]);
        $this->row('duna', ['translation_key' => 'k', 'language' => 'it', 'fields' => ['isbn' => '1']]);
        $from = $this->row('messiah', ['fields' => ['isbn' => '2']]);
        $this->link($from, 'related', 0, $en);

        $this->migrate();

        $answer = $this->getJson('/api/v2/entries/book/duna?language=en')->assertOk()->json();
        $this->assertSame(['dune', 'Dune', 'en', 'Text', '1'], [$answer['slug'], $answer['title'], $answer['language'], $answer['body'], $answer['fields']['isbn']]);
        $this->assertSame([['language' => 'en', 'slug' => 'dune'], ['language' => 'it', 'slug' => 'duna']], $answer['translations']);
        $this->assertSame([['type' => 'book', 'slug' => 'duna', 'title' => 'Duna']], $this->getJson('/api/v2/entries/book/messiah?language=it')->json('fields.related'));
    }

    public function test_links_to_two_languages_of_a_content_become_one(): void
    {
        $en = $this->row('dune', ['translation_key' => 'k']);
        $it = $this->row('duna', ['translation_key' => 'k', 'language' => 'it']);
        $from = $this->row('messiah');
        $this->link($from, 'related', 0, $en);
        $this->link($from, 'related', 1, $it);
        $this->link($it, 'related', 0, $from);
        $this->link($en, 'related', 0, $it);

        $this->migrate();

        $this->assertSame([[$from, $en]], DB::table('entry_references')->get()->map(static fn ($r): array => [$r->entry_id, $r->target_entry_id])->all());
    }

    public function test_files_follow_their_field_and_the_copies_of_the_other_languages_go(): void
    {
        $en = $this->row('dune', ['translation_key' => 'k']);
        $it = $this->row('duna', ['translation_key' => 'k', 'language' => 'it']);
        $kept = $this->file($en, 'cover', 'https://source.test/a.png');
        $this->file($it, 'cover', 'https://source.test/a.png');
        $scan = $this->file($it, 'scans', null);

        $this->migrate();

        $version = DB::table('entry_versions')->where('language', 'it')->value('id');
        $this->assertSame(
            [$kept => ['App\Models\Entry', $en], $scan => ['App\Models\EntryVersion', $version]],
            DB::table('media')->orderBy('id')->get()->mapWithKeys(static fn ($m): array => [$m->id => [$m->model_type, $m->model_id]])->all(),
        );
    }

    public function test_what_is_in_the_bin_stays_there(): void
    {
        $gone = $this->row('gone', ['deleted_at' => '2026-03-01 00:00:00']);
        $live = $this->row('live', ['translation_key' => 'k', 'language' => 'it']);
        $this->row('old', ['translation_key' => 'k', 'language' => 'it', 'deleted_at' => '2026-03-01 00:00:00']);

        $this->migrate();

        $this->assertSame([$gone => '2026-03-01 00:00:00', $live => null], DB::table('entries')->orderBy('id')->pluck('deleted_at', 'id')->all());
        $this->assertSame(['gone' => '2026-03-01 00:00:00', 'live' => null, 'old' => '2026-03-01 00:00:00'], DB::table('entry_versions')->orderBy('slug')->pluck('deleted_at', 'slug')->all());
    }

    public function test_a_draft_original_does_not_hide_its_published_translation(): void
    {
        $this->row('dune', ['translation_key' => 'k', 'published_at' => null]);
        $this->row('duna', ['translation_key' => 'k', 'language' => 'it', 'published_at' => '2026-01-05 00:00:00']);

        $this->migrate();

        $this->assertSame(['2026-01-05 00:00:00'], DB::table('entries')->pluck('published_at')->all());
        $this->assertSame(['duna'], $this->getJson('/api/v2/entries/book?language=en')->json('data.*.slug'));
    }

    public function test_it_stops_on_a_language_that_is_not_declared(): void
    {
        $this->row('dune', ['language' => 'fr']);
        $this->assertRefused('the language "fr" is not in GLLHUB_LANGUAGES');
    }

    public function test_it_stops_on_two_rows_of_a_content_in_one_language(): void
    {
        $this->row('dune', ['translation_key' => 'k']);
        $this->row('dune-2', ['translation_key' => 'k']);
        $this->assertRefused('more than one row in "en"');
    }

    public function test_it_stops_on_curated_values_that_disagree(): void
    {
        $this->row('dune', ['translation_key' => 'k', 'curated' => ['position' => 1]]);
        $this->row('duna', ['translation_key' => 'k', 'language' => 'it', 'curated' => ['position' => 2]]);
        $this->assertRefused('the curated value "position" belongs to the content');
    }

    public function test_it_stops_on_curated_links_that_disagree_but_not_on_two_languages_of_one_target(): void
    {
        $en = $this->row('dune', ['translation_key' => 'k']);
        $it = $this->row('duna', ['translation_key' => 'k', 'language' => 'it']);
        $targetEn = $this->row('target', ['translation_key' => 't']);
        $targetIt = $this->row('bersaglio', ['translation_key' => 't', 'language' => 'it']);
        $other = $this->row('other');
        $this->link($en, 'sequel', 0, $targetEn);
        $this->link($it, 'sequel', 0, $other);
        $this->assertRefused('the curated value "sequel" belongs to the content');

        DB::table('entry_references')->where('entry_id', $it)->update(['target_entry_id' => $targetIt]);
        $this->migrate();
        $this->assertSame([[$en, $targetEn]], DB::table('entry_references')->get()->map(static fn ($r): array => [$r->entry_id, $r->target_entry_id])->all());
    }

    public function test_it_stops_on_a_file_a_person_put_on_a_translation(): void
    {
        $this->row('dune', ['translation_key' => 'k']);
        $this->file($this->row('duna', ['translation_key' => 'k', 'language' => 'it']), 'cover', null);
        $this->assertRefused('a person uploaded "a.png" in "cover"');
    }

    public function test_it_stops_on_a_translation_that_waits_for_a_later_date(): void
    {
        $this->row('dune', ['translation_key' => 'k']);
        $this->row('duna', ['translation_key' => 'k', 'language' => 'it', 'published_at' => now()->addYear()->format('Y-m-d H:i:s')]);
        $this->assertRefused('in the future, while another language is already published');
    }

    public function test_it_stops_on_a_type_that_is_not_installed(): void
    {
        $this->row('dune', ['type' => 'film']);
        $this->assertRefused('the type "film" is not installed');
    }
}
