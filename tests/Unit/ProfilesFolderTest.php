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

use function array_keys;
use function basename;
use function error_clear_last;
use function error_get_last;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function glob;
use function restore_error_handler;
use function rtrim;
use function set_error_handler;

use const E_USER_WARNING;
use const GLOB_NOSORT;

/**
 * Tests where and how profiles are saved.
 *
 * @internal
 */
#[CoversClass(ProfilesFolder::class)]
final class ProfilesFolderTest extends TestCase
{
    /**
     * The figures of one call as xhprof records them.
     */
    private const array CALL = ['ct' => 1, 'wt' => 10, 'cpu' => 8, 'mu' => 0, 'pmu' => 0];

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
     * Checks that a missing folder is made, open to this user only.
     *
     * @throws Exception When the count cannot be taken.
     * @throws ExpectationFailedException When the folder or its mode differ.
     * @throws GeneratorNotSupportedException When the list is a generator.
     * @throws RandomException When a name cannot be made.
     * @throws RuntimeException When the folder of this test cannot be created.
     */
    #[Test]
    public function testCreatesAMissingFolderPrivately(): void
    {
        $folder = "{$this->folder()->path()}new/deeper/";

        new ProfilesFolder($folder)->save(['main()' => self::CALL]);

        $this->assertCount(1, $this->jsonFiles($folder));
        // Only this user may open the folders it made, so other users cannot read the profiles.
        $this->assertSame(0o700, (int) fileperms("{$this->folder()->path()}new") & 0o777);
        $this->assertSame(0o700, (int) fileperms($folder) & 0o777);
    }


    /**
     * Checks that a path without a closing slash still names the folder.
     *
     * @throws Exception When the count cannot be taken.
     * @throws ExpectationFailedException When the file is not in the folder.
     * @throws GeneratorNotSupportedException When the list is a generator.
     * @throws RandomException When a name cannot be made.
     * @throws RuntimeException When the folder of this test cannot be created.
     */
    #[Test]
    public function testSavesInAFolderGivenWithoutSlash(): void
    {
        new ProfilesFolder(rtrim($this->folder()->path(), characters: '/'))->save(['main()' => self::CALL]);

        $this->assertCount(1, $this->jsonFiles($this->folder()->path()));
    }


    /**
     * Checks that an empty path means the working directory.
     *
     * @throws Exception When the count cannot be taken.
     * @throws ExpectationFailedException When the file is not in the working directory.
     * @throws GeneratorNotSupportedException When the list is a generator.
     * @throws RandomException When a name cannot be made.
     * @throws RuntimeException When the folder of this test cannot be created.
     */
    #[Test]
    public function testEmptyPathMeansTheWorkingDirectory(): void
    {
        $workingDirectory = "{$this->folder()->path()}cwd/";

        new ProfilesFolder('')->save(['main()' => self::CALL]);

        $this->assertCount(1, $this->jsonFiles($workingDirectory));
    }


    /**
     * Checks the file names of two saves in the same second.
     *
     * @throws Exception When the count cannot be taken.
     * @throws ExpectationFailedException When a file is missing or misnamed.
     * @throws GeneratorNotSupportedException When the list is a generator.
     * @throws RandomException When a name cannot be made.
     * @throws RuntimeException When the folder of this test cannot be created.
     */
    #[Test]
    public function testKeepsTwoSavesInOneSecondApart(): void
    {
        $profilesFolder = new ProfilesFolder($this->folder()->path());

        foreach (['first', 'second'] as $run) {
            $profilesFolder->save(["main()==>{$run}" => self::CALL]);
        }

        $files = $profilesFolder->profileFiles();

        $this->assertCount(2, $files);
        // A list, although "." and ".." were filtered out ahead of the two files.
        $this->assertSame([0, 1], array_keys($files));

        foreach ($files as $file) {
            $this->assertMatchesRegularExpression('/^\d+\.[0-9a-f]{16}\.application\.json$/', basename($file));
        }
    }


    /**
     * Checks that a byte that is not UTF-8 in a function name is saved as the replacement character.
     *
     * @throws Exception When the count cannot be taken.
     * @throws ExpectationFailedException When the name is not in the file.
     * @throws GeneratorNotSupportedException When the list is a generator.
     * @throws RandomException When a name cannot be made.
     * @throws RuntimeException When the folder of this test cannot be created.
     */
    #[Test]
    public function testSavesANameThatIsNotUtf8(): void
    {
        $profilesFolder = new ProfilesFolder($this->folder()->path());
        // PHP accepts any byte above 0x7f in a function name; a file path in a profile key can hold the same bytes.
        $profilesFolder->save(["main()==>caf\xe9" => self::CALL]);

        $files = $profilesFolder->profileFiles();

        $this->assertCount(1, $files);

        foreach ($files as $file) {
            // The byte became the replacement character U+FFFD, which JSON writes as an escape.
            $this->assertSame(
                '{"main()==>caf\\ufffd":{"ct":1,"wt":10,"cpu":8,"mu":0,"pmu":0}}',
                file_get_contents($file),
            );
        }
    }


    /**
     * Checks that a folder that cannot be made gives one warning that names it, and nothing is saved.
     *
     * @throws ExpectationFailedException When the warnings differ.
     * @throws RandomException When a name cannot be made.
     * @throws RuntimeException When the folder of this test cannot be created.
     */
    #[Test]
    public function testWarnsOnceWhereNoFolderCanBeMade(): void
    {
        // A file stands where the folder would have to go.
        file_put_contents("{$this->folder()->path()}blocker", data: '');
        $folder = "{$this->folder()->path()}blocker/profiles";

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): true {
            $warnings[] = [$level, $message];

            return true;
        });
        error_clear_last();

        try {
            new ProfilesFolder($folder)->save(['main()' => self::CALL]);
        } finally {
            restore_error_handler();
        }

        // A write after the failed mkdir() would warn a second time.
        $this->assertSame(
            [[E_USER_WARNING, "XhprofTrace could not create {$folder}/, so the profile was not saved."]],
            $warnings,
        );
        // mkdir()'s own warning was held back, so PHP's handler never saw it.
        $this->assertNull(error_get_last());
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
     * Lists the JSON files in a folder.
     *
     * @return list<string>
     */
    private function jsonFiles(string $folder): array
    {
        $files = glob("{$folder}*.json", GLOB_NOSORT);

        if ($files === false) {
            return [];
        }

        return $files;
    }
}
