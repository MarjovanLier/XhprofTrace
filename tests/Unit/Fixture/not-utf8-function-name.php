<?php

declare(strict_types=1);

namespace MarjovanLier\XhprofTrace\Tests\Unit\Fixture;

/**
 * The name ends in byte 0xE9, Latin-1 for "e" with an acute accent. On its own that byte is not valid UTF-8.
 *
 * The file holds the raw byte because PHP cannot build a function name from an escape sequence.
 */
function xhprofTraceCafé(): void {}

xhprofTraceCafé();
