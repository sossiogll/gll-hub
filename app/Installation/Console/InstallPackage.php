<?php

declare(strict_types=1);

namespace App\Installation\Console;

use App\Installation\InstallationFailed;
use App\Installation\PackageInstaller;
use Illuminate\Console\Command;

final class InstallPackage extends Command
{
    protected $signature = 'gllhub:packages:install {package : Its Composer name, with a version if not the newest that fits: acme/library:1.2.0}';

    protected $description = 'Install a package, or change its version';

    public function handle(PackageInstaller $installer): int
    {
        [$package, $version] = explode(':', $this->argument('package'), 2) + [1 => null];
        try {
            $this->info("{$package} {$installer->install($package, $version)} is in use.");

            return self::SUCCESS;
        } catch (InstallationFailed $e) {
            $this->error("{$e->problem->value}: {$e->getMessage()}");

            return self::FAILURE;
        }
    }
}
