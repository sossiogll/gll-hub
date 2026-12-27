<?php

use App\Content\Reading\Languages;
use App\Content\Rules\Placement;
use App\Models\EntryVersion;
use App\Packages\PackageRegistry;
use Gll\Hub\Contracts\Content\ContentTypeDefinition;
use Gll\Hub\Contracts\Content\Field;
use Gll\Hub\Contracts\Content\FieldType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * One row per language becomes one header per content and one version per language (ADR 0006).
 *
 * It moves real content, so it first looks for every case it could not move without losing something, and stops with
 * the whole list before writing anything. There is no way back but the backup.
 */
return new class extends Migration
{
    private const HEADER = 'App\Models\Entry';
    private const VERSION = 'App\Models\EntryVersion';

    public function up(): void
    {
        $contents = $this->contents();
        $problems = $this->problems($contents);
        if ($problems !== []) {
            throw new RuntimeException("The contents were not moved and nothing was changed. Fix these first:\n- " . implode("\n- ", $problems));
        }

        Schema::table('entries', static fn (Blueprint $table) => $table->unique(['id', 'type']));
        $this->createVersions();

        try {
            $orphans = DB::transaction(function () use ($contents): array {
                $expected = $this->census($contents);
                $orphans = [];
                foreach ($contents as $rows) {
                    array_push($orphans, ...$this->move($rows));
                }
                $this->moveLinks($contents);
                $this->verify($expected);

                return $orphans;
            });
        } catch (Throwable $e) {
            Schema::drop('entry_versions');
            Schema::table('entries', static fn (Blueprint $table) => $table->dropUnique(['id', 'type']));

            throw $e;
        }

        $this->reduceEntries();
        // The copies a sync made for the other languages: their files go with the rows, through the media library.
        Media::whereIn('id', $orphans)->get()->each->delete();
    }

    public function down(): void
    {
        throw new RuntimeException('There is no way back from headers and versions: restore the backup taken before the migration.');
    }

    /** @return list<Collection<int, stdClass>> the rows of each content, the original first */
    private function contents(): array
    {
        $rows = DB::table('entries')->orderBy('id')->get(['id', 'type', 'slug', 'language', 'translation_key', 'curated', 'published_at', 'deleted_at']);
        if ($rows->isEmpty()) {
            return [];
        }

        $main = app(Languages::class)->default();
        $rank = static fn (stdClass $row): array => [$row->deleted_at !== null, $row->language !== $main, $row->id];

        return $rows
            ->groupBy(static fn (stdClass $row): string => $row->translation_key === null ? "id {$row->id}" : "key {$row->type} {$row->translation_key}")
            ->map(static fn (Collection $group): Collection => $group->sort(static fn (stdClass $a, stdClass $b): int => $rank($a) <=> $rank($b))->values())
            ->values()
            ->all();
    }

    /**
     * @param list<Collection<int, stdClass>> $contents
     * @return list<string>
     */
    private function problems(array $contents): array
    {
        $problems = [];
        foreach ($contents as $rows) {
            $type = $this->type($rows[0]->type);
            if ($type === null) {
                $problems[] = $this->names($rows) . ": the type \"{$rows[0]->type}\" is not installed, so what is translatable is not known; install its package";
                continue;
            }

            foreach ($rows as $row) {
                if (! in_array($row->language, app(Languages::class)->available(), true)) {
                    $problems[] = $this->name($row) . ": the language \"{$row->language}\" is not in GLLHUB_LANGUAGES";
                }
            }
            foreach ($rows->whereNull('deleted_at')->groupBy('language') as $language => $same) {
                if ($same->count() > 1) {
                    $problems[] = $this->names($same) . ": the content has more than one row in \"{$language}\"";
                }
            }
            array_push($problems, ...$this->disagreements($rows, $type), ...$this->uploads($rows, $type), ...$this->scheduled($rows));
        }

        return $problems;
    }

    /**
     * What a person curates belongs to the content: if the languages say different things, only a person can choose.
     *
     * @param Collection<int, stdClass> $rows
     * @return list<string>
     */
    private function disagreements(Collection $rows, ContentTypeDefinition $type): array
    {
        $links = $this->links($rows->pluck('id')->all(), array_map(
            static fn (Field $f): string => $f->key,
            array_filter($type->fields, static fn (Field $f): bool => $f->type === FieldType::Reference && $f->curated),
        ));
        $shared = fn (stdClass $row): array => array_filter(
            Placement::shared($type, json_decode($row->curated, true)) + ($links[$row->id] ?? []),
            static fn (mixed $value): bool => $value !== null && $value !== [],
        );

        $problems = [];
        $ofOriginal = $shared($rows[0]);
        foreach ($rows->slice(1) as $row) {
            $own = $shared($row);
            foreach (array_keys($own + $ofOriginal) as $key) {
                if (($own[$key] ?? null) != ($ofOriginal[$key] ?? null)) {
                    $problems[] = $this->names(collect([$rows[0], $row])) . ": the curated value \"{$key}\" belongs to the content and is not the same";
                }
            }
        }

        return $problems;
    }

    /**
     * @param Collection<int, stdClass> $rows
     * @return list<string>
     */
    private function uploads(Collection $rows, ContentTypeDefinition $type): array
    {
        $problems = [];
        foreach ($rows->slice(1) as $row) {
            foreach ($this->files($row->id) as $file) {
                if (! Placement::isTranslatable($type, $file->collection_name) && ! isset(json_decode($file->custom_properties, true)['source_url'])) {
                    $problems[] = $this->name($row) . ": a person uploaded \"{$file->file_name}\" in \"{$file->collection_name}\", which belongs to the content; move it to " . $this->name($rows[0]);
                }
            }
        }

        return $problems;
    }

    /**
     * A version is published or not; only the content has a date. A later date on one language cannot be kept.
     *
     * @param Collection<int, stdClass> $rows
     * @return list<string>
     */
    private function scheduled(Collection $rows): array
    {
        $now = now()->format('Y-m-d H:i:s');
        $dates = $rows->pluck('published_at')->filter();
        if (! $dates->contains(static fn (string $date): bool => $date <= $now)) {
            return [];
        }

        return $rows
            ->filter(static fn (stdClass $row): bool => $row->published_at !== null && $row->published_at > $now)
            ->map(fn (stdClass $row): string => $this->name($row) . ": it is dated {$row->published_at}, in the future, while another language is already published")
            ->values()
            ->all();
    }

    private function createVersions(): void
    {
        Schema::create('entry_versions', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('entry_id');
            // The header's, repeated only for the index on slugs; the foreign key below keeps the two equal.
            $table->string('type', 63);
            $table->string('language', 12);
            $table->string('slug', 190);
            $table->string('title', 500);
            $table->text('summary')->nullable();
            $table->longText('body')->nullable();
            $table->string('body_format', 16)->default('markdown');
            // The values of translatable fields only: what the source owns, and what the person owns.
            $table->json('fields');
            $table->json('curated');
            $table->boolean('is_original')->default(false);
            // What the source says of itself, to be told apart from an original the core had to choose.
            $table->boolean('original_at_source')->default(false);
            $table->boolean('published')->default(false);
            // The identity at the source; null when the version was written here. Nulled, not cascaded: deleting a
            // source keeps the content.
            $table->foreignId('source_instance_id')->nullable()->constrained('source_instances')->nullOnDelete();
            $table->string('external_id')->nullable();
            $table->string('fingerprint', 64)->nullable();
            $table->text('canonical_url')->nullable();
            $table->timestamp('source_updated_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->boolean('language_corrected')->default(false);
            // The hash of this version's text, and that of the original's when a person last confirmed the translation:
            // while the second is not the original's first, the translation is to review.
            $table->string('text_hash', 64);
            $table->string('translated_from', 64)->nullable();
            $table->timestamps();
            $table->softDeletes();
            // Null for a version in the bin, so it does not hold its language.
            $table->string('live_language', 12)->nullable()->virtualAs('CASE WHEN deleted_at IS NULL THEN language END');

            $table->foreign(['entry_id', 'type'])->references(['id', 'type'])->on('entries')->cascadeOnDelete();
            // The arbiters of concurrent writers.
            $table->unique(['entry_id', 'live_language']);
            $table->unique(['type', 'language', 'slug']);
            $table->unique(['source_instance_id', 'external_id']);
        });
    }

    /**
     * @param Collection<int, stdClass> $rows
     * @return list<int> the files that belong to no one any more
     */
    private function move(Collection $rows): array
    {
        $type = $this->type($rows[0]->type);
        $full = DB::table('entries')->whereIn('id', $rows->pluck('id'))->get()->keyBy('id');
        $original = $full[$rows[0]->id];
        $orphans = [];

        foreach ($rows as $row) {
            $row = $full[$row->id];
            $fields = Placement::translatable($type, json_decode($row->fields, true));
            $curated = Placement::translatable($type, json_decode($row->curated, true));
            $versionId = DB::table('entry_versions')->insertGetId([
                'entry_id' => $original->id,
                'is_original' => $row === $original,
                'published' => $row->published_at !== null,
                'fields' => json_encode($fields),
                'curated' => json_encode($curated),
                'text_hash' => EntryVersion::hashOfText($row->title, $row->summary, $row->body, $fields, $curated),
            ] + array_intersect_key((array) $row, array_flip([
                'type', 'language', 'slug', 'title', 'summary', 'body', 'body_format', 'source_instance_id', 'external_id',
                'fingerprint', 'canonical_url', 'source_updated_at', 'synced_at', 'created_at', 'updated_at', 'deleted_at',
            ])));

            foreach ($this->files($row->id) as $file) {
                if (Placement::isTranslatable($type, $file->collection_name)) {
                    DB::table('media')->where('id', $file->id)->update(['model_type' => self::VERSION, 'model_id' => $versionId]);
                } elseif ($row !== $original) {
                    $orphans[] = $file->id;
                }
            }
        }

        DB::table('entries')->where('id', $original->id)->update([
            'fields' => json_encode(Placement::shared($type, json_decode($original->fields, true))),
            'curated' => json_encode(Placement::shared($type, json_decode($original->curated, true))),
            // A content whose original is a draft but has a published translation is visible today, and stays so.
            'published_at' => $original->published_at ?? $full->pluck('published_at')->filter()->min(),
            'author_id' => $original->author_id ?? $full->pluck('author_id')->filter()->first(),
            'deleted_at' => $full->contains(static fn (stdClass $r): bool => $r->deleted_at === null) ? null : $full->max('deleted_at'),
        ]);

        return $orphans;
    }

    /**
     * Links between rows become links between headers. Two rows of one content are the same end, so a link to each
     * is one link; the rows that stop being headers go here, once nothing points at them.
     *
     * @param list<Collection<int, stdClass>> $contents
     */
    private function moveLinks(array $contents): void
    {
        foreach ($contents as $rows) {
            $others = $rows->slice(1)->pluck('id')->all();
            if ($others !== []) {
                DB::table('entry_references')->whereIn('target_entry_id', $others)->update(['target_entry_id' => $rows[0]->id]);
                DB::table('entries')->whereIn('id', $others)->delete();
            }
        }

        $kept = [];
        foreach (DB::table('entry_references')->whereNotNull('target_entry_id')->orderBy('position')->get(['id', 'entry_id', 'field', 'target_entry_id']) as $link) {
            $end = "{$link->entry_id} {$link->field} {$link->target_entry_id}";
            if (isset($kept[$end]) || $link->entry_id === $link->target_entry_id) {
                DB::table('entry_references')->where('id', $link->id)->delete();
            }
            $kept[$end] = true;
        }
    }

    /**
     * What must be there after the move, counted before it.
     *
     * @param list<Collection<int, stdClass>> $contents
     * @return array{contents: int, versions: list<string>, links: list<string>}
     */
    private function census(array $contents): array
    {
        $header = [];
        foreach ($contents as $rows) {
            foreach ($rows as $row) {
                $header[$row->id] = $rows[0]->id;
            }
        }

        $links = [];
        foreach (DB::table('entry_references')->whereNotNull('target_entry_id')->get(['entry_id', 'field', 'target_entry_id']) as $link) {
            $to = $header[$link->target_entry_id];
            // Only the original's links are kept, and a content does not link to itself.
            if ($header[$link->entry_id] === $link->entry_id && $to !== $link->entry_id) {
                $links[] = "{$link->entry_id} {$link->field} {$to}";
            }
        }

        return ['contents' => count($contents), 'versions' => $this->addresses('entries'), 'links' => $this->sorted($links)];
    }

    /** @param array{contents: int, versions: list<string>, links: list<string>} $expected */
    private function verify(array $expected): void
    {
        $links = DB::table('entry_references')->whereNotNull('target_entry_id')->get(['entry_id', 'field', 'target_entry_id'])
            ->map(static fn (stdClass $link): string => "{$link->entry_id} {$link->field} {$link->target_entry_id}")
            ->all();
        $found = ['contents' => DB::table('entries')->count(), 'versions' => $this->addresses('entry_versions'), 'links' => $this->sorted($links)];

        foreach ($expected as $what => $value) {
            if ($found[$what] !== $value) {
                throw new RuntimeException("The {$what} after the move are not those before it. The move was undone.");
            }
        }
    }

    /** @return list<string> */
    private function addresses(string $table): array
    {
        return $this->sorted(DB::table($table)->get(['type', 'language', 'slug', 'source_instance_id', 'external_id'])
            ->map(static fn (stdClass $row): string => implode(' ', (array) $row))
            ->all());
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function sorted(array $lines): array
    {
        $lines = array_values(array_unique($lines));
        sort($lines);

        return $lines;
    }

    private function reduceEntries(): void
    {
        Schema::table('entries', static function (Blueprint $table): void {
            $table->dropForeign(['source_instance_id']);
            $table->dropUnique(['source_instance_id', 'external_id']);
            $table->dropUnique(['type', 'language', 'slug']);
            $table->dropIndex(['translation_key']);
        });
        Schema::table('entries', static function (Blueprint $table): void {
            $table->dropColumn([
                'slug', 'title', 'summary', 'body', 'body_format', 'language', 'source_instance_id', 'external_id',
                'fingerprint', 'canonical_url', 'source_updated_at', 'synced_at',
            ]);
            // Two writers that bring two languages of a new content race on this one.
            $table->unique(['type', 'translation_key']);
        });
    }

    private function type(string $key): ?ContentTypeDefinition
    {
        return app(PackageRegistry::class)->contentType($key);
    }

    /** @return Collection<int, stdClass> */
    private function files(int $rowId): Collection
    {
        return DB::table('media')->where('model_type', self::HEADER)->where('model_id', $rowId)->get(['id', 'collection_name', 'file_name', 'custom_properties']);
    }

    /**
     * @param list<int> $rowIds
     * @param array<array-key, string> $fields
     * @return array<int, array<string, list<string>>> what each row points at, by field, whichever language of it
     */
    private function links(array $rowIds, array $fields): array
    {
        if ($fields === [] || count($rowIds) < 2) {
            return [];
        }

        $links = [];
        $rows = DB::table('entry_references')
            ->join('entries', 'entries.id', '=', 'entry_references.target_entry_id')
            ->whereIn('entry_references.entry_id', $rowIds)
            ->whereIn('entry_references.field', $fields)
            ->orderBy('entry_references.position')
            ->get(['entry_references.entry_id', 'entry_references.field', 'entries.id as target', 'entries.type', 'entries.translation_key']);
        foreach ($rows as $row) {
            $target = $row->translation_key === null ? "id {$row->target}" : "key {$row->type} {$row->translation_key}";
            $links[$row->entry_id][$row->field][$target] = $target;
        }

        return array_map(static fn (array $byField): array => array_map('array_values', $byField), $links);
    }

    private function name(stdClass $row): string
    {
        return "entry {$row->id} ({$row->type} \"{$row->slug}\", {$row->language})";
    }

    /** @param Collection<int, stdClass> $rows */
    private function names(Collection $rows): string
    {
        return $rows->map($this->name(...))->implode(' and ');
    }
};
