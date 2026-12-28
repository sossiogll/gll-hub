<?php

declare(strict_types=1);

namespace App\Installation;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/** Runs Composer in a release. Scripts and plugins are off: nothing of a package runs while it is being installed. */
final readonly class Composer
{
    private const TIMEOUT = 300;

    private const OUTPUT = 4000;

    /** @param list<string> $repositories addresses of Composer repositories, or folders that hold packages */
    public function __construct(private CoreLibraries $core, private array $repositories, private string $cache)
    {
    }

    /**
     * @param array<string, string> $packages constraint by name
     * @param list<string> $updating the only ones that may change version, with what they need; empty = whatever has to
     */
    public function install(string $release, array $packages, array $updating): void
    {
        $folders = array_values(array_filter($this->repositories, static fn (string $address): bool => str_starts_with($address, '/')));
        File::put("{$release}/composer.json", (string) json_encode([
            'require' => (object) $packages,
            'replace' => $this->core->versions(),
            'repositories' => array_map(static fn (string $address): array => [
                'type' => in_array($address, $folders, true) ? 'path' : 'composer',
                'url' => $address,
            ], $this->repositories),
            // A package read from a folder is on a branch, not on a release.
            'minimum-stability' => $folders === [] ? 'stable' : 'dev',
            'prefer-stable' => true,
            'config' => ['prepend-autoloader' => false],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $result = Process::path($release)
            ->timeout(self::TIMEOUT)
            ->env(['COMPOSER_HOME' => "{$this->cache}/home", 'COMPOSER_CACHE_DIR' => $this->cache])
            ->run([
                'composer', 'update', ...(File::exists("{$release}/composer.lock") ? $updating : []),
                '--with-all-dependencies', '--minimal-changes', '--no-dev', '--no-plugins', '--no-scripts', '--prefer-dist',
                '--optimize-autoloader', '--no-interaction', '--no-progress', '--no-ansi',
            ]);

        if ($result->failed()) {
            throw InstallationFailed::because(match ($result->exitCode()) {
                2 => InstallationProblem::DoesNotFit,
                100 => InstallationProblem::Unreachable,
                default => InstallationProblem::ComposerFailed,
            }, self::reason($result));
        }
    }

    private static function reason(ProcessResult $result): string
    {
        $output = trim($result->errorOutput() . "\n" . $result->output());

        // What comes before is the list of the steps that went well.
        preg_match('/^(?:Your requirements could not be resolved|In \w+\.php line \d+:).*/ms', $output, $failure);

        return Str::substr($failure[0] ?? $output, -self::OUTPUT);
    }
}
