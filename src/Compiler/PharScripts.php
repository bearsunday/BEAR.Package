<?php

declare(strict_types=1);

namespace BEAR\Package\Compiler;

use BEAR\AppMeta\Meta;
use BEAR\Package\Exception\PharPathLeakException;
use BEAR\Package\Exception\PharWritesInsideArchiveException;
use BEAR\Package\Injector\CompileMarker;
use BEAR\Package\Injector\CompileRecord;
use BEAR\Package\Module;
use BEAR\Package\Module\Import\ImportApp;
use BEAR\Package\Module\ResourceObjectModule;
use BEAR\Package\Types;
use FilesystemIterator;
use Phar;
use Ray\Compiler\Compiler;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function array_keys;
use function bin2hex;
use function file_get_contents;
use function in_array;
use function mkdir;
use function preg_match;
use function preg_quote;
use function random_bytes;
use function rmdir;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtr;
use function substr;
use function sys_get_temp_dir;
use function unlink;

/**
 * Recompile the DI scripts of the archive's applications with appDir under its alias.
 *
 * @codeCoverageIgnore runs only where a phar is written, which no coverage run does
 * @psalm-import-type AppDir from Types
 * @psalm-import-type AppName from Types
 * @psalm-import-type CompiledScripts from Types
 * @psalm-import-type Context from Types
 */
final class PharScripts
{
    /** A whole path only: not part of a longer name, and not a URL's authority after `scheme:/`. */
    private const string HOST_PATH = '#(?<![\w.-])(?<!:/)%s(?![\w.-])#';

    /**
     * @param AppDir          $appDir  the tree the archive was built from
     * @param list<ImportApp> $imports inside $appDir, as PharManifest::roots() requires
     *
     * @throws PharPathLeakException
     * @throws PharWritesInsideArchiveException
     */
    public function __invoke(Phar $phar, string $alias, string $appDir, CompileRecord $host, array $imports): void
    {
        $root = 'phar://' . $alias;
        $hostPaths = [$appDir, 'phar://' . $phar->getPath()];
        $scriptDirs = $this->compile($root, '', $host->appName, $host->context, $hostPaths);
        foreach ($imports as $import) {
            $dir = substr($this->slashed($import->appDir()), strlen($this->slashed($appDir)));
            $scriptDirs += $this->compile($root, $dir, $import->appName, $import->context, $hostPaths);
        }

        $this->replace($phar, $scriptDirs);
    }

    /**
     * @param non-empty-string       $root
     * @param AppName                $appName
     * @param Context                $context
     * @param list<non-empty-string> $hostPaths
     *
     * @return array<string, CompiledScripts> script directory in the archive => its scripts and marker
     *
     * @throws PharPathLeakException
     * @throws PharWritesInsideArchiveException
     */
    private function compile(string $root, string $dir, string $appName, string $context, array $hostPaths): array
    {
        $appDir = $root . $dir;
        $meta = new Meta($appName, $context, $appDir);
        $stage = sys_get_temp_dir() . '/bear-phar-di-' . bin2hex(random_bytes(8));
        mkdir($stage, 0700, true);
        try {
            $module = (new Module())($meta, $context);
            $module->install(new ResourceObjectModule($meta->getResourceListGenerator()));
            (new Compiler())->compile($module, $stage);
            (new Compiler())->compile((new Module())($meta, $context), $stage);
            $tmpDir = CompiledWriteDir::of($stage);
            if (str_starts_with($tmpDir, 'phar://')) {
                throw new PharWritesInsideArchiveException($appDir, $tmpDir);
            }

            $scripts = $this->scripts($stage);
            $this->assertNoHostPath($scripts, $hostPaths);
            $scripts[CompileMarker::FILENAME] = CompileMarker::content($appName, $context, $appDir);

            return [substr($meta->buildDir, strlen($root) + 1) . '/di/' => $scripts];
        } finally {
            $this->remove($stage);
        }
    }

    /** @return CompiledScripts path relative to $dir => contents */
    private function scripts(string $dir): array
    {
        $scripts = [];
        foreach ($this->walk($dir, RecursiveIteratorIterator::LEAVES_ONLY) as $file) {
            if (in_array($file->getFilename(), PharManifest::BUILD_NOISE, true)) {
                continue;
            }

            $scripts[substr($file->getPathname(), strlen($dir) + 1)] = (string) file_get_contents($file->getPathname());
        }

        return $scripts;
    }

    /**
     * @param CompiledScripts        $scripts
     * @param list<non-empty-string> $hostPaths
     *
     * @throws PharPathLeakException
     */
    private function assertNoHostPath(array $scripts, array $hostPaths): void
    {
        $leaks = [];
        foreach ($scripts as $name => $contents) {
            // Ray.Compiler writes strings through var_export(), which escapes a backslash and an apostrophe.
            $slashed = strtr($contents, ['\\\\' => '/', "\\'" => "'", '\\' => '/']);
            foreach ($hostPaths as $path) {
                if (preg_match(sprintf(self::HOST_PATH, preg_quote($this->slashed($path), '#')), $slashed) !== 1) {
                    continue;
                }

                $leaks[$name] = $path;
            }
        }

        if ($leaks !== []) {
            throw new PharPathLeakException($leaks);
        }
    }

    /** @param array<string, CompiledScripts> $scriptDirs */
    private function replace(Phar $phar, array $scriptDirs): void
    {
        $root = 'phar://' . $phar->getPath() . '/';
        $stale = [];
        foreach ($this->walk($root, RecursiveIteratorIterator::LEAVES_ONLY) as $entry) {
            $name = substr($entry->getPathname(), strlen($root));
            foreach (array_keys($scriptDirs) as $scriptDir) {
                if (str_starts_with($name, $scriptDir)) {
                    $stale[] = $name;
                    break;
                }
            }
        }

        $phar->startBuffering();
        foreach ($stale as $name) {
            $phar->delete($name);
        }

        foreach ($scriptDirs as $scriptDir => $scripts) {
            foreach ($scripts as $name => $contents) {
                $phar[$scriptDir . $name] = $contents;
            }
        }

        $phar->stopBuffering();
    }

    private function slashed(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    /**
     * Paths are joined with `/` on Windows too: the names are phar entries.
     *
     * @param RecursiveIteratorIterator::LEAVES_ONLY|RecursiveIteratorIterator::CHILD_FIRST $mode
     *
     * @return iterable<SplFileInfo>
     */
    private function walk(string $dir, int $mode): iterable
    {
        return new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS), $mode);
    }

    private function remove(string $dir): void
    {
        foreach ($this->walk($dir, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($dir);
    }
}
