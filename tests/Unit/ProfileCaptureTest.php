<?php

declare(strict_types=1);

namespace MarjovanLier\XhprofTrace;

use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Exception;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\GeneratorNotSupportedException;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use RuntimeException;

use function file_get_contents;
use function glob;
use function usleep;

use const GLOB_NOSORT;

/**
 * Runs the real xhprof extension, so it needs ext-xhprof loaded.
 *
 * @internal
 */
#[CoversClass(Trace::class)]
#[CoversClass(ProfilesFolder::class)]
final class ProfileCaptureTest extends TestCase
{
    /**
     * The folder of this test, made on first use.
     */
    private ?TemporaryFolder $temporaryFolder = null;


    /**
     * Removes the folder of this test.
     */
    #[Override]
    protected function tearDown(): void
    {
        $this->temporaryFolder?->remove();
    }


    /**
     * Checks that built-in functions are in the profile, with CPU time and memory.
     *
     * @throws Exception When the count cannot be taken.
     * @throws ExpectationFailedException When the call or its figures are missing.
     * @throws GeneratorNotSupportedException When the list is a generator.
     * @throws RandomException When a name cannot be made.
     * @throws RuntimeException When the folder of this test cannot be created.
     */
    #[Test]
    public function testRecordsBuiltInsWithCpuAndMemory(): void
    {
        $trace = new Trace($this->folder()->path());
        $trace->enable();
        usleep(microseconds: 1);
        $trace->disable();

        $files = $this->profileFiles();

        $this->assertCount(1, $files);

        foreach ($files as $file) {
            // xhprof writes the figures of a call in this order; cpu and mu are there only with their flags.
            $this->assertMatchesRegularExpression(
                '/"[^"]*==>usleep":\{"ct":1,"wt":\d+,"cpu":\d+,"mu":-?\d+,"pmu":\d+\}/',
                (string) file_get_contents($file),
            );
        }
    }


    /**
     * Checks that disable() saves nothing when enable() did not start a profile.
     *
     * @throws ExpectationFailedException When a file was saved.
     * @throws RandomException When a name cannot be made.
     * @throws RuntimeException When the folder of this test cannot be created.
     */
    #[Test]
    public function testDisableWithoutEnableSavesNothing(): void
    {
        new Trace($this->folder()->path())->disable();

        $this->assertSame([], $this->profileFiles());
    }


    /**
     * Checks that a second disable() saves no second, empty profile.
     *
     * @throws Exception When the count cannot be taken.
     * @throws ExpectationFailedException When the number of files differs.
     * @throws GeneratorNotSupportedException When the list is a generator.
     * @throws RandomException When a name cannot be made.
     * @throws RuntimeException When the folder of this test cannot be created.
     */
    #[Test]
    public function testDisableTwiceSavesOneProfile(): void
    {
        $trace = new Trace($this->folder()->path());
        $trace->enable();
        $trace->disable();

        $this->assertCount(1, $this->profileFiles());

        $trace->disable();

        $this->assertCount(1, $this->profileFiles());
    }


    /**
     * Returns the folder of this test, and makes it on first use.
     *
     * @throws RandomException When the folder cannot be named.
     * @throws RuntimeException When the folder cannot be created.
     */
    private function folder(): TemporaryFolder
    {
        return $this->temporaryFolder ??= new TemporaryFolder();
    }


    /**
     * Lists the JSON files in the folder of this test.
     *
     * @return list<string>
     *
     * @throws RandomException When the folder cannot be named.
     * @throws RuntimeException When the folder cannot be created.
     */
    private function profileFiles(): array
    {
        $files = glob("{$this->folder()->path()}*.json", GLOB_NOSORT);

        if ($files === false) {
            return [];
        }

        return $files;
    }
}
