<?php

declare(strict_types=1);

namespace Atatusoft\CliBootstrap;

/** Separates declared classmaps from namespace paths when admitting Composer's merged map. */
final class AutoloadRules
{
    /** @var array<string, list<string>> */
    private array $psr4 = [];
    /** @var array<string, list<string>> */
    private array $psr0 = [];
    /** @var list<string> */
    private array $classmaps = [];

    /** @param list<string> $directories */
    public function addPsr4(string $prefix, array $directories): void
    {
        $this->psr4[$prefix] = [...($this->psr4[$prefix] ?? []), ...$directories];
    }

    /** @param list<string> $directories */
    public function addPsr0(string $prefix, array $directories): void
    {
        $this->psr0[$prefix] = [...($this->psr0[$prefix] ?? []), ...$directories];
    }

    public function addClassmap(string $path): void { $this->classmaps[] = $path; }

    public function allowsClass(string $class, string $file): bool
    {
        foreach ($this->classmaps as $path) {
            if ($file === $path || str_starts_with($file, $path . DIRECTORY_SEPARATOR)) return true;
        }
        foreach ($this->psr4 as $prefix => $directories) {
            if (!str_starts_with($class, $prefix)) continue;
            $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
            foreach ($directories as $directory) if (realpath($directory . DIRECTORY_SEPARATOR . $relative) === $file) return true;
        }
        $lastNamespace = strrpos($class, '\\');
        $relative = $lastNamespace === false ? str_replace('_', DIRECTORY_SEPARATOR, $class)
            : str_replace('\\', DIRECTORY_SEPARATOR, substr($class, 0, $lastNamespace + 1))
                . str_replace('_', DIRECTORY_SEPARATOR, substr($class, $lastNamespace + 1));
        foreach ($this->psr0 as $prefix => $directories) {
            if (!str_starts_with($class, $prefix)) continue;
            foreach ($directories as $directory) if (realpath($directory . DIRECTORY_SEPARATOR . $relative . '.php') === $file) return true;
        }
        return false;
    }
}
