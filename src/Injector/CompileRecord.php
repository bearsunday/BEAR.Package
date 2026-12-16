<?php

declare(strict_types=1);

namespace BEAR\Package\Injector;

use BEAR\Package\Types;

/**
 * What a compile wrote into a script directory.
 *
 * @see CompileMarker
 * @psalm-import-type AppName from Types
 * @psalm-import-type Context from Types
 * @psalm-import-type AppDir from Types
 * @internal
 */
final class CompileRecord
{
    /**
     * @param AppName $appName
     * @param Context $context
     * @param AppDir  $appDir
     */
    public function __construct(
        public readonly string $appName,
        public readonly string $context,
        public readonly string $appDir,
        public readonly int $time,
    ) {
    }
}
