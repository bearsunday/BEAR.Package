<?php

declare(strict_types=1);

namespace BEAR\Package\Compiler;

use BEAR\Package\Exception\PharEntryNotFoundException;
use BEAR\Package\Exception\PharNotCompiledException;
use BEAR\Package\Exception\PharPreloadForAnotherBuildException;
use BEAR\Package\Exception\PharStaleOutputException;
use BEAR\Package\Injector\CompileMarker;
use BEAR\Package\Module\Import\ImportApp;
use Phar;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

use function array_map;
use function assert;
use function BEAR\Package\deleteFiles;
use function chdir;
use function copy;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_exists;
use function file_put_contents;
use function getcwd;
use function implode;
use function is_dir;
use function mkdir;
use function realpath;
use function rmdir;
use function sprintf;
use function str_replace;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function var_export;

use const PHP_BINARY;

/**
 * Writing an archive takes -d phar.readonly=0, so PharBuilder is exercised through the
 * worker, the way Compiler::phar() runs it. Its decisions are PharManifest's.
 *
 * @see PharManifestTest
 */
class PharBuilderTest extends TestCase
{
    /** @var non-empty-string */
    private string $appDir;

    /** @var non-empty-string */
    private string $writeDir;

    protected function setUp(): void
    {
        $this->appDir = sys_get_temp_dir() . '/bear-pharbuild-' . uniqid();
        $this->writeDir = sys_get_temp_dir() . '/bear-write-' . uniqid();
    }

    protected function tearDown(): void
    {
        deleteFiles($this->appDir);
        @rmdir($this->appDir);
        deleteFiles($this->writeDir);
        @rmdir($this->writeDir);
    }

    /** @return non-empty-string */
    private function buildDir(): string
    {
        return $this->appDir . '/var/build/prod-app';
    }

    public function testPacksWhatTheManifestSelected(): void
    {
        $scriptDir = $this->compiled($this->writeDir . '/My/App/prod-app/tmp');
        file_put_contents($scriptDir . '/Fake_App-.php', "<?php\nreturn null;\n");
        file_put_contents($scriptDir . '/compile.lock', 'noise');
        ! is_dir($this->appDir . '/src') && mkdir($this->appDir . '/src', 0777, true);
        file_put_contents($this->appDir . '/src/App.php', "<?php\n");
        file_put_contents($this->appDir . '/.env', 'SECRET=1');
        file_put_contents($this->appDir . '/env.json', '{"SECRET": 2}');
        mkdir($this->appDir . '/vendor-bin/tools/vendor', 0777, true);
        file_put_contents($this->appDir . '/vendor-bin/tools/vendor/phpstan.php', "<?php\n");
        mkdir($this->appDir . '/build/coverage', 0777, true);
        file_put_contents($this->appDir . '/build/coverage/index.html', '<html></html>');
        $this->entry();
        $this->vendor();

        [$exitCode, $output] = $this->worker('public/index.php');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Phar: ' . realpath($this->appDir) . '/app.phar', $output);
        $phar = 'phar://' . realpath($this->appDir . '/app.phar');
        $this->assertTrue(file_exists($phar . '/public/index.php'), 'the stub requires this entry');
        $this->assertTrue(file_exists($phar . '/src/App.php'));
        $this->assertFalse(file_exists($phar . '/var/build/prod-app/di/Fake_App-.php'), 'the scripts of the host build do not ship');
        $this->assertSame('phar://app.phar', CompileMarker::read($phar . '/var/build/prod-app/di')?->appDir, 'the scripts were compiled under the alias');
        $this->assertTrue(file_exists($phar . '/var/build/prod-app/di/' . CompileMarker::FILENAME), 'the boot reads the marker from the archive');
        $this->assertFalse(file_exists($phar . '/.env'));
        $this->assertFalse(file_exists($phar . '/env.json'), 'a secret at the root ships under any name');
        $this->assertFalse(file_exists($phar . '/var/build/prod-app/di/compile.lock'));
        $this->assertFalse(file_exists($phar . '/app.phar'), 'the archive packed itself');
        $this->assertFalse(file_exists($phar . '/vendor-bin/tools/vendor/phpstan.php'));
        $this->assertFalse(file_exists($phar . '/build/coverage/index.html'));
        $this->assertStringContainsString('Not packed: build, vendor-bin', $output, 'a dropped directory is named at the build');
    }

    public function testModuleThatBuildsAPathFromDir(): void
    {
        $this->compiled($this->writeDir . '/My/App/leak-prod-app/tmp', 'leak-prod-app');
        $this->entry();
        mkdir($this->appDir . '/src/Module', 0777, true);
        file_put_contents($this->appDir . '/src/Module/LeakModule.php', <<<'PHP'
            <?php

            namespace FakeVendor\MinApp\Module;

            use Ray\Di\AbstractModule;

            class LeakModule extends AbstractModule
            {
                protected function configure(): void
                {
                    $this->bind()->annotatedWith('template_dir')->toInstance(dirname(__DIR__, 2) . '/templates');
                }
            }
            PHP);
        $this->vendor('src/Module/LeakModule.php');

        [$exitCode, $output] = $this->worker('public/index.php', buildDir: $this->appDir . '/var/build/leak-prod-app');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('PharPathLeakException: ', $output);
        $this->assertStringContainsString(' holds ' . realpath($this->appDir), $output);
        $this->assertFileDoesNotExist($this->appDir . '/app.phar');
    }

    public function testModuleThatFailsUnderTheAlias(): void
    {
        $this->compiled($this->writeDir . '/My/App/boom-prod-app/tmp', 'boom-prod-app');
        $this->entry();
        mkdir($this->appDir . '/src/Module', 0777, true);
        file_put_contents($this->appDir . '/src/Module/BoomModule.php', <<<'PHP'
            <?php

            namespace FakeVendor\MinApp\Module;

            use Ray\Di\AbstractModule;
            use RuntimeException;

            class BoomModule extends AbstractModule
            {
                protected function configure(): void
                {
                    throw new RuntimeException('boom');
                }
            }
            PHP);
        $this->vendor('src/Module/BoomModule.php');

        [$exitCode, $output] = $this->worker('public/index.php', buildDir: $this->appDir . '/var/build/boom-prod-app');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('RuntimeException: boom', $output);
        $this->assertFileDoesNotExist($this->appDir . '/app.phar');
    }

    public function testImportCompiledUnderTheAlias(): void
    {
        $this->import(true);

        [$exitCode, $output] = $this->worker('public/index.php');

        $this->assertSame(0, $exitCode, $output);
        $phar = 'phar://' . realpath($this->appDir . '/app.phar');
        $scripts = $phar . '/import/var/build/prod-app/di';
        $this->assertSame('phar://app.phar/import', CompileMarker::read($scripts)?->appDir);
        $this->assertTrue(CompileMarker::matches($scripts, 'FakeVendor\PharImport', 'prod-app', $phar . '/import'), 'the import boots from the archive');
    }

    public function testImportOfAnImport(): void
    {
        $hostDir = $this->compiled($this->writeDir . '/My/App/prod-app/tmp');
        $this->entry();
        $importDir = $this->importable('import', 'PharImport', true);
        $this->imports($hostDir, 'FakeVendor\\PharImport');
        $this->importable('nested', 'PharNested', true);
        $this->imports($importDir, 'FakeVendor\\PharNested');
        $this->vendor('import/src/Module/AppModule.php', 'nested/src/Module/AppModule.php');

        [$exitCode, $output] = $this->worker('public/index.php');

        $this->assertSame(0, $exitCode, $output);
        $phar = 'phar://' . realpath($this->appDir . '/app.phar');
        $scripts = $phar . '/nested/var/build/prod-app/di';
        $this->assertSame('phar://app.phar/nested', CompileMarker::read($scripts)?->appDir);
        $this->assertTrue(CompileMarker::matches($scripts, 'FakeVendor\PharNested', 'prod-app', $phar . '/nested'), 'the import of the import boots from the archive');
    }

    /** Each is compiled for the archive, so each application and context is reached once. */
    public function testImportsThatImportEachOther(): void
    {
        $hostDir = $this->compiled($this->writeDir . '/My/App/prod-app/tmp');
        $b = 'ReachB' . uniqid();
        $c = 'ReachC' . uniqid();
        $this->imports($this->importable('b', $b, true), 'FakeVendor\\MinApp', 'FakeVendor\\' . $c);
        $this->imports($this->importable('c', $c, true), 'FakeVendor\\' . $b);
        require $this->appDir . '/b/src/Module/AppModule.php';
        require $this->appDir . '/c/src/Module/AppModule.php';
        $host = CompileMarker::read($hostDir);
        assert($host !== null);

        /** @var list<ImportApp> $reached */
        $reached = (new ReflectionMethod(PharBuilder::class, 'reachable'))->invoke(new PharBuilder(), $host, [new ImportApp('blog', 'FakeVendor\\' . $b, 'prod-app')]);

        $this->assertSame(['FakeVendor\\' . $b, 'FakeVendor\\' . $c], array_map(static fn (ImportApp $import): string => $import->appName, $reached));
    }

    public function testImportOfAnImportThatWasNeverCompiled(): void
    {
        $hostDir = $this->compiled($this->writeDir . '/My/App/prod-app/tmp');
        $b = 'ReachB' . uniqid();
        $c = 'ReachC' . uniqid();
        $this->imports($this->importable('b', $b, true), 'FakeVendor\\' . $c);
        unlink($this->importable('c', $c, true) . '/' . CompileMarker::FILENAME);
        require $this->appDir . '/b/src/Module/AppModule.php';
        require $this->appDir . '/c/src/Module/AppModule.php';
        $host = CompileMarker::read($hostDir);
        assert($host !== null);

        $this->expectException(PharNotCompiledException::class);
        (new ReflectionMethod(PharBuilder::class, 'reachable'))->invoke(new PharBuilder(), $host, [new ImportApp('blog', 'FakeVendor\\' . $b, 'prod-app')]);
    }

    /** Recompiled under the alias, the default write directory is inside the archive. */
    public function testImportThatWritesInsideTheArchive(): void
    {
        $this->import(false);

        [$exitCode, $output] = $this->worker('public/index.php');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('PharWritesInsideArchiveException: phar://app.phar/import, writes phar://app.phar/import/var/tmp/prod-app', $output);
        $this->assertFileDoesNotExist($this->appDir . '/app.phar');
    }

    public function testEntryThatIsNotOnDisk(): void
    {
        $this->compiled($this->writeDir . '/My/App/prod-app/tmp');

        $this->expectException(PharEntryNotFoundException::class);
        (new PharBuilder())($this->appDir, $this->buildDir(), 'public/nowhere.php');
    }

    /** The header the compile writes is what the pack matches, so a matching one passes. */
    public function testPreloadOfTheContextBeingPacked(): void
    {
        mkdir($this->appDir, 0777, true);
        file_put_contents($this->appDir . '/preload.php', "<?php\n\n// prod-app preload\n");
        $guard = new ReflectionMethod(PharBuilder::class, 'preloadMatchesTheBuild');

        $guard->invoke(null, $this->appDir, 'prod-app');

        $this->assertFileExists($this->appDir . '/preload.php');
    }

    /** One is written per compile at a fixed path, so the loop over contexts reaches this. */
    public function testPreloadLeftBehindByAnotherContext(): void
    {
        $this->compiled($this->writeDir . '/My/App/prod-app/tmp');
        $this->entry();
        file_put_contents($this->appDir . '/preload.php', "<?php\n\n// prod-hal-app preload\n");

        $this->expectException(PharPreloadForAnotherBuildException::class);
        (new PharBuilder())($this->appDir, $this->buildDir(), 'public/index.php');
    }

    public function testPreloadOfThisContextShips(): void
    {
        $this->compiled($this->writeDir . '/My/App/prod-app/tmp');
        $this->entry();
        $this->vendor();
        file_put_contents($this->appDir . '/preload.php', "<?php\n\n// prod-app preload\n");

        [$exitCode, $output] = $this->worker('public/index.php');

        $this->assertSame(0, $exitCode, $output);
        $this->assertTrue(isset((new Phar($this->appDir . '/app.phar'))['preload.php']));
    }

    /** An entry the manifest drops would leave a stub requiring a path the archive lacks. */
    public function testEntryThatCannotShip(): void
    {
        $this->compiled($this->writeDir . '/My/App/prod-app/tmp');
        file_put_contents($this->appDir . '/.env', 'SECRET=1');
        $this->vendor();

        [$exitCode, $output] = $this->worker('.env');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('PharEntryNotPackedException: ' . realpath($this->appDir) . '/.env', $output);
    }

    public function testEntryInADirectoryOfItsOwn(): void
    {
        $this->compiled($this->writeDir . '/My/App/prod-app/tmp');
        mkdir($this->appDir . '/bootstrap', 0777, true);
        file_put_contents($this->appDir . '/bootstrap/admin.php', "<?php\n");
        $this->vendor();

        [$exitCode, $output] = $this->worker('bootstrap/admin.php');

        $this->assertSame(0, $exitCode, $output);
        $phar = 'phar://' . realpath($this->appDir . '/app.phar');
        $this->assertTrue(file_exists($phar . '/bootstrap/admin.php'), 'the stub requires this entry');
        $this->assertStringNotContainsString('Not packed: bootstrap', $output);
    }

    public function testTreeThatWasNeverCompiled(): void
    {
        $this->entry();

        $this->expectException(PharNotCompiledException::class);
        (new PharBuilder())($this->appDir, $this->buildDir(), 'public/index.php');
    }

    /** Packing into whatever survives at the output path would ship the last build's entries too. */
    public function testPreviousArchiveThatCannotBeRemoved(): void
    {
        $this->compiled($this->writeDir . '/My/App/prod-app/tmp');
        $this->entry();
        mkdir($this->appDir . '/app.phar', 0777, true);

        $this->expectException(PharStaleOutputException::class);
        (new PharBuilder())($this->appDir, $this->buildDir(), 'public/index.php');
    }

    public function testWorkerUnderAReadOnlyPharIni(): void
    {
        $this->compiled($this->writeDir . '/My/App/prod-app/tmp');
        $this->entry();
        $this->vendor();

        [$exitCode, $output] = $this->worker('public/index.php', readOnly: true);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('start this worker with -d phar.readonly=0', $output);
    }

    /** A relative output is resolved before anything else looks at it. */
    public function testRelativeOutputIsResolvedBeforeTheStaleCheck(): void
    {
        $this->compiled($this->writeDir . '/My/App/prod-app/tmp');
        $this->entry();
        mkdir($this->appDir . '/vendor/app.phar', 0777, true);

        $cwd = getcwd();
        chdir($this->appDir);
        try {
            (new PharBuilder())($this->appDir, $this->buildDir(), 'public/index.php', 'vendor/app.phar');
            $this->fail('a directory at the output path is a stale output');
        } catch (PharStaleOutputException $e) {
            $this->assertStringContainsString($this->norm((string) realpath($this->appDir)), $this->norm($e->getMessage()));
        } finally {
            chdir($cwd !== false ? $cwd : dirname(__DIR__, 2));
        }
    }

    /**
     * An output named relative to the tree must not end up inside the archive being written.
     *
     * vendor/ ships, so only the manifest's own exclusion holds the output out of it.
     */
    public function testRelativeOutputUnderTheApplicationTree(): void
    {
        $this->compiled($this->writeDir . '/My/App/prod-app/tmp');
        $this->entry();
        $this->vendor();

        $cwd = getcwd();
        chdir($this->appDir);
        try {
            [$exitCode, $output] = $this->worker('public/index.php', 'vendor/app.phar');
        } finally {
            chdir($cwd !== false ? $cwd : dirname(__DIR__, 2));
        }

        $this->assertSame(0, $exitCode, $output);
        $built = realpath($this->appDir) . '/vendor/app.phar';
        $this->assertStringContainsString($this->norm($built), $this->norm($output));
        $phar = new Phar($built);
        $this->assertTrue(isset($phar['vendor/autoload.php']), 'vendor/ ships');
        $this->assertFalse(isset($phar['vendor/app.phar']), 'the archive packed itself');
    }

    /** The worker runs under the deploy's ini, where assert() is off. */
    public function testWorkerWithoutAnApplication(): void
    {
        [$exitCode, $output] = $this->worker('public/index.php');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('holds no vendor/autoload.php', $output);
    }

    public function testWorkerWithoutItsArguments(): void
    {
        exec(sprintf('%s %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg(self::workerScript())), $lines, $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('usage:', implode("\n", $lines));
    }

    public function testWorkerWithTheRightArgumentCountButAnEmptyBuildDirectory(): void
    {
        [$exitCode, $output] = $this->worker('public/index.php', '', false, '');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('the build directory and the entry are both required', $output);
    }

    /** @return array{int, string} exit code and merged output of one worker run */
    private function worker(string $entry, string $output = '', bool $readOnly = false, string|null $buildDir = null): array
    {
        $command = sprintf(
            '%s -d phar.readonly=%d %s %s %s %s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            (int) $readOnly,
            escapeshellarg(self::workerScript()),
            escapeshellarg($this->appDir),
            escapeshellarg($buildDir ?? $this->buildDir()),
            escapeshellarg($entry),
            escapeshellarg($output),
        );
        exec($command, $lines, $exitCode);

        return [$exitCode, implode("\n", $lines)];
    }

    private static function workerScript(): string
    {
        return dirname(__DIR__, 2) . '/bin/phar-worker.php';
    }

    /**
     * A build: the marker saying which one it is, and the Meta the container answers with.
     *
     * @param non-empty-string $tmpDir
     *
     * @return non-empty-string the script directory the build was written to
     */
    private function compiled(string $tmpDir, string $context = 'prod-app'): string
    {
        $scriptDir = $this->appDir . '/var/build/' . $context . '/di';
        ! is_dir($scriptDir) && mkdir($scriptDir, 0777, true);
        CompileMarker::write($scriptDir, 'FakeVendor\MinApp', $context, $this->appDir);
        ! is_dir($this->appDir . '/src/Resource/Page') && mkdir($this->appDir . '/src/Resource/Page', 0777, true);
        copy(dirname(__DIR__) . '/Fake/fake-min-app/src/Resource/Page/Index.php', $this->appDir . '/src/Resource/Page/Index.php');
        file_put_contents(
            $scriptDir . '/BEAR_AppMeta_AbstractAppMeta-.php',
            sprintf(
                "<?php\n\nreturn new \\BEAR\\AppMeta\\Meta('FakeVendor\\\\MinApp', %s, %s, %s, %s);\n",
                var_export($context, true),
                var_export($this->appDir, true),
                var_export($tmpDir, true),
                var_export(dirname($tmpDir) . '/log', true),
            ),
        );

        return $scriptDir;
    }

    /**
     * A host importing an application inside its tree, whose build writes outside it.
     *
     * @param bool $readOnly whether the import installs ReadOnlyAppModule
     */
    private function import(bool $readOnly): void
    {
        $hostDir = $this->compiled($this->writeDir . '/My/App/prod-app/tmp');
        $this->entry();
        $this->importable('import', 'PharImport', $readOnly);
        $this->imports($hostDir, 'FakeVendor\PharImport');
        $this->vendor('import/src/Module/AppModule.php');
    }

    /**
     * An application at $dir of the tree, compiled on disk.
     *
     * @param non-empty-string $dir
     * @param non-empty-string $vendorName FakeVendor\{$vendorName}
     * @param bool             $readOnly   whether it installs ReadOnlyAppModule
     *
     * @return non-empty-string its script directory
     */
    private function importable(string $dir, string $vendorName, bool $readOnly): string
    {
        $appDir = $this->appDir . '/' . $dir;
        $appName = 'FakeVendor\\' . $vendorName;
        mkdir($appDir . '/src/Module', 0777, true);
        file_put_contents($appDir . '/src/Module/AppModule.php', sprintf(<<<'PHP'
            <?php

            namespace %s\Module;

            use BEAR\Package\Module\ReadOnlyAppModule;
            use BEAR\Package\PackageModule;
            use Ray\Di\AbstractModule;

            class AppModule extends AbstractModule
            {
                protected function configure(): void
                {
                    $this->install(new PackageModule());
                    %s
                }
            }

            class App extends \FakeVendor\MinApp\Module\App
            {
            }
            PHP, $appName, $readOnly ? '$this->install(new ReadOnlyAppModule());' : ''));
        mkdir($appDir . '/src/Resource/Page', 0777, true);
        file_put_contents($appDir . '/src/Resource/Page/Index.php', "<?php\n");
        $scriptDir = $appDir . '/var/build/prod-app/di';
        mkdir($scriptDir, 0777, true);
        CompileMarker::write($scriptDir, $appName, 'prod-app', $appDir);
        $writeDir = $this->writeDir . '/FakeVendor/' . $vendorName . '/prod-app';
        file_put_contents($scriptDir . '/BEAR_AppMeta_AbstractAppMeta-.php', sprintf(
            "<?php\n\nreturn new \\BEAR\\AppMeta\\Meta(%s, 'prod-app', %s, %s, %s);\n",
            var_export($appName, true),
            var_export($appDir, true),
            var_export($writeDir . '/tmp', true),
            var_export($writeDir . '/log', true),
        ));

        return $scriptDir;
    }

    /**
     * The ImportAppConfig binding of a compiled container.
     *
     * @param non-empty-string $scriptDir
     * @param non-empty-string ...$appNames
     */
    private function imports(string $scriptDir, string ...$appNames): void
    {
        $imports = '';
        foreach ($appNames as $appName) {
            $imports .= sprintf("new \\BEAR\\Package\\Module\\Import\\ImportApp('blog', %s, 'prod-app'), ", var_export($appName, true));
        }

        file_put_contents($scriptDir . '/-BEAR_Resource_Annotation_ImportAppConfig.php', "<?php\n\nreturn [" . $imports . "];\n");
    }

    /** Windows spells realpath() with backslashes, and the worker prints what it was given. */
    private function norm(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    private function entry(): void
    {
        mkdir($this->appDir . '/public', 0777, true);
        file_put_contents($this->appDir . '/public/index.php', "<?php\n");
    }

    /**
     * An autoloader the worker can require: the fixture is not a Composer project.
     *
     * @param string ...$appFiles files of the tree to load with it, so their __DIR__ is a path of the tree
     */
    private function vendor(string ...$appFiles): void
    {
        $requires = '';
        foreach ($appFiles as $appFile) {
            $requires .= sprintf("require dirname(__DIR__) . %s;\n", var_export('/' . $appFile, true));
        }

        mkdir($this->appDir . '/vendor', 0777, true);
        file_put_contents(
            $this->appDir . '/vendor/autoload.php',
            sprintf(
                "<?php\n\$loader = require %s;\n%sreturn \$loader;\n",
                var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
                $requires,
            ),
        );
    }
}
