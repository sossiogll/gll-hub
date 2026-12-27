<?php

declare(strict_types=1);

namespace App\Content;

/** Where an entry from a source ended up. */
final readonly class StoredVersion
{
    /** @param bool $original the content's own values, files and links are this version's */
    public function __construct(
        public int $entryId,
        public int $versionId,
        public WriteOutcome $outcome,
        public bool $original,
    ) {
    }
}
