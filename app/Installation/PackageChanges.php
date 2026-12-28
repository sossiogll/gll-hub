<?php

declare(strict_types=1);

namespace App\Installation;

use App\Models\ChangeKind;
use App\Models\ChangeStatus;
use App\Models\PackageChange;
use App\Models\User;
use LogicException;
use Throwable;

/** The changes asked for in the panel. Whoever answers a browser only writes them down; the scheduler makes them. */
final readonly class PackageChanges
{
    public function __construct(private PackageFolder $folder, private PackageInstaller $installer)
    {
    }

    /** Whether this instance lets the panel change its packages. */
    public function open(): bool
    {
        return (bool) config('gllhub.packages.from_panel');
    }

    public function request(ChangeKind $kind, string $package, ?string $version, User $by): PackageChange
    {
        if (! $this->open()) {
            throw new LogicException('This instance does not let the panel change its packages.');
        }

        return PackageChange::create([
            'kind' => $kind, 'package' => $package, 'version' => $version, 'status' => ChangeStatus::Waiting, 'requested_by' => $by->getKey(),
        ]);
    }

    /** Makes the changes that wait, one after the other, in the order they were asked for. */
    public function apply(): void
    {
        if (! PackageChange::unfinished()->exists()) {
            return;
        }
        $this->folder->exclusively(function (): void {
            // Whoever was making them held the lock, and the lock is free.
            PackageChange::where('status', ChangeStatus::Running)->update([
                'status' => ChangeStatus::Failed, 'problem' => InstallationProblem::Interrupted, 'finished_at' => now(),
                'message' => 'The installation was interrupted. The packages in use did not change.',
            ]);
            while (($change = PackageChange::where('status', ChangeStatus::Waiting)->oldest('id')->first()) !== null) {
                $change->update(['status' => ChangeStatus::Running]);
                $this->make($change);
            }
        });
    }

    private function make(PackageChange $change): void
    {
        try {
            if ($change->kind === ChangeKind::Install) {
                $change->version = $this->installer->install($change->package, $change->version);
            } else {
                $this->installer->remove($change->package);
            }
            $change->update(['status' => ChangeStatus::Done, 'finished_at' => now()]);
        } catch (InstallationFailed $e) {
            $change->update(['status' => ChangeStatus::Failed, 'problem' => $e->problem, 'message' => $e->getMessage(), 'finished_at' => now()]);
        } catch (Throwable $e) {
            report($e);
            $change->update(['status' => ChangeStatus::Failed, 'problem' => InstallationProblem::Unexpected, 'message' => $e->getMessage(), 'finished_at' => now()]);
        }
    }
}
