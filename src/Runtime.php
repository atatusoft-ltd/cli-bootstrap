<?php

declare(strict_types=1);

namespace Atatusoft\CliBootstrap;

use Composer\Autoload\ClassLoader;

final class Runtime
{
    private ?\Closure $callback = null;

    /**
     * @param list<string> $directories
     * @param list<string> $packages
     */
    public function __construct(
        public readonly ClassLoader $loader,
        public readonly array $directories,
        public readonly array $packages,
        private readonly PackageGraph $graph,
        private readonly AutoloadRules $rules,
    ) {}

    public function register(): void
    {
        if ($this->callback !== null) throw new \LogicException('The scoped CLI runtime is already registered.');
        $this->callback = function (string $class): void {
            $file = $this->loader->findFile($class);
            if ($file === false) return;
            $canonical = realpath($file);
            if ($canonical === false || !$this->contains($canonical) || !$this->rules->allowsClass($class, $canonical)) {
                throw new \RuntimeException('A tool class resolves outside its declared dependency paths.');
            }
            (static function (string $path): void { require $path; })($canonical);
        };
        spl_autoload_register($this->callback, true, true);
    }

    public function unregister(): void
    {
        if ($this->callback !== null) spl_autoload_unregister($this->callback);
        $this->callback = null;
    }

    public function contains(string $path): bool
    {
        if (!$this->graph->ownsRuntimePath($path)) return false;
        foreach ($this->directories as $directory) {
            if ($path === $directory || str_starts_with($path, $directory . DIRECTORY_SEPARATOR)) return true;
        }
        return false;
    }
}
