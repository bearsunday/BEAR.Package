<?php

declare(strict_types=1);

namespace BEAR\Package\Compiler;

use BEAR\Package\Exception\PharPathLeakException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

use function sprintf;
use function var_export;

class PharScriptsTest extends TestCase
{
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
