<?php

declare(strict_types=1);

namespace Atatusoft\CliBootstrap;

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use Composer\Semver\Semver;

final class Bootstrap
{
    private static bool $attempted = false;

    /** No application autoload.php, autoload_real.php or platform_check.php is executed. */
    public static function load(string $toolRoot, string $vendorDirectory): Runtime
    {
        if (self::$attempted) throw new \LogicException('CLI bootstrap can be attempted only once per process.');
        self::$attempted = true;
        if (spl_autoload_functions() !== []) {
            throw new \RuntimeException('CLI isolation must start before any application autoloader.');
        }
        $vendor = realpath($vendorDirectory);
        if ($vendor === false) throw new \RuntimeException('The tool dependency directory is missing.');
        if (!class_exists(ClassLoader::class, false)) require_once $vendor . '/composer/ClassLoader.php';
        $graph = PackageGraph::read($toolRoot, $vendor);
        // Omitting a vendor directory prevents InstalledVersions from importing installed.php itself.
        $loader = new ClassLoader();
        $paths = [];
        $files = [];
        $classRules = new AutoloadRules();
        foreach ($graph->selected as $name) {
            $root = $graph->directories[$name] ?? null;
            $autoload = $graph->packages[$name]['autoload'] ?? [];
            if (!is_array($autoload)) throw new \RuntimeException('Invalid runtime autoload rules.');
            if ($root === null) {
                if ($autoload !== []) throw new \RuntimeException('A metapackage cannot own autoload rules.');
                continue;
            }
            foreach (['psr-4', 'psr-0'] as $kind) {
                $rules = $autoload[$kind] ?? [];
                if (!is_array($rules)) throw new \RuntimeException('Invalid namespace autoload rules.');
                foreach ($rules as $prefix => $entries) {
                    if (!is_string($prefix)) throw new \RuntimeException('An autoload namespace must be a string.');
                    $directories = [];
                    foreach (self::readPaths($entries) as $entry) {
                        $path = self::resolvePath($root, $entry, allowMissing: true);
                        if (file_exists($path) && !is_dir($path)) throw new \RuntimeException('A namespace autoload path is not a directory.');
                        $directories[] = $path;
                        $paths[] = $path;
                    }
                    if ($kind === 'psr-4') {
                        $loader->addPsr4($prefix, $directories);
                        $classRules->addPsr4($prefix, $directories);
                    } else {
                        $loader->add($prefix, $directories);
                        $classRules->addPsr0($prefix, $directories);
                    }
                }
            }
            foreach (self::readPaths($autoload['classmap'] ?? []) as $entry) {
                // Composer owns wildcard expansion; matched generated entries are checked below.
                foreach (glob($root . '/' . $entry, GLOB_BRACE) ?: [] as $match) {
                    $path = self::resolvePath($root, substr($match, strlen($root) + 1));
                    $paths[] = $path;
                    $classRules->addClassmap($path);
                }
            }
            foreach (self::readPaths($autoload['files'] ?? []) as $entry) {
                $path = self::resolvePath($root, $entry);
                if (!is_file($path)) throw new \RuntimeException('A required dependency bootstrap file is missing.');
                $files[$path] = true;
            }
        }
        $runtime = new Runtime($loader, array_values(array_unique($paths)), $graph->selected, $graph, $classRules);
        $classmap = [];
        foreach (MetadataReader::read($vendor . '/composer/autoload_classmap.php') as $class => $file) {
            if (!is_string($class) || !is_string($file)) throw new \RuntimeException('Invalid generated classmap.');
            $path = realpath($file);
            if ($path !== false && $runtime->contains($path) && $classRules->allowsClass($class, $path)) {
                $classmap[$class] = $path;
            }
        }
        $loader->addClassMap($classmap);
        $orderedFiles = [];
        $filesMap = $vendor . '/composer/autoload_files.php';
        foreach (is_file($filesMap) ? MetadataReader::read($filesMap) : [] as $id => $file) {
            if (!is_string($id) || !is_string($file)) throw new \RuntimeException('Invalid generated file autoload map.');
            $path = realpath($file);
            if ($path !== false && isset($files[$path])) {
                $orderedFiles[$id] = $path;
                unset($files[$path]);
            }
        }
        if ($files !== []) throw new \RuntimeException('Required tool bootstrap files are absent from Composer metadata.');
        $installed = $graph->installed;
        require_once $vendor . '/composer/InstalledVersions.php';
        InstalledVersions::reload($installed);
        $runtime->register();
        try {
            self::verifyPlatform($graph);
            if (!isset($GLOBALS['__composer_autoload_files'])) $GLOBALS['__composer_autoload_files'] = [];
            $loadedFiles =& $GLOBALS['__composer_autoload_files'];
            if (!is_array($loadedFiles)) throw new \RuntimeException('Invalid Composer loaded-file state.');
            foreach ($orderedFiles as $id => $path) {
                if (empty($loadedFiles[$id])) {
                    $loadedFiles[$id] = true;
                    (static function (string $file): void { require $file; })($path);
                }
            }
        } catch (\Throwable $failure) {
            $runtime->unregister();
            throw $failure;
        }
        return $runtime;
    }

    /** @return list<string> */
    private static function readPaths(mixed $value): array
    {
        if (is_string($value)) return [$value];
        if (!is_array($value) || !array_is_list($value)) throw new \RuntimeException('Invalid Composer autoload paths.');
        foreach ($value as $entry) if (!is_string($entry)) throw new \RuntimeException('Invalid Composer autoload path.');
        return $value;
    }

    private static function resolvePath(string $root, string $entry, bool $allowMissing = false): string
    {
        if (str_contains($entry, "\0")) throw new \RuntimeException('Invalid dependency path.');
        $path = realpath($root . '/' . $entry);
        if ($path === false && $allowMissing) {
            $segments = [];
            foreach (explode('/', str_replace('\\', '/', $entry)) as $segment) {
                if ($segment === '' || $segment === '.') continue;
                if ($segment === '..') {
                    if ($segments === []) throw new \RuntimeException('An autoload path escapes its owning package.');
                    array_pop($segments);
                } else $segments[] = $segment;
            }
            $candidate = $root . ($segments === [] ? '' : DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments));
            $suffix = [];
            while (!file_exists($candidate) && !is_link($candidate)) {
                array_unshift($suffix, basename($candidate));
                $candidate = dirname($candidate);
            }
            $ancestor = realpath($candidate);
            if ($ancestor !== false && is_dir($ancestor)) {
                $path = $ancestor . ($suffix === [] ? '' : DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $suffix));
            }
        }
        if ($path === false || ($path !== $root && !str_starts_with($path, $root . DIRECTORY_SEPARATOR))) {
            throw new \RuntimeException('An autoload path escapes its owning package or is missing.');
        }
        return $path;
    }

    private static function verifyPlatform(PackageGraph $graph): void
    {
        foreach ($graph->selected as $name) {
            foreach (PackageGraph::readRequirements($graph->packages[$name]['require'] ?? []) as $required => $constraint) {
                if ($required === 'php') $version = PHP_VERSION;
                elseif ($required === 'php-64bit') $version = PHP_INT_SIZE === 8 ? PHP_VERSION : false;
                elseif (str_starts_with($required, 'ext-')) $version = phpversion(substr($required, 4));
                else continue;
                if ($version === false && str_starts_with($required, 'ext-') && $graph->resolve($required, $constraint) !== null
                    && InstalledVersions::satisfies(new \Composer\Semver\VersionParser(), $required, $constraint)) continue;
                if ($version === false || !Semver::satisfies($version, $constraint)) {
                    throw new \RuntimeException('The selected PHP does not satisfy ' . $name . ': ' . $required . ' ' . $constraint . '.');
                }
            }
        }
    }
}
