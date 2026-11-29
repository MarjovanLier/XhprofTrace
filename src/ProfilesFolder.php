<?php

declare(strict_types=1);

namespace MarjovanLier\XhprofTrace;

use JsonException;
use Random\RandomException;

use function array_filter;
use function array_map;
use function array_values;
use function bin2hex;
use function file_put_contents;
use function fileowner;
use function fileperms;
use function fstat;
use function is_dir;
use function is_link;
use function json_encode;
use function mkdir;
use function random_bytes;
use function restore_error_handler;
use function rtrim;
use function scandir;
use function set_error_handler;
use function str_ends_with;
use function sys_get_temp_dir;
use function time;
use function tmpfile;
use function trigger_error;

use const E_USER_WARNING;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const SCANDIR_SORT_ASCENDING;

/**
 * The folder that holds the profile files, and the checks that keep other users out of the default one.
 *
 * @internal
 * @see \MarjovanLier\XhprofTrace\ProfilesFolderTest
 */
final readonly class ProfilesFolder
{
    /**
     * End of the name of every profile file save() writes; profileFiles() returns only files with this ending.
     *
     * Changing it leaves the files users already saved out of their reports.
     */
    private const string PROFILE_FILE_SUFFIX = '.application.json';

    /**
     * The folder, with a closing slash.
     */
    private string $path;

    /**
     * Whether the folder is the default one in the system temp directory, which other users share on Linux.
     */
    private bool $isDefault;


    /**
     * @param string|null $path The folder; null for xhprof-trace/ in the system temp directory, '' for the current one.
     */
    public function __construct(?string $path)
    {
        $this->isDefault = $path === null;
        // The file name is appended to this path, so without a closing slash it would land beside the folder.
        // A path that already ends in a slash gets a second one, which the filesystem reads as one.
        $this->path = match ($path) {
            null => sys_get_temp_dir() . '/xhprof-trace/',
            '' => './',
            default => "{$path}/",
        };
    }


    /**
     * Saves one profile in a new file, and creates the folder when it is missing.
     *
     * @param array<mixed> $profile What xhprof_disable() returned.
     *
     * @throws RandomException When no random bytes are available for the file name.
     */
    public function save(array $profile): void
    {
        $exists = $this->create();
        $usable = $exists && $this->isUsable();

        if (!$usable) {
            return;
        }

        try {
            // Keys hold function names and file paths, which can contain bytes that are not UTF-8;
            // without the substitute flag one such byte would stop the save.
            $json = json_encode($profile, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (JsonException $jsonException) {
            // A profile of integers nested two deep cannot fail to encode, but the application being
            // profiled must not crash on its profiler, so a failure only warns.
            trigger_error("XhprofTrace could not encode a profile: {$jsonException->getMessage()}", E_USER_WARNING);

            return;
        }

        // The random part keeps two runs in the same second from writing to the same file.
        $filename = $this->path . time() . '.' . bin2hex(random_bytes(length: 8)) . self::PROFILE_FILE_SUFFIX;
        file_put_contents($filename, $json);
    }


    /**
     * Lists the profile files in the folder; none when the default folder is not private.
     *
     * @return list<string> The paths of the files.
     */
    public function profileFiles(): array
    {
        $exists = is_dir($this->path);

        if (!$exists) {
            return [];
        }

        $usable = $this->isUsable();

        if (!$usable) {
            return [];
        }

        // A list and a name check instead of glob(), which reads "[" or "*" in the folder path as a pattern.
        // Sorted, so the files come in the same order on every filesystem.
        $names = scandir($this->path, SCANDIR_SORT_ASCENDING);

        if ($names === false) {
            return [];
        }

        $path = $this->path;

        return array_map(
            static fn(string $name): string => "{$path}{$name}",
            // Other JSON files in the same folder (a composer.json, say) are not profiles.
            array_values(array_filter(
                $names,
                static fn(string $name): bool => str_ends_with($name, self::PROFILE_FILE_SUFFIX),
            )),
        );
    }


    /**
     * Whether profiles may be saved in and read from the folder; when they may not, a warning says why.
     *
     * On Linux every user shares the system temp directory, so another user could make the default folder
     * first and read each profile saved in it, or make it a symlink to somewhere else. A folder the caller
     * chose is the caller's responsibility and is not checked.
     */
    private function isUsable(): bool
    {
        if (!$this->isDefault) {
            return true;
        }

        $private = $this->isPrivate();

        if ($private) {
            return true;
        }

        trigger_error(
            "{$this->path} is not a private folder of this user, so XhprofTrace neither saves nor reads profiles there.",
            E_USER_WARNING,
        );

        return false;
    }


    /**
     * Whether the folder is a real folder that belongs to the user this process runs as, and no other user
     * may read, write or enter it.
     */
    private function isPrivate(): bool
    {
        // With the closing slash, is_link() would look at the folder the link points to.
        $folder = rtrim($this->path, characters: '/');

        // tmpfile() makes a file this process owns, which gives the user it runs as without ext-posix.
        $probe = tmpfile();

        if ($probe === false) {
            return false;
        }

        $probeStat = fstat($probe);
        $isLink = is_link($folder);
        $owner = fileowner($folder);
        $permissions = fileperms($folder);

        return $probeStat !== false
            && !$isLink
            && $owner === $probeStat['uid']
            && $permissions !== false
            && ($permissions & 0o077) === 0;
    }


    /**
     * Creates the folder when it is missing, open to the user this process runs as only.
     *
     * mkdir() runs even when the folder exists, because another process can create it between any check
     * and the call. Its warnings, which frameworks often turn into exceptions, are held back: "File exists"
     * is that race, and any other failure, such as a denied permission, becomes one warning that names the
     * folder.
     *
     * @return bool Whether the folder exists afterwards.
     */
    private function create(): bool
    {
        $path = $this->path;
        set_error_handler(static fn(): true => true);
        $created = mkdir($path, permissions: 0o700, recursive: true);
        restore_error_handler();

        $exists = $created || is_dir($path);

        if (!$exists) {
            trigger_error("XhprofTrace could not create {$path}, so the profile was not saved.", E_USER_WARNING);
        }

        return $exists;
    }
}
