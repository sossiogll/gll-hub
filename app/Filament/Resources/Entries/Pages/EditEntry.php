<?php

declare(strict_types=1);

namespace App\Filament\Resources\Entries\Pages;

use App\Content\EntryEditor;
use App\Content\InvalidEntry;
use App\Content\ReferenceStore;
use App\Filament\Resources\Entries\EntryForm;
use App\Filament\Resources\Entries\EntryFormState;
use App\Filament\Resources\Entries\EntryResource;
use App\Models\Entry;
use App\Models\EntryVersion;
use App\Packages\PackageRegistry;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Gll\Hub\Contracts\Content\ContentTypeDefinition;
use Gll\Hub\Contracts\Content\FieldType;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Url;

class EditEntry extends EditRecord
{
    protected static string $resource = EntryResource::class;

    /** The version shown; null = the original. */
    #[Url]
    public ?string $language = null;

    private ?EntryVersion $version = null;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        abort_if($this->language !== null && $this->version()->language !== $this->language, 404);
    }

    public function form(Schema $schema): Schema
    {
        return EntryForm::configure($schema, $this->definition(), $this->version());
    }

    public function version(): EntryVersion
    {
        return $this->version ??= $this->getRecord()->versions()->firstWhere('language', $this->language) ?? $this->getRecord()->originalVersion;
    }

    /** The form holds the content and its version together; references live in their own table. */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $version = $this->version();
        $data = $version->only(['title', 'slug', 'language', 'summary', 'body']) + [
            'published_at' => $data['published_at'],
            'fields' => $data['fields'] + $version->fields,
            'curated' => $data['curated'] + $version->curated,
        ];

        $targets = app(ReferenceStore::class)->targets($this->getRecord()->id);
        foreach ($this->definition()?->fields ?? [] as $field) {
            if ($field->type === FieldType::Reference) {
                $ids = $targets[$field->key] ?? [];
                $data[$field->curated ? 'curated' : 'fields'][$field->key] = $field->multiple ? $ids : ($ids[0] ?? null);
            }
        }

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Entry $record */
        $type = $this->definition();

        try {
            $this->version = app(EntryEditor::class)->update($this->version(), EntryFormState::input($type, $data, $this->version()));
            $this->language = $this->version->language;

            return $record->refresh();
        } catch (InvalidEntry $refused) {
            throw EntryFormState::refusal($refused, $type);
        }
    }

    protected function getHeaderActions(): array
    {
        $others = $this->getRecord()->versions->sortBy('language')->reject(fn (EntryVersion $v): bool => $v->is($this->version()));

        return [
            ...$others->map(fn (EntryVersion $v): Action => Action::make("language_{$v->id}")
                ->label($v->language)
                ->color('gray')
                ->url(EntryResource::getUrl('edit', ['record' => $this->getRecord(), 'language' => $v->language])))->values()->all(),
            DeleteAction::make()->visible(fn (): bool => $this->getRecord()->isHandWritten() && ! $this->getRecord()->trashed()),
            RestoreAction::make(),
            ForceDeleteAction::make()->visible(fn (): bool => $this->getRecord()->isHandWritten() && $this->getRecord()->trashed()),
        ];
    }

    private function definition(): ?ContentTypeDefinition
    {
        return app(PackageRegistry::class)->contentType($this->getRecord()->type);
    }
}
