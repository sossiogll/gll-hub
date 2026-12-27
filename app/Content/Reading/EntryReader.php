<?php

declare(strict_types=1);

namespace App\Content\Reading;

use App\Models\EntryReference;
use App\Models\EntryVersion;
use Gll\Hub\Contracts\Content\ContentTypeDefinition;
use Illuminate\Database\Eloquent\Collection;

/** Finds what the API serves: only what is published, one version per content. */
final class EntryReader
{
    public function __construct(private readonly TranslationPreference $preference)
    {
    }

    /**
     * @param list<SortKey> $sort
     * @param int|null $refersTo only the contents with a link to this one, by any field
     * @return array{0: Collection<int, EntryVersion>, 1: int} the page, and the total across pages
     */
    public function page(string $type, string $language, array $sort, ContentTypeDefinition $definition, int $page, int $perPage, ?int $refersTo = null): array
    {
        $best = $this->preference->best($language)->where('entries.type', $type);
        if ($refersTo !== null) {
            $best->whereIn('entries.id', EntryReference::where('target_entry_id', $refersTo)->select('entry_id'));
        }

        return [
            EntrySort::apply((clone $best), $definition, $sort)->forPage($page, $perPage)->get(),
            (clone $best)->count(),
        ];
    }

    /** A slug may belong to any language. */
    public function find(string $type, string $slug, string $language): ?EntryVersion
    {
        $entryId = $this->entryId($type, $slug, $language);

        return $entryId === null ? null : $this->preference->best($language)->where('entries.id', $entryId)->first();
    }

    /** The content a slug leads to. The language asked for wins when several contents share it. */
    public function entryId(string $type, string $slug, string $language): ?int
    {
        return EntryVersion::visible()
            ->where('entry_versions.type', $type)
            ->where('entry_versions.slug', $slug)
            ->orderByRaw('CASE WHEN entry_versions.language = ? THEN 0 ELSE 1 END', [$language])
            ->orderBy('entry_versions.id')
            ->value('entry_versions.entry_id');
    }
}
