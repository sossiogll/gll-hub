<?php

declare(strict_types=1);

namespace App\Content\Rules;

use Gll\Hub\Contracts\Content\ContentTypeDefinition;

/**
 * Where a value or a file of a content lives: with the content, or with one of its languages. The type decides, by
 * marking a field translatable. A key the type does not declare belongs to the content, where it stays untouched.
 */
final class Placement
{
    public static function isTranslatable(ContentTypeDefinition $type, string $key): bool
    {
        return $type->field($key)?->translatable ?? false;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed> those that belong to one language
     */
    public static function translatable(ContentTypeDefinition $type, array $values): array
    {
        return array_filter($values, static fn (int|string $key): bool => self::isTranslatable($type, (string) $key), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed> those that belong to the content
     */
    public static function shared(ContentTypeDefinition $type, array $values): array
    {
        return array_diff_key($values, self::translatable($type, $values));
    }
}
