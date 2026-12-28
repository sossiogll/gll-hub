<?php

declare(strict_types=1);

namespace App\Filament\Resources\Entries;

use App\Content\Reading\Languages;
use App\Content\Rules\Slug;
use App\Filament\Fields\FieldFactory;
use App\Filament\Resources\Entries\Pages\EditEntry;
use App\Models\Entry;
use App\Models\EntryVersion;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Gll\Hub\Contracts\Content\ContentTypeDefinition;
use Gll\Hub\Contracts\Content\Field;
use Gll\Hub\Contracts\Content\FieldType;

/**
 * The form of a content in one language: the text of that version, beside the original's when it is a translation,
 * then what every language shares, then the curated values. The fields come from the content's type. What a person may
 * edit follows who owns it: everything on what is hand-written; on what comes from a source, the curated values and
 * the language.
 */
final class EntryForm
{
    /** Where the page keeps the original's text, which is only shown. */
    public const ORIGINAL = 'original';

    /** @param EntryVersion|null $version null = a content that does not exist yet */
    public static function configure(Schema $schema, ?ContentTypeDefinition $type, ?EntryVersion $version): Schema
    {
        $fields = collect($type?->fields ?? [])->groupBy(static fn (Field $f): string => match (true) {
            $f->curated => 'curated',
            $f->translatable => 'text',
            default => 'shared',
        });
        $text = $fields->get('text', collect())->all();
        $contentIsSynced = $version !== null && ! $version->entry->isHandWritten();

        $sections = [self::text($type, $version, $text)];
        if ($version?->isTranslationByHand()) {
            $sections = [Grid::make(['xl' => 2])->schema([...$sections, self::original($version->entry->originalVersion, $text)])];
        }
        $sections[] = self::shared($type, $fields->get('shared', collect())->all(), $contentIsSynced);
        if ($fields->has('curated')) {
            $sections[] = Section::make('Curated')
                ->description('How the site presents the content. Yours: a sync never touches these.')
                ->columns(2)
                ->schema(self::fields($fields['curated']->all(), false));
        }

        return $schema->columns(1)->components($sections);
    }

    /** @param list<Field> $fields */
    private static function text(?ContentTypeDefinition $type, ?EntryVersion $version, array $fields): Section
    {
        $synced = $version !== null && ! $version->isHandWritten();
        $translation = $version?->isTranslationByHand() ?? false;
        $new = $version === null || ! $version->exists;
        // An entry whose type is no longer installed has no fields to edit, so it is shown and left alone.
        $locked = $synced || $type === null;
        if ($new && $translation) {
            // A file needs a version to belong to.
            $fields = array_values(array_filter($fields, static fn (Field $f): bool => $f->type !== FieldType::Media));
        }

        [$heading, $description] = match (true) {
            $synced => ['Synced from ' . ($version->sourceInstance?->label ?? 'a source'), 'These values belong to the source and are shown as they were last synced. Only the language can be corrected.'],
            $translation => ["Translation: {$version->language}", 'What you leave empty shows the original\'s value.' . ($new ? ' Files can be added once it is saved.' : '')],
            default => ['Entry', null],
        };

        return Section::make($heading)
            ->description($description)
            ->columns(2)
            ->schema([
                ...self::lockedIf($locked, [
                    TextInput::make('title')
                        ->markAsRequired()
                        ->extraInputAttributes(['maxlength' => 500])
                        ->live(onBlur: true)
                        ->afterStateUpdated(static function (Get $get, Set $set, ?string $old, ?string $state) use ($new): void {
                            // Follow the title until the person writes a slug of their own.
                            $current = (string) $get('slug');
                            if ($new && ($current === '' || $current === self::slugOf($old))) {
                                $set('slug', self::slugOf($state));
                            }
                        })
                        ->columnSpanFull(),
                    TextInput::make('slug')
                        ->helperText($new ? 'Built from the title; change it to choose your own.' : 'The address of the entry. Empty keeps the current one.'),
                ]),
                // A new translation is into the language the person picked to get here.
                self::language($synced)->disabled($type === null || ($new && $translation)),
                ...self::lockedIf($locked, [
                    ...($translation ? [Toggle::make('published')->label('Published')->helperText('Off = a draft: only you see it.')->columnSpanFull()] : []),
                    Textarea::make('summary')->rows(3)->columnSpanFull(),
                    MarkdownEditor::make('body')->columnSpanFull(),
                ]),
                // What a translation leaves empty is the original's, so nothing here is asked for.
                ...array_map(
                    static fn (Component $field): Component => $translation ? $field->markAsRequired(false) : $field,
                    self::fields($fields, $locked),
                ),
            ]);
    }

    /** @param list<Field> $fields */
    private static function original(EntryVersion $original, array $fields): Section
    {
        return Section::make("Original: {$original->language}")
            ->description('To read while you translate.')
            ->statePath(self::ORIGINAL)
            ->model($original)
            ->columns(2)
            ->schema([
                ...self::lockedIf(true, [
                    TextInput::make('title')->columnSpanFull(),
                    Textarea::make('summary')->rows(3)->columnSpanFull(),
                    MarkdownEditor::make('body')->columnSpanFull(),
                ]),
                ...array_map(static fn (Field $field): Component => FieldFactory::field($field, true), $fields),
            ]);
    }

    /** @param list<Field> $fields */
    private static function shared(?ContentTypeDefinition $type, array $fields, bool $synced): Section
    {
        return Section::make('In every language')
            ->description($synced ? 'These values belong to the source: the next sync overwrites any change.' : null)
            ->columns(2)
            ->schema([
                ...self::lockedIf($synced || $type === null, [
                    DateTimePicker::make('published_at')
                        ->label('Published at')
                        ->timezone('UTC')
                        ->seconds(false)
                        ->helperText('UTC. Empty = not published.'),
                    SpatieMediaLibraryFileUpload::make('media.thumbnail')
                        ->label('Thumbnail')
                        ->collection(Entry::THUMBNAIL)
                        ->image(),
                ]),
                ...self::fields($fields, $synced),
            ]);
    }

    private static function language(bool $synced): Select
    {
        $languages = app(Languages::class);
        $choices = $languages->available();

        return Select::make('language')
            ->markAsRequired()
            ->options(array_combine($choices, $choices))
            ->default($languages->default())
            ->selectablePlaceholder(false)
            ->helperText($synced ? 'Yours to correct when the source has it wrong; a sync then leaves it alone.' : null);
    }

    /**
     * @param list<Field> $fields
     * @return list<Component>
     */
    private static function fields(array $fields, bool $locked): array
    {
        return array_map(static function (Field $field) use ($locked): Component {
            $component = FieldFactory::field($field, $locked);
            if ($field->type === FieldType::Media && $field->translatable) {
                // The page's record is the content; these files belong to the version it shows.
                $component->model(static fn (EditEntry|Pages\CreateEntry $livewire): EntryVersion|string => $livewire->version() ?? EntryVersion::class);
            }

            return $component;
        }, $fields);
    }

    /**
     * @param list<Component> $components
     * @return list<Component>
     */
    private static function lockedIf(bool $locked, array $components): array
    {
        return array_map(static fn (Component $component): Component => $component->disabled($locked)->dehydrated(! $locked), $components);
    }

    private static function slugOf(?string $title): string
    {
        return blank($title) ? '' : Slug::from($title);
    }
}
