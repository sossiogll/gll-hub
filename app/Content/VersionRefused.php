<?php

declare(strict_types=1);

namespace App\Content;

use RuntimeException;

/** What a source sent is valid, but storing it would break the content it belongs to. What is stored stays as it is. */
final class VersionRefused extends RuntimeException
{
    /** The content already has a version in that language. */
    public const LANGUAGE_TAKEN = 'language_taken';

    /** The installation does not declare the language. */
    public const LANGUAGE_NOT_DECLARED = 'language_not_declared';

    /** The source now says it is another content. */
    public const CONTENT_CHANGED = 'content_changed';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
