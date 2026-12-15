<?php

declare(strict_types=1);

namespace BEAR\Package\Compiler;

use PHPUnit\Framework\TestCase;

use function BEAR\Package\deleteFiles;
use function file_put_contents;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;

class CompiledWriteDirTest extends TestCase
{
    /** @var non-empty-string */
    private string $scriptDir;

    protected function setUp(): void
    {
        $this->scriptDir = sys_get_temp_dir() . '/bear-writedir-' . uniqid();
        mkdir($this->scriptDir, 0777, true);
        file_put_contents(
            $this->scriptDir . '/BEAR_AppMeta_AbstractAppMeta-.php',
            "<?php\n\nreturn new \\BEAR\\AppMeta\\Meta('FakeVendor\\\\HelloWorld', 'prod-app', '/app', '/write/tmp', '/write/log');\n",
        );
    }

    protected function tearDown(): void
    {
        deleteFiles($this->scriptDir);
        @rmdir($this->scriptDir);
    }

    public function testOf(): void
    {
        $this->assertSame('/write/tmp', CompiledWriteDir::of($this->scriptDir));
    }

    public function testTmpAndLog(): void
    {
        $this->assertSame(['/write/tmp', '/write/log'], (new CompiledWriteDir())($this->scriptDir));
    }
}
