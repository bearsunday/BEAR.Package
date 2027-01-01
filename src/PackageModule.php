<?php

declare(strict_types=1);

namespace BEAR\Package;

use BEAR\Package\Exception\UnknownDefaultsException;
use BEAR\Package\Module\NoHttpMethodOverrideModule;
use BEAR\Package\Module\Psr6NullModule;
use BEAR\Package\Provide\Error\VndErrorModule;
use BEAR\Package\Provide\Logger\PsrLoggerModule;
use BEAR\Package\Provide\Representation\CreatedResourceModule;
use BEAR\Package\Provide\Router\WebRouterModule;
use BEAR\QueryRepository\QueryRepositoryModule;
use BEAR\Resource\Module\NoJsonSchemaFallbackModule;
use BEAR\Resource\Module\StatelessResourceModule;
use BEAR\Streamer\StreamModule;
use BEAR\Sunday\Module\SundayModule;
use Override;
use Ray\Compiler\DiCompileModule;
use Ray\Di\AbstractModule;

use function is_string;
use function sprintf;

/**
 * Provides framework base bindings
 */
final class PackageModule extends AbstractModule
{
    private readonly string $defaults;

    /**
     * @param AbstractModule|string|null $defaults The BEAR.Package version whose defaults the app uses, ex) '1.29'
     *                                             ('' keeps the original ones), or the module to chain
     */
    public function __construct(AbstractModule|string|null $defaults = '', AbstractModule|null $module = null)
    {
        $this->defaults = is_string($defaults) ? $defaults : '';

        parent::__construct($defaults instanceof AbstractModule ? $defaults : $module);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function configure(): void
    {
        $this->installDefaults(); // first: an installed module does not replace a binding

        $this->install(new QueryRepositoryModule());
        $this->override(new Psr6NullModule());
        $this->install(new WebRouterModule());
        $this->install(new VndErrorModule());
        $this->install(new PsrLoggerModule());
        $this->install(new StreamModule());
        $this->install(new CreatedResourceModule());
        $this->install(new DiCompileModule(false));
        $this->install(new SundayModule());
    }

    private function installDefaults(): void
    {
        switch ($this->defaults) {
            case '':
                return;

            case '1.29':
                $this->install(new NoHttpMethodOverrideModule());
                $this->install(new NoJsonSchemaFallbackModule());
                $this->install(new StatelessResourceModule());

                return;

            default:
                throw new UnknownDefaultsException(sprintf("'%s' (known: '1.29')", $this->defaults));
        }
    }
}
