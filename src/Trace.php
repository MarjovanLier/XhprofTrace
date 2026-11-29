<?php

declare(strict_types=1);

namespace MarjovanLier\XhprofTrace;

use Random\RandomException;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;

use function xhprof_disable;
use function xhprof_enable;

use const XHPROF_FLAGS_CPU;
use const XHPROF_FLAGS_MEMORY;

/**
 * Profiles PHP code with the xhprof extension, saves each run as a file, and reports where the time
 * and memory went over all saved runs.
 *
 * @api
 */
final class Trace
{
    /**
     * Where the profile files are saved and read.
     */
    private readonly ProfilesFolder $profilesFolder;

    /**
     * Whether enable() started a profile that disable() has not saved yet.
     */
    private bool $enabled = false;


    /**
     * @param string|null $profilesDir The folder for the profile files; null for xhprof-trace/ in the system
     *                                 temp directory, '' for the current folder.
     */
    public function __construct(?string $profilesDir = null)
    {
        $this->profilesFolder = new ProfilesFolder($profilesDir);
    }


    /**
     * Starts profiling, with CPU time and memory.
     */
    public function enable(): void
    {
        // Built-in functions stay in the profile, so time spent in a database or HTTP call is visible.
        xhprof_enable(XHPROF_FLAGS_MEMORY | XHPROF_FLAGS_CPU);
        $this->enabled = true;
    }


    /**
     * Stops the profiling enable() started and saves the profile; does nothing when it did not start one.
     *
     * @throws RandomException When no random bytes are available for the file name.
     */
    public function disable(): void
    {
        if (!$this->enabled) {
            return;
        }

        $this->enabled = false;
        // Stop first, so the calls that save the file are not in the profile.
        $this->profilesFolder->save(xhprof_disable());
    }


    /**
     * Writes a table of every profiled function, summed over all saved runs.
     *
     * @param OutputInterface $output Where the table is written, such as a command's output; the console by default.
     */
    public function displayReport(OutputInterface $output = new ConsoleOutput()): void
    {
        new Report($this->profilesFolder->profileFiles())->render($output);
    }
}
