<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Filament\Livewire\PackageSettingsForm;
use App\Filament\Pages\Packages;
use App\Filament\Resources\Entries\EntryResource;
use App\Filament\Widgets\EntriesPerType;
use App\Filament\Widgets\FailingInstances;
use App\Filament\Widgets\InstancesByStatus;
use App\Models\SyncStatus;
use App\Models\PackageSetting;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\Fixtures\Bad\NonConformingPackage;

final class PanelTest extends AdminTestCase
{
    public function test_a_guest_is_sent_to_the_login(): void
    {
        Auth::logout();

        $this->get('/admin')->assertRedirect('/admin/login');
    }

    public function test_the_panel_loads_for_a_signed_in_user(): void
    {
        $this->get('/admin')->assertOk()->assertSee('gllHub')->assertSee('Books');
    }

    public function test_no_page_of_the_panel_loads_images_from_an_address_written_in_a_text(): void
    {
        $own = "img-src 'self' data: blob: https://ui-avatars.com";
        $entry = $this->handWritten('Mine');

        foreach (['/admin', EntryResource::getUrl('index'), EntryResource::getUrl('edit', ['record' => $entry])] as $page) {
            $this->get($page)->assertOk()->assertHeader('Content-Security-Policy', $own);
        }
        Auth::logout();
        $this->get('/admin/login')->assertOk()->assertHeader('Content-Security-Policy', $own);
    }

    public function test_there_is_one_navigation_item_per_content_type_in_the_content_group(): void
    {
        $items = EntryResource::getNavigationItems();

        $this->assertCount(1, $items);
        $this->assertSame('Books', $items[0]->getLabel());
        $this->assertSame('Content', $items[0]->getGroup());
        $this->assertStringContainsString('tab=book', $items[0]->getUrl());
    }

    public function test_the_packages_page_lists_accepted_and_rejected_packages(): void
    {
        $this->registry->register(new NonConformingPackage());

        Livewire::test(Packages::class)
            ->assertSee('Library')
            ->assertSee('acme/library')
            ->assertSee('version 1.2.0')
            ->assertSee('Book (book)')
            ->assertSee('Catalog (catalog)')
            ->assertSee('https://hub.example.test/webhooks/acme/library/push')
            ->assertSee('Rejected: ' . $this->registry->rejected()[0]->name)
            ->assertSee($this->registry->rejected()[0]->reasons[0]);
    }

    public function test_package_wide_settings_get_their_defaults_and_keep_a_secret_left_blank(): void
    {
        Livewire::test(PackageSettingsForm::class, ['package' => 'acme/library'])
            ->fillForm(['credentials' => ['key' => 'abc', 'secret' => 'hook']])
            ->call('save')
            ->assertHasNoErrors();

        $stored = PackageSetting::find('acme/library');
        $this->assertSame(['region' => 'eu'], $stored->settings);
        $this->assertSame(['key' => 'abc', 'secret' => 'hook'], $stored->credentials);

        Livewire::test(PackageSettingsForm::class, ['package' => 'acme/library'])
            ->assertDontSee('abc')
            ->fillForm(['settings' => ['region' => 'us'], 'credentials' => ['key' => '', 'secret' => '']])
            ->call('save');

        $stored = PackageSetting::find('acme/library');
        $this->assertSame(['region' => 'us'], $stored->settings);
        $this->assertSame(['key' => 'abc', 'secret' => 'hook'], $stored->credentials);
    }

    public function test_the_dashboard_counts_entries_and_lists_the_instances_that_need_attention(): void
    {
        $this->handWritten('Dune');
        $this->handWritten('Emma');
        $failing = $this->makeInstance(attributes: ['label' => 'Broken shelf', 'status' => SyncStatus::Failing, 'last_error' => 'Bad token']);
        $healthy = $this->makeInstance('latest', ['label' => 'Fine shelf', 'status' => SyncStatus::Ok]);

        Livewire::test(EntriesPerType::class)->assertSee('Books')->assertSee('2');
        Livewire::test(InstancesByStatus::class)->assertSee('Failing')->assertSee('Ok');
        Livewire::test(FailingInstances::class)
            ->assertCanSeeTableRecords([$failing])
            ->assertCanNotSeeTableRecords([$healthy])
            ->assertSee('Bad token');
    }
}
