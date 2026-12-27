<?php

declare(strict_types=1);

namespace App\Sync;

use App\Content\EntryWriter;
use App\Content\ImportRemoteMedia;
use App\Content\ReferenceStore;
use App\Content\RemoteMediaPruner;
use App\Content\Rules\Placement;
use App\Content\VersionRefused;
use App\Content\WriteOutcome;
use App\Models\SourceInstance;
use App\Packages\PackageRegistry;
use Gll\Hub\Contracts\Content\ContentTypeDefinition;
use Gll\Hub\Contracts\Content\EntryRules;
use Gll\Hub\Contracts\Content\FieldType;
use Gll\Hub\Contracts\Source\ExternalEntry;
use Gll\Hub\Contracts\Source\RemoteMedia;
use Gll\Hub\Contracts\Source\SourceDefinition;
use Psr\Log\LoggerInterface;

/**
 * The one way an entry from a source enters the store. An entry that breaks the contract's rules, that its source
 * could not read, or that would break the content it belongs to, is reported and left out, never fatal to the run;
 * what is stored for it stays as it is.
 */
final class EntryUpserter
{
    public function __construct(
        private readonly PackageRegistry $registry,
        private readonly EntryWriter $writer,
        private readonly ReferenceStore $references,
        private readonly RemoteMediaPruner $pruner,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function apply(SourceInstance $instance, SourceDefinition $source, ExternalEntry $entry, SyncReport $report): void
    {
        $violations = EntryRules::violations($source, array_values($this->registry->contentTypes()), $entry);
        if ($violations !== []) {
            $report->refusedByRules($entry->externalId, $entry->language, $violations);
            $this->logRefusal('Entry refused by the rules', $instance, $entry, ['violations' => $violations]);

            return;
        }
        if ($entry->refusal !== null) {
            $report->refusedBySource($entry->externalId, $entry->language, $entry->refusal);
            $this->logRefusal('Entry refused by its source', $instance, $entry, ['reason' => $entry->refusal]);

            return;
        }

        $type = $this->registry->contentType($entry->type);
        try {
            $stored = $this->writer->save($instance->id, $entry, $type);
        } catch (VersionRefused $refused) {
            $report->refusedByTheStore($refused->reason, $entry->externalId, $entry->language, $refused->getMessage());
            $this->logRefusal('Entry refused by the store', $instance, $entry, ['code' => $refused->reason, 'reason' => $refused->getMessage()]);

            return;
        }
        $report->wrote($stored->outcome);

        if ($stored->outcome === WriteOutcome::Unchanged) {
            return;
        }

        $files = $entry->media;
        if ($stored->original) {
            $this->references->replace($stored->entryId, $entry->references, $this->referenceFieldsOwnedBySource($type));
        } else {
            $files = array_values(array_filter($files, static fn (RemoteMedia $m): bool => Placement::isTranslatable($type, $m->field)));
        }
        $this->pruner->keepOnly($stored, $files);
        foreach ($files as $media) {
            ImportRemoteMedia::dispatch($stored->versionId, $media);
        }
    }

    /** @param array<string, mixed> $why */
    private function logRefusal(string $message, SourceInstance $instance, ExternalEntry $entry, array $why): void
    {
        $this->logger->warning($message, [
            'package' => $instance->package,
            'instance' => $instance->getKey(),
            'external_id' => $entry->externalId,
            'language' => $entry->language,
            ...$why,
        ]);
    }

    /**
     * A person may curate a Reference field too; a sync that replaced every reference of the entry would erase it.
     *
     * @return list<string>
     */
    private function referenceFieldsOwnedBySource(ContentTypeDefinition $type): array
    {
        $owned = [];
        foreach ($type->fields as $field) {
            if ($field->type === FieldType::Reference && ! $field->curated) {
                $owned[] = $field->key;
            }
        }

        return $owned;
    }
}
