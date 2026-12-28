<?php

declare(strict_types=1);

namespace App\Installation\Console;

use App\Installation\InstallationFailed;
use App\Installation\InstallationProblem;
use App\Installation\PackageInstaller;
use Illuminate\Console\Command;

/** Run at every start, before the processes that serve. Packages that do not fit never keep gllHub from starting. */
final class PreparePackages extends Command
{
    protected $signature = 'gllhub:packages:prepare';

    protected $description = 'Make the installed packages match this version of gllHub and the packages asked for';

    public function handle(PackageInstaller $installer): int
    {
        if (! config('gllhub.packages.enabled')) {
            $this->info('Started without packages: they are prepared at the next start with them.');

            return self::SUCCESS;
        }
        try {
            foreach ($installer->prepare() as $package => $reason) {
                $this->warn("Left out {$package}: {$reason}");
            }

            return self::SUCCESS;
        } catch (InstallationFailed $e) {
            $this->error("{$e->problem->value}: {$e->getMessage()}");

            return $e->problem === InstallationProblem::Unreachable ? self::SUCCESS : self::FAILURE;
        }
    }
}
