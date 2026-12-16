<?php

declare(strict_types=1);

namespace BEAR\Package\Exception;

use function implode;
use function sprintf;

/**
 * A DI script of the archive holds a path of the build machine.
 *
 * The module built the path from something other than AppMeta's appDir, such as __DIR__.
 *
 * @see https://bearsunday.github.io/manuals/1.0/en/phar.html#when-the-build-stops
 * @codeCoverageIgnore thrown only where a phar is written, which no coverage run does
 */
final class PharPathLeakException extends RuntimeException
{
    /** @param array<string, string> $leaks script => leaked path */
    public function __construct(array $leaks)
    {
        $lines = [];
        foreach ($leaks as $script => $path) {
            $lines[] = sprintf('%s holds %s', $script, $path);
        }

        parent::__construct(implode('; ', $lines));
    }
}
