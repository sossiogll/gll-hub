<?php

declare(strict_types=1);

namespace App\Installation;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** What Packagist says of the packages anyone can install. Only read, to show it: Composer decides what is installed. */
final readonly class PublicPackages
{
    /** What a package of gllHub declares as `type` in its composer.json. */
    public const TYPE = 'gllhub-package';

    private const TIMEOUT = 5;

    private const FRESH_SECONDS = 600;

    /**
     * @return array{total: int, packages: list<array{name: string, description: string, repository: string|null, downloads: int}>}
     * @throws InstallationFailed when Packagist does not answer
     */
    public function search(string $text, int $page, int $perPage): array
    {
        $query = ['q' => $text, 'type' => self::TYPE, 'page' => $page, 'per_page' => $perPage];

        return Cache::remember('packages.search.' . hash('sha256', serialize($query)), self::FRESH_SECONDS, static function () use ($query): array {
            try {
                $response = Http::timeout(self::TIMEOUT)->acceptJson()->get('https://packagist.org/search.json', $query);
            } catch (ConnectionException) {
                $response = null;
            }
            if (! $response?->successful() || ! is_array($response->json('results'))) {
                throw InstallationFailed::because(InstallationProblem::Unreachable, 'Packagist does not answer.');
            }

            return [
                'total' => (int) $response->json('total'),
                'packages' => array_map(static fn (array $found): array => [
                    'name' => (string) $found['name'],
                    'description' => (string) ($found['description'] ?? ''),
                    // Written by whoever published it: nothing but a web address becomes a link.
                    'repository' => str_starts_with((string) ($found['repository'] ?? ''), 'https://') ? $found['repository'] : null,
                    'downloads' => (int) ($found['downloads'] ?? 0),
                ], array_values($response->json('results'))),
            ];
        });
    }

    /**
     * The newest stable version of each package. One that Packagist does not know, or did not answer about, is not there.
     *
     * @param list<string> $packages
     * @return array<string, string>
     */
    public function newest(array $packages): array
    {
        sort($packages);
        if ($packages === []) {
            return [];
        }

        return Cache::remember('packages.newest.' . hash('sha256', serialize($packages)), self::FRESH_SECONDS, static function () use ($packages): array {
            $answers = Http::pool(static fn (Pool $pool): array => array_map(
                static fn (string $package) => $pool->as($package)->timeout(self::TIMEOUT)->acceptJson()->get("https://repo.packagist.org/p2/{$package}.json"),
                $packages,
            ));
            $newest = [];
            foreach ($packages as $package) {
                $answer = $answers[$package] ?? null;
                $versions = $answer instanceof Response && $answer->successful() ? array_column($answer->json()['packages'][$package] ?? [], 'version') : [];
                $stable = preg_grep('/^v?\d+(\.\d+)*$/', $versions) ?: [];
                usort($stable, static fn (string $a, string $b): int => version_compare(ltrim($b, 'v'), ltrim($a, 'v')));
                if ($stable !== []) {
                    $newest[$package] = $stable[0];
                }
            }

            return $newest;
        });
    }
}
