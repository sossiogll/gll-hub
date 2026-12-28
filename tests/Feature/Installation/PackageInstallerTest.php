<?php

declare(strict_types=1);

namespace Tests\Feature\Installation;

use App\Installation\CoreLibraries;
use App\Installation\InstallationFailed;
use App\Installation\InstallationProblem;
use App\Installation\PackageFolder;
use App\Models\WantedPackage;
use Closure;
use Gll\Hub\Contracts\Contracts;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;

final class PackageInstallerTest extends InstallationTestCase
{
    public function test_a_package_is_installed_at_the_newest_version_and_stays_at_it(): void
    {
        $this->assertSame('1.4.0', $this->installer()->install('acme/library'));
        $this->newest = '2.0.0';
        $this->installer()->install('acme/films');

        $this->assertSame(['acme/films' => '2.0.0', 'acme/library' => '1.4.0'], $this->inUse());
        $this->assertSame($this->inUse(), $this->wanted());
    }

    public function test_only_the_package_asked_for_may_change_version(): void
    {
        $this->installer()->install('acme/library');
        $this->installer()->install('acme/films', '1.0.0');

        $this->assertContains('acme/films', $this->runs[1]['command']);
        $this->assertNotContains('acme/library', $this->runs[1]['command']);
        $this->assertSame(['acme/films' => '1.0.0', 'acme/library' => '1.4.0'], $this->runs[1]['require']);
    }

    public function test_composer_is_told_what_the_core_brings_and_runs_nothing_of_a_package(): void
    {
        $this->installer()->install('acme/library');

        $core = $this->runs[0]['replace'];
        $this->assertSame(Contracts::VERSION, $core['gllhub/contracts']);
        $this->assertSame(app()->version(), ltrim($core['laravel/framework'], 'v'));
        // Part of the framework, under a name of its own.
        $this->assertSame($core['laravel/framework'], $core['illuminate/support']);
        $this->assertContains('--no-scripts', $this->runs[0]['command']);
        $this->assertContains('--no-plugins', $this->runs[0]['command']);
    }

    public function test_a_package_in_a_folder_counts_as_its_next_release_whatever_its_branch(): void
    {
        foreach (['films' => ['dev-main' => '1.x-dev'], 'library' => []] as $name => $aliases) {
            File::makeDirectory("{$this->path}/sources/{$name}", recursive: true);
            File::put("{$this->path}/sources/{$name}/composer.json", (string) json_encode(['name' => "acme/{$name}", 'extra' => ['branch-alias' => $aliases]]));
        }
        config(['gllhub.packages.repositories' => ["{$this->path}/sources/*", '/nowhere', 'https://packages.example']]);

        $this->installer()->install('acme/films');

        $this->assertSame([
            ['type' => 'path', 'url' => "{$this->path}/sources/films", 'options' => ['versions' => ['acme/films' => '1.x-dev']]],
            // Without that promise, Composer goes by the branch.
            ['type' => 'path', 'url' => "{$this->path}/sources/library"],
            // Composer says what is wrong with it.
            ['type' => 'path', 'url' => '/nowhere'],
            ['type' => 'composer', 'url' => 'https://packages.example'],
        ], $this->runs[0]['repositories']);
        $this->assertSame('dev', $this->runs[0]['minimum-stability']);
    }

    public function test_the_queue_is_told_to_start_again(): void
    {
        Cache::forget('illuminate:queue:restart');
        $this->installer()->install('acme/library');

        $this->assertNotNull(Cache::get('illuminate:queue:restart'));
    }

    /** @return array<string, array{InstallationProblem, Closure(self): void}> */
    public static function failures(): array
    {
        return [
            'another version of a library of the core' => [InstallationProblem::DoesNotFit, static fn (self $t) => $t->composerRefuses['acme/films'] = ['exit' => 2, 'output' => 'Your requirements could not be resolved: laravel']],
            'no network' => [InstallationProblem::Unreachable, static fn (self $t) => $t->composerRefuses['acme/films'] = ['exit' => 100, 'output' => 'curl error 6']],
            'composer breaks' => [InstallationProblem::ComposerFailed, static fn (self $t) => $t->composerRefuses['acme/films'] = ['exit' => 1, 'output' => 'laravel']],
            'code that does not load' => [InstallationProblem::Refused, static fn (self $t) => $t->trialRefuses['acme/films'] = 'laravel'],
            'not a package of gllHub' => [InstallationProblem::NotAPackage, static fn (self $t) => $t->strangers[] = 'acme/films'],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_failure_leaves_everything_as_it_was(InstallationProblem $problem, Closure $arrange): void
    {
        $this->installer()->install('acme/library');
        $release = (new PackageFolder($this->path))->release();
        $arrange($this);

        try {
            $this->installer()->install('acme/films');
            $this->fail('It was installed.');
        } catch (InstallationFailed $e) {
            $this->assertSame($problem, $e->problem);
            $this->assertNotSame('', $e->getMessage());
        }

        $this->assertSame($release, (new PackageFolder($this->path))->release());
        $this->assertSame(['acme/library' => '1.4.0'], $this->wanted());
        $this->assertSame(1, $this->releases());
    }

    public function test_a_package_is_removed(): void
    {
        $this->installer()->install('acme/library');
        $this->installer()->install('acme/films');
        $this->installer()->remove('acme/library');

        $this->assertSame(['acme/films' => '1.4.0'], $this->inUse());
        $this->assertSame($this->inUse(), $this->wanted());
    }

    public function test_a_package_another_one_needs_is_not_removed(): void
    {
        $this->brings['acme/films'] = ['acme/library'];
        $this->installer()->install('acme/library', '1.0.0');
        $this->installer()->install('acme/films');

        $this->assertProblem(InstallationProblem::Needed, fn () => $this->installer()->remove('acme/library'));
        $this->assertSame(['acme/films' => '1.4.0', 'acme/library' => '1.0.0'], $this->wanted());
    }

    public function test_only_what_was_asked_for_can_be_removed(): void
    {
        $this->assertProblem(InstallationProblem::NotInstalled, fn () => $this->installer()->remove('acme/library'));
    }

    public function test_a_library_of_the_core_or_an_option_is_not_a_package(): void
    {
        $this->assertProblem(InstallationProblem::NotAPackage, fn () => $this->installer()->install('laravel/framework'));
        $this->assertProblem(InstallationProblem::NotAPackage, fn () => $this->installer()->install('--working-dir=/tmp/x'));
        $this->assertSame([], $this->runs);
    }

    public function test_the_reason_leaves_out_the_steps_that_went_well(): void
    {
        $this->composerRefuses['acme/films'] = ['exit' => 100, 'output' => "Updating dependencies\n\nIn CurlDownloader.php line 390:\n\n  curl error 6"];

        try {
            $this->installer()->install('acme/films');
            $this->fail('It was installed.');
        } catch (InstallationFailed $e) {
            $this->assertStringStartsWith('In CurlDownloader.php', $e->getMessage());
            $this->assertStringContainsString('curl error 6', $e->getMessage());
        }
    }

    public function test_two_installations_at_once_do_not_mix(): void
    {
        $this->app->make(PackageFolder::class)->exclusively(function (): void {
            // Another process has an instance of its own.
            $other = new PackageFolder($this->path);
            $this->assertProblem(InstallationProblem::Busy, static fn () => $other->exclusively(static fn () => null));
        });

        $this->assertSame('free', (new PackageFolder($this->path))->exclusively(static fn (): string => 'free'));
    }

    public function test_a_missing_folder_is_said(): void
    {
        $folder = new PackageFolder('/nonexistent');

        $this->assertProblem(InstallationProblem::FolderNotWritable, static fn () => $folder->exclusively(static fn () => null));
    }

    public function test_the_release_before_is_kept_and_older_ones_go(): void
    {
        foreach (['1.0.0', '1.1.0', '1.2.0'] as $version) {
            $this->installer()->install('acme/library', $version);
            foreach (File::directories("{$this->path}/releases") as $release) {
                touch($release, time() - 7200);
            }
        }

        $this->assertSame(2, $this->releases());
        $this->assertSame(['acme/library' => '1.2.0'], $this->inUse());
    }

    public function test_preparing_does_nothing_when_nothing_changed(): void
    {
        $this->assertSame([], $this->installer()->prepare());
        $this->installer()->install('acme/library');
        $this->assertSame([], $this->installer()->prepare());

        $this->assertCount(1, $this->runs);
    }

    public function test_a_lost_folder_is_built_again_from_the_database(): void
    {
        $this->installer()->install('acme/library');
        $this->newest = '2.0.0';
        File::deleteDirectory($this->path, preserve: true);

        $this->assertSame([], $this->installer()->prepare());
        $this->assertSame(['acme/library' => '1.4.0'], $this->inUse());
    }

    public function test_after_an_update_of_the_core_a_package_that_no_longer_fits_is_left_out(): void
    {
        $this->installer()->install('acme/films');
        $this->installer()->install('acme/library');
        $this->updateTheCore();
        $this->composerRefuses['acme/films'] = ['exit' => 2, 'output' => 'Your requirements could not be resolved: contracts'];

        $this->assertSame(['acme/films'], array_keys($this->installer()->prepare()));
        $this->assertSame(['acme/library' => '1.4.0'], $this->inUse());
        $this->assertStringContainsString('contracts', WantedPackage::findOrFail('acme/films')->left_out);

        // Said once: the next start has nothing to do.
        $runs = count($this->runs);
        $this->assertSame([], $this->installer()->prepare());
        $this->assertCount($runs, $this->runs);

        // Another package does not bring it back; asking for it does, once it fits.
        $this->installer()->install('acme/songs');
        $this->assertArrayNotHasKey('acme/films', $this->inUse());
        $this->composerRefuses = [];
        $this->installer()->install('acme/films');
        $this->assertSame(['acme/films', 'acme/library', 'acme/songs'], array_keys($this->wanted()));
    }

    public function test_preparing_without_a_network_keeps_what_is_in_use(): void
    {
        $this->installer()->install('acme/library');
        $this->updateTheCore();
        $this->composerRefuses['acme/library'] = ['exit' => 100, 'output' => 'curl error 6'];

        $this->assertSame(0, Artisan::call('gllhub:packages:prepare'));
        $this->assertStringContainsString('unreachable', Artisan::output());
        $this->assertSame(['acme/library' => '1.4.0'], $this->inUse());
        $this->assertSame($this->inUse(), $this->wanted());
    }

    public function test_a_package_nobody_answers_about_is_not_left_out_with_one_that_does_not_fit(): void
    {
        $this->installer()->install('acme/films');
        $this->installer()->install('acme/library');
        $this->updateTheCore();
        $this->composerRefuses = [
            'acme/films' => ['exit' => 2, 'output' => 'does not fit'],
            'acme/library' => ['exit' => 100, 'output' => 'curl error 6'],
        ];

        $this->assertProblem(InstallationProblem::Unreachable, fn () => $this->installer()->prepare());
        $this->assertSame(['acme/films', 'acme/library'], array_keys($this->inUse()));
        $this->assertSame($this->inUse(), $this->wanted());
    }

    public function test_starting_without_packages_does_not_depend_on_them(): void
    {
        $this->installer()->install('acme/library');
        $this->updateTheCore();
        config(['gllhub.packages.enabled' => false]);

        $this->artisan('gllhub:packages:prepare')->assertSuccessful();
        $this->assertCount(1, $this->runs);
    }

    public function test_the_commands_say_how_it_went(): void
    {
        $this->artisan('gllhub:packages:install', ['package' => 'acme/library:1.2.0'])->expectsOutputToContain('acme/library 1.2.0 is in use')->assertSuccessful();
        $this->artisan('gllhub:packages:remove', ['package' => 'acme/films'])->expectsOutputToContain('not_installed')->assertFailed();
        $this->artisan('gllhub:packages:remove', ['package' => 'acme/library'])->assertSuccessful();
        $this->assertSame([], $this->inUse());
    }

    private function updateTheCore(): void
    {
        $installed = "{$this->path}/core.json";
        File::put($installed, (string) json_encode(['packages' => [['name' => 'laravel/framework', 'version' => 'v99.0.0']]]));
        $this->app->bind(CoreLibraries::class, static fn (): CoreLibraries => new CoreLibraries($installed));
    }

    private function assertProblem(InstallationProblem $problem, Closure $does): void
    {
        try {
            $does();
        } catch (InstallationFailed $e) {
            $this->assertSame($problem, $e->problem);

            return;
        }
        $this->fail("Nothing failed, {$problem->value} was expected.");
    }
}
