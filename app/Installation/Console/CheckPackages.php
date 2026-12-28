<?php

declare(strict_types=1);

namespace App\Installation\Console;

use App\Packages\PackageRegistry;
use Illuminate\Console\Command;

/** What the installer runs on a release before it is used, in a process that may well not survive it. */
final class CheckPackages extends Command
{
    protected $signature = 'gllhub:packages:check';

    protected $description = 'Fail if a package is refused, and say why';

    protected $hidden = true;

    public function handle(PackageRegistry $registry): int
    {
        foreach ($registry->rejected() as $rejected) {
            $this->line("{$rejected->name}: " . implode('; ', $rejected->reasons));
        }

        return $registry->rejected() === [] ? self::SUCCESS : self::FAILURE;
    }
}
