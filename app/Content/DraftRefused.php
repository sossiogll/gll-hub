<?php

declare(strict_types=1);

namespace App\Content;

use App\Models\Draft;
use App\Models\DraftState;
use RuntimeException;

/** Why a program may not write a draft, whatever its text says. The reason is the stable code of the API. */
final class DraftRefused extends RuntimeException
{
    public const NOT_FOUND = 'not_found';

    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function notFound(string $what): self
    {
        return new self(self::NOT_FOUND, $what);
    }

    public static function another(): self
    {
        return new self('draft_is_another', 'This id belongs to a draft of another content or language.');
    }

    public static function tooMany(int $open): self
    {
        return new self('too_many_drafts', "{$open} drafts already wait for a person.");
    }

    public static function languageTaken(string $language): self
    {
        return new self('language_taken', "The content already has a version in \"{$language}\".");
    }

    public static function discarded(): self
    {
        return new self('discarded', 'A person put this in the bin. Only a person takes it out.');
    }

    /** @throws self */
    public static function unlessOpen(Draft $draft): void
    {
        match ($draft->state()) {
            DraftState::Open => null,
            DraftState::Discarded => throw self::discarded(),
            DraftState::TakenOver, DraftState::Published => throw new self('draft_taken_over', 'A person saved this draft, and it is theirs now.'),
        };
    }
}
