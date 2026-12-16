<?php

declare(strict_types=1);

namespace BEAR\Package\Injector;

use BEAR\Package\Exception\DirectoryNotWritableException;
use BEAR\Package\Types;
use Phar;
use UnexpectedValueException;

use function explode;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function is_array;
use function is_file;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function rename;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;
use function time;
use function uniqid;
use function unlink;

use const JSON_THROW_ON_ERROR;

/**
 * Marker file written after a successful AOT compile.
 *
 * Presence means a compile has run here, not that the scripts still match the sources.
 *
 * @see https://github.com/bearsunday/BEAR.Package/issues/483
 * @psalm-import-type AppName from Types
 * @psalm-import-type Context from Types
 * @psalm-import-type AppDir from Types
 * @internal
 */
final class CompileMarker
{
    public const string FILENAME = '.bear-compile.json';
    private const string PHAR = 'phar://';

    /** @codeCoverageIgnore */
    private function __construct()
    {
    }

    public static function path(string $scriptDir): string
    {
        return $scriptDir . '/' . self::FILENAME;
    }

    /** Null when the directory holds no marker, or one this version cannot read. */
    public static function read(string $scriptDir): CompileRecord|null
    {
        $path = self::path($scriptDir);
        if (! file_exists($path)) {
            return null;
        }

        /** @var mixed $record */
        $record = json_decode((string) @file_get_contents($path), true);
        if (! is_array($record)) {
            return null;
        }

        /** @var mixed $time */
        $time = $record['time'] ?? null;

        return self::record(
            self::field($record, 'app'),
            self::field($record, 'context'),
            self::field($record, 'appDir'),
            is_int($time) ? $time : 0,
        );
    }

    /**
     * @param array<array-key, mixed> $record
     *
     * @return non-empty-string|null
     */
    private static function field(array $record, string $key): string|null
    {
        /** @var mixed $value */
        $value = $record[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param AppName|null $appName
     * @param Context|null $context
     * @param AppDir|null  $appDir
     */
    private static function record(string|null $appName, string|null $context, string|null $appDir, int $time): CompileRecord|null
    {
        if ($appName === null || $context === null || $appDir === null) {
            return null;
        }

        return new CompileRecord($appName, $context, $appDir, $time);
    }

    /**
     * @param AppName $appName
     * @param Context $context
     */
    public static function matches(string $scriptDir, string $appName, string $context, string $appDir): bool
    {
        $record = self::read($scriptDir);

        return $record !== null
            && $record->appName === $appName
            && $record->context === $context
            && ($record->appDir === $appDir || self::samePhar($record->appDir, $appDir));
    }

    /**
     * A phar build records the alias (phar://app.phar, or phar://app.phar/vendor/... for an import);
     * a boot sees the archive's real path.
     */
    private static function samePhar(string $recorded, string $appDir): bool
    {
        if (! str_starts_with($recorded, self::PHAR) || ! str_starts_with($appDir, self::PHAR)) {
            return false;
        }

        [$alias, $dir] = explode('/', substr($recorded, strlen(self::PHAR)), 2) + [1 => ''];
        $dir = $dir === '' ? '' : '/' . $dir;
        $path = substr($appDir, strlen(self::PHAR));
        if (! str_ends_with($path, $dir)) {
            return false;
        }

        $archive = substr($path, 0, strlen($path) - strlen($dir));
        // new Phar() creates a missing archive when phar.readonly is off.
        if (! is_file($archive)) {
            return false;
        }

        try {
            return (new Phar($archive))->getAlias() === $alias;
        } catch (UnexpectedValueException) {
            return false;
        }
    }

    /**
     * Written through a temporary file: a concurrent boot must not read a half-written marker.
     *
     * @throws DirectoryNotWritableException A marker that cannot be persisted makes every later boot recompile.
     */
    public static function write(string $scriptDir, string $appName, string $context, string $appDir): void
    {
        $path = self::path($scriptDir);
        $temp = $path . '.' . uniqid('', true);
        $content = self::content($appName, $context, $appDir);
        if (@file_put_contents($temp, $content) !== false && @rename($temp, $path)) {
            return;
        }

        @unlink($temp);

        throw new DirectoryNotWritableException($path);
    }

    public static function content(string $appName, string $context, string $appDir): string
    {
        return json_encode([
            'app' => $appName,
            'context' => $context,
            'appDir' => $appDir,
            'time' => time(),
        ], JSON_THROW_ON_ERROR) . "\n";
    }
}
