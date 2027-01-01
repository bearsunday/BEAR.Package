<?php

declare(strict_types=1);

namespace BEAR\Package;

use BEAR\AppMeta\Meta;
use BEAR\Package\Exception\UnknownDefaultsException;
use BEAR\Package\Module\AppMetaModule;
use BEAR\Package\Module\NoHttpMethodOverrideModule;
use BEAR\Package\Module\WriteModule;
use BEAR\Package\Provide\Router\HttpMethodParamsInterface;
use BEAR\Resource\Exception\JsonSchemaNotFoundException;
use BEAR\Resource\Module\JsonSchemaModule;
use BEAR\Resource\Resource;
use BEAR\Resource\ResourceClient;
use BEAR\Resource\ResourceInterface;
use FakeVendor\HelloWorld\Resource\App\SchemaBesideClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ray\Compiler\CompiledInjector;
use Ray\Compiler\Compiler as DiCompiler;
use Ray\Di\AbstractModule;
use Ray\Di\Injector as RayInjector;
use Ray\Di\InjectorInterface;

use function assert;
use function mkdir;
use function sys_get_temp_dir;
use function uniqid;

final class PackageModuleTest extends TestCase
{
    /** @return array<string, array{callable(AbstractModule): InjectorInterface}> */
    public static function injectors(): array
    {
        return [
            'injector' => [static fn (AbstractModule $module): InjectorInterface => new RayInjector($module)],
            'compiled' => [
                static function (AbstractModule $module): InjectorInterface {
                    $dir = sys_get_temp_dir() . '/' . uniqid('bear-package-defaults-');
                    mkdir($dir);
                    (new DiCompiler())->compile($module, $dir);

                    return new CompiledInjector($dir);
                },
            ],
        ];
    }

    /** @param callable(AbstractModule): InjectorInterface $newInjector */
    #[DataProvider('injectors')]
    public function testWithoutVersion(callable $newInjector): void
    {
        $injector = $newInjector($this->app(new PackageModule()));

        $this->assertSame(['delete', 'put'], $this->overriddenMethods($injector));
        $this->assertInstanceOf(Resource::class, $injector->getInstance(ResourceInterface::class));
        $this->assertSame(200, $this->schemaBesideClass($injector)->onGet()->code);
    }

    /** @param callable(AbstractModule): InjectorInterface $newInjector */
    #[DataProvider('injectors')]
    public function testVersion129(callable $newInjector): void
    {
        $injector = $newInjector($this->app(new PackageModule('1.29')));

        $this->assertSame(['post', 'post'], $this->overriddenMethods($injector));
        $this->assertInstanceOf(ResourceClient::class, $injector->getInstance(ResourceInterface::class));
        $this->expectException(JsonSchemaNotFoundException::class);
        $this->schemaBesideClass($injector)->onGet();
    }

    public function testUnknownVersion(): void
    {
        $this->expectException(UnknownDefaultsException::class);
        $this->expectExceptionMessage("'1.30' (known: '1.29')");

        new PackageModule('1.30');
    }

    public function testModuleIsStillChained(): void
    {
        $chained = new NoHttpMethodOverrideModule();

        $this->assertSame(['post', 'post'], $this->overriddenMethods(new RayInjector(new PackageModule($chained))));
        $this->assertSame(['post', 'post'], $this->overriddenMethods(new RayInjector(new PackageModule(module: $chained))));
        $this->assertSame(['delete', 'put'], $this->overriddenMethods(new RayInjector(new PackageModule(null))));
    }

    public function testStandaloneAfterPackageModule(): void
    {
        $module = new PackageModule();
        $module->install(new NoHttpMethodOverrideModule());

        $this->assertSame(['post', 'post'], $this->overriddenMethods(new RayInjector($module)));
    }

    private function app(PackageModule $module): AbstractModule
    {
        $meta = new Meta('FakeVendor\\HelloWorld', 'app');
        $module->install(new AppMetaModule($meta));
        $module->install(new WriteModule($meta, 'app'));
        $module->install(new JsonSchemaModule(__DIR__, __DIR__));
        $module->install(new class extends AbstractModule {
            protected function configure(): void
            {
                $this->bind(SchemaBesideClass::class);
            }
        });

        return $module;
    }

    private function schemaBesideClass(InjectorInterface $injector): SchemaBesideClass
    {
        $ro = $injector->getInstance(SchemaBesideClass::class);
        assert($ro instanceof SchemaBesideClass);

        return $ro;
    }

    /** @return array{string, string} */
    private function overriddenMethods(InjectorInterface $injector): array
    {
        $params = $injector->getInstance(HttpMethodParamsInterface::class);
        assert($params instanceof HttpMethodParamsInterface);

        return [
            $params->get(['REQUEST_METHOD' => 'POST'], [], ['_method' => 'DELETE'])[0],
            $params->get(['REQUEST_METHOD' => 'POST', 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'PUT'], [], ['id' => '1'])[0],
        ];
    }
}
