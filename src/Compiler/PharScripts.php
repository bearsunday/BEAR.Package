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
use CallbackFilterIterator;
use FilesystemIterator;
use Iterator;
use Phar;
use Ray\Compiler\Compiler;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function bin2hex;
use function count;
use function file_get_contents;
use function file_put_contents;
use function in_array;
use function is_file;
use function mkdir;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function preg_replace_callback;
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
 * @internal
 */
final class PharScripts
{
    /** A whole path only: not part of a longer name, and not a URL's authority after `scheme:/`. */
    private const string HOST_PATH = '#(?<![\w.-])(?<!:/)%s(?![\w.-])#';

    /** The name of an AOP proxy, which Ray.Aop derives from the directory it compiles into. */
    private const string PROXY_NAME = '/\bclass\s+\K\S+(?=\s+extends\s)/';

    /** A preload.php line that compiles a file of the script directory, capturing the file. */
    private const string PRELOAD_SCRIPT = "#^.*'/%s/([^']+)'.*\n#m";

    /**
     * @param AppDir          $appDir  the tree the archive was built from
     * @param list<ImportApp> $imports every application the host reaches, inside $appDir as PharManifest::roots() requires
     *
     * @return int entries added to the archive
     *
     * @throws PharPathLeakException
     * @throws PharWritesInsideArchiveException
     */
    public function __invoke(Phar $phar, string $alias, string $appDir, CompileRecord $host, array $imports): int
    {
        $root = 'phar://' . $alias;
        $hostPaths = [$appDir, 'phar://' . $phar->getPath()];
        // Laid out as the archive is, so one write adds it all: each write rewrites the whole archive.
        $stage = sys_get_temp_dir() . '/bear-phar-di-' . bin2hex(random_bytes(8));
        mkdir($stage, 0700, true);
        try {
            $scriptDirs = [$this->compile($stage, $root, '', $host->appName, $host->context, $hostPaths)];
            foreach ($imports as $import) {
                $dir = substr($this->slashed($import->appDir()), strlen($this->slashed($appDir)));
                $scriptDirs[] = $this->compile($stage, $root, $dir, $import->appName, $import->context, $hostPaths);
            }

            $this->preload($appDir, $stage, $scriptDirs);
            $staged = new CallbackFilterIterator(
                $this->walk($stage, RecursiveIteratorIterator::LEAVES_ONLY),
                static fn (SplFileInfo $file): bool => ! in_array($file->getFilename(), PharManifest::BUILD_NOISE, true),
            );
            $phar->startBuffering();
            $added = $phar->buildFromIterator($staged, $stage);
            $phar->stopBuffering();

            return count($added);
        } finally {
            $this->remove($stage);
        }
    }

    /**
     * @param non-empty-string       $root
     * @param AppName                $appName
     * @param Context                $context
     * @param list<non-empty-string> $hostPaths
     *
     * @return non-empty-string the script directory, relative to the archive's root
     *
     * @throws PharPathLeakException
     * @throws PharWritesInsideArchiveException
     */
    private function compile(string $stage, string $root, string $dir, string $appName, string $context, array $hostPaths): string
    {
        $appDir = $root . $dir;
        $meta = new Meta($appName, $context, $appDir);
        $scriptDir = substr($meta->buildDir, strlen($root) + 1) . '/di';
        $staged = $stage . '/' . $scriptDir;
        mkdir($staged, 0777, true);
        $module = (new Module())($meta, $context);
        $module->install(new ResourceObjectModule($meta->getResourceListGenerator()));
        (new Compiler())->compile($module, $staged);
        (new Compiler())->compile((new Module())($meta, $context), $staged);
        foreach ((new CompiledWriteDir())($staged) as $writeDir) {
            if (str_starts_with($writeDir, 'phar://')) {
                throw new PharWritesInsideArchiveException($appDir, $writeDir);
            }
        }

        $this->assertNoHostPath($this->scripts($staged), $hostPaths);
        CompileMarker::write($staged, $appName, $context, $appDir);

        return $scriptDir;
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

    /**
     * Point the tree's preload.php at the recompiled proxies.
     *
     * A proxy is matched by its source without its name; a line naming a file the archive lacks
     * and no proxy matches is dropped.
     *
     * @param list<non-empty-string> $scriptDirs relative to the archive's root
     */
    private function preload(string $appDir, string $stage, array $scriptDirs): void
    {
        $preload = $appDir . '/preload.php';
        if (! is_file($preload)) {
            return;
        }

        $contents = (string) file_get_contents($preload);
        foreach ($scriptDirs as $scriptDir) {
            $proxies = [];
            foreach (new FilesystemIterator($stage . '/' . $scriptDir) as $file) {
                /** @var SplFileInfo $file */
                $source = $this->unnamed($file->getPathname());
                if ($source === null) {
                    continue;
                }

                $proxies[$source] = $file->getFilename();
            }

            $contents = (string) preg_replace_callback(
                sprintf(self::PRELOAD_SCRIPT, preg_quote($scriptDir, '#')),
                function (array $line) use ($appDir, $stage, $scriptDir, $proxies): string {
                    if (is_file($stage . '/' . $scriptDir . '/' . $line[1])) {
                        return $line[0];
                    }

                    $source = $this->unnamed($appDir . '/' . $scriptDir . '/' . $line[1]);
                    $proxy = $source === null ? null : $proxies[$source] ?? null;

                    return $proxy === null ? '' : str_replace($line[1], $proxy, $line[0]);
                },
                $contents,
            );
        }

        file_put_contents($stage . '/preload.php', $contents);
    }

    /** A proxy's source without its name; null for any other file. */
    private function unnamed(string $file): string|null
    {
        if (! is_file($file)) {
            return null;
        }

        $source = (string) preg_replace(self::PROXY_NAME, '', (string) file_get_contents($file), 1, $count);

        return $count === 1 ? $source : null;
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
     * @return Iterator<string, SplFileInfo>
     */
    private function walk(string $dir, int $mode): Iterator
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
