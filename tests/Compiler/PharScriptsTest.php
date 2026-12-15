<?php

declare(strict_types=1);

namespace BEAR\Package\Compiler;

use BEAR\Package\Exception\PharPathLeakException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

use function BEAR\Package\deleteFiles;
use function file_get_contents;
use function file_put_contents;
use function mkdir;
use function rmdir;
use function sprintf;
use function str_replace;
use function sys_get_temp_dir;
use function uniqid;
use function var_export;

class PharScriptsTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function proxyDeclarations(): array
    {
        return [
            'class' => ['class Index%s extends Index'],
            'readonly class' => ['readonly class Index%s extends Index'],
            'attribute on the line' => ['#[\AllowDynamicProperties] class Index%s extends Index'],
        ];
    }

    /**
     * The tree's preload names the proxies compiled for the tree; the archive's are named for the stage.
     */
    #[DataProvider('proxyDeclarations')]
    public function testPreloadNamesTheRecompiledProxies(string $declaration): void
    {
        $dir = sys_get_temp_dir() . '/bear-preload-' . uniqid();
        $scriptDir = 'var/build/prod-app/di';
        mkdir($dir . '/app/' . $scriptDir, 0777, true);
        mkdir($dir . '/stage/' . $scriptDir, 0777, true);
        $proxy = "<?php\n\n" . $declaration . " implements \\Ray\\Aop\\WeavedInterface\n{\n}\n";
        file_put_contents($dir . '/app/' . $scriptDir . '/Index111.php', sprintf($proxy, '111'));
        file_put_contents($dir . '/stage/' . $scriptDir . '/Index222.php', sprintf($proxy, '222'));
        file_put_contents($dir . '/stage/' . $scriptDir . '/Foo-.php', "<?php\n");
        file_put_contents($dir . '/stage/' . $scriptDir . '/User222.php', str_replace('Index', 'User', sprintf($proxy, '222')));
        $line = "    opcache_compile_file(__DIR__ . '/%s/%s');\n";
        file_put_contents($dir . '/app/preload.php', "<?php\n" . sprintf($line, $scriptDir, 'Foo-.php') . sprintf($line, $scriptDir, 'Index111.php') . sprintf($line, $scriptDir, 'Gone-.php'));

        try {
            (new ReflectionMethod(PharScripts::class, 'preload'))->invoke(new PharScripts(), $dir . '/app', $dir . '/stage', [$scriptDir]);
            $preload = (string) file_get_contents($dir . '/stage/preload.php');
        } finally {
            deleteFiles($dir);
            @rmdir($dir);
        }

        $this->assertSame("<?php\n" . sprintf($line, $scriptDir, 'Foo-.php') . sprintf($line, $scriptDir, 'Index222.php'), $preload);
    }

    public function testWindowsPathWrittenByVarExport(): void
    {
        $path = 'C:\Users\me\app';
        $script = sprintf("<?php\n\nreturn %s;\n", var_export($path . '\templates', true));

        $this->expectException(PharPathLeakException::class);
        $this->expectExceptionMessage('Foo-.php holds ' . $path);
        (new ReflectionMethod(PharScripts::class, 'assertNoHostPath'))->invoke(new PharScripts(), ['Foo-.php' => $script], [$path]);
    }

    public function testScriptsUnderTheAlias(): void
    {
        $script = sprintf("<?php\n\nreturn %s;\n", var_export('phar://app.phar/templates', true));

        (new ReflectionMethod(PharScripts::class, 'assertNoHostPath'))->invoke(new PharScripts(), ['Foo-.php' => $script], ['/home/me/app']);

        $this->addToAssertionCount(1);
    }

    /** The host at /app is not the app in phar://app.phar. */
    public function testAHostPathInsideTheAlias(): void
    {
        $script = sprintf("<?php\n\nreturn %s;\n", var_export('phar://app.phar/templates', true));

        (new ReflectionMethod(PharScripts::class, 'assertNoHostPath'))->invoke(new PharScripts(), ['Foo-.php' => $script], ['/app']);

        $this->addToAssertionCount(1);
    }

    /** The host at /app is not the user in mysql://app:pw@db. */
    public function testAUrlWhoseAuthorityIsTheHostName(): void
    {
        $script = sprintf("<?php\n\nreturn %s;\n", var_export('mysql://app:pw@db/app', true));

        (new ReflectionMethod(PharScripts::class, 'assertNoHostPath'))->invoke(new PharScripts(), ['Foo-.php' => $script], ['/app']);

        $this->addToAssertionCount(1);
    }

    public function testAFileUrlUnderTheHost(): void
    {
        $script = sprintf("<?php\n\nreturn %s;\n", var_export('file:///app/templates', true));

        $this->expectException(PharPathLeakException::class);
        $this->expectExceptionMessage('Foo-.php holds /app');
        (new ReflectionMethod(PharScripts::class, 'assertNoHostPath'))->invoke(new PharScripts(), ['Foo-.php' => $script], ['/app']);
    }

    public function testAPathUnderTheHost(): void
    {
        $script = sprintf("<?php\n\nreturn %s;\n", var_export('/app/templates', true));

        $this->expectException(PharPathLeakException::class);
        $this->expectExceptionMessage('Foo-.php holds /app');
        (new ReflectionMethod(PharScripts::class, 'assertNoHostPath'))->invoke(new PharScripts(), ['Foo-.php' => $script], ['/app']);
    }

    public function testWindowsPathWrittenWithForwardSlashes(): void
    {
        $path = 'C:\work\app';
        $script = sprintf("<?php\n\nreturn %s;\n", var_export('C:/work/app/config.json', true));

        $this->expectException(PharPathLeakException::class);
        $this->expectExceptionMessage('Foo-.php holds ' . $path);
        (new ReflectionMethod(PharScripts::class, 'assertNoHostPath'))->invoke(new PharScripts(), ['Foo-.php' => $script], [$path]);
    }

    public function testPathWithAnApostrophe(): void
    {
        $path = "/home/O'Brien/app";
        $script = sprintf("<?php\n\nreturn %s;\n", var_export($path . '/templates', true));

        $this->expectException(PharPathLeakException::class);
        $this->expectExceptionMessage('Foo-.php holds ' . $path);
        (new ReflectionMethod(PharScripts::class, 'assertNoHostPath'))->invoke(new PharScripts(), ['Foo-.php' => $script], [$path]);
    }
}
