<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Livewire\PackageSettingsForm;
use App\Installation\InstallationFailed;
use App\Installation\InstallationProblem;
use App\Installation\PackageChanges;
use App\Installation\PackageInstaller;
use App\Installation\PublicPackages;
use App\Models\ChangeKind;
use App\Models\ChangeStatus;
use App\Models\Entry;
use App\Models\PackageChange;
use App\Models\SourceInstance;
use App\Models\WantedPackage;
use App\Packages\AcceptedPackage;
use App\Packages\PackageDiscovery;
use App\Packages\PackageRegistry;
use App\Packages\Provided;
use App\Webhooks\WebhookUrl;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * What the installed packages provide, which were refused and why, and the settings they share. Here a person also asks for
 * a package to be added, changed or removed; the scheduler does it, and this page shows how it went.
 */
class Packages extends Page implements HasTable
{
    use InteractsWithTable;

    private const CHANGES_SHOWN = 5;

    private const ATTEMPTS_PER_MINUTE = 5;

    /** The scheduler passes every minute: after this long without it, something is wrong. */
    private const LATE_MINUTES = 3;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?string $navigationLabel = 'Packages';

    protected static ?string $title = 'Packages';

    /** Why the search has no answer, when it has none. */
    private ?string $unanswered = null;

    public function content(Schema $schema): Schema
    {
        $registry = app(PackageRegistry::class);
        $wanted = WantedPackage::orderBy('name')->get()->toBase()->keyBy('name');
        $newest = app(PublicPackages::class)->newest($wanted->keys()->all());
        $sections = array_filter([$this->changes()]);

        foreach ($registry->packages() as $name => $package) {
            $sections[] = $this->accepted($package)->headerActions($this->changesOf($name, $wanted->get($name), $newest[$name] ?? null));
        }
        if ($registry->packages() === []) {
            $sections[] = Section::make('No package in use')->schema([
                TextEntry::make('none')->hiddenLabel()->state('Without packages gllHub has no content types and no sources.'),
            ]);
        }
        foreach ($registry->rejected() as $rejected) {
            $sections[] = $this->unused("Rejected: {$rejected->name}", 'The core does not run this package.', $rejected->name, $rejected->reasons)
                ->headerActions($this->changesOf($rejected->name, $wanted->get($rejected->name), $newest[$rejected->name] ?? null));
        }
        $shown = [...array_keys($registry->packages()), ...array_column($registry->rejected(), 'name')];
        foreach ($wanted->except($shown) as $name => $package) {
            $sections[] = $this->unused("Not in use: {$name}", "Version {$package->version} was installed.", $name, [
                $package->left_out ?? 'gllHub started without it.',
            ])->headerActions($this->changesOf($name, $package, $newest[$name] ?? null));
        }
        if (app(PackageChanges::class)->open()) {
            $sections[] = EmbeddedTable::make();
        }

        return $schema->components($sections);
    }

    /** Called by the page itself while a change is under way: once all are made, the menu has to follow too. */
    public function follow(): void
    {
        if (! PackageChange::unfinished()->exists()) {
            $this->redirect(static::getUrl());
        }
    }

    /** The packages of Packagist that declare to be of gllHub. */
    public function table(Table $table): Table
    {
        return $table
            ->heading('Find packages')
            ->description('Published on Packagist by their authors. Nobody has reviewed them.')
            ->records($this->found(...))
            ->searchable()
            ->paginated([10, 25, 50])
            ->columns([
                TextColumn::make('name')->label('Package')->description(static fn (array $record): string => $record['description'])->wrap(),
                TextColumn::make('repository')
                    ->label('Source code')
                    ->url(static fn (array $record): ?string => $record['repository'], shouldOpenInNewTab: true)
                    ->placeholder('Not declared'),
                TextColumn::make('downloads')->numeric(),
            ])
            ->recordActions([
                $this->installing(Action::make('install'))
                    ->visible(static fn (array $record): bool => ! WantedPackage::whereKey($record['name'])->exists())
                    ->modalHeading(static fn (array $record): string => "Install {$record['name']}")
                    ->action(fn (array $record, array $data) => $this->ask(ChangeKind::Install, $record['name'], $data['version'])),
            ])
            ->emptyStateHeading(fn (): string => $this->unanswered ?? 'No package found');
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->installing(Action::make('installByName'), [
                TextInput::make('package')->required()->regex(PackageInstaller::NAME)->placeholder('vendor/package')
                    ->helperText('Also from the other places this instance installs from.'),
            ])
                ->label('Install by name')
                ->action(fn (array $data) => $this->ask(ChangeKind::Install, $data['package'], $data['version'])),
        ];
    }

    /** @return LengthAwarePaginator<string, array<string, mixed>> */
    private function found(?string $search, int $page, int|string $recordsPerPage): LengthAwarePaginator
    {
        $this->unanswered = null;
        try {
            $found = app(PublicPackages::class)->search(trim((string) $search), $page, (int) $recordsPerPage);
        } catch (InstallationFailed $e) {
            $this->unanswered = $e->getMessage();
            $found = ['total' => 0, 'packages' => []];
        }

        return new LengthAwarePaginator(array_column($found['packages'], null, 'name'), $found['total'], (int) $recordsPerPage, $page);
    }

    private function changes(): ?Section
    {
        $changes = PackageChange::with('requester')->latest('id')->limit(self::CHANGES_SHOWN)->get();
        if ($changes->isEmpty()) {
            return null;
        }
        $unfinished = PackageChange::unfinished()->oldest('id')->first();
        $late = $unfinished?->status === ChangeStatus::Waiting && $unfinished->created_at->isBefore(now()->subMinutes(self::LATE_MINUTES));

        return Section::make('Latest changes')
            ->description(match (true) {
                $late => 'Nobody is making them: check that the scheduler is running.',
                $unfinished !== null => 'The scheduler makes them within a minute. This page follows.',
                default => null,
            })
            ->extraAttributes($unfinished === null ? [] : ['wire:poll.3s' => 'follow'])
            ->collapsible()
            ->schema($changes->map(static fn (PackageChange $change): TextEntry => TextEntry::make("change_{$change->id}")
                ->label(trim(($change->kind === ChangeKind::Install ? 'Install' : 'Remove') . " {$change->package} {$change->version}"))
                ->state(match ($change->status) {
                    ChangeStatus::Waiting => 'Waiting',
                    ChangeStatus::Running => 'Under way',
                    ChangeStatus::Done => 'Done',
                    ChangeStatus::Failed => 'Nothing changed. ' . InstallationProblem::from($change->problem)->sentence(),
                })
                ->color(match ($change->status) {
                    ChangeStatus::Done => 'success',
                    ChangeStatus::Failed => 'danger',
                    default => 'warning',
                })
                ->helperText($change->message === null ? null : new HtmlString(nl2br(e($change->message))))
                ->hint(($change->requester?->name ?? 'A deleted account') . ', ' . $change->created_at->diffForHumans()))->all());
    }

    /** @return list<Action> none for a package that only came with another one */
    private function changesOf(string $name, ?WantedPackage $wanted, ?string $newest): array
    {
        if ($wanted === null) {
            return [];
        }

        return [
            $this->installing(Action::make('change'))
                ->label($newest !== null && version_compare(ltrim($newest, 'v'), ltrim($wanted->version, 'v'), '>') ? "Update to {$newest}" : 'Change version')
                ->modalHeading("Change the version of {$name}")
                ->action(fn (array $data) => $this->ask(ChangeKind::Install, $name, $data['version'])),
            $this->guarded(Action::make('remove'))
                ->color('danger')
                ->modalHeading("Remove {$name}")
                ->modalDescription(self::whatStops($name))
                ->schema([self::password()])
                ->action(fn () => $this->ask(ChangeKind::Remove, $name)),
        ];
    }

    private static function whatStops(string $name): string
    {
        $types = array_map(static fn (Provided $type): string => $type->key(), app(PackageRegistry::class)->package($name)?->types ?? []);
        $contents = Entry::whereIn('type', $types)->count();
        $sources = SourceInstance::where('package', $name)->count();

        return "{$contents} contents will no longer be served and {$sources} sources will no longer sync. "
            . 'They stay in the database, and work again if the package comes back.';
    }

    /** @param list<TextInput> $before */
    private function installing(Action $action, array $before = []): Action
    {
        return $this->guarded($action)
            ->modalDescription('A package runs inside gllHub: it can read and change everything here, secrets included. Install only what you trust.')
            ->schema([
                ...$before,
                TextInput::make('version')->placeholder('The newest that fits')->maxLength(50)->regex('/^[\w.\/-]+$/D'),
                self::password(),
            ]);
    }

    private function guarded(Action $action): Action
    {
        return $action
            ->authorize(static fn (): bool => app(PackageChanges::class)->open())
            ->modalSubmitActionLabel('Confirm')
            ->rateLimit(self::ATTEMPTS_PER_MINUTE);
    }

    private static function password(): TextInput
    {
        return TextInput::make('password')->label('Your password')->password()->required()->currentPassword()->dehydrated(false);
    }

    private function ask(ChangeKind $kind, string $package, ?string $version = null): void
    {
        app(PackageChanges::class)->request($kind, $package, $version, auth()->user());
        Notification::make()->success()->title('Asked')->body('The scheduler does it within a minute.')->send();
        // What this request has already drawn does not know of the change.
        $this->redirect(static::getUrl());
    }

    /** @param list<string> $reasons */
    private function unused(string $heading, string $description, string $name, array $reasons): Section
    {
        return Section::make($heading)->key(self::keyOf($name))->description($description)->schema([
            TextEntry::make('reasons_' . self::keyOf($name))->label('Reasons')->state($reasons)->listWithLineBreaks()->bulleted(),
        ]);
    }

    /** By name and not by position: the list can change between showing a button and pressing it. */
    private static function keyOf(string $name): string
    {
        return 'package_' . strtr($name, ['/' => '__', '.' => '_dot_', ' ' => '_']);
    }

    private function accepted(AcceptedPackage $package): Section
    {
        $manifest = $package->manifest;
        $key = self::keyOf($manifest->name);
        $version = app(PackageDiscovery::class)->versions()[$manifest->name] ?? 'unknown';
        $entries = [];
        $lists = [
            'Content types' => array_map(fn (Provided $p): string => "{$p->definition->label} ({$p->key()})", $package->types),
            'Sources' => array_map(fn (Provided $p): string => "{$p->definition->label} ({$p->key()})", $package->sources),
            'Webhooks' => array_map(fn (Provided $p): string => "{$p->definition->label}: " . WebhookUrl::of($p), $package->webhooks),
            'Logins' => array_map(fn (Provided $p): string => "{$p->definition->label} ({$p->key()})", $package->logins),
        ];
        foreach ($lists as $label => $items) {
            if ($items !== []) {
                $entries[] = TextEntry::make('provides_' . Str::slug($label) . "_{$key}")->label($label)->state($items)->listWithLineBreaks()->bulleted();
            }
        }
        if ($package->settings() !== [] || $package->credentials() !== []) {
            $entries[] = Section::make('Settings')
                ->description('Shared by every source, webhook and login of the package.')
                ->schema([Livewire::make(PackageSettingsForm::class, ['package' => $manifest->name])->key("settings_{$key}")])
                ->compact();
        }

        return Section::make($manifest->label)
            ->key($key)
            ->description("{$manifest->name} · version {$version} · contract {$manifest->contracts}" . ($manifest->description !== '' ? " · {$manifest->description}" : ''))
            ->schema($entries === [] ? [TextEntry::make("empty_{$key}")->hiddenLabel()->state('Provides nothing.')] : $entries);
    }
}
