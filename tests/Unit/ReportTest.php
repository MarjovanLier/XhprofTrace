<?php

declare(strict_types=1);

namespace MarjovanLier\XhprofTrace;

use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;

use function array_filter;
use function array_map;
use function array_values;
use function chmod;
use function explode;
use function file_put_contents;
use function mkdir;
use function str_starts_with;
use function trim;

use const PHP_EOL;

/**
 * Tests the report through displayReport(), the way a user runs it: profile files in a folder, a table out.
 *
 * @internal
 */
#[CoversClass(Trace::class)]
#[CoversClass(ProfilesFolder::class)]
#[CoversClass(Report::class)]
final class ReportTest extends TestCase
{
    /**
     * The column titles the report prints.
     */
    private const array HEADER = [
        'Function',
        'Calls',
        'Wall incl. (ms)',
        'Wall excl. (ms)',
        'CPU excl. (ms)',
        'Memory change excl. (KB)',
        'Runs',
    ];

    /**
     * One run as xhprof stores it: one entry per caller and callee pair, plus the root "main()".
     *
     * "helper" has two callers and frees memory. The Composer, Zend and PHPStan calls are left out of the
     * report, but their time still comes off their callers. Times are in microseconds, memory in bytes.
     * The class names are made up, so Rector does not turn them into ::class references.
     */
    private const array FIRST_RUN = [
        'main()' => ['ct' => 1, 'wt' => 10_000, 'cpu' => 8_000, 'mu' => 110_592, 'pmu' => 0],
        'main()==>load' => ['ct' => 1, 'wt' => 3_000, 'cpu' => 2_000, 'mu' => 102_400, 'pmu' => 0],
        'load==>Composer\Fixture\Loader::loadClass' => ['ct' => 4, 'wt' => 1_000, 'cpu' => 1_000, 'mu' => 1_024, 'pmu' => 0],
        'load==>helper' => ['ct' => 2, 'wt' => 400, 'cpu' => 300, 'mu' => -2_048, 'pmu' => 0],
        'main()==>query' => ['ct' => 1, 'wt' => 5_000, 'cpu' => 1_000, 'mu' => 1_024, 'pmu' => 0],
        'query==>Zend_Db_Adapter::query' => ['ct' => 1, 'wt' => 4_000, 'cpu' => 500, 'mu' => 512, 'pmu' => 0],
        'query==>helper' => ['ct' => 1, 'wt' => 100, 'cpu' => 100, 'mu' => 0, 'pmu' => 0],
        'main()==>PHPStan\Fixture\Analyser::analyse' => ['ct' => 1, 'wt' => 500, 'cpu' => 500, 'mu' => 0, 'pmu' => 0],
    ];

    /**
     * A second run, with "query" called twice.
     */
    private const array SECOND_RUN = [
        'main()' => ['ct' => 1, 'wt' => 15_000, 'cpu' => 3_000, 'mu' => 2_048, 'pmu' => 0],
        'main()==>query' => ['ct' => 2, 'wt' => 12_000, 'cpu' => 1_500, 'mu' => 1_024, 'pmu' => 0],
        'query==>Zend_Db_Adapter::query' => ['ct' => 2, 'wt' => 3_000, 'cpu' => 1_000, 'mu' => 0, 'pmu' => 0],
    ];

    /**
     * The table rows for SECOND_RUN alone.
     */
    private const array SECOND_RUN_ROWS = [
        ['main()', '1', '15.00', '3.00', '1.50', '1.0', '1'],
        ['query', '2', '12.00', '9.00', '0.50', '1.0', '1'],
    ];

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
     * Checks the sums over two runs and the order of the rows.
     *
     * @throws ExpectationFailedException When the rows differ.
     * @throws RandomException When a name cannot be made.
     * @throws RuntimeException When the folder of this test cannot be created.
     */
    #[Test]
    public function testSumsEveryRunWithHottestFunctionLast(): void
    {
        $this->saveProfile($this->folder()->path(), self::FIRST_RUN);
        $this->saveProfile($this->folder()->path(), self::SECOND_RUN);

        $this->assertSame(
            [
                self::HEADER,
                ['helper', '3', '0.50', '0.50', '0.40', '-2.0', '1'],
                ['load', '1', '3.00', '1.60', '0.70', '101.0', '1'],
                ['main()', '2', '25.00', '4.50', '6.00', '8.0', '2'],
                ['query', '3', '17.00', '9.90', '0.90', '1.5', '2'],
            ],
            $this->renderReport($this->folder()->path()),
        );
    }


    /**
     * Checks that files without profile data and other JSON files are skipped.
     *
     * @throws ExpectationFailedException When the rows differ.
     * @throws RandomException When a name cannot be made.
     * @throws RuntimeException When the folder of this test cannot be created.
     */
    #[Test]
    public function testReadsOnlyProfileFilesThatHoldData(): void
    {
        $this->saveProfile($this->folder()->path(), self::SECOND_RUN);
        // Saved by an older version for a disable without an enable.
        $this->writeFile('1792832674.bbbbbbbbbbbbbbbb.application.json', 'null');
        // Cut off mid-write.
        $this->writeFile('1792832675.cccccccccccccccc.application.json', '{"main()": {"ct": 1,');
        // A folder with a profile's name is not a file.
        mkdir("{$this->folder()->path()}1792832676.dddddddddddddddd.application.json");
        // Valid profile data, but not a file disable() saves.
        $this->writeFile('composer.json', '{"main()": {"ct": 1, "wt": 1, "cpu": 1, "mu": 1, "pmu": 0}}');
        // json_decode() turns a numeric key into an int; the report still reads it as a name. The figures sit on
        // the rounding edge of the report (5 microseconds is 0.01 ms, 4 is 0.00 ms; 52 bytes is 0.1 KB, 51 is 0.0 KB),
        // so a total that starts one off from 0 shows in the table.
        $this->writeFile(
            '1792832677.eeeeeeeeeeeeeeee.application.json',
            '{"42": {"ct": 1, "wt": 4, "cpu": 4, "mu": 51, "pmu": 0}, '
            . '"43": {"ct": 1, "wt": 5, "cpu": 5, "mu": 52, "pmu": 0}}',
        );

        $this->assertSame(
            [
                self::HEADER,
                ['42', '1', '0.00', '0.00', '0.00', '0.0', '1'],
                ['43', '1', '0.01', '0.01', '0.01', '0.1', '1'],
                ...self::SECOND_RUN_ROWS,
            ],
            $this->renderReport($this->folder()->path()),
        );
    }


    /**
     * Checks a folder whose path a pattern search would misread.
     *
     * @throws ExpectationFailedException When the rows differ.
     * @throws RandomException When a name cannot be made.
     * @throws RuntimeException When the folder of this test cannot be created.
     */
    #[Test]
    public function testReadsAFolderWithBracketsInItsName(): void
    {
        // A pattern search would read "[1]" as "the character 1" and find nothing.
        $this->saveProfile("{$this->folder()->path()}run[1]", self::SECOND_RUN);

        $this->assertSame(
            [self::HEADER, ...self::SECOND_RUN_ROWS],
            $this->renderReport("{$this->folder()->path()}run[1]"),
        );
    }


    /**
     * Checks that only the shared default folder is checked for privacy.
     *
     * @throws ExpectationFailedException When the rows differ.
     * @throws RandomException When a name cannot be made.
     * @throws RuntimeException When the folder of this test cannot be created.
     */
    #[Test]
    public function testReadsACallerFolderOthersCanWrite(): void
    {
        // A folder the caller set is the caller's choice.
        chmod($this->folder()->path(), permissions: 0o777);
        $this->saveProfile($this->folder()->path(), self::SECOND_RUN);

        $this->assertSame(
            [self::HEADER, ...self::SECOND_RUN_ROWS],
            $this->renderReport($this->folder()->path()),
        );
    }


    /**
     * Checks the report of an empty folder and of a folder that does not exist.
     *
     * @throws ExpectationFailedException When the rows differ.
     * @throws RandomException When the folder cannot be named.
     * @throws RuntimeException When the folder cannot be created.
     */
    #[Test]
    public function testShowsOnlyTheHeaderWithoutProfiles(): void
    {
        $this->assertSame([self::HEADER], $this->renderReport($this->folder()->path()));
        $this->assertSame([self::HEADER], $this->renderReport("{$this->folder()->path()}missing"));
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
     * Renders the report of a folder and returns the cells of each table row, the header first.
     *
     * @return list<list<string>>
     */
    private function renderReport(string $profilesDir): array
    {
        $bufferedOutput = new BufferedOutput();
        new Trace($profilesDir)->displayReport($bufferedOutput);

        // Border lines start with "+"; header and data lines start with "|".
        $lines = array_filter(
            explode(PHP_EOL, $bufferedOutput->fetch()),
            static fn(string $line): bool => str_starts_with($line, '|'),
        );

        return array_values(array_map(
            /**
             * @return list<string>
             */
            static fn(string $line): array => array_map(
                trim(...),
                explode(separator: '|', string: trim($line, characters: '|')),
            ),
            $lines,
        ));
    }


    /**
     * Saves a profile in a folder, the way disable() does.
     *
     * @param array<string, array{ct: int, wt: int, cpu: int, mu: int, pmu: int}> $profile
     *
     * @throws RandomException When no random bytes are available for the file name.
     */
    private function saveProfile(string $folder, array $profile): void
    {
        new ProfilesFolder($folder)->save($profile);
    }


    /**
     * Writes a file in the folder of this test.
     *
     * @throws RandomException When the folder cannot be named.
     * @throws RuntimeException When the folder cannot be created.
     */
    private function writeFile(string $name, string $contents): void
    {
        file_put_contents($this->folder()->path() . $name, $contents);
    }
}
