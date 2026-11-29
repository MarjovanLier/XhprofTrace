<?php

declare(strict_types=1);

namespace MarjovanLier\XhprofTrace;

use PHPUnit\Framework\Attributes\After;
use Random\RandomException;
use RuntimeException;

/**
 * Gives a test case a folder of its own, made on first use and removed after each test.
 *
 * The hook is an #[After] method of a trait, not a tearDown() override in each final test class: such an
 * override must stay protected, which phpforge reports as a member of a final class that could be private.
 *
 * @internal
 */
trait TemporaryFolderTrait
{
    /**
     * The folder of this test, made on first use.
     */
    private ?TemporaryFolder $temporaryFolder = null;


    /**
     * Removes the folder of this test.
     */
    #[After]
    protected function removeTemporaryFolder(): void
    {
        $this->temporaryFolder?->remove();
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
}
