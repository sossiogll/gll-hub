<?php

declare(strict_types=1);

namespace App\Installation\Console;

use App\Installation\InstallationFailed;
use App\Installation\InstallationProblem;
use App\Installation\PackageChanges;
use Illuminate\Console\Command;

final class ApplyPackageChanges extends Command
{
    protected $signature = 'gllhub:packages:apply';

    protected $description = 'Make the changes of packages asked for in the panel';

    public function handle(PackageChanges $changes): int
    {
        try {
            $changes->apply();
        } catch (InstallationFailed $e) {
            // Whoever is installing also makes the changes that wait, or the next minute does.
            if ($e->problem !== InstallationProblem::Busy) {
                throw $e;
            }
        }

        return self::SUCCESS;
    }
}
