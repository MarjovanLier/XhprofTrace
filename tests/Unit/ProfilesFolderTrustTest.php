<?php

declare(strict_types=1);

namespace MarjovanLier\XhprofTrace;

use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use ReflectionException;
use ReflectionMethod;
use RuntimeException;

use function chmod;
use function error_clear_last;
use function error_get_last;
use function mkdir;
use function restore_error_handler;
use function set_error_handler;
use function symlink;
use function trigger_error;

use const E_USER_WARNING;

/**
 * Tests the folder checks that no public call reaches in a repeatable way, through reflection.
 *
 * @internal
 */
#[CoversClass(ProfilesFolder::class)]
final class ProfilesFolderTrustTest extends TestCase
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
     * Checks which folders count as private.
     *
     * @throws ExpectationFailedException When a folder is judged wrongly.
     * @throws RandomException When a name cannot be made.
     * @throws ReflectionException When isPrivate() is missing.
     * @throws RuntimeException When the folder of this test cannot be created.
     */
    #[Test]
    public function testTrustsOnlyARealPrivateFolder(): void
    {
        $target = "{$this->folder()->path()}target";
        mkdir($target);
        chmod($target, permissions: 0o700);
        symlink($target, "{$this->folder()->path()}link");

        $isPrivate = $this->privateMethod('isPrivate');

        $this->assertTrue($isPrivate->invoke(new ProfilesFolder($target)));
        // The link could point anywhere, so a folder of this user is not enough.
        $this->assertFalse($isPrivate->invoke(new ProfilesFolder("{$this->folder()->path()}link")));

        // Any right for others is too much: here they can only enter it, and read a file whose name they know.
        chmod($target, permissions: 0o701);
        $this->assertFalse($isPrivate->invoke(new ProfilesFolder($target)));
    }


    /**
     * Checks that a folder that already exists gives no warning, as when another process just made it.
     *
     * @throws ExpectationFailedException When a warning got through or the handler was not restored.
     * @throws RandomException When a name cannot be made.
     * @throws ReflectionException When create() is missing.
     * @throws RuntimeException When the folder of this test cannot be created.
     */
    #[Test]
    public function testIgnoresAFolderAnotherProcessJustMade(): void
    {
        $create = $this->privateMethod('create');
        $profilesFolder = new ProfilesFolder($this->folder()->path());

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): true {
            $warnings[] = [$level, $message];

            return true;
        });
        error_clear_last();

        try {
            $this->assertTrue($create->invoke($profilesFolder));

            // This one must still reach the handler above, so create() put back the handler it replaced.
            trigger_error('after', E_USER_WARNING);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([[E_USER_WARNING, 'after']], $warnings);
        // The "File exists" warning was held back, so PHP's own handler never saw it.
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
     * Returns a private method of ProfilesFolder.
     *
     * The name is a parameter, so no tool can prove the method exists and the exception stays declared.
     *
     * @throws ReflectionException When the method does not exist.
     */
    private function privateMethod(string $name): ReflectionMethod
    {
        return new ReflectionMethod(ProfilesFolder::class, $name);
    }
}
