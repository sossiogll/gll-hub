<?php

declare(strict_types=1);

namespace Tests;

use App\Content\Rules\Placement;
use App\Models\Entry;
use App\Models\EntryVersion;
use App\Models\SourceInstance;
use App\Packages\PackageRegistry;
use App\Sync\SourceSynchronizer;
use App\Sync\SyncReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\Book;
use Tests\Fixtures\LibraryPackage;
use Tests\Fixtures\Script;

/** A database, a registry holding only the fixture package, and a script for its sources. */
abstract class HubTestCase extends TestCase
{
    use RefreshDatabase;

    protected Script $script;

    protected PackageRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->script = new Script();
        $this->app->instance(Script::class, $this->script);

        $this->registry = new PackageRegistry();
        $this->registry->register(new LibraryPackage());
        $this->app->instance(PackageRegistry::class, $this->registry);
    }

    /** @param array<string, mixed> $attributes */
    protected function makeInstance(string $source = 'catalog', array $attributes = []): SourceInstance
    {
        // forceFill: status, cursor and the like are the core's to write, not mass-assignable.
        $instance = (new SourceInstance())->forceFill($attributes + [
            'package' => 'acme/library',
            'source_key' => $source,
            'label' => "Library {$source}",
            'settings' => ['shelf' => 'a'],
        ]);
        $instance->save();

        return $instance;
    }

    /**
     * A version written straight in the store, with its content: a new one, or the one that has the same key.
     *
     * @param array<string, mixed> $attributes of either of the two
     */
    protected function makeVersion(array $attributes): EntryVersion
    {
        $type = Book::definition();
        $attributes += ['type' => 'book', 'language' => 'en', 'title' => ucfirst($attributes['slug']), 'fields' => [], 'curated' => [], 'translation_key' => null, 'published_at' => null];
        $ofContent = array_flip(['type', 'translation_key', 'published_at', 'author_id']);

        $entry = $attributes['translation_key'] === null ? null : Entry::where('type', $attributes['type'])->firstWhere('translation_key', $attributes['translation_key']);
        $original = $entry === null;
        $entry ??= Entry::create([
            'fields' => Placement::shared($type, $attributes['fields']),
            'curated' => Placement::shared($type, $attributes['curated']),
        ] + array_intersect_key($attributes, $ofContent));

        $version = (new EntryVersion())->forceFill([
            'entry_id' => $entry->id,
            'type' => $entry->type,
            'is_original' => $original,
            'published' => $attributes['published_at'] !== null,
            'fields' => Placement::translatable($type, $attributes['fields']),
            'curated' => Placement::translatable($type, $attributes['curated']),
        ] + array_diff_key($attributes, $ofContent));
        $version->save();

        return $version;
    }

    /** The version of an entry of a source. */
    protected function versionOf(string $externalId): EntryVersion
    {
        return EntryVersion::where('external_id', $externalId)->sole();
    }

    /** @param list<string>|null $externalIds */
    protected function sync(SourceInstance $instance, ?array $externalIds = null): SyncReport
    {
        return $this->app->make(SourceSynchronizer::class)->run($instance, $externalIds);
    }
}
