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
 * Has no setUp() that sets a folder, so the test sees the default.
 *
 * @internal
 */
#[CoversClass(Trace::class)]
final class DefaultProfilesDirTest extends TestCase
{
    /**
     * Runs in its own process, because the other tests already set a folder in this one.
     *
     * @throws JsonException
     */
    #[RunInSeparateProcess]
    public function testReadsProfilesFromTheSystemTempFolderByDefault(): void
    {
        $folder = sys_get_temp_dir() . '/xhprof-trace/';
        $file = $folder . time() . '.' . bin2hex(random_bytes(8)) . '.application.json';

        if (!is_dir($folder)) {
            mkdir($folder, recursive: true);
        }

        file_put_contents(
            $file,
            json_encode(
                ['main()==>xhprofTraceDefaultFolderProbe' => ['ct' => 1, 'wt' => 1, 'cpu' => 1, 'mu' => 1, 'pmu' => 1]],
                JSON_THROW_ON_ERROR,
            ),
        );

        try {
            $bufferedOutput = new BufferedOutput();
            Trace::displayReportCLI($bufferedOutput);

            self::assertStringContainsString('xhprofTraceDefaultFolderProbe', $bufferedOutput->fetch());
        } finally {
            unlink($file);
        }
    }
}
