<?php

declare(strict_types=1);

namespace Tests\Feature\Installation;

use App\Installation\PackageFolder;
use App\Installation\PackageInstaller;
use App\Models\WantedPackage;
use App\Packages\PackageDiscovery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/** An installer whose Composer and whose trial of a release are pretended: what they answer is up to each test. */
abstract class InstallationTestCase extends TestCase
{
    use RefreshDatabase;

    protected string $path;

    /** @var array<string, array{exit: int, output: string}> what Composer answers when the package is among those asked for */
    protected array $composerRefuses = [];

    /** @var array<string, string> what the trial of a release says of a package */
    protected array $trialRefuses = [];

    /** @var array<string, list<string>> what each package brings with it */
    protected array $brings = [];

    /** @var list<string> Composer packages that are not of gllHub */
    protected array $strangers = [];

    /** @var list<array<string, mixed>> the composer.json of every run, with the command under "command" */
    protected array $runs = [];

    protected string $newest = '1.4.0';

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = sys_get_temp_dir() . '/packages-' . bin2hex(random_bytes(6));
        File::makeDirectory($this->path);
        $this->app->singleton(PackageFolder::class, fn (): PackageFolder => new PackageFolder($this->path));

        Process::preventStrayProcesses();
        Process::fake(fn (PendingProcess $process) => $process->command[0] === 'composer' ? $this->compose($process) : $this->try($process));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->path);
        parent::tearDown();
    }

    protected function installer(): PackageInstaller
    {
        return $this->app->make(PackageInstaller::class);
    }

    /** @return array<string, string> what a process that starts now would find */
    protected function inUse(): array
    {
        $versions = (new PackageDiscovery((new PackageFolder($this->path))->installedJson()))->versions();
        ksort($versions);

        return $versions;
    }

    /** @return array<string, string> */
    protected function wanted(): array
    {
        return WantedPackage::whereNull('left_out')->orderBy('name')->pluck('version', 'name')->all();
    }

    protected function releases(): int
    {
        return count(File::directories("{$this->path}/releases"));
    }

    private function compose(PendingProcess $process): mixed
    {
        $manifest = File::json("{$process->path}/composer.json");
        $this->runs[] = $manifest + ['command' => $process->command];
        foreach ($this->composerRefuses as $package => $answer) {
            if (isset($manifest['require'][$package])) {
                return Process::result(errorOutput: $answer['output'], exitCode: $answer['exit']);
            }
        }
        $installed = [];
        foreach ($manifest['require'] as $name => $version) {
            foreach ([$name => $version, ...array_fill_keys($this->brings[$name] ?? [], '1.0.0')] as $each => $asked) {
                $installed[$each] = [
                    'name' => $each, 'version' => $asked === '*' ? $this->newest : $asked,
                    'extra' => in_array($each, $this->strangers, true) ? [] : ['gllhub' => ['package' => 'Acme\\Entry']],
                ];
            }
        }
        File::makeDirectory("{$process->path}/vendor/composer", recursive: true);
        File::put("{$process->path}/vendor/composer/installed.json", (string) json_encode(['packages' => array_values($installed)]));
        File::put("{$process->path}/vendor/autoload.php", '<?php');
        File::put("{$process->path}/composer.lock", (string) json_encode($installed));

        return Process::result();
    }

    private function try(PendingProcess $process): mixed
    {
        $installed = (new PackageDiscovery($process->environment['GLLHUB_PACKAGES_RELEASE'] . '/vendor/composer/installed.json'))->versions();
        $refused = array_intersect_key($this->trialRefuses, $installed);

        return Process::result(output: implode("\n", $refused), exitCode: $refused === [] ? 0 : 1);
    }
}
