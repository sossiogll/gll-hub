<?php

declare(strict_types=1);

namespace App\Installation;

use Gll\Hub\Contracts\Contracts;
use Illuminate\Support\Facades\File;

/**
 * What the core brings, at its exact versions. Composer is told that all of it is there already, so it neither installs
 * nor changes any of it, and refuses a package that needs another version.
 */
final readonly class CoreLibraries
{
    private const CONTRACT = 'gllhub/contracts';

    public function __construct(private string $installedJson)
    {
    }

    /** @return array<string, string> version by Composer package name */
    public function versions(): array
    {
        $versions = [];
        $replaced = [];
        foreach (File::json($this->installedJson, JSON_THROW_ON_ERROR)['packages'] as $library) {
            $versions[$library['name']] = $library['version'];
            foreach ($library['replace'] ?? [] as $name => $constraint) {
                $replaced[$name] = $constraint === 'self.version' ? $library['version'] : $constraint;
            }
        }
        // It lives with the core, where Composer only sees a branch.
        $versions[self::CONTRACT] = Contracts::VERSION;
        $versions += $replaced;
        ksort($versions);

        return $versions;
    }
}
