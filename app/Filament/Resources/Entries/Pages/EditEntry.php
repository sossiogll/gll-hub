<?php

declare(strict_types=1);

namespace App\Filament\Resources\Entries\Pages;

use App\Content\EntryEditor;
use App\Content\InvalidEntry;
use App\Content\Reading\Languages;
use App\Content\ReferenceStore;
use App\Filament\Resources\Entries\EntryForm;
use App\Filament\Resources\Entries\EntryFormState;
use App\Filament\Resources\Entries\EntryResource;
use App\Models\Entry;
use App\Models\EntryVersion;
use Closure;
use App\Packages\PackageRegistry;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Gll\Hub\Contracts\Content\ContentTypeDefinition;
use Gll\Hub\Contracts\Content\FieldType;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/** A content, one language at a time. A declared language it lacks opens as an empty translation. */
class EditEntry extends EditRecord
{
    protected static string $resource = EntryResource::class;

    /** The language shown; null = the original's. */
    #[Url]
    public ?string $language = null;

    /** The hash of the original's text the person has before them: what a translation is saved or confirmed against. */
    #[Locked]
    public string $original = '';

    private ?EntryVersion $version = null;

    private bool $translated = false;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $declared = $this->language === null || in_array($this->language, app(Languages::class)->available(), true);
        abort_unless($declared || $this->version()->exists, 404);
        $this->original = $this->getRecord()->originalVersion->text_hash;

        parent::mount($record);
    }

    public function form(Schema $schema): Schema
    {
        return EntryForm::configure($schema, $this->definition(), $this->version());
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.entries.languages')->viewData(fn (): array => ['languages' => $this->languages()]),
            Callout::make(fn (): string => "Written by {$this->version()->openDraft?->program}")
                ->description(fn (): string => $this->version()->is_original
                    ? 'Nobody else sees it until you give it a date. From your first save it is yours, and the program cannot change it.'
                    : 'Nobody else sees it until you publish it. From your first save it is yours, and the program cannot change it.')
                ->info()
                ->visible(fn (): bool => $this->version()->openDraft !== null),
            $this->getFormContentComponent(),
            $this->getRelationManagersContentComponent(),
        ]);
    }

    public function version(): EntryVersion
    {
        /** @var Entry $entry */
        $entry = $this->getRecord();

        return $this->version ??= match ($this->language) {
            null => $entry->originalVersion,
            default => $entry->versions()->firstWhere('language', $this->language) ?? app(EntryEditor::class)->draft($entry, $this->language),
        };
    }

    /** The form holds the content and its version together; references live in their own table. */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $version = $this->version();
        $text = static fn (EntryVersion $v): array => $v->only(['title', 'slug', 'language', 'summary', 'body', 'published', 'fields']);
        $data = [
            ...$text($version),
            'published_at' => $data['published_at'],
            'fields' => $data['fields'] + $version->fields,
            'curated' => $data['curated'] + $version->curated,
            EntryForm::ORIGINAL => $version->isTranslationByHand() ? $text($this->getRecord()->originalVersion) : [],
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
        $version = $this->version();
        $input = EntryFormState::input($type, $data, $version);
        $editor = app(EntryEditor::class);

        try {
            $this->translated = ! $version->exists || $version->trashed();
            $this->version = $this->translated
                ? $editor->translate($version, $input, $this->original)
                : $editor->update($version, $input);
            $this->language = $this->version->language;

            return $record->refresh();
        } catch (InvalidEntry $refused) {
            throw EntryFormState::refusal($refused, $type);
        }
    }

    /** A translation just stored has more to show than the empty form it came from: its files, its actions. */
    protected function getRedirectUrl(): ?string
    {
        return $this->translated ? EntryResource::getUrl('edit', ['record' => $this->getRecord(), 'language' => $this->language]) : null;
    }

    protected function getHeaderActions(): array
    {
        $stored = fn (): bool => $this->version()->isTranslationByHand() && $this->version()->exists && ! $this->version()->trashed();

        return [
            Action::make('confirm')
                ->label('Translation is up to date')
                ->icon(Heroicon::Check)
                ->color('warning')
                ->visible(fn (): bool => $stored() && $this->version()->isToReview($this->getRecord()->originalVersion))
                ->action(fn () => $this->orSayWhy(function (EntryEditor $editor): void {
                    $editor->confirm($this->version(), $this->original);
                    Notification::make()->success()->title('Confirmed against the original shown here')->send();
                })),
            Action::make('discard')
                ->label('Put this translation in the bin')
                ->icon(Heroicon::Trash)
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription('The other languages stay. If a source gives this language, its text takes the place of yours at the next sync. Opening this language again brings back what you wrote.')
                ->visible($stored)
                ->action(fn () => $this->orSayWhy(function (EntryEditor $editor): void {
                    $editor->discard($this->version());
                    $this->redirect(EntryResource::getUrl('edit', ['record' => $this->getRecord()]));
                })),
            DeleteAction::make()->visible(fn (): bool => $this->getRecord()->isHandWritten() && ! $this->getRecord()->trashed()),
            RestoreAction::make(),
            ForceDeleteAction::make()->visible(fn (): bool => $this->getRecord()->isHandWritten() && $this->getRecord()->trashed()),
        ];
    }

    /** @param Closure(EntryEditor): void $action */
    private function orSayWhy(Closure $action): void
    {
        try {
            $action(app(EntryEditor::class));
        } catch (InvalidEntry $refused) {
            Notification::make()->danger()->title('Not done')->body($refused->getMessage())->send();
        }
    }

    /** @return list<array{label: string, url: string, active: bool, icon: Heroicon|null, badge: string|null, color: string}> */
    private function languages(): array
    {
        /** @var Entry $entry */
        $entry = $this->getRecord();
        $versions = $entry->versions()->with('openDraft')->get()->keyBy('language');
        // A version may be in a language that is no longer declared: it is still there to be seen.
        $languages = array_unique([...app(Languages::class)->available(), ...$versions->keys()]);

        return array_map(function (string $language) use ($entry, $versions): array {
            $version = $versions->get($language);
            $state = $version === null ? ['label' => null, 'color' => 'gray'] : EntryResource::stateOf($version, $entry->originalVersion);

            return [
                'label' => $version === null ? "Translate into {$language}" : $language,
                'url' => EntryResource::getUrl('edit', ['record' => $entry, 'language' => $language]),
                'active' => $this->version()->language === $language,
                'icon' => $version === null ? Heroicon::Plus : null,
                'badge' => $state['label'],
                'color' => $state['color'],
            ];
        }, array_values($languages));
    }

    private function definition(): ?ContentTypeDefinition
    {
        return app(PackageRegistry::class)->contentType($this->getRecord()->type);
    }
}
