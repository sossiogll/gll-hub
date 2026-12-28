<?php

declare(strict_types=1);

namespace App\Http\Api;

use RuntimeException;

/** A definitive refusal of the API, with its stable code. */
final class ApiError extends RuntimeException
{
    /** @param list<string> $violations each thing that is wrong, when there can be several */
    public function __construct(public readonly string $errorCode, public readonly int $status, string $message, public readonly array $violations = [])
    {
        parent::__construct($message);
    }

    public static function notFound(string $message): self
    {
        return new self('not_found', 404, $message);
    }

    public static function unauthenticated(): self
    {
        return new self('unauthenticated', 401, 'A valid token is needed.');
    }

    public static function tooLarge(int $bytes): self
    {
        return new self('too_large', 413, "The request is larger than {$bytes} bytes.");
    }

    public static function invalid(string $message): self
    {
        return new self('invalid_request', 422, $message);
    }
}
