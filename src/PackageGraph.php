<?php

declare(strict_types=1);

namespace Atatusoft\CliBootstrap;

use Composer\Autoload\ClassLoader;
use Composer\Semver\Intervals;
use Composer\Semver\VersionParser;

/**
 * The installed dependency graph is read as data; application requirements are never roots.
 * @phpstan-import-type Snapshot from InstalledMetadata
 */
final class PackageGraph
{
    /** @var array<string, array<string, mixed>> */
    public private(set) array $packages = [];
    /** @var array<string, string> */
    public private(set) array $directories = [];
    /** @var list<string> Dependencies precede their dependants. */
    public private(set) array $selected = [];
    /** @var Snapshot */
    public private(set) array $installed;
    /** @var array<string, true> */
    private array $visited = [];
    private VersionParser $versionParser;
    private ?string $bootstrapName = null;

    private function __construct() {}

    public static function read(string $toolRoot, string $vendorDirectory): self
    {
        $graph = new self();
        $graph->installed = InstalledMetadata::read($vendorDirectory . '/composer/installed.php');
        $installed = self::readJson($vendorDirectory . '/composer/installed.json');
        $packages = $installed['packages'] ?? null;
        if (!is_array($packages) || !array_is_list($packages) || count($packages) > 10_000) {
            throw new \RuntimeException('Composer 2 installed package metadata is required.');
        }
        foreach ($packages as $package) {
            if (!is_array($package)) {
                throw new \RuntimeException('Invalid installed Composer package.');
            }
            $package = self::readObject($package);
            $name = $package['name'] ?? null;
            $installPath = $package['install-path'] ?? null;
            if (!is_string($name) || (!is_string($installPath) && ($package['type'] ?? null) !== 'metapackage')) {
                throw new \RuntimeException('Invalid installed package identity or path.');
            }
            if (isset($graph->packages[$name])) throw new \RuntimeException('Duplicate installed package: ' . $name);
            $graph->packages[$name] = $package;
            $path = is_string($installPath) ? realpath($vendorDirectory . '/composer/' . $installPath) : false;
            // Metapackages have no directory and no autoloadable code.
            if ($path !== false && is_dir($path)) $graph->directories[$name] = $path;
        }
        $roots = [];
        foreach ([$toolRoot, dirname(__DIR__)] as $root) {
            $manifest = self::readJson($root . '/composer.json');
            $name = $manifest['name'] ?? null;
            $path = realpath($root);
            if (!is_string($name) || $path === false) throw new \RuntimeException('A named tool package is required.');
            if (isset($graph->packages[$name])) {
                if (($graph->directories[$name] ?? null) !== $path) {
                    throw new \RuntimeException('The running tool does not match its installed package: ' . $name);
                }
                $graph->verifyInstalledRecord($name);
            }
            $graph->packages[$name] = $manifest;
            $graph->directories[$name] = $path;
            $roots[] = $name;
            if ($root === dirname(__DIR__)) $graph->bootstrapName = $name;
        }
        // Constraint parsing is this library's declared dependency. Load only that
        // namespace while resolving the rest of the graph, then remove the loader.
        if (!class_exists(ClassLoader::class, false)) require_once $vendorDirectory . '/composer/ClassLoader.php';
        $semverRoot = $graph->directories['composer/semver'] ?? throw new \RuntimeException('The bootstrap requires installed composer/semver.');
        $graph->verifyInstalledRecord('composer/semver');
        $semverAutoload = $graph->packages['composer/semver']['autoload'] ?? null;
        $semverPsr4 = is_array($semverAutoload) ? ($semverAutoload['psr-4'] ?? null) : null;
        $semverPaths = is_array($semverPsr4) ? ($semverPsr4['Composer\\Semver\\'] ?? null) : null;
        if (is_string($semverPaths)) $semverPaths = [$semverPaths];
        if (!is_array($semverPaths) || !array_is_list($semverPaths) || $semverPaths === []) {
            throw new \RuntimeException('The installed Semver package has no supported namespace mapping.');
        }
        $constraintLoader = new ClassLoader();
        foreach ($semverPaths as $path) {
            $resolved = is_string($path) ? realpath($semverRoot . '/' . $path) : false;
            if ($resolved === false || !is_dir($resolved) || ($resolved !== $semverRoot && !str_starts_with($resolved, $semverRoot . DIRECTORY_SEPARATOR))) {
                throw new \RuntimeException('The Semver namespace escapes its package or is missing.');
            }
            $constraintLoader->addPsr4('Composer\\Semver\\', $resolved);
        }
        $loadConstraint = static function (string $class) use ($constraintLoader, $semverRoot): void {
            $file = $constraintLoader->findFile($class);
            if ($file === false) return;
            $canonical = realpath($file);
            if ($canonical === false || !str_starts_with($canonical, $semverRoot . DIRECTORY_SEPARATOR)) {
                throw new \RuntimeException('A constraint class escapes its Semver package.');
            }
            (static function (string $source): void { require $source; })($canonical);
        };
        spl_autoload_register($loadConstraint, true, true);
        try {
            $graph->versionParser = new VersionParser();
            foreach ($roots as $root) $graph->visit($root);
        } finally {
            spl_autoload_unregister($loadConstraint);
        }
        return $graph;
    }

    /** @return array<string, mixed> */
    public static function readJson(string $path): array
    {
        $source = is_file($path) ? file_get_contents($path, length: 8_388_609) : false;
        if ($source === false || strlen($source) > 8_388_608) throw new \RuntimeException('Missing or oversized Composer JSON metadata: ' . $path);
        $data = json_decode($source, true, 64, JSON_THROW_ON_ERROR);
        return self::readObject($data);
    }

    /** @return array<string, mixed> */
    private static function readObject(mixed $data): array
    {
        if (!is_array($data)) throw new \RuntimeException('Composer metadata must be a JSON object.');
        $object = [];
        foreach ($data as $key => $value) {
            if (!is_string($key)) throw new \RuntimeException('Composer metadata must have named fields.');
            $object[$key] = $value;
        }
        return $object;
    }

    /** @return array<string, string> */
    public static function readRequirements(mixed $data): array
    {
        if (!is_array($data)) throw new \RuntimeException('Composer requirements must be an object.');
        foreach ($data as $name => $constraint) {
            if (!is_string($name) || !is_string($constraint)) throw new \RuntimeException('Invalid Composer requirement.');
        }
        return $data;
    }

    public function resolve(string $name, string $constraint = '*'): ?string
    {
        if ($name === 'php' || $name === 'php-64bit' || str_starts_with($name, 'ext-')
            || str_starts_with($name, 'lib-') || str_starts_with($name, 'composer-')) {
            if (!str_starts_with($name, 'ext-') || extension_loaded(substr($name, 4))) return null;
        }
        if (isset($this->packages[$name])) {
            $this->verifyVersion($name, $constraint);
            return $name;
        }
        $providers = [];
        foreach ($this->packages as $candidate => $package) {
            foreach (['provide', 'replace'] as $field) {
                $links = self::readRequirements($package[$field] ?? []);
                if (isset($links[$name])) {
                    $provided = $links[$name] === 'self.version'
                        ? [$this->readVersion($candidate), ...($this->installed['versions'][$candidate]['aliases'] ?? [])] : [$links[$name]];
                    foreach ($provided as $version) {
                        if (Intervals::haveIntersections($this->versionParser->parseConstraints($version), $this->versionParser->parseConstraints($constraint))) {
                            $providers[$candidate] = true;
                        }
                    }
                }
            }
        }
        if ($providers === [] && str_starts_with($name, 'ext-')) return null;
        if (count($providers) !== 1) throw new \RuntimeException('Missing or ambiguous installed provider for ' . $name . '.');
        return array_key_first($providers);
    }

    private function visit(string $name): void
    {
        if (isset($this->visited[$name])) return;
        if (!isset($this->directories[$name]) && ($this->packages[$name]['type'] ?? null) !== 'metapackage') {
            throw new \RuntimeException('Required tool package directory is missing: ' . $name);
        }
        $this->verifyInstalledRecord($name);
        $this->visited[$name] = true;
        $requirements = self::readRequirements($this->packages[$name]['require'] ?? []);
        ksort($requirements);
        foreach ($requirements as $required => $constraint) {
            $resolved = $this->resolve($required, $constraint);
            if ($resolved !== null) $this->visit($resolved);
        }
        $this->selected[] = $name;
    }

    private function readVersion(string $name): string
    {
        $package = $this->packages[$name];
        $version = $package['version_normalized'] ?? $package['version'] ?? ($this->installed['versions'][$name]['version'] ?? null);
        if (!is_string($version)) throw new \RuntimeException('Installed package version is unavailable: ' . $name);
        return $version;
    }

    private function verifyVersion(string $name, string $constraint): void
    {
        if ($constraint === '*') return;
        $required = $this->versionParser->parseConstraints($constraint);
        $versions = [$this->readVersion($name), ...($this->installed['versions'][$name]['aliases'] ?? [])];
        foreach ($versions as $version) {
            if (Intervals::haveIntersections($this->versionParser->parseConstraints($version), $required)) return;
        }
        throw new \RuntimeException('Installed package does not satisfy the tool requirement: ' . $name . ' ' . $constraint);
    }

    private function verifyInstalledRecord(string $name): void
    {
        $record = $this->installed['versions'][$name] ?? null;
        // The bootstrap source can be used explicitly before its first local installation.
        // Its version remains unavailable through Composer until installation records it.
        if ($record === null && $name === $this->bootstrapName) return;
        if ($record === null) throw new \RuntimeException('Installed version metadata is missing for ' . $name . '.');
        $expected = $this->directories[$name] ?? null;
        $recordPath = isset($record['install_path']) ? realpath($record['install_path']) : false;
        if (($expected === null && $recordPath !== false) || ($expected !== null && $recordPath !== $expected)) {
            throw new \RuntimeException('Installed version metadata points to a different package: ' . $name);
        }
        $package = $this->packages[$name];
        $version = $package['version_normalized'] ?? null;
        if (is_string($version) && $version !== ($record['version'] ?? null)) {
            throw new \RuntimeException('Installed version metadata disagrees with the package version: ' . $name);
        }
        $source = $package['source'] ?? null;
        $dist = $package['dist'] ?? null;
        $sourceReference = is_array($source) ? ($source['reference'] ?? null) : null;
        $distReference = is_array($dist) ? ($dist['reference'] ?? null) : null;
        // Match Composer's installed.php reference selection for source and dist installs.
        $reference = match ($package['installation-source'] ?? null) {
            'source' => $sourceReference,
            'dist' => $distReference,
            default => null,
        };
        $reference ??= ($sourceReference ?: $distReference) ?: null;
        if (is_string($reference) && $reference !== $record['reference']) {
            throw new \RuntimeException('Installed version metadata disagrees with the package reference: ' . $name);
        }
        if ($name === $this->installed['root']['name'] && realpath($this->installed['root']['install_path']) !== $expected) {
            throw new \RuntimeException('Composer root metadata points to a different tool installation.');
        }
    }

    public function ownsRuntimePath(string $path): bool
    {
        $owner = null;
        $length = -1;
        foreach ($this->directories as $name => $root) {
            if (($path === $root || str_starts_with($path, $root . DIRECTORY_SEPARATOR)) && strlen($root) > $length) {
                $owner = $name;
                $length = strlen($root);
            }
        }
        return in_array($owner, $this->selected, true);
    }
}
