<?php

declare(strict_types=1);

namespace App\Filament\Resources\Entries\RelationManagers;

use App\Filament\Resources\Entries\EntryResource;
use App\Models\EntryReference;
use App\Packages\PackageRegistry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** The contents that link to this one, by any field. A link is written where it starts, so here they are only shown. */
class ReferencedByRelationManager extends RelationManager
{
    protected static string $relationship = 'referencedBy';

    protected static ?string $title = 'Linked from';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $type = static fn (EntryReference $record) => app(PackageRegistry::class)->contentType($record->entry->type);

        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->whereHas('entry')->with('entry.originalVersion'))
            ->columns([
                TextColumn::make('entry.originalVersion.title')->label('Title')->limit(60),
                TextColumn::make('entry.type')->label('Type')->badge()->formatStateUsing(static fn (EntryReference $record): string => $type($record)?->label ?? $record->entry->type),
                TextColumn::make('field')->label('By')->formatStateUsing(static fn (EntryReference $record): string => $type($record)?->field($record->field)?->label ?? $record->field),
            ])
            ->recordUrl(static fn (EntryReference $record): string => EntryResource::getUrl('edit', ['record' => $record->entry_id]))
            ->emptyStateHeading('Nothing links to it');
    }
}
