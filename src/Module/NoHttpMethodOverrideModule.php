<?php

declare(strict_types=1);

namespace BEAR\Package\Module;

use BEAR\Package\Annotation\HttpMethodOverride;
use Override;
use Ray\Di\AbstractModule;

/** A POST stays a POST: `_method` and `X-HTTP-Method-Override` are not read */
final class NoHttpMethodOverrideModule extends AbstractModule
{
    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function configure(): void
    {
        $this->bind()->annotatedWith(HttpMethodOverride::class)->toInstance(false);
    }
}
