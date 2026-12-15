<?php

declare(strict_types=1);

namespace BEAR\Package\Injector;

use PHPUnit\Framework\TestCase;

use function BEAR\Package\deleteFiles;
use function file_put_contents;
use function mkdir;
use function sys_get_temp_dir;
use function uniqid;

/** A marker this version cannot read is a marker that is not there. */
class CompileMarkerTest extends TestCase
{
    /** @var non-empty-string */
    private string $scriptDir;

    protected function setUp(): void
    {
        $this->scriptDir = sys_get_temp_dir() . '/bear-marker-' . uniqid();
        mkdir($this->scriptDir, 0777, true);
    }

    protected function tearDown(): void
    {
        deleteFiles($this->scriptDir);
    }

    public function testWhatWasWrittenIsWhatIsRead(): void
    {
        CompileMarker::write($this->scriptDir, 'My\App', 'prod-app', '/app');

        $record = CompileMarker::read($this->scriptDir);

        $this->assertInstanceOf(CompileRecord::class, $record);
        $this->assertSame('My\App', $record->appName);
        $this->assertSame('prod-app', $record->context);
        $this->assertSame('/app', $record->appDir);
        $this->assertGreaterThan(0, $record->time);
    }

    public function testAMarkerThatIsNotJson(): void
    {
        $this->marker('not json at all');

        $this->assertNull(CompileMarker::read($this->scriptDir));
    }

    /** The 1.22 marker was a text file, so an upgraded deployment recompiles once. */
    public function testAMarkerMissingTheFieldsThisVersionNeeds(): void
    {
        $this->marker('{"context":"prod-app"}');

        $this->assertNull(CompileMarker::read($this->scriptDir));
    }

    public function testAMarkerWithAnEmptyField(): void
    {
        $this->marker('{"app":"","context":"prod-app","appDir":"/app"}');

        $this->assertNull(CompileMarker::read($this->scriptDir));
    }

    /** Which build the scripts are and the tree they were compiled for, nothing about where that build writes. */
    public function testMatchesTheApplicationContextAndTreeTheScriptsHold(): void
    {
        CompileMarker::write($this->scriptDir, 'My\App', 'prod-app', '/app');

        $this->assertTrue(CompileMarker::matches($this->scriptDir, 'My\App', 'prod-app', '/app'));
        $this->assertFalse(CompileMarker::matches($this->scriptDir, 'My\App', 'prod-hal-app', '/app'));
        $this->assertFalse(CompileMarker::matches($this->scriptDir, 'Other\App', 'prod-app', '/app'));
        $this->assertFalse(CompileMarker::matches($this->scriptDir, 'My\App', 'prod-app', '/moved'));
    }

    /** An alias names no archive until one is opened under it. */
    public function testAPharAliasMatchesNoUnopenedArchive(): void
    {
        CompileMarker::write($this->scriptDir, 'My\App', 'prod-app', 'phar://app.phar');

        $this->assertFalse(CompileMarker::matches($this->scriptDir, 'My\App', 'prod-app', 'phar:///deploy/app.phar'));
    }

    public function testAnImportMatchesOnlyItsOwnDirectoryInTheArchive(): void
    {
        CompileMarker::write($this->scriptDir, 'My\Blog', 'prod-app', 'phar://app.phar/vendor/my/blog');

        $this->assertFalse(CompileMarker::matches($this->scriptDir, 'My\Blog', 'prod-app', 'phar:///deploy/app.phar/vendor/my/shop'));
    }

    public function testAFileThatIsNotAPhar(): void
    {
        $file = $this->scriptDir . '/app.phar';
        file_put_contents($file, 'not a phar');
        CompileMarker::write($this->scriptDir, 'My\App', 'prod-app', 'phar://app.phar');

        $this->assertFalse(CompileMarker::matches($this->scriptDir, 'My\App', 'prod-app', 'phar://' . $file));
    }

    private function marker(string $content): void
    {
        file_put_contents(CompileMarker::path($this->scriptDir), $content);
    }
}
