<?php

declare(strict_types=1);

namespace App\Installation\Console;

use App\Installation\InstallationFailed;
use App\Installation\PackageInstaller;
use Illuminate\Console\Command;

final class RemovePackage extends Command
{
    protected $signature = 'gllhub:packages:remove {package : Its Composer name}';

    protected $description = 'Remove a package; its contents stay in the database and are not served until it is back';

    public function handle(PackageInstaller $installer): int
    {
        try {
            $installer->remove($this->argument('package'));
            $this->info("{$this->argument('package')} is no longer in use.");

            return self::SUCCESS;
        } catch (InstallationFailed $e) {
            $this->error("{$e->problem->value}: {$e->getMessage()}");

            return self::FAILURE;
        }
    }
}
