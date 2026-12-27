<?php

declare(strict_types=1);

namespace App\Filament\Resources\Entries;

use App\Content\Reading\Languages;
use App\Content\Rules\Slug;
use App\Filament\Fields\FieldFactory;
use App\Models\Entry;
use App\Models\EntryVersion;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Gll\Hub\Contracts\Content\ContentTypeDefinition;
use Gll\Hub\Contracts\Content\Field;
use Gll\Hub\Contracts\Content\FieldType;

/**
 * The form of a content in one language: the core's own fields, then the fields its type declares, those of the
 * content and those of the version together. What a person may edit follows who owns it: everything on what is
 * hand-written; on what comes from a source, the curated fields and the language.
 */
final class EntryForm
{
    public static function configure(Schema $schema, ?ContentTypeDefinition $type, ?EntryVersion $version): Schema
    {
        $synced = $version !== null && ! $version->isHandWritten();
        $fields = $type?->fields ?? [];

        $sections = [self::core($type, $version, $synced)];
        if ($synced) {
            $sections[] = self::fields('From the source', 'The source owns these; the next sync overwrites any change.', array_filter($fields, static fn (Field $f): bool => ! $f->curated), true);
            $sections[] = self::fields('Curated', 'Yours: a sync never touches these.', array_filter($fields, static fn (Field $f): bool => $f->curated), false);
        } else {
            $sections[] = self::fields($type?->label ?? 'Fields', null, $fields, false);
        }

        return $schema->components(array_values(array_filter($sections)));
    }

    private static function core(?ContentTypeDefinition $type, ?EntryVersion $version, bool $synced): Section
    {
        $creating = $version === null;
        // An entry whose type is no longer installed has no fields to edit, so it is shown and left alone.
        $locked = $synced || $type === null;

        return Section::make($synced ? 'Synced from ' . ($version->sourceInstance?->label ?? 'a source') : 'Entry')
            ->description($synced ? 'These values belong to the source and are shown as they were last synced. Only the language can be corrected.' : null)
            ->columns(2)
            ->schema([
                ...array_map(static fn (Component $component): Component => $component->disabled($locked)->dehydrated(! $locked), [
                    TextInput::make('title')
                        ->markAsRequired()
                        ->extraInputAttributes(['maxlength' => 500])
                        ->live(onBlur: true)
                        ->afterStateUpdated(static function (Get $get, Set $set, ?string $old, ?string $state) use ($creating): void {
                            // Follow the title until the person writes a slug of their own.
                            $current = (string) $get('slug');
                            if ($creating && ($current === '' || $current === self::slugOf($old))) {
                                $set('slug', self::slugOf($state));
                            }
                        })
                        ->columnSpanFull(),
                    TextInput::make('slug')
                        ->helperText($creating ? 'Built from the title; change it to choose your own.' : 'The address of the entry. Empty keeps the current one.'),
                ]),
                self::language($version)->disabled($type === null),
                ...array_map(static fn (Component $component): Component => $component->disabled($locked)->dehydrated(! $locked), [
                    DateTimePicker::make('published_at')
                        ->label('Published at')
                        ->timezone('UTC')
                        ->seconds(false)
                        ->helperText('UTC. Empty = not published.'),
                    SpatieMediaLibraryFileUpload::make('media.thumbnail')
                        ->label('Thumbnail')
                        ->collection(Entry::THUMBNAIL)
                        ->image(),
                    Textarea::make('summary')->rows(3)->columnSpanFull(),
                    MarkdownEditor::make('body')->columnSpanFull(),
                ]),
            ]);
    }

    private static function language(?EntryVersion $version): Select
    {
        $languages = app(Languages::class);
        $choices = $languages->available();

        return Select::make('language')
            ->markAsRequired()
            ->options(array_combine($choices, $choices))
            ->default($languages->default())
            ->selectablePlaceholder(false)
            ->helperText($version?->isHandWritten() === false ? 'Yours to correct when the source has it wrong; a sync then leaves it alone.' : null);
    }

    /**
     * @param array<array-key, Field> $fields
     */
    private static function fields(string $heading, ?string $description, array $fields, bool $readOnly): ?Section
    {
        if ($fields === []) {
            return null;
        }

        return Section::make($heading)
            ->description($description)
            ->columns(2)
            ->schema(array_map(static fn (Field $field): Component => self::field($field, $readOnly), array_values($fields)));
    }

    private static function field(Field $field, bool $readOnly): Component
    {
        $component = FieldFactory::field($field, $readOnly);
        if ($field->type === FieldType::Media && $field->translatable) {
            // The page's record is the content; these files belong to the version it shows.
            $component->model(static fn (Page $livewire): EntryVersion|string => $livewire->version() ?? EntryVersion::class);
        }

        return $component;
    }

    private static function slugOf(?string $text): string
    {
        return trim((string) $text) === '' ? '' : Slug::from((string) $text);
    }
}
