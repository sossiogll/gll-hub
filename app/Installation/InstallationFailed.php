<?php

declare(strict_types=1);

namespace App\Installation;

use RuntimeException;

final class InstallationFailed extends RuntimeException
{
    private function __construct(public readonly InstallationProblem $problem, string $message)
    {
        parent::__construct($message);
    }

    public static function because(InstallationProblem $problem, string $message): self
    {
        return new self($problem, $message);
    }
}
