<?php

declare(strict_types=1);

namespace App\Content\Reading;

use App\Models\EntryReference;

/**
 * Resolved references as readers see them: each target in the language asked for when it has it. What is unresolved or
 * not published is not listed.
 */
final class ReferenceReader
{
    public function __construct(private readonly TranslationPreference $preference)
    {
    }

    /**
     * @param list<int> $entryIds
     * @return array<int, array<string, list<array{type: string, slug: string, title: string}>>> by entry id, by field
     */
    public function of(array $entryIds, string $language): array
    {
        $references = EntryReference::whereIn('entry_id', $entryIds)
            ->whereNotNull('target_entry_id')
            ->orderBy('position')
            ->get(['entry_id', 'field', 'target_entry_id'])
            // A source may name two languages of one content.
            ->unique(static fn (EntryReference $r): string => "{$r->entry_id} {$r->field} {$r->target_entry_id}");

        $targets = $references->isEmpty() ? collect() : $this->preference->best($language)
            ->whereIn('entries.id', $references->pluck('target_entry_id')->unique())
            ->get(['entry_versions.entry_id', 'entry_versions.type', 'entry_versions.slug', 'entry_versions.title'])
            ->keyBy('entry_id');

        $shaped = [];
        foreach ($references as $reference) {
            $target = $targets[$reference->target_entry_id] ?? null;
            if ($target !== null) {
                $shaped[$reference->entry_id][$reference->field][] = ['type' => $target->type, 'slug' => $target->slug, 'title' => $target->title];
            }
        }

        return $shaped;
    }
}
