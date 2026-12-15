<?php

declare(strict_types=1);

namespace BEAR\Package\Provide\Router;

use Aura\Cli\CliFactory;
use BEAR\Package\Exception\InvalidCliSapiException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function assert;
use function dirname;
use function file_exists;
use function file_put_contents;
use function serialize;
use function unlink;
use function unserialize;

use const DIRECTORY_SEPARATOR;

class CliRouterTest extends TestCase
{
    private CliRouter $router;
    private string $stdInFile;

    protected function setUp(): void
    {
        $stdOut = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'stdout.log';
        $this->stdInFile = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'stdin.text';
        $stdIo = (new CliFactory())->newStdio('php://stdin', $stdOut);
        $httpMethodParams = new HttpMethodParams();
        $httpMethodParams->setStdIn($this->stdInFile);
        $this->router = new CliRouter(new WebRouter('page://self', $httpMethodParams), $stdIo, $this->stdInFile);
    }

    protected function tearDown(): void
    {
        @unlink(__DIR__ . '/stdin.text');
        @unlink(__DIR__ . '/stdout.log');
    }

    /**
     * @return (string|string[])[][]
     * @phpstan-return array{0:              array{0: string, 1: string, 2: array<string>, 3: array<string>, 4: string}}
     */
    public static function argvProvider(): array
    {
        return [
            ['get', 'page://self/?name=bear', ['name' => 'bear'], [], ''],
            ['post', 'page://self/?name=bear', [], ['name' => 'bear'], ''],
            ['put', 'page://self/?name=bear', [], [], 'name=bear'],
            ['patch', 'page://self/?name=bear', [], [], 'name=bear'],
            ['delete', 'page://self/?name=bear', [], [], 'name=bear'],
        ];
    }

    /**
     * @param array<string, string> $get
     * @param array<string, string> $post
     */
    #[DataProvider('argvProvider')]
    public function testMatch(string $argv2, string $argv3, array $get, array $post, string $stdin): void
    {
        $server = [
            'argv' => [
                'php',
                $argv2,
                $argv3,
            ],
            'argc' => 3,
        ];
        $globals = [
            '_GET' => $get,
            '_POST' => $post,
        ];
        if ($stdin) {
            file_put_contents($this->stdInFile, $stdin);
        }

        $request = $this->router->match($globals, $server); // @phpstan-ignore-line
        $this->assertSame($argv2, $request->method);
        $this->assertSame('page://self/', $request->path);
        $this->assertSame(['name' => 'bear'], $request->query);
    }

    public function testMatchDropsNonStringQueryKeys(): void
    {
        // parse_str() casts the numeric key "0" to int, which QueryParamNormalizer::normalize() skips.
        $server = [
            'argv' => [
                'php',
                'get',
                'page://self/?0=zero&name=bear',
            ],
            'argc' => 3,
        ];
        $globals = [
            '_GET' => [],
            '_POST' => [],
        ];
        $request = $this->router->match($globals, $server); // @phpstan-ignore-line
        $this->assertSame(['name' => 'bear'], $request->query);
    }

    public function testMatchWithFragmentAppendsItToPath(): void
    {
        $server = [
            'argv' => [
                'php',
                'get',
                'page://self/user?id=1#link=self:blog',
            ],
            'argc' => 3,
        ];
        $globals = [
            '_GET' => [],
            '_POST' => [],
        ];
        $request = $this->router->match($globals, $server); // @phpstan-ignore-line
        $this->assertSame('page://self/user#link=self:blog', $request->path);
        $this->assertSame(['id' => '1'], $request->query);
        $this->assertSame('get page://self/user?id=1#link=self:blog', (string) $request);
    }

    #[DataProvider('bodyMethodProvider')]
    public function testMatchWithoutStdInFile(string $method): void
    {
        $router = new CliRouter(new WebRouter('page://self', new HttpMethodParams()));
        $server = [
            'argv' => ['php', $method, 'page://self/?name=bear'],
            'argc' => 3,
        ];
        $request = $router->match(['_GET' => [], '_POST' => []], $server); // @phpstan-ignore-line
        $this->assertSame($method, $request->method);
        $this->assertSame(['name' => 'bear'], $request->query);
    }

    /** @return list<array{string}> */
    public static function bodyMethodProvider(): array
    {
        return [['put'], ['patch'], ['delete']];
    }

    public function testOption(): void
    {
        $server = [
            'argv' => [
                'php',
                'options',
                'page://self/',
            ],
            'argc' => 3,
        ];
        $globals = [
            '_GET' => [],
            '_POST' => [],
        ];
        $request = $this->router->match($globals, $server); // @phpstan-ignore-line
        $this->assertSame('options', $request->method);
        $this->assertSame('page://self/', $request->path);
    }

    public function testGenerate(): void
    {
        $actual = $this->router->generate('', []);
        $this->assertFalse((bool) $actual);
    }

    public function testError(): void
    {
        $this->router->setTerminateException(new InvalidArgumentException());
        $this->expectException(InvalidArgumentException::class);
        $server = [
            'argv' => [
                'php',
                'get',
            ],
            'argc' => 2,
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/',
        ];
        $globals = [
            '_GET' => [],
            '_POST' => [],
        ];
        $this->router->match($globals, $server);
    }

    public function testStdInCleanup(): void
    {
        file_put_contents($this->stdInFile, '');
        $exists = file_exists($this->stdInFile);
        $this->assertTrue($exists);
        unset($this->router);
        $exists = file_exists($this->stdInFile);
        $this->assertFalse($exists);
    }

    public function testNonCliSapiThrowsException(): void
    {
        $this->expectException(InvalidCliSapiException::class);
        $server = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/',
        ];
        $globals = [
            '_GET' => [],
            '_POST' => [],
        ];

        $this->router->match($globals, $server);
    }

    public function testSerializable(): void
    {
        $router = unserialize(serialize($this->router));
        assert($router instanceof CliRouter);
        $router->setTerminateException(new InvalidArgumentException());
        $this->expectException(InvalidArgumentException::class);
        $router->match(
            [
                '_GET' => [],
                '_POST' => [],
            ],
            [ // @phpstan-ignore-line
                'argc' => 1,
                'argv' => ['page.php'],
            ],
        );
    }
}
