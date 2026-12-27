<?php

declare(strict_types=1);

namespace App\Http\Api;

use App\Content\DraftText;
use App\Content\Translates;
use Gll\Hub\Contracts\Content\EntryRules;
use Illuminate\Http\Request;
use JsonException;

/** The text of a draft as a request gives it, or the refusal when it breaks the contract. */
final readonly class DraftBody
{
    private const KEYS = ['language', 'title', 'slug', 'summary', 'body', 'fields'];

    /** As long as the column that keeps it. */
    private const MAX_REVISION = 64;

    public static function read(Request $request): DraftText
    {
        $max = (int) config('gllhub.drafts.max_bytes');
        $content = $request->getContent();
        if (strlen($content) > $max) {
            throw ApiError::tooLarge($max);
        }

        try {
            $body = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $body = null;
        }
        if (! is_array($body) || $body === [] || array_is_list($body)) {
            throw ApiError::invalid('The body must be a JSON object.');
        }

        $translates = $body['translates'] ?? null;
        self::only($body, [...self::KEYS, $translates === null ? 'type' : 'translates'], '');
        if ($translates !== null) {
            if (! is_array($translates)) {
                throw ApiError::invalid('"translates" must be an object.');
            }
            self::only($translates, ['type', 'slug', 'revision'], 'translates.');
        }

        $language = self::text($body, 'language');
        if (! EntryRules::isLanguage($language)) {
            throw ApiError::invalid('"language" is not a language tag.');
        }
        $fields = $body['fields'] ?? [];
        if (! is_array($fields) || ($fields !== [] && array_is_list($fields))) {
            throw ApiError::invalid('"fields" must be an object.');
        }

        return new DraftText(
            type: self::text($translates ?? $body, 'type'),
            translates: $translates === null ? null : new Translates(self::slug($translates) ?? throw ApiError::invalid('"translates.slug" is required.'), self::revision($translates)),
            language: $language,
            title: self::text($body, 'title'),
            slug: self::slug($body),
            summary: self::optional($body, 'summary'),
            body: self::optional($body, 'body'),
            fields: $fields,
        );
    }

    /**
     * @param array<array-key, mixed> $values
     * @param list<string> $keys
     */
    private static function only(array $values, array $keys, string $in): void
    {
        foreach (array_keys($values) as $key) {
            if (! in_array($key, $keys, true)) {
                throw ApiError::invalid("\"{$in}{$key}\" is not part of a draft.");
            }
        }
    }

    /** @param array<array-key, mixed> $values */
    private static function text(array $values, string $key): string
    {
        return self::optional($values, $key) ?? throw ApiError::invalid("\"{$key}\" is required.");
    }

    /**
     * @param array<array-key, mixed> $values
     * @return string|null null = left empty
     */
    private static function optional(array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;
        if ($value !== null && ! is_string($value)) {
            throw ApiError::invalid("\"{$key}\" must be a text.");
        }

        return $value === null || trim($value) === '' ? null : $value;
    }

    /** @param array<array-key, mixed> $values */
    private static function slug(array $values): ?string
    {
        $slug = self::optional($values, 'slug');
        if ($slug !== null && ! ReadParameters::isSlug($slug)) {
            throw ApiError::invalid('"slug" is not valid.');
        }

        return $slug;
    }

    /** @param array<array-key, mixed> $values */
    private static function revision(array $values): string
    {
        $revision = self::text($values, 'revision');
        if (strlen($revision) > self::MAX_REVISION) {
            throw ApiError::invalid('"revision" is not one this API gives.');
        }

        return $revision;
    }
}
