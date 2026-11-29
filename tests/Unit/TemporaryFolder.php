<?php

declare(strict_types=1);

namespace MarjovanLier\XhprofTrace;

use Random\RandomException;
use RuntimeException;

use function array_diff;
use function bin2hex;
use function chdir;
use function getcwd;
use function glob;
use function is_dir;
use function is_link;
use function mkdir;
use function random_bytes;
use function rmdir;
use function rtrim;
use function scandir;
use function sys_get_temp_dir;
use function unlink;

use const GLOB_NOSORT;
use const SCANDIR_SORT_NONE;

/**
 * A folder of its own under the system temp directory, removed again with everything in it.
 *
 * Its cwd/ subfolder is the working directory until remove(), so a mutant that drops the folder from a
 * path (under Infection) writes there, not into the repository.
 *
 * @internal
 */
final readonly class TemporaryFolder
{
    /**
     * The folder, with a closing slash.
     */
    private string $path;

    /**
     * The working directory before this folder replaced it.
     */
    private string $previousDirectory;


    /**
     * Creates the folder and its cwd/ subfolder, and makes cwd/ the working directory.
     *
     * @throws RandomException When no random bytes are available for the folder name.
     * @throws RuntimeException When the folder cannot be created.
     */
    public function __construct()
    {
        $this->path = sys_get_temp_dir() . '/xhprof-trace-test-' . bin2hex(random_bytes(length: 4)) . '/';
        $created = mkdir("{$this->path}cwd/", recursive: true);
        $ready = $created || is_dir("{$this->path}cwd/");

        if (!$ready) {
            throw new RuntimeException("Could not create {$this->path}cwd/.");
        }

        $this->previousDirectory = (string) getcwd();
        chdir("{$this->path}cwd/");
    }


    /**
     * Returns the folder, with a closing slash.
     */
    public function path(): string
    {
        return $this->path;
    }


    /**
     * Restores the working directory, and removes the folder, everything in it, and any profile a mutant
     * saved beside it by dropping the closing slash.
     */
    public function remove(): void
    {
        chdir($this->previousDirectory);
        self::removeDirectory($this->path);

        $besideFolder = glob(rtrim($this->path, characters: '/') . '*.application.json', GLOB_NOSORT);

        foreach ($besideFolder === false ? [] : $besideFolder as $file) {
            unlink($file);
        }
    }


    /**
     * Removes a folder and everything in it; a symlink is removed, not followed.
     *
     * A glob would miss the names a mutant can write (no ".json" ending, or a leading dot).
     */
    private static function removeDirectory(string $directory): void
    {
        $entries = scandir($directory, SCANDIR_SORT_NONE);

        foreach (array_diff($entries === false ? [] : $entries, ['.', '..']) as $entry) {
            $path = $directory . $entry;
            $isFolder = is_dir($path) && !is_link($path);

            if ($isFolder) {
                self::removeDirectory("{$path}/");

                continue;
            }

            unlink($path);
        }

        rmdir($directory);
    }
}
