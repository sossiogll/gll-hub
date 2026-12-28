<?php

declare(strict_types=1);

namespace App\Installation;

use Closure;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Where the installed packages live, outside the core's own `vendor`:
 *
 *   releases/<id>/   one complete installation: composer.json, composer.lock, vendor
 *   current          a link to the release in use, moved in one step
 *   cache/           Composer's, so the same versions install again without a network
 *
 * Every start of PHP reads the link, and a release is never changed once in use: what runs keeps its files, what
 * starts gets the new ones.
 */
final class PackageFolder
{
    /** A release this young may still be running somewhere, even after two newer ones. */
    private const KEEP_SECONDS = 3600;

    /** @var resource|null */
    private $lock = null;

    private ?string $broken = null;

    /**
     * @param bool $enabled whether this process loads the packages
     * @param string|null $candidate a release to load in place of the one in use, to try it
     */
    public function __construct(private readonly string $path, private readonly bool $enabled = true, private readonly ?string $candidate = null)
    {
    }

    /** The one in use. */
    public function release(): ?string
    {
        // Not is_link and realpath: PHP remembers their answers.
        $target = @readlink("{$this->path}/current");

        return $target === false ? null : "{$this->path}/{$target}";
    }

    public function installedJson(): string
    {
        return $this->vendor() . '/composer/installed.json';
    }

    /** Makes the classes of the installed packages loadable. Their code never stops the core from starting. */
    public function load(): void
    {
        $autoload = $this->vendor() . '/autoload.php';
        if (! is_file($autoload)) {
            return;
        }
        try {
            require_once $autoload;
        } catch (Throwable $e) {
            $this->broken = $e->getMessage();
        }
    }

    /** Why the installed packages could not be loaded, if they could not. */
    public function broken(): ?string
    {
        return $this->broken;
    }

    private function vendor(): string
    {
        // Without a release to load the path leads nowhere, and nothing is found there.
        return ($this->candidate ?? ($this->enabled ? $this->release() : null)) . '/vendor';
    }

    public function cache(): string
    {
        return "{$this->path}/cache";
    }

    /**
     * One installation at a time, whoever asks. The lock is a file's, so it goes away with the process that holds it.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public function exclusively(Closure $work): mixed
    {
        if ($this->lock !== null) {
            return $work();
        }
        $handle = is_dir($this->path) ? @fopen("{$this->path}/lock", 'c') : false;
        if ($handle === false) {
            throw InstallationFailed::because(InstallationProblem::FolderNotWritable, "{$this->path} is missing or cannot be written by this process.");
        }
        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                throw InstallationFailed::because(InstallationProblem::Busy, 'Another installation is running.');
            }
            $this->lock = $handle;

            return $work();
        } finally {
            $this->lock = null;
            fclose($handle);
        }
    }

    /** An empty release, not in use. */
    public function create(): string
    {
        $release = "{$this->path}/releases/" . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
        File::makeDirectory($release, recursive: true);

        return $release;
    }

    public function use(string $release): void
    {
        $previous = $this->release();
        $next = "{$this->path}/next";
        File::delete($next);
        symlink('releases/' . basename($release), $next);
        rename($next, "{$this->path}/current");

        foreach (File::directories("{$this->path}/releases") as $old) {
            if (! in_array(basename($old), [basename($release), basename((string) $previous)], true) && filemtime($old) < time() - self::KEEP_SECONDS) {
                File::deleteDirectory($old);
            }
        }
    }

    public function discard(string $release): void
    {
        File::deleteDirectory($release);
    }
}
