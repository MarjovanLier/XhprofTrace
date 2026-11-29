<?php

declare(strict_types=1);

namespace MarjovanLier\XhprofTrace\Tests\Unit;

use JsonException;
use MarjovanLier\XhprofTrace\Trace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Has no setUp() that sets a folder, so the tests see the default.
 *
 * Each test runs in its own process, because the other tests already set a folder in this one. The default
 * folder is shared by every test process, and Infection runs several at once, so each test holds a lock.
 *
 * @internal
 */
#[CoversClass(Trace::class)]
final class DefaultProfilesDirTest extends TestCase
{
    /**
     * @throws JsonException
     */
    #[RunInSeparateProcess]
    public function testReadsProfilesFromTheSystemTempFolderByDefault(): void
    {
        $lock = $this->lockDefaultFolder();
        $file = $this->writeProbeProfile();

        try {
            self::assertStringContainsString('xhprofTraceDefaultFolderProbe', $this->renderReport());
        } finally {
            unlink($file);
            flock($lock, LOCK_UN);
        }
    }


    /**
     * Runs the real xhprof extension, so it needs ext-xhprof loaded.
     *
     * @throws JsonException
     */
    #[RunInSeparateProcess]
    public function testSkipsADefaultFolderOtherUsersCanWrite(): void
    {
        $lock = $this->lockDefaultFolder();
        $folder = $this->defaultFolder();
        $file = $this->writeProbeProfile();
        $mode = (int) fileperms($folder) & 0o777;
        $namesBefore = scandir($folder);

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = [$level, $message];

            return true;
        });

        // Another user could have made the folder like this, to read what is saved in it.
        chmod($folder, 0o777);

        try {
            Trace::enableXhprof();
            Trace::disableXhprof();
            $report = $this->renderReport();
            $namesAfter = scandir($folder);
        } finally {
            restore_error_handler();
            chmod($folder, $mode);
            unlink($file);
            flock($lock, LOCK_UN);
        }

        $warning = [
            E_USER_WARNING,
            $folder . ' is not a private folder of this user, so XhprofTrace neither saves nor reads profiles there.',
        ];

        // One warning from disableXhprof(), one from the report.
        self::assertSame([$warning, $warning], $warnings);
        self::assertStringNotContainsString('xhprofTraceDefaultFolderProbe', $report);
        // No profile was saved.
        self::assertSame($namesBefore, $namesAfter);
    }


    /**
     * Waits until no other test process uses the default folder, and makes the folder private.
     *
     * @return resource The lock, held until it is released or the process ends.
     */
    private function lockDefaultFolder()
    {
        $lock = fopen(sys_get_temp_dir() . '/xhprof-trace-tests.lock', 'c');
        self::assertIsResource($lock);
        flock($lock, LOCK_EX);

        if (!is_dir($this->defaultFolder())) {
            mkdir($this->defaultFolder(), 0o700, true);
        }

        // A folder left by an earlier test run or made by hand can be open to others, which the library refuses.
        chmod($this->defaultFolder(), 0o700);

        return $lock;
    }


    private function defaultFolder(): string
    {
        return sys_get_temp_dir() . '/xhprof-trace/';
    }


    /**
     * @return string The path of the profile file.
     *
     * @throws JsonException
     */
    private function writeProbeProfile(): string
    {
        $file = $this->defaultFolder() . time() . '.' . bin2hex(random_bytes(8)) . '.application.json';

        file_put_contents(
            $file,
            json_encode(
                ['main()==>xhprofTraceDefaultFolderProbe' => ['ct' => 1, 'wt' => 1, 'cpu' => 1, 'mu' => 1, 'pmu' => 1]],
                JSON_THROW_ON_ERROR,
            ),
        );

        return $file;
    }


    private function renderReport(): string
    {
        $bufferedOutput = new BufferedOutput();
        Trace::displayReportCLI($bufferedOutput);

        return $bufferedOutput->fetch();
    }
}
