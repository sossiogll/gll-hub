<?php

namespace App\Providers;

use App\Installation\Composer;
use App\Installation\CoreLibraries;
use App\Installation\PackageFolder;
use App\Packages\PackageDiscovery;
use App\Packages\PackageRegistry;
use App\Runtime\LaravelHttpClient;
use Gll\Hub\Contracts\Http\HttpClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The release is set only by the installer, in the process that tries one before it is used.
        $this->app->singleton(PackageFolder::class, static fn (): PackageFolder => new PackageFolder(
            (string) config('gllhub.packages.path'),
            (bool) config('gllhub.packages.enabled'),
            getenv('GLLHUB_PACKAGES_RELEASE') ?: null,
        ));
        $this->app->bind(CoreLibraries::class, static fn (): CoreLibraries => new CoreLibraries(base_path('vendor/composer/installed.json')));
        $this->app->bind(Composer::class, static fn ($app): Composer => new Composer(
            $app->make(CoreLibraries::class),
            (array) config('gllhub.packages.repositories'),
            $app->make(PackageFolder::class)->cache(),
        ));

        $this->app->bind(PackageDiscovery::class, static fn ($app): PackageDiscovery => new PackageDiscovery($app->make(PackageFolder::class)->installedJson()));

        // Once per process: discovery reads Composer's data and instantiates every package.
        $this->app->singleton(PackageRegistry::class, static function ($app): PackageRegistry {
            $folder = $app->make(PackageFolder::class);
            $registry = new PackageRegistry();
            if ($folder->broken() !== null) {
                $registry->reject('installed packages', ["their code cannot be loaded: {$folder->broken()}"]);

                return $registry;
            }

            return $app->make(PackageDiscovery::class)->populate($registry);
        });

        $this->app->bind(HttpClient::class, LaravelHttpClient::class);
    }

    public function boot(): void
    {
        $this->app->make(PackageFolder::class)->load();

        // Per caller and per endpoint, so a noisy sender cannot starve the others.
        RateLimiter::for('webhooks', fn (Request $request): Limit => Limit::perMinute((int) config('gllhub.webhooks.per_minute'))
            ->by($request->ip().'|'.$request->route('package').'/'.$request->route('key')));

        RateLimiter::for('api-v2', fn (Request $request): Limit => Limit::perMinute((int) config('gllhub.api.per_minute'))
            ->by((string) $request->ip()));

        RateLimiter::for('drafts', fn (Request $request): Limit => Limit::perMinute((int) config('gllhub.drafts.per_minute'))
            ->by('drafts|'.$request->user()?->currentAccessToken()?->getKey()));
    }
}
