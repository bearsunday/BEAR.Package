<?php

declare(strict_types=1);

namespace BEAR\Package\Injector;

use BEAR\AppMeta\Meta;
use BEAR\Package\Exception\DirectoryNotWritableException;
use BEAR\Package\Exception\NotCompiledException;
use BEAR\Package\Injector;
use BEAR\Resource\ResourceInterface;
use BEAR\Sunday\Extension\Application\AppInterface;
use FakeVendor\HelloWorld\FakeCompileStepException;
use FakeVendor\HelloWorld\FakeDep;
use FakeVendor\HelloWorld\FakeDep2;
use FakeVendor\HelloWorld\FakeDepInterface;
use FakeVendor\HelloWorld\Resource\Page\Injection;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;
use Ray\Compiler\CompiledInjector;
use Ray\Compiler\Exception\Unbound;
use Ray\Di\AbstractModule;
use Ray\Di\Injector as RayInjector;
use ReflectionMethod;
use ReflectionProperty;

use function assert;
use function dirname;
use function escapeshellarg;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fileinode;
use function filemtime;
use function glob;
use function ini_get;
use function ini_set;
use function is_int;
use function is_string;
use function json_decode;
use function mkdir;
use function realpath;
use function rmdir;
use function shell_exec;
use function sprintf;
use function str_ends_with;
use function sys_get_temp_dir;
use function time;
use function touch;
use function uniqid;
use function unlink;

use const PHP_BINARY;

class PackageInjectorTest extends TestCase
{
    /** Remove the compile marker and DI scripts so a prod factory() starts cold. */
    private static function cleanProdDi(string $scriptDir): void
    {
        @unlink(CompileMarker::path($scriptDir));
        foreach (glob($scriptDir . '/*.php') ?: [] as $file) {
            @unlink($file);
        }
    }

    public function testOriginalBind(): void
    {
        $injector = Injector::getInstance('FakeVendor\HelloWorld', 'app', dirname(__DIR__) . '/Fake/fake-app');
        $resource = $injector->getInstance(ResourceInterface::class);
        assert($resource instanceof ResourceInterface);
        $page = $resource->newInstance('page://self/injection');
        assert($page instanceof Injection);
        $this->assertInstanceOf(FakeDep::class, $page->foo);
    }

    #[Depends('testOriginalBind')]
    public function testGetOverrideInstance(): void
    {
        $injector = Injector::getOverrideInstance('FakeVendor\HelloWorld', 'app', dirname(__DIR__) . '/Fake/fake-app', new class extends AbstractModule{
            protected function configure(): void
            {
                $this->bind(FakeDepInterface::class)->to(FakeDep2::class);
            }
        });
        $resource = $injector->getInstance(ResourceInterface::class);
        assert($resource instanceof ResourceInterface);
        $page = $resource->newInstance('page://self/injection');
        assert($page instanceof Injection);
        $this->assertInstanceOf(FakeDep2::class, $page->foo);
    }

    public function testOverrideScriptDirIsIsolatedFromDefault(): void
    {
        $appDir = dirname(__DIR__) . '/Fake/fake-app';
        $defaultInjector = Injector::getInstance('FakeVendor\HelloWorld', 'app', $appDir);
        assert($defaultInjector instanceof RayInjector);
        $defaultDir = (new ReflectionProperty(RayInjector::class, 'classDir'))->getValue($defaultInjector);
        assert(is_string($defaultDir));
        $this->assertTrue(str_ends_with($defaultDir, '/di'));

        $overrideModule = new class extends AbstractModule {
            protected function configure(): void
            {
                $this->bind(FakeDepInterface::class)->to(FakeDep2::class);
            }
        };
        $overrideInjector = Injector::getOverrideInstance('FakeVendor\HelloWorld', 'app', $appDir, $overrideModule);
        assert($overrideInjector instanceof RayInjector);
        $overrideDir = (new ReflectionProperty(RayInjector::class, 'classDir'))->getValue($overrideInjector);
        assert(is_string($overrideDir));

        $this->assertSame($defaultDir, dirname($overrideDir));
    }

    public function testDifferentOverrideModulesUseDifferentScriptDirs(): void
    {
        $appDir = dirname(__DIR__) . '/Fake/fake-app';
        $moduleA = new class extends AbstractModule {
            protected function configure(): void
            {
                $this->bind(FakeDepInterface::class)->to(FakeDep2::class);
            }
        };
        $moduleB = new class extends AbstractModule {
            protected function configure(): void
            {
            }
        };

        $injectorA = Injector::getOverrideInstance('FakeVendor\HelloWorld', 'app', $appDir, $moduleA);
        $injectorB = Injector::getOverrideInstance('FakeVendor\HelloWorld', 'app', $appDir, $moduleB);
        assert($injectorA instanceof RayInjector);
        assert($injectorB instanceof RayInjector);

        $dirA = (new ReflectionProperty(RayInjector::class, 'classDir'))->getValue($injectorA);
        $dirB = (new ReflectionProperty(RayInjector::class, 'classDir'))->getValue($injectorB);
        assert(is_string($dirA));
        assert(is_string($dirB));

        $this->assertNotSame($dirA, $dirB);
    }

    #[Depends('testGetOverrideInstance')]
    public function testDefaultInjectorUnaffectedAfterOverride(): void
    {
        (new ReflectionProperty(PackageInjector::class, 'instances'))->setValue([]);

        $injector = Injector::getInstance('FakeVendor\HelloWorld', 'app', dirname(__DIR__) . '/Fake/fake-app');
        $resource = $injector->getInstance(ResourceInterface::class);
        assert($resource instanceof ResourceInterface);
        $page = $resource->newInstance('page://self/injection');
        assert($page instanceof Injection);
        $this->assertInstanceOf(FakeDep::class, $page->foo);
    }

    public function testScriptDirWithoutOverride(): void
    {
        $meta = new Meta('FakeVendor\HelloWorld', 'app', dirname(__DIR__) . '/Fake/fake-app');
        $scriptDir = new ReflectionMethod(PackageInjector::class, 'scriptDir');
        $this->assertSame($meta->appDir . '/var/build/app/di', $scriptDir->invoke(null, $meta, null, false));
    }

    public function testOverrideScriptDirAcrossEntryPoints(): void
    {
        $plain = $this->overrideScriptDirs(0);
        $later = $this->overrideScriptDirs(3);

        $this->assertNotSame($plain['class'], $later['class']);
        $this->assertSame($plain['devDir'], $later['devDir']);
        $this->assertNotSame($plain['prodDir'], $later['prodDir']);
    }

    /**
     * Builds one override module in a fresh process after compiling $anonymousBefore anonymous classes
     *
     * @return array{class: string, devDir: string, prodDir: string}
     */
    private function overrideScriptDirs(int $anonymousBefore): array
    {
        $script = dirname(__DIR__) . '/script/override-script-dir.php';
        // A cached compile would freeze the anonymous class counter
        $command = sprintf('%s -d opcache.enable_cli=0 %s %d', escapeshellarg(PHP_BINARY), escapeshellarg($script), $anonymousBefore);
        $dirs = json_decode((string) shell_exec($command), true);
        $this->assertIsArray($dirs);

        /** @var array{class: string, devDir: string, prodDir: string} $dirs */
        return $dirs;
    }

    public function testFactoryKeysAnOverrideDirectoryByWhetherItIsProd(): void
    {
        $appDir = dirname(__DIR__) . '/Fake/fake-app';
        // One declaration, a fresh instance per factory: override() takes over the module's container
        $newModule = static fn (): AbstractModule => new class extends AbstractModule {
            protected function configure(): void
            {
            }
        };
        $module = $newModule();
        $scriptDir = new ReflectionMethod(PackageInjector::class, 'scriptDir');
        $devMeta = new Meta('FakeVendor\HelloWorld', 'app', $appDir);
        $prodMeta = new Meta('FakeVendor\HelloWorld', 'prod-app', $appDir);

        $dev = PackageInjector::factory($devMeta, 'app', $module);
        $errorLog = sys_get_temp_dir() . '/bear-errorlog-' . uniqid('', true) . '.log';
        $previous = (string) ini_get('error_log');
        ini_set('error_log', $errorLog);
        try {
            $prod = PackageInjector::factory($prodMeta, 'prod-app', $newModule());
        } finally {
            ini_set('error_log', $previous);
            @unlink($errorLog);
        }

        $this->assertSame($scriptDir->invoke(null, $devMeta, $module, false), (new ReflectionProperty(RayInjector::class, 'classDir'))->getValue($dev));
        $prodDir = $scriptDir->invoke(null, $prodMeta, $module, true);
        $compiledDir = (new ReflectionProperty(CompiledInjector::class, 'scriptDir'))->getValue($prod);
        assert(is_string($prodDir) && is_string($compiledDir));
        // CompiledInjector keeps the directory with the platform's separators
        $this->assertSame(realpath($prodDir), realpath($compiledDir));
    }

    public function testProdFactoryReusesAotScriptsWhenMarkerPresent(): void
    {
        (new ReflectionProperty(PackageInjector::class, 'instances'))->setValue([]);
        $appDir = dirname(__DIR__) . '/Fake/fake-app';
        $meta = new Meta('FakeVendor\HelloWorld', 'prod-app', $appDir);
        $scriptDir = $appDir . '/var/build/prod-app/di';
        self::cleanProdDi($scriptDir);

        $first = PackageInjector::factory($meta, 'prod-app');

        $this->assertInstanceOf(CompiledInjector::class, $first);
        $this->assertTrue(file_exists(CompileMarker::path($scriptDir)));

        $phpScripts = glob($scriptDir . '/*.php');
        $this->assertNotFalse($phpScripts);
        $this->assertNotSame([], $phpScripts);
        $inodes = [];
        foreach ($phpScripts as $file) {
            $inodes[$file] = fileinode($file);
        }

        $second = PackageInjector::factory($meta, 'prod-app');
        $this->assertInstanceOf(CompiledInjector::class, $second);
        $second->getInstance(AppInterface::class);
        foreach ($inodes as $file => $inode) {
            $this->assertSame($inode, fileinode($file), $file . ' was rewritten');
        }
    }

    public function testProdFactoryLogsAndCompilesWhenMarkerMissing(): void
    {
        (new ReflectionProperty(PackageInjector::class, 'instances'))->setValue([]);
        $appDir = dirname(__DIR__) . '/Fake/fake-app';
        $meta = new Meta('FakeVendor\HelloWorld', 'prod-app', $appDir);
        $scriptDir = $appDir . '/var/build/prod-app/di';
        self::cleanProdDi($scriptDir);

        // The prod logger writes through ErrorLogHandler, so error_log is the destination.
        $errorLog = sys_get_temp_dir() . '/bear-errorlog-' . uniqid('', true) . '.log';
        $previous = (string) ini_get('error_log');
        ini_set('error_log', $errorLog);

        try {
            $injector = PackageInjector::factory($meta, 'prod-app');
        } finally {
            ini_set('error_log', $previous);
        }

        $this->assertInstanceOf(CompiledInjector::class, $injector);
        $injector->getInstance(AppInterface::class);
        $this->assertStringContainsString('Compiled DI scripts on demand', (string) file_get_contents($errorLog));
        $this->assertTrue(file_exists(CompileMarker::path($scriptDir)));
        @unlink($errorLog);
    }

    public function testProdFactoryIgnoresSourceChangesWhenMarkerPresent(): void
    {
        (new ReflectionProperty(PackageInjector::class, 'instances'))->setValue([]);
        $appDir = dirname(__DIR__) . '/Fake/fake-app';
        $meta = new Meta('FakeVendor\HelloWorld', 'prod-app', $appDir);
        $scriptDir = $appDir . '/var/build/prod-app/di';

        PackageInjector::factory($meta, 'prod-app');
        $phpScripts = glob($scriptDir . '/*.php');
        $this->assertNotFalse($phpScripts);
        $inodes = [];
        foreach ($phpScripts as $file) {
            $inodes[$file] = fileinode($file);
        }

        $source = $appDir . '/src/Module/AppModule.php';
        $original = filemtime($source);
        assert(is_int($original));
        try {
            // A source change must not invalidate the marker — freshness is the
            // deploy's responsibility, not a fingerprint the framework checks.
            touch($source, time() + 5);
            $injector = PackageInjector::factory($meta, 'prod-app');
        } finally {
            touch($source, $original);
        }

        $this->assertInstanceOf(CompiledInjector::class, $injector);
        foreach ($inodes as $file => $inode) {
            $this->assertSame($inode, fileinode($file), $file . ' was rewritten');
        }
    }

    /**
     * A marker over a broken build is a deploy error. The boot hands back the build it was
     * told about - it must not quietly compile a replacement - and resolving through it is
     * what reports the breakage.
     */
    public function testProdFactoryDoesNotRebuildWhenMarkerPresentButScriptsBroken(): void
    {
        (new ReflectionProperty(PackageInjector::class, 'instances'))->setValue([]);
        $appDir = dirname(__DIR__) . '/Fake/fake-app';
        $meta = new Meta('FakeVendor\HelloWorld', 'prod-app', $appDir);
        $scriptDir = $appDir . '/var/build/prod-app/di';

        PackageInjector::factory($meta, 'prod-app');
        $phpScripts = glob($scriptDir . '/*.php');
        $this->assertNotFalse($phpScripts);
        foreach ($phpScripts as $file) {
            unlink($file);
        }

        try {
            $injector = PackageInjector::factory($meta, 'prod-app');
            $this->assertSame([], glob($scriptDir . '/*.php'), 'the broken build was rebuilt');

            $this->expectException(Unbound::class);
            $injector->getInstance(AppInterface::class);
        } finally {
            // Leave the script dir uncompiled so later tests start cold again.
            self::cleanProdDi($scriptDir);
        }
    }

    public function testCompileMarkerEdgeCases(): void
    {
        $missingDir = sys_get_temp_dir() . '/bear-marker-' . uniqid('', true);
        $this->assertFalse(CompileMarker::matches($missingDir, 'FakeVendor\HelloWorld', 'prod-app', '/app'));

        $dir = sys_get_temp_dir() . '/bear-marker-' . uniqid('', true);
        @mkdir($dir, 0777, true);
        try {
            $this->assertFalse(CompileMarker::matches($dir, 'FakeVendor\HelloWorld', 'prod-app', '/app'));
            CompileMarker::write($dir, 'FakeVendor\HelloWorld', 'prod-app', '/app');
            $this->assertTrue(CompileMarker::matches($dir, 'FakeVendor\HelloWorld', 'prod-app', '/app'));
        } finally {
            @unlink(CompileMarker::path($dir));
            @rmdir($dir);
        }
    }

    /**
     * A boot that cannot rewrite the scripts is told the tree holds no build, instead of failing
     * on the write: an archive, an immutable image, or here a path nothing can be created under.
     */
    public function testBootThatCannotReplaceTheScripts(): void
    {
        $inTheWay = sys_get_temp_dir() . '/bear-not-a-dir-' . uniqid('', true);
        file_put_contents($inTheWay, 'not a directory');
        $meta = new Meta('FakeVendor\HelloWorld', 'prod-app', dirname(__DIR__) . '/Fake/fake-app');
        $module = new class extends AbstractModule {
            protected function configure(): void
            {
            }
        };

        try {
            $this->expectException(NotCompiledException::class);
            ProdInjector::create($module, $inTheWay . '/di', $meta, 'prod-app');
        } finally {
            @unlink($inTheWay);
        }
    }

    /** An archive that is not there has no ancestor to ask, and the working directory does not answer for it. */
    public function testBootWhoseScriptDirHasNoExistingAncestor(): void
    {
        $meta = new Meta('FakeVendor\HelloWorld', 'prod-app', dirname(__DIR__) . '/Fake/fake-app');
        $module = new class extends AbstractModule {
            protected function configure(): void
            {
            }
        };

        $this->expectException(NotCompiledException::class);
        ProdInjector::create($module, 'phar:///deploy/app.phar/var/build/prod-app/di', $meta, 'prod-app');
    }

    /** A marker that cannot be persisted makes every later boot recompile, so it must not be swallowed. */
    public function testCompileMarkerWriteFailsLoudlyWhenNotWritable(): void
    {
        $missingDir = sys_get_temp_dir() . '/bear-marker-missing-' . uniqid('', true);
        $this->expectException(DirectoryNotWritableException::class);
        CompileMarker::write($missingDir, 'FakeVendor\HelloWorld', 'prod-app', '/app');
    }

    /** The on-demand branch mirrors the compile command's steps, so a first boot has the same build output. */
    public function testProdFactoryRunsTheStepsOnDemand(): void
    {
        $appDir = dirname(__DIR__) . '/Fake/fake-app';
        $meta = new Meta('FakeVendor\HelloWorld', 'prod-step-app', $appDir);
        $scriptDir = $appDir . '/var/build/prod-step-app/di';
        self::cleanProdDi($scriptDir);
        @unlink($appDir . '/var/build/prod-step-app/alpha/alpha-1.txt');
        @unlink($appDir . '/var/build/prod-step-app/beta/beta-1.txt');

        $injector = PackageInjector::factory($meta, 'prod-step-app');

        $this->assertInstanceOf(CompiledInjector::class, $injector);
        $this->assertFileExists($appDir . '/var/build/prod-step-app/alpha/alpha-1.txt');
        $this->assertFileExists($appDir . '/var/build/prod-step-app/beta/beta-1.txt');
        $this->assertFileExists(CompileMarker::path($scriptDir));
    }

    public function testAFailedStepOnDemandLeavesNoMarker(): void
    {
        $appDir = dirname(__DIR__) . '/Fake/fake-app';
        $meta = new Meta('FakeVendor\HelloWorld', 'prod-failstep-app', $appDir);
        $scriptDir = $appDir . '/var/build/prod-failstep-app/di';
        self::cleanProdDi($scriptDir);

        $this->expectException(FakeCompileStepException::class);

        try {
            PackageInjector::factory($meta, 'prod-failstep-app');
        } finally {
            $this->assertFileDoesNotExist(CompileMarker::path($scriptDir));
        }
    }
}
