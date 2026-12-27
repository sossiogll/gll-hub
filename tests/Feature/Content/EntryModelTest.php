<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Models\Entry;
use App\Models\EntryVersion;
use App\Models\PackageSetting;
use App\Models\SourceInstance;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\HubTestCase;

final class EntryModelTest extends HubTestCase
{
    private function version(array $attributes = []): EntryVersion
    {
        return $this->makeVersion($attributes + ['slug' => 'dune']);
    }

    public function test_fields_and_curated_are_arrays_that_default_to_empty(): void
    {
        $entry = Entry::create(['type' => 'book'])->fresh();

        $this->assertSame([], $entry->fields);
        $this->assertSame([], $entry->curated);

        $entry->update(['fields' => ['isbn' => '1'], 'curated' => ['featured' => true]]);

        $this->assertSame(['isbn' => '1'], $entry->fresh()->fields);
        $this->assertSame(['featured' => true], $entry->fresh()->curated);
    }

    public function test_a_slug_is_unique_per_type_and_language_even_in_the_bin(): void
    {
        $first = $this->version();
        $this->version(['language' => 'it']);
        $this->version(['type' => 'essay']);

        $first->delete();

        $this->expectException(UniqueConstraintViolationException::class);
        $this->version();
    }

    public function test_a_version_of_a_source_is_unique_by_instance_and_external_id(): void
    {
        $instance = $this->makeInstance();
        $this->version(['slug' => 'a'])->forceFill(['source_instance_id' => $instance->id, 'external_id' => '1'])->save();
        // Entries written by hand have no instance and no external id, and any number of them is fine.
        $this->version(['slug' => 'b']);
        $this->version(['slug' => 'c']);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->version(['slug' => 'd'])->forceFill(['source_instance_id' => $instance->id, 'external_id' => '1'])->save();
    }

    public function test_a_content_has_one_live_version_per_language(): void
    {
        $this->version(['translation_key' => 'k']);
        $first = $this->version(['translation_key' => 'k', 'language' => 'it']);
        $first->delete();
        $this->version(['translation_key' => 'k', 'language' => 'it', 'slug' => 'duna']);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->version(['translation_key' => 'k', 'language' => 'it', 'slug' => 'duna-2']);
    }

    public function test_the_hash_of_the_text_follows_the_text_and_nothing_else(): void
    {
        $version = $this->version(['fields' => ['claim' => 'One'], 'curated' => ['blurb' => 'b']]);
        $hash = $version->text_hash;

        $version->update(['slug' => 'moved', 'published' => true, 'canonical_url' => 'https://books.test/1']);
        $this->assertSame($hash, $version->fresh()->text_hash);

        foreach (['title' => 'T', 'summary' => 'S', 'body' => 'B', 'fields' => ['claim' => 'Two'], 'curated' => ['blurb' => 'c']] as $column => $value) {
            $before = $version->text_hash;
            $version->update([$column => $value]);
            $this->assertNotSame($before, $version->text_hash, $column);
        }
    }

    public function test_deleting_a_content_for_good_takes_its_versions_and_their_files(): void
    {
        Storage::fake('public');
        $version = $this->version();
        $version->addMediaFromString('scan')->usingFileName('scan.txt')->toMediaCollection('scans');

        $version->entry->forceDelete();

        $this->assertSame([0, 0], [EntryVersion::withTrashed()->count(), DB::table('media')->count()]);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_removing_a_source_instance_keeps_its_content(): void
    {
        $instance = $this->makeInstance();
        $this->version()->forceFill(['source_instance_id' => $instance->id, 'external_id' => '1'])->save();

        $instance->delete();

        $this->assertNull(EntryVersion::sole()->source_instance_id);
        $this->assertTrue(Entry::sole()->isHandWritten());
    }

    public function test_media_has_a_collection_for_each_media_field_and_the_thumbnail(): void
    {
        $version = $this->version();
        $entry = $version->entry;

        $this->assertTrue($entry->getMediaCollection('cover')->singleFile, 'a single Media field keeps one file');
        $this->assertFalse($entry->getMediaCollection('gallery')->singleFile, 'a multiple Media field keeps many');
        $this->assertTrue($entry->getMediaCollection('thumbnail')->singleFile);
        $this->assertNull($entry->getMediaCollection('isbn'), 'only Media fields get a collection');
        $this->assertNull($entry->getMediaCollection('scans'), 'the files of a translatable field are not with the content');
        $this->assertNotNull($version->getMediaCollection('scans'));
        $this->assertNull($version->getMediaCollection('cover'));
    }

    public function test_an_entry_of_an_unknown_type_still_has_its_thumbnail(): void
    {
        $entry = $this->version(['type' => 'from-a-removed-package'])->entry;

        $this->assertNotNull($entry->getMediaCollection('thumbnail'));
        $this->assertNull($entry->getMediaCollection('cover'));
    }

    public function test_credentials_are_encrypted_at_rest_and_never_serialized(): void
    {
        $instance = $this->makeInstance(attributes: ['credentials' => ['token' => 'abc-secret-token']]);
        $package = PackageSetting::create(['package' => 'acme/library', 'settings' => ['a' => 1], 'credentials' => ['secret' => 'xyz-secret-value']]);

        foreach ([$instance, $package] as $model) {
            $this->assertArrayNotHasKey('credentials', $model->toArray());
            $this->assertStringNotContainsString('-secret-', $model->toJson());
        }
        $this->assertSame(['a' => 1], $package->toArray()['settings']);

        $this->assertStringNotContainsString('abc-secret-token', DB::table('source_instances')->value('credentials'));
        $this->assertStringNotContainsString('xyz-secret-value', DB::table('package_settings')->value('credentials'));
        $this->assertSame(['token' => 'abc-secret-token'], SourceInstance::find($instance->id)->credentials);
        $this->assertSame(['secret' => 'xyz-secret-value'], PackageSetting::find('acme/library')->credentials);
    }

    public function test_a_new_instance_is_enabled_and_pending(): void
    {
        $instance = SourceInstance::create(['package' => 'acme/library', 'source_key' => 'catalog', 'label' => 'L']);

        $fresh = $instance->fresh();
        $this->assertTrue($fresh->enabled);
        $this->assertSame('pending', $fresh->status->value);
        $this->assertSame([], $fresh->settings);
        $this->assertNull($fresh->credentials);
        $this->assertNull($fresh->interval_minutes);
        $this->assertNull($fresh->cursor);
    }
}
