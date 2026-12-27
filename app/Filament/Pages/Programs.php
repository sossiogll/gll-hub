<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Content\DraftTokens;
use App\Models\Draft;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Laravel\Sanctum\PersonalAccessToken;
use UnitEnum;

/** Which programs may write drafts, until when. A token is shown once, when it is made. */
class Programs extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?string $title = 'Programs';

    protected ?string $subheading = 'A program with a token can write drafts through the API. It cannot publish, change what is published or open this panel.';

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(PersonalAccessToken::query())
            ->columns([
                TextColumn::make('name')->label('Program')->searchable(),
                TextColumn::make('open')
                    ->label('Drafts waiting for you')
                    ->state(static fn (PersonalAccessToken $record): int => Draft::open()->where('program', $record->name)->count()),
                TextColumn::make('created_at')->label('Created')->dateTime()->sortable(),
                TextColumn::make('expires_at')
                    ->label('Valid until')
                    ->dateTime()
                    ->sortable()
                    ->color(static fn (PersonalAccessToken $record): ?string => $record->expires_at->isPast() ? 'danger' : null),
            ])
            ->defaultSort('expires_at')
            ->emptyStateHeading('No program can write here')
            ->recordActions([
                Action::make('revoke')
                    ->icon(Heroicon::Trash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('The program stops at once. Its drafts stay.')
                    ->action(static fn (PersonalAccessToken $record) => $record->delete()),
            ]);
    }

    protected function getHeaderActions(): array
    {
        $max = (int) config('gllhub.drafts.token_days');

        return [
            Action::make('create')
                ->label('New token')
                ->schema([
                    TextInput::make('program')
                        ->required()
                        ->maxLength(DraftTokens::MAX_NAME)
                        ->helperText('The same name as an older token goes on with the same drafts.'),
                    TextInput::make('days')->label('Valid for, in days')->integer()->required()->minValue(1)->maxValue($max)->default($max),
                ])
                ->action(fn (array $data) => $this->replaceMountedAction('show', [
                    'token' => DraftTokens::issue(auth()->user(), $data['program'], (int) $data['days']),
                ])),
        ];
    }

    public function showAction(): Action
    {
        return Action::make('show')
            ->modalHeading('Copy the token now')
            ->modalDescription('It is not stored and cannot be shown again. Whoever has it can write drafts here.')
            ->schema([TextInput::make('token')->readOnly()->copyable()])
            ->fillForm(static fn (array $arguments): array => ['token' => $arguments['token']])
            ->closeModalByClickingAway(false)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('I have copied it');
    }
}
