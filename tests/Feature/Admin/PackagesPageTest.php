<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Filament\Pages\Packages;
use App\Models\ChangeKind;
use App\Models\ChangeStatus;
use App\Models\PackageChange;
use App\Models\WantedPackage;
use App\Packages\PackageDiscovery;
use App\Packages\PackageRegistry;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/** Adding, changing and removing packages from the panel. What an installation does is tested in tests/Feature/Installation. */
final class PackagesPageTest extends AdminTestCase
{
    /** @var array<string, mixed>|null what the search answers; null = nothing */
    private ?array $results = ['total' => 1, 'results' => [
        ['name' => 'acme/films', 'description' => 'Films <b>you</b> saw', 'repository' => 'https://git.example.test/films', 'downloads' => 12],
    ]];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => match (true) {
            str_starts_with($request->url(), 'https://packagist.org/search.json') => $this->results === null ? Http::failedConnection() : Http::response($this->results),
            $request->url() === 'https://repo.packagist.org/p2/acme/library.json' => Http::response(['packages' => ['acme/library' => [
                ['version' => '2.0.0-beta1'], ['version' => 'v1.9.0'], ['version' => 'v1.10.0'], ['version' => '1.2.0'],
            ]]]),
            default => Http::response('', 404),
        });
    }

    public function test_the_version_shown_is_the_one_composer_installed(): void
    {
        $installed = tempnam(sys_get_temp_dir(), 'installed');
        File::put($installed, (string) json_encode(['packages' => [['name' => 'acme/library', 'version' => '1.2.5']]]));
        $this->app->bind(PackageDiscovery::class, static fn (): PackageDiscovery => new PackageDiscovery($installed));

        Livewire::test(Packages::class)->assertSee('version 1.2.5');
        $this->artisan('gllhub:packages')->expectsOutputToContain('1.2.5');
        File::delete($installed);
    }

    public function test_a_search_shows_only_packages_of_gllhub(): void
    {
        Livewire::test(Packages::class)
            ->searchTable('films')
            ->assertSee('acme/films')
            ->assertSee('Films <b>you</b> saw')
            ->assertSee('https://git.example.test/films');

        Http::assertSent(static fn (Request $request): bool => $request['q'] === 'films' && $request['type'] === 'gllhub-package');
    }

    public function test_a_repository_that_is_not_a_web_address_is_not_a_link(): void
    {
        $this->results['results'][0]['repository'] = 'javascript:alert(1)';

        Livewire::test(Packages::class)->assertSee('acme/films')->assertDontSee('alert(1)');
    }

    public function test_a_search_without_an_answer_is_not_an_empty_result(): void
    {
        $this->results = null;
        Livewire::test(Packages::class)->assertSee('Packagist does not answer.')->assertDontSee('No package found');

        // And it is not remembered.
        $this->results = ['total' => 0, 'results' => []];
        Livewire::test(Packages::class)->assertSee('No package found')->assertDontSee('Packagist does not answer.');
    }

    public function test_installing_asks_for_the_password_and_leaves_the_work_to_the_scheduler(): void
    {
        $install = TestAction::make('install')->table('acme/films');
        $page = Livewire::test(Packages::class)
            ->mountAction($install)
            ->assertMountedActionModalSee('it can read and change everything here');

        $page->fillForm(['password' => 'wrong'])->callMountedAction()->assertHasFormErrors(['password']);
        $this->assertSame(0, PackageChange::count());

        Livewire::test(Packages::class)->callAction($install, ['password' => 'password'])->assertHasNoFormErrors()->assertRedirect(Packages::getUrl());
        Livewire::test(Packages::class)->assertSee('Waiting');

        $change = PackageChange::sole();
        $this->assertSame([ChangeKind::Install, 'acme/films', null, ChangeStatus::Waiting], [$change->kind, $change->package, $change->version, $change->status]);
        $this->assertTrue($change->requester->is(auth()->user()));
    }

    public function test_the_password_cannot_be_guessed(): void
    {
        $install = TestAction::make('install')->table('acme/films');
        for ($i = 0; $i < 5; $i++) {
            Livewire::test(Packages::class)->callAction($install, ['password' => "guess {$i}"]);
        }
        Livewire::test(Packages::class)->callAction($install, ['password' => 'password']);

        $this->assertSame(0, PackageChange::count());
    }

    public function test_a_package_is_installed_by_name_at_a_version(): void
    {
        Livewire::test(Packages::class)
            ->callAction('installByName', ['package' => '--no-plugins', 'version' => null, 'password' => 'password'])
            ->assertHasFormErrors(['package']);
        Livewire::test(Packages::class)
            ->callAction('installByName', ['package' => 'acme/private', 'version' => '1.0.0', 'password' => 'password'])
            ->assertHasNoFormErrors();

        $this->assertSame(['acme/private', '1.0.0'], [PackageChange::sole()->package, PackageChange::sole()->version]);
    }

    public function test_a_newer_stable_version_is_offered_and_not_taken(): void
    {
        WantedPackage::create(['name' => 'acme/library', 'version' => '1.2.0']);

        Livewire::test(Packages::class)
            ->assertSee('Update to v1.10.0')
            ->callAction($this->of('acme/library', 'change'), ['version' => null, 'password' => 'password']);

        $this->assertSame([ChangeKind::Install, 'acme/library'], [PackageChange::sole()->kind, PackageChange::sole()->package]);
    }

    public function test_the_newest_version_is_not_an_update(): void
    {
        WantedPackage::create(['name' => 'acme/library', 'version' => 'v1.10.0']);

        Livewire::test(Packages::class)->assertSee('Change version')->assertDontSee('Update to');
    }

    public function test_removing_says_what_stops_working(): void
    {
        WantedPackage::create(['name' => 'acme/library', 'version' => '1.2.0']);
        $this->handWritten('Dune');
        $this->handWritten('Emma');
        $this->makeInstance();

        Livewire::test(Packages::class)
            ->mountAction($this->of('acme/library', 'remove'))
            ->assertMountedActionModalSee('2 contents will no longer be served and 1 sources will no longer sync.')
            ->fillForm(['password' => 'password'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame(ChangeKind::Remove, PackageChange::sole()->kind);
    }

    public function test_a_package_that_only_came_with_another_has_no_buttons(): void
    {
        Livewire::test(Packages::class)->assertSee('acme/library')->assertDontSee('Change version');
    }

    public function test_a_package_that_is_not_in_use_says_why_and_can_be_removed(): void
    {
        $this->app->instance(PackageRegistry::class, new PackageRegistry());
        WantedPackage::create(['name' => 'acme/library', 'version' => '1.2.0', 'left_out' => 'It needs contracts 2.']);
        WantedPackage::create(['name' => 'acme/songs', 'version' => '1.0.0']);

        Livewire::test(Packages::class)
            ->assertSee('Not in use: acme/library')
            ->assertSee('It needs contracts 2.')
            ->assertSee('gllHub started without it.')
            ->callAction($this->of('acme/songs', 'remove'), ['password' => 'password']);

        $this->assertSame('acme/songs', PackageChange::sole()->package);
    }

    public function test_the_outcome_is_shown_and_the_page_follows_until_there_is_one(): void
    {
        $change = PackageChange::create(['kind' => ChangeKind::Install, 'package' => 'acme/films', 'status' => ChangeStatus::Waiting, 'requested_by' => auth()->id()]);

        $page = Livewire::test(Packages::class)->assertSeeHtml('wire:poll.3s="follow"')->call('follow')->assertNoRedirect();

        $this->travel(4)->minutes();
        Livewire::test(Packages::class)->assertSee('check that the scheduler is running');

        $change->update(['status' => ChangeStatus::Failed, 'problem' => 'does_not_fit', 'message' => "Problem 1\n<script>x</script>"]);
        $page->call('follow')->assertRedirect(Packages::getUrl());
        Livewire::test(Packages::class)
            ->assertSee('Nothing changed. No version fits this gllHub and the other packages.')
            ->assertDontSeeHtml('<script>x</script>')
            ->assertDontSeeHtml('wire:poll.3s="follow"');
    }

    public function test_an_instance_can_close_the_changes(): void
    {
        config(['gllhub.packages.from_panel' => false]);
        WantedPackage::create(['name' => 'acme/library', 'version' => '1.2.0']);

        Livewire::test(Packages::class)
            ->assertSee('acme/library')
            ->assertDontSee('Find packages')
            ->assertDontSee('Update to')
            ->assertDontSee('Remove')
            ->assertActionHidden('installByName');
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), 'search.json'));
    }

    private function of(string $package, string $action): TestAction
    {
        return TestAction::make($action)->schemaComponent('package_' . str_replace('/', '__', $package), schema: 'content');
    }
}
