<?php

declare(strict_types=1);

namespace MarjovanLier\XhprofTrace;

use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use RuntimeException;
use SplFileObject;
use Symfony\Component\Console\Output\BufferedOutput;

use function bin2hex;
use function chmod;
use function file_put_contents;
use function is_dir;
use function mkdir;
use function random_bytes;
use function restore_error_handler;
use function scandir;
use function set_error_handler;
use function sys_get_temp_dir;
use function time;
use function unlink;

use const E_USER_WARNING;
use const LOCK_EX;
use const LOCK_UN;
use const SCANDIR_SORT_ASCENDING;

/**
 * Tests the default folder, xhprof-trace/ in the system temp directory.
 *
 * Every test process shares that folder, and Infection runs several at once, so each test holds a lock.
 *
 * @internal
 */
#[CoversClass(Trace::class)]
#[CoversClass(ProfilesFolder::class)]
#[CoversClass(Report::class)]
final class DefaultProfilesDirTest extends TestCase
{
    /**
     * A folder of this test that serves as the working directory, made on first use.
     */
    private ?TemporaryFolder $temporaryFolder = null;


    /**
     * Restores the working directory and removes the folder of this test.
     */
    #[Override]
    protected function tearDown(): void
    {
        $this->temporaryFolder?->remove();
    }


    /**
     * Checks that a Trace without a folder reads the default one.
     *
     * @throws ExpectationFailedException When the probe is not in the report.
     * @throws LogicException When the lock file is a folder.
     * @throws RandomException When a name cannot be made.
     * @throws RuntimeException When the lock file or the folder of this test cannot be made.
     */
    #[Test]
    public function testReadsTheSystemTempFolderByDefault(): void
    {
        $lock = $this->lockDefaultFolder();
        $file = $this->writeProbeProfile();

        try {
            $this->assertStringContainsString('xhprofTraceDefaultFolderProbe', $this->renderReport());
        } finally {
            unlink($file);
            $lock->flock(LOCK_UN);
        }
    }


    /**
     * Checks that a default folder other users can write is neither written nor read, with a warning.
     *
     * @throws ExpectationFailedException When the folder was used or the warnings differ.
     * @throws LogicException When the lock file is a folder.
     * @throws RandomException When a name cannot be made.
     * @throws RuntimeException When the lock file or the folder of this test cannot be made.
     */
    #[Test]
    public function testSkipsADefaultFolderOthersCanWrite(): void
    {
        $lock = $this->lockDefaultFolder();
        $folder = $this->defaultFolder();
        $file = $this->writeProbeProfile();
        $namesBefore = scandir($folder, SCANDIR_SORT_ASCENDING);

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): true {
            $warnings[] = [$level, $message];

            return true;
        });

        // Another user could have made the folder like this, to read what is saved in it.
        chmod($folder, permissions: 0o777);

        try {
            $profilesFolder = new ProfilesFolder(path: null);
            $profilesFolder->save(['main()' => ['ct' => 1, 'wt' => 1, 'cpu' => 1, 'mu' => 1, 'pmu' => 1]]);
            $files = $profilesFolder->profileFiles();
            $namesAfter = scandir($folder, SCANDIR_SORT_ASCENDING);
        } finally {
            restore_error_handler();
            chmod($folder, permissions: 0o700);
            unlink($file);
            $lock->flock(LOCK_UN);
        }

        $warning = [
            E_USER_WARNING,
            "{$folder} is not a private folder of this user, so XhprofTrace neither saves nor reads profiles there.",
        ];

        // One warning from save(), one from profileFiles().
        $this->assertSame([$warning, $warning], $warnings);
        $this->assertSame([], $files);
        // No profile was saved.
        $this->assertSame($namesBefore, $namesAfter);
    }


    /**
     * Waits until no other test process uses the default folder, and makes the folder private.
     *
     * A folder left by an earlier test run or made by hand can be open to others, which the library refuses.
     *
     * @return SplFileObject The lock, held until it is released or the object is freed.
     *
     * @throws LogicException When the lock file is a folder.
     * @throws RandomException When the working folder cannot be named.
     * @throws RuntimeException When the lock file or the working folder cannot be made.
     */
    private function lockDefaultFolder(): SplFileObject
    {
        $this->temporaryFolder ??= new TemporaryFolder();

        $lock = new SplFileObject(sys_get_temp_dir() . '/xhprof-trace-tests.lock', mode: 'c');
        $lock->flock(LOCK_EX);

        $exists = is_dir($this->defaultFolder());

        if (!$exists) {
            mkdir($this->defaultFolder(), permissions: 0o700, recursive: true);
        }

        chmod($this->defaultFolder(), permissions: 0o700);

        return $lock;
    }


    /**
     * Returns the default folder, with a closing slash.
     */
    private function defaultFolder(): string
    {
        return sys_get_temp_dir() . '/xhprof-trace/';
    }


    /**
     * Saves a profile with a recognisable function name in the default folder.
     *
     * @return string The path of the file.
     *
     * @throws RandomException When no random bytes are available for the file name.
     */
    private function writeProbeProfile(): string
    {
        $file = $this->defaultFolder() . time() . '.' . bin2hex(random_bytes(length: 8)) . '.application.json';

        file_put_contents(
            $file,
            data: '{"main()==>xhprofTraceDefaultFolderProbe": {"ct": 1, "wt": 1, "cpu": 1, "mu": 1, "pmu": 1}}',
        );

        return $file;
    }


    /**
     * Renders the report of the default folder.
     */
    private function renderReport(): string
    {
        $bufferedOutput = new BufferedOutput();
        new Trace()->displayReport($bufferedOutput);

        return $bufferedOutput->fetch();
    }
}
