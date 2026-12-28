<?php

declare(strict_types=1);

namespace App\Content\Reading;

use App\Models\EntryVersion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/** Which version stands for a content in a language: the one asked for, then the main one, then the original. */
final class TranslationPreference
{
    public function __construct(private readonly Languages $languages)
    {
    }

    /** @return Builder<EntryVersion> one visible version per content, joined to its header */
    public function best(string $requested): Builder
    {
        $main = $this->languages->default();

        return EntryVersion::visible()->where('entry_versions.id', '=', static fn (QueryBuilder $best) => $best
            ->select('candidate.id')
            ->from('entry_versions as candidate')
            ->whereColumn('candidate.entry_id', 'entries.id')
            ->whereNull('candidate.deleted_at')
            ->where('candidate.published', true)
            ->orderByRaw('CASE WHEN candidate.language = ? THEN 0 WHEN candidate.language = ? THEN 1 ELSE 2 END', [$requested, $main])
            ->orderByDesc('candidate.is_original')
            ->orderBy('candidate.id')
            ->limit(1));
    }
}
