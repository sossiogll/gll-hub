<?php

declare(strict_types=1);

namespace Tests\Feature\Installation;

use App\Installation\PackageChanges;
use App\Installation\PackageFolder;
use App\Models\ChangeKind;
use App\Models\ChangeStatus;
use App\Models\PackageChange;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;

final class PackageChangesTest extends InstallationTestCase
{
    public function test_asking_changes_nothing_until_the_scheduler_passes(): void
    {
        $change = $this->ask(ChangeKind::Install, 'acme/library');

        $this->assertSame([], $this->inUse());
        $this->assertSame(ChangeStatus::Waiting, $change->status);

        $this->artisan('gllhub:packages:apply')->assertSuccessful();

        $change->refresh();
        $this->assertSame(ChangeStatus::Done, $change->status);
        $this->assertSame('1.4.0', $change->version);
        $this->assertNotNull($change->finished_at);
        $this->assertSame(['acme/library' => '1.4.0'], $this->inUse());
    }

    public function test_changes_are_made_in_order_and_one_that_fails_does_not_stop_the_next(): void
    {
        $this->composerRefuses['acme/films'] = ['exit' => 2, 'output' => 'does not fit'];
        $asked = [
            $this->ask(ChangeKind::Install, 'acme/library'),
            $this->ask(ChangeKind::Install, 'acme/films'),
            $this->ask(ChangeKind::Remove, 'acme/library'),
            $this->ask(ChangeKind::Install, 'acme/songs', '1.0.0'),
        ];

        $this->artisan('gllhub:packages:apply')->assertSuccessful();

        $this->assertSame(['done', 'failed', 'done', 'done'], array_map(static fn (PackageChange $c): string => $c->refresh()->status->value, $asked));
        $this->assertSame(['does_not_fit', 'does not fit'], [$asked[1]->problem, $asked[1]->message]);
        $this->assertSame(['acme/songs' => '1.0.0'], $this->inUse());
    }

    public function test_a_change_whose_process_ended_is_closed_and_not_repeated(): void
    {
        $change = $this->ask(ChangeKind::Install, 'acme/library');
        $change->update(['status' => ChangeStatus::Running]);

        $this->artisan('gllhub:packages:apply')->assertSuccessful();

        $this->assertSame(ChangeStatus::Failed, $change->refresh()->status);
        $this->assertSame('interrupted', $change->problem);
        $this->assertSame([], $this->runs);
    }

    public function test_while_another_installation_runs_the_changes_wait(): void
    {
        $change = $this->ask(ChangeKind::Install, 'acme/library');

        $exit = (new PackageFolder($this->path))->exclusively(static fn (): int => Artisan::call('gllhub:packages:apply'));

        $this->assertSame(0, $exit);
        $this->assertSame(ChangeStatus::Waiting, $change->refresh()->status);
    }

    public function test_the_scheduler_makes_them_every_minute(): void
    {
        $event = collect($this->app->make(Schedule::class)->events())->first(static fn ($event): bool => str_contains((string) $event->command, 'gllhub:packages:apply'));

        $this->assertSame('* * * * *', $event?->expression);
        $this->assertTrue($event->runInBackground);
    }

    private function ask(ChangeKind $kind, string $package, ?string $version = null): PackageChange
    {
        return $this->app->make(PackageChanges::class)->request($kind, $package, $version, User::factory()->create());
    }
}
