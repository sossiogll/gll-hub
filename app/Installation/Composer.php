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
        $repositories = array_merge(...array_map(self::repositories(...), $this->repositories));
        File::put("{$release}/composer.json", (string) json_encode([
            'require' => (object) $packages,
            'replace' => $this->core->versions(),
            'repositories' => $repositories,
            // A package read from a folder is on a branch, not on a release.
            'minimum-stability' => in_array('path', array_column($repositories, 'type'), true) ? 'dev' : 'stable',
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

    /**
     * What Composer reads at an address: a folder that holds packages becomes one for each.
     *
     * Composer names what is in a folder after its branch, which no other package asks for. So it is told the release the
     * package says its main branch leads to.
     *
     * @return list<array<string, mixed>>
     */
    private static function repositories(string $address): array
    {
        if (! str_starts_with($address, '/')) {
            return [['type' => 'composer', 'url' => $address]];
        }
        $packages = array_map(static function (string $file): array {
            $package = File::json($file);
            $next = $package['extra']['branch-alias']['dev-main'] ?? null;

            return ['type' => 'path', 'url' => dirname($file)]
                + ($next === null ? [] : ['options' => ['versions' => [$package['name'] => $next]]]);
        }, File::glob("{$address}/composer.json"));

        return $packages === [] ? [['type' => 'path', 'url' => $address]] : $packages;
    }

    private static function reason(ProcessResult $result): string
    {
        $output = trim($result->errorOutput() . "\n" . $result->output());

        // What comes before is the list of the steps that went well.
        preg_match('/^(?:Your requirements could not be resolved|In \w+\.php line \d+:).*/ms', $output, $failure);

        return Str::substr($failure[0] ?? $output, -self::OUTPUT);
    }
}
