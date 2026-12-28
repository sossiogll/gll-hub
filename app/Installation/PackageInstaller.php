<?php

declare(strict_types=1);

namespace App\Installation;

use App\Models\WantedPackage;
use App\Packages\PackageDiscovery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * The one way packages are added, changed and removed. Each time it builds a complete release beside the one in use, tries it
 * in a process of its own and only then switches: whatever goes wrong before that leaves everything as it was.
 */
final readonly class PackageInstaller
{
    /** The names Composer accepts. One starting with a dash would be an option of its command. */
    public const NAME = '/^[a-z0-9]([_.-]?[a-z0-9]+)*\/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$/D';

    private const CHECK_TIMEOUT = 60;

    /** What a release was built from, kept inside it. */
    private const MADE_OF = 'made-of.json';

    public function __construct(private PackageFolder $folder, private Composer $composer, private CoreLibraries $core)
    {
    }

    /** Adds a package, or changes its version. Without a version: the newest that fits. Returns the version now in use. */
    public function install(string $package, ?string $version = null): string
    {
        if (preg_match(self::NAME, $package) !== 1) {
            throw InstallationFailed::because(InstallationProblem::NotAPackage, "{$package} is not the name of a package.");
        }
        if (isset($this->core->versions()[$package])) {
            throw InstallationFailed::because(InstallationProblem::NotAPackage, "{$package} is a library of the core, not a gllHub package.");
        }

        return $this->folder->exclusively(function () use ($package, $version): string {
            $installed = $this->build([$package => $version ?? '*'] + $this->wanted(), [$package]);

            return $installed[$package];
        });
    }

    public function remove(string $package): void
    {
        $this->folder->exclusively(function () use ($package): void {
            $wanted = $this->wanted(leftOut: true);
            if (! isset($wanted[$package])) {
                throw InstallationFailed::because(InstallationProblem::NotInstalled, "{$package} is not among the packages that were asked for.");
            }
            $this->build(array_diff_key($this->wanted(), [$package => true]), [$package], without: $package);
        });
    }

    /**
     * Makes the release in use match the core and the packages that were asked for, which an update of gllHub or a restored
     * database can change. A package that no longer fits is left out with its reason, and the others stay.
     *
     * @return array<string, string> the reason of each package left out, by name
     */
    public function prepare(): array
    {
        return $this->folder->exclusively(function (): array {
            $wanted = $this->wanted(leftOut: true);
            if ($this->madeOf($this->folder->release()) === $this->ingredients($wanted) || ($wanted === [] && $this->folder->release() === null)) {
                return [];
            }
            try {
                $this->build($wanted, []);

                return [];
            } catch (InstallationFailed $e) {
                // Without an answer nobody knows whether a package fits: what is in use stays, and the next start tries again.
                if ($e->problem === InstallationProblem::Unreachable) {
                    throw $e;
                }
                $reasons = $this->leaveOut($wanted);
            }
            $this->build(array_diff_key($wanted, $reasons), [], leftOut: $reasons);

            return $reasons;
        });
    }

    /**
     * @param array<string, string> $wanted
     * @return array<string, string>
     */
    private function leaveOut(array $wanted): array
    {
        $fit = [];
        $reasons = [];
        foreach ($wanted as $package => $version) {
            try {
                $this->folder->discard($this->attempt([...$fit, $package => $version], [])[0]);
                $fit[$package] = $version;
            } catch (InstallationFailed $e) {
                if ($e->problem === InstallationProblem::Unreachable) {
                    throw $e;
                }
                $reasons[$package] = $e->getMessage();
            }
        }

        return $reasons;
    }

    /**
     * @param array<string, string> $packages
     * @param list<string> $updating
     * @param array<string, string> $leftOut
     * @return array<string, string> the versions installed
     */
    private function build(array $packages, array $updating, array $leftOut = [], ?string $without = null): array
    {
        [$release, $installed] = $this->attempt($packages, $updating);

        if ($without !== null && isset($installed[$without])) {
            $this->folder->discard($release);
            throw InstallationFailed::because(InstallationProblem::Needed, "{$without} is needed by another installed package.");
        }

        $versions = array_intersect_key($installed, $packages);
        File::put("{$release}/" . self::MADE_OF, (string) json_encode($this->ingredients($versions + array_intersect_key($this->wanted(leftOut: true), $leftOut)), JSON_THROW_ON_ERROR));

        // The table first: if the switch fails its changes are undone, and prepare() trusts the table.
        DB::transaction(function () use ($versions, $leftOut, $without, $release): void {
            WantedPackage::whereKey($without)->delete();
            foreach ($versions as $name => $version) {
                WantedPackage::updateOrCreate(['name' => $name], ['version' => $version, 'left_out' => null]);
            }
            foreach ($leftOut as $name => $reason) {
                WantedPackage::whereKey($name)->update(['left_out' => $reason]);
            }
            $this->folder->use($release);
        });
        // The queue keeps the code it started with. The web server and the scheduler start anew by themselves.
        Artisan::call('queue:restart');

        return $installed;
    }

    /**
     * @param array<string, string> $packages
     * @param list<string> $updating
     * @return array{string, array<string, string>} the release, and the versions in it
     */
    private function attempt(array $packages, array $updating): array
    {
        $current = $this->folder->release();
        $release = $this->folder->create();
        try {
            if ($current !== null && File::exists("{$current}/composer.lock")) {
                File::copy("{$current}/composer.lock", "{$release}/composer.lock");
            }
            $this->composer->install($release, $packages, $updating);

            $found = new PackageDiscovery("{$release}/vendor/composer/installed.json");
            $others = array_keys(array_diff_key($packages, $found->entryPoints()));
            if ($others !== []) {
                throw InstallationFailed::because(InstallationProblem::NotAPackage, implode(', ', $others) . ' is not a gllHub package.');
            }
            $check = Process::timeout(self::CHECK_TIMEOUT)->env(['GLLHUB_PACKAGES_RELEASE' => $release])->run([PHP_BINARY, base_path('artisan'), 'gllhub:packages:check', '--no-ansi']);
            if ($check->failed()) {
                throw InstallationFailed::because(InstallationProblem::Refused, trim($check->output() . "\n" . $check->errorOutput()));
            }

            return [$release, $found->versions()];
        } catch (Throwable $e) {
            $this->folder->discard($release);
            throw $e;
        }
    }

    /** @return array<string, string> version by name, of the packages that were asked for */
    private function wanted(bool $leftOut = false): array
    {
        return WantedPackage::query()->when(! $leftOut, static fn ($query) => $query->whereNull('left_out'))->orderBy('name')->pluck('version', 'name')->all();
    }

    /**
     * @param array<string, string> $packages
     * @return array{core: string, packages: array<string, string>}
     */
    private function ingredients(array $packages): array
    {
        ksort($packages);

        return ['core' => hash('sha256', (string) json_encode($this->core->versions(), JSON_THROW_ON_ERROR)), 'packages' => $packages];
    }

    /** @return array<mixed>|null */
    private function madeOf(?string $release): ?array
    {
        $file = "{$release}/" . self::MADE_OF;

        return $release !== null && File::exists($file) ? File::json($file) : null;
    }
}
