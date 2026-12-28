<?php

declare(strict_types=1);

namespace App\Filament\Resources\Entries;

use App\Content\Reading\Languages;
use App\Filament\Resources\Entries\Pages\CreateEntry;
use App\Filament\Resources\Entries\Pages\EditEntry;
use App\Filament\Resources\Entries\Pages\ListEntries;
use App\Filament\Resources\Entries\RelationManagers\ReferencedByRelationManager;
use App\Models\Entry;
use App\Models\EntryVersion;
use App\Models\SourceInstance;
use App\Packages\PackageRegistry;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Navigation\NavigationItem;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use UnitEnum;

use function Filament\Support\original_request;

/**
 * Every content of every type, in one resource, one line each whatever its languages. What a type is called and what
 * fields it has come from the registry, so a package adds a type to the admin by being installed.
 */
class EntryResource extends Resource
{
    public const ALL = '_all';

    protected static ?string $model = Entry::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'Content';

    protected static ?string $modelLabel = 'entry';

    protected static ?string $pluralModelLabel = 'entries';

    public static function getEloquentQuery(): Builder
    {
        // The trashed filter decides what is shown.
        return parent::getEloquentQuery()->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function getRecordTitle(?Model $record): string|Htmlable|null
    {
        /** @var Entry|null $record */
        return $record?->originalVersion?->title;
    }

    /** One item per content type, pointing at the list scoped to it. */
    public static function getNavigationItems(): array
    {
        $items = [];
        $sort = 0;
        foreach (app(PackageRegistry::class)->contentTypes() as $key => $type) {
            $items[] = NavigationItem::make($type->pluralLabel)
                ->key(static::class . ':' . $key)
                ->group(static::getNavigationGroup())
                ->icon(static::getNavigationIcon())
                ->sort($sort++)
                ->isActiveWhen(static fn (): bool => original_request()->routeIs(static::getRouteBaseName() . '.*') && original_request()->query('tab') === $key)
                ->url(static::getUrl('index', ['tab' => $key]));
        }

        return $items;
    }

    public static function form(Schema $schema): Schema
    {
        // The fields depend on the type of the entry, so each page builds its form (see EntryForm).
        return $schema;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with(['originalVersion.openDraft', 'versions.openDraft']))
            ->columns([
                TextColumn::make('originalVersion.title')->label('Title')->searchable(query: self::searchTitles(...))->sortable()->limit(60),
                TextColumn::make('type')
                    ->badge()
                    ->formatStateUsing(static fn (string $state): string => app(PackageRegistry::class)->contentType($state)?->label ?? $state)
                    ->toggleable(),
                TextColumn::make('versions.language')
                    ->label('Languages')
                    ->badge()
                    ->color(static fn (string $state, Entry $record): string => self::stateOf($record->versions->firstWhere('language', $state), $record->originalVersion)['color']),
                TextColumn::make('originalVersion.sourceInstance.label')->label('Origin')->placeholder(static fn (Entry $record): string => $record->originalVersion->openDraft === null ? 'Written by hand' : "Written by {$record->originalVersion->openDraft->program}"),
                TextColumn::make('published_at')->dateTime()->sortable()->placeholder('Not published'),
                TextColumn::make('originalVersion.synced_at')->label('Synced at')->dateTime()->sortable()->placeholder('Never'),
            ])
            ->defaultSort('updated_at', 'desc')
            ->filters([
                TrashedFilter::make(),
                SelectFilter::make('missing')
                    ->label('Missing in')
                    ->options(static fn (): array => array_combine(app(Languages::class)->available(), app(Languages::class)->available()))
                    ->query(static fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                        ? $query
                        : $query->whereDoesntHave('versions', static fn (Builder $q): Builder => $q->where('language', $data['value']))),
                Filter::make('review')
                    ->label('Translations to review')
                    ->toggle()
                    ->query(static fn (Builder $query): Builder => $query->whereHas('versions', static fn (Builder $q): Builder => $q->toReview())),
                Filter::make('programs')
                    ->label('Drafts from programs')
                    ->toggle()
                    ->query(static fn (Builder $query): Builder => $query->whereHas('versions', static fn (Builder $q): Builder => $q->whereHas('openDraft'))),
                SelectFilter::make('origin')
                    ->options(static fn (): array => ['hand' => 'Written by hand'] + SourceInstance::query()->orderBy('label')->pluck('label', 'id')->all())
                    ->query(static function (Builder $query, array $data): Builder {
                        $origin = $data['value'] ?? null;

                        return match (true) {
                            blank($origin) => $query,
                            $origin === 'hand' => $query->whereHas('originalVersion', static fn (Builder $q): Builder => $q->whereNull('source_instance_id')),
                            default => $query->whereHas('versions', static fn (Builder $q): Builder => $q->withTrashed()->where('source_instance_id', $origin)),
                        };
                    }),
            ])
            ->recordActions([
                EditAction::make(),
                // A synced entry deleted here would be brought back by the next sync, so only the person's can be removed.
                DeleteAction::make()->visible(static fn (Entry $record): bool => $record->isHandWritten() && ! $record->trashed()),
                RestoreAction::make(),
                ForceDeleteAction::make()->visible(static fn (Entry $record): bool => $record->isHandWritten() && $record->trashed()),
            ]);
    }

    /**
     * How a version stands, the same in the list and on its page.
     *
     * @return array{label: string|null, color: string}
     */
    public static function stateOf(EntryVersion $version, EntryVersion $original): array
    {
        return match (true) {
            $version->openDraft !== null => ['label' => "from {$version->openDraft->program}", 'color' => 'info'],
            ! $version->published => ['label' => 'draft', 'color' => 'gray'],
            $version->isToReview($original) => ['label' => 'to review', 'color' => 'warning'],
            $version->is_original => ['label' => 'original', 'color' => 'primary'],
            default => ['label' => null, 'color' => 'success'],
        };
    }

    public static function getRelations(): array
    {
        return [ReferencedByRelationManager::class];
    }

    /**
     * A title in any language finds the content.
     *
     * @param Builder<Entry> $query
     * @return Builder<Entry>
     */
    private static function searchTitles(Builder $query, string $search): Builder
    {
        return $query->whereHas('versions', static fn (Builder $q): Builder => $q->where('title', 'like', '%' . addcslashes($search, '%_\\') . '%'));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEntries::route('/'),
            'create' => CreateEntry::route('/create'),
            'edit' => EditEntry::route('/{record}/edit'),
        ];
    }
}
