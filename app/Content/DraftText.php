<?php

declare(strict_types=1);

namespace App\Content;

/** A text as a program gives it: values under the keys the type declares, references as addresses. */
final readonly class DraftText
{
    /**
     * @param string $type of the new content, or of the one it translates
     * @param Translates|null $translates null = a new content
     * @param array<string, mixed> $fields
     */
    public function __construct(
        public string $type,
        public ?Translates $translates,
        public string $language,
        public string $title,
        public ?string $slug,
        public ?string $summary,
        public ?string $body,
        public array $fields,
    ) {
    }
}
