<?php

declare(strict_types=1);

use Atatusoft\CliBootstrap\MetadataReader;
use Atatusoft\CliBootstrap\PackageGraph;
use Atatusoft\CliBootstrap\Runtime;
use Atatusoft\CliBootstrap\AutoloadRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__) . '/bootstrap.php';

/** Existing test dependencies are supplied by the invoking tool; no installation is performed. */
final class BootstrapTest extends TestCase
{
    private string $temporary;

    protected function setUp(): void
    {
        $this->temporary = sys_get_temp_dir() . '/cli-bootstrap-test-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->temporary, 0700));
        // The library reports resolved installation paths, such as /private/var for /var on macOS.
        $this->temporary = (string) realpath($this->temporary);
    }

    protected function tearDown(): void
    {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->temporary, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) rmdir($entry->getPathname());
            else unlink($entry->getPathname());
        }
        rmdir($this->temporary);
    }

    public function testGeneratedMetadataIsParsedAsData(): void
    {
        $file = $this->temporary . '/map.php';
        file_put_contents($file, <<<'PHP'
<?php
$vendorDir = dirname(__DIR__);
$baseDir = dirname($vendorDir);
return array('Vendor\\Example' => $vendorDir . '/package/Class.php', 'root' => __DIR__,
    'nested' => [0 => true, 1 => false, 2 => null, 3 => 'C:\\example\\\'quoted']);
PHP);
        self::assertSame(['Vendor\\Example' => dirname($this->temporary) . '/package/Class.php', 'root' => $this->temporary,
            'nested' => [true, false, null, "C:\\example\\'quoted"]], MetadataReader::read($file));
    }

    /** @return iterable<string, array{string}> */
    public static function executableMetadata(): iterable
    {
        yield 'before return' => ["file_put_contents(__DIR__ . '/marker', 'ran'); return array();"];
        yield 'inside array' => ["return array('x' => file_put_contents(__DIR__ . '/marker', 'ran'));"];
        yield 'after return' => ["return array(); file_put_contents(__DIR__ . '/marker', 'ran');"];
        yield 'unknown variable' => ["\$application = dirname(__DIR__); return array();"];
        yield 'object' => ["return array('object' => new stdClass());"];
        yield 'duplicate key' => ["return array('x' => 1, 'x' => 2);"];
    }

    #[DataProvider('executableMetadata')]
    public function testExecutableMetadataIsRejectedWithoutRunningIt(string $source): void
    {
        $file = $this->temporary . '/map.php';
        file_put_contents($file, '<?php ' . $source);
        try {
            MetadataReader::read($file);
            self::fail('Executable metadata was accepted.');
        } catch (RuntimeException) {
            self::assertFileDoesNotExist($this->temporary . '/marker');
        }
    }

    public function testRealCompilerDependenciesLoadWithoutApplicationOrDevelopmentAutoloaders(): void
    {
        $result = $this->runChild(<<<'PHP'
$GLOBALS['_composer_autoload_path'] = $argv[3] . '/poison.php';
file_put_contents($GLOBALS['_composer_autoload_path'], '<?php file_put_contents(__DIR__."/marker","ran");');
$runtime = Atatusoft\CliBootstrap\Bootstrap::load($argv[2], $argv[2] . '/vendor');
if (class_exists('PHPUnit\\Framework\\TestCase') || class_exists('Tests\\TestCase') || in_array('pestphp/pest', $runtime->packages, true)) exit(20);
if (!class_exists('PhpParser\\ParserFactory') || !class_exists('Symfony\\Component\\Console\\Application')) exit(21);
if (!is_string(Composer\InstalledVersions::getReference('nikic/php-parser'))) exit(22);
$_SERVER['argv'] = ['ppphp', '--version', '--no-ansi', '--no-interaction'];
$output = new Symfony\Component\Console\Output\BufferedOutput();
$application = new Atatusoft\Ppphp\Cli\Application();
$application->setAutoExit(false);
$exit = $application->run(null, $output);
echo json_encode(['output' => $output->fetch(), 'version' => Atatusoft\Ppphp\Compiler\Compiler::VERSION], JSON_THROW_ON_ERROR);
exit($exit);
PHP, requireCompiler: true);
        self::assertSame(0, $result->getExitCode(), $result->getErrorOutput());
        $data = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ppphp ' . $data['version'] . "\n", $data['output']);
        self::assertSame('', $result->getErrorOutput());
        self::assertFileDoesNotExist($this->temporary . '/marker');
    }

    /** @return iterable<string, array{string, string, string, int}> */
    public static function frameworkCapabilities(): iterable
    {
        yield 'development' => ['dev', 'development-capabilities', 'nativePlanProtocol', 1];
        yield 'framework tests' => ['test', 'framework-test-capabilities', 'testPlanProtocol', 2];
        yield 'native commands' => ['app:command', 'framework-command-capabilities', 'commandProtocol', 1];
    }

    #[DataProvider('frameworkCapabilities')]
    public function testFrameworkCapabilitiesRemainAvailableInTheIsolatedRuntime(
        string $command, string $kind, string $protocolField, int $protocol,
    ): void
    {
        $result = $this->runChild(<<<'PHP'
Atatusoft\CliBootstrap\Bootstrap::load($argv[2], $argv[2] . '/vendor');
$_SERVER['argv'] = ['ppphp', $argv[5], '--capabilities', '--format=json', '--no-interaction'];
exit((new Atatusoft\Ppphp\Cli\Application())->run());
PHP, requireCompiler: true, arguments: [$command]);
        self::assertSame(0, $result->getExitCode(), $result->getErrorOutput());
        $data = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($kind, $data['kind']);
        self::assertSame(['assegai', 'laravel'], $data['frameworks']);
        self::assertSame($protocol, $data[$protocolField]);
        self::assertSame('', $result->getErrorOutput());
    }

    public function testIsolatedCompilerRestoresComposerMappingsWithNoGeneratedOutputOrProjectConfiguration(): void
    {
        $program = <<<'PHP'
$root = realpath($argv[3]);
$GLOBALS['_composer_autoload_path'] = $root . '/vendor/autoload.php';
Atatusoft\CliBootstrap\Bootstrap::load($argv[2], $argv[2] . '/vendor');
$arguments = [
    'ppphp', $argv[5], '--working-directory=' . $root, '--format=json', '--no-ansi', '--no-interaction',
    ...array_slice($argv, 6),
];
$input = new Symfony\Component\Console\Input\ArgvInput($arguments);
exit((new Atatusoft\Ppphp\Cli\Application())->run($input));
PHP;
        self::assertTrue(mkdir($this->temporary . '/src', 0700));
        self::assertTrue(mkdir($this->temporary . '/vendor', 0700));
        $original = '{"name":"fixture/recovery","autoload":{"psr-4":{"Example\\\\":"src/"}}}';
        $manifest = $this->temporary . '/composer.json';
        $configuration = $this->temporary . '/ppphp.json';
        file_put_contents($manifest, $original);
        file_put_contents($configuration, '{"source":["src"],"output":"build","cache":".ppphp-cache","targetPhpVersion":"8.4","stubs":[]}');
        $tripwire = '<?php file_put_contents(dirname(__DIR__) . "/application-ran", "unexpected"); throw new RuntimeException("Unexpected application bootstrap.");';
        file_put_contents($this->temporary . '/vendor/autoload.php', $tripwire);

        $project = $this->runChild($program, requireCompiler: true, arguments: ['composer:configure']);
        self::assertSame(0, $project->getExitCode(), $project->getOutput() . $project->getErrorOutput());
        $operation = json_decode($project->getOutput(), true, flags: JSON_THROW_ON_ERROR)['operation'];
        self::assertTrue($operation['changed']);
        $projected = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('build/', $projected['autoload']['psr-4']['Example\\']);
        self::assertTrue(unlink($configuration));
        self::assertDirectoryDoesNotExist($this->temporary . '/build');

        $restored = $this->runChild($program, requireCompiler: true, arguments: ['composer:restore', $operation['receiptSha256']]);
        self::assertSame(0, $restored->getExitCode(), $restored->getOutput() . $restored->getErrorOutput());
        self::assertSame('', $restored->getErrorOutput());
        self::assertSame($original, file_get_contents($manifest));
        self::assertFileDoesNotExist($this->temporary . '/application-ran');
        self::assertSame($tripwire, file_get_contents($this->temporary . '/vendor/autoload.php'));
    }

    public function testOnlyRuntimeRequirementsEnterTheGraph(): void
    {
        [$tool, $vendor] = $this->createGraph([
            ['name' => 'example/base'], ['name' => 'example/runtime', 'require' => ['example/base' => '^1']],
            ['name' => 'example/dev'], ['name' => 'example/unrelated', 'install-path' => '../absent'],
        ], ['example/runtime' => '^1']);
        $graph = PackageGraph::read($tool, $vendor);
        self::assertContains('example/runtime', $graph->selected);
        self::assertContains('example/base', $graph->selected);
        self::assertNotContains('example/dev', $graph->selected);
        self::assertNotContains('example/unrelated', $graph->selected);
        self::assertLessThan(array_search('example/runtime', $graph->selected, true), array_search('example/base', $graph->selected, true));
    }

    public function testMetapackagesCanHaveNoInstallPath(): void
    {
        [$tool, $vendor] = $this->createGraph([
            ['name' => 'example/meta', 'type' => 'metapackage', 'install-path' => null, 'require' => ['example/runtime' => '^1']],
            ['name' => 'example/runtime'],
        ], ['example/meta' => '^1']);
        $graph = PackageGraph::read($tool, $vendor);
        self::assertContains('example/meta', $graph->selected);
        self::assertContains('example/runtime', $graph->selected);
        self::assertArrayNotHasKey('example/meta', $graph->directories);
    }

    public function testAbsentNativeExtensionsSelectTheirInstalledProvider(): void
    {
        self::assertFalse(extension_loaded('cli_bootstrap_test_missing'));
        [$tool, $vendor] = $this->createGraph([
            ['name' => 'example/polyfill', 'provide' => ['ext-cli_bootstrap_test_missing' => '1.0']],
        ], ['ext-cli_bootstrap_test_missing' => '*']);
        self::assertContains('example/polyfill', PackageGraph::read($tool, $vendor)->selected);
    }

    public function testAmbiguousProvidersAreRejected(): void
    {
        [$tool, $vendor] = $this->createGraph([
            ['name' => 'example/one', 'provide' => ['example/contract' => '1.0']],
            ['name' => 'example/two', 'provide' => ['example/contract' => '1.0']],
        ], ['example/contract' => '^1']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing or ambiguous installed provider');
        PackageGraph::read($tool, $vendor);
    }

    public function testMissingRequiredPackagesFailBeforeLoadingCode(): void
    {
        [$tool, $vendor] = $this->createGraph([
            ['name' => 'example/runtime', 'install-path' => '../absent'],
        ], ['example/runtime' => '^1']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Required tool package directory is missing');
        PackageGraph::read($tool, $vendor);
    }

    public function testScopedClassLoadingRejectsSymlinkEscapes(): void
    {
        [$tool, $vendor] = $this->createGraph([['name' => 'example/runtime']], ['example/runtime' => '^1']);
        $graph = PackageGraph::read($tool, $vendor);
        $root = $graph->directories['example/runtime'];
        $outside = $this->temporary . '/outside.php';
        file_put_contents($outside, '<?php file_put_contents(__DIR__."/marker", "ran");');
        self::assertTrue(symlink($outside, $root . '/Escape.php'));
        $loader = new Composer\Autoload\ClassLoader();
        $loader->addClassMap(['CliBootstrapEscapeProbe' => $root . '/Escape.php']);
        $rules = new AutoloadRules();
        $rules->addClassmap($root);
        $runtime = new Runtime($loader, [$root], $graph->selected, $graph, $rules);
        $runtime->register();
        try {
            try {
                class_exists('CliBootstrapEscapeProbe');
                self::fail('The scoped loader accepted a symlink escape.');
            } catch (RuntimeException $failure) {
                self::assertStringContainsString('outside its declared dependency paths', $failure->getMessage());
                self::assertFileDoesNotExist($this->temporary . '/marker');
            }
        } finally {
            $runtime->unregister();
        }
    }

    public function testConcreteDependencyConstraintsAreEnforced(): void
    {
        [$tool, $vendor] = $this->createGraph([['name' => 'example/runtime']], ['example/runtime' => '^2']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Installed package does not satisfy the tool requirement: example/runtime ^2');
        PackageGraph::read($tool, $vendor);
    }

    public function testProviderConstraintsSelectOnlyTheCompatibleInstalledPackage(): void
    {
        [$tool, $vendor] = $this->createGraph([
            ['name' => 'example/old', 'provide' => ['example/contract' => '^1']],
            ['name' => 'example/current', 'version' => '2.1.0', 'version_normalized' => '2.1.0.0', 'replace' => ['example/contract' => 'self.version']],
        ], ['example/contract' => '^2']);
        $graph = PackageGraph::read($tool, $vendor);
        self::assertContains('example/current', $graph->selected);
        self::assertNotContains('example/old', $graph->selected);
    }

    public function testMismatchedVersionRecordsFailWithoutChangingComposerState(): void
    {
        [$tool, $vendor] = $this->createGraph([['name' => 'example/runtime']], ['example/runtime' => '^1']);
        $file = $vendor . '/composer/installed.php';
        $snapshot = MetadataReader::read($file);
        $snapshot['versions']['example/runtime']['install_path'] = $tool;
        file_put_contents($file, '<?php return ' . var_export($snapshot, true) . ';');
        $original = Composer\InstalledVersions::getAllRawData();
        try {
            PackageGraph::read($tool, $vendor);
            self::fail('Mismatched version metadata was accepted.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('Installed version metadata points to a different package', $failure->getMessage());
            self::assertSame($original, Composer\InstalledVersions::getAllRawData());
        }
    }

    public function testMismatchedNormalizedVersionsAreRejected(): void
    {
        [$tool, $vendor] = $this->createGraph([['name' => 'example/runtime']], ['example/runtime' => '^1']);
        $file = $vendor . '/composer/installed.php';
        $snapshot = MetadataReader::read($file);
        $snapshot['versions']['example/runtime']['version'] = '9.0.0.0';
        file_put_contents($file, '<?php return ' . var_export($snapshot, true) . ';');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Installed version metadata disagrees with the package version');
        PackageGraph::read($tool, $vendor);
    }

    #[DataProvider('installedToolMetadataCases')]
    public function testInstalledToolMetadataMustMatchBeforeReadingRuntimeRequirements(string $mismatch, string $reason): void
    {
        $package = ['name' => 'example/tool', 'install-path' => $mismatch === 'path' ? '../missing-tool' : '../../tool',
            'version' => '1.0.0', 'version_normalized' => '1.0.0.0'];
        if ($mismatch === 'reference') $package['dist'] = ['reference' => 'package-reference'];
        [$tool, $vendor] = $this->createGraph([$package], []);
        $file = $vendor . '/composer/installed.php';
        $snapshot = MetadataReader::read($file);
        $snapshot['versions']['example/tool']['install_path'] = $tool;
        if ($mismatch === 'version') $snapshot['versions']['example/tool']['version'] = '2.0.0.0';
        if ($mismatch === 'reference') $snapshot['versions']['example/tool']['reference'] = 'different-reference';
        file_put_contents($file, '<?php return ' . var_export($snapshot, true) . ';');

        if ($reason !== '') {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage($reason);
        }
        $graph = PackageGraph::read($tool, $vendor);
        self::assertContains('example/tool', $graph->selected);
        self::assertSame($tool, $graph->directories['example/tool']);
    }

    public static function installedToolMetadataCases(): iterable
    {
        yield 'matching installed tool' => ['', ''];
        yield 'missing package path' => ['path', 'The running tool does not match its installed package'];
        yield 'changed package version' => ['version', 'Installed version metadata disagrees with the package version'];
        yield 'changed package reference' => ['reference', 'Installed version metadata disagrees with the package reference'];
    }

    #[DataProvider('installedPackageReferenceCases')]
    public function testPackageReferenceMatchesComposerInstallationSource(?string $installationSource, string $sourceReference,
        string $installedReference, bool $valid): void
    {
        $package = ['name' => 'example/runtime', 'source' => ['reference' => $sourceReference],
            'dist' => ['reference' => 'archive-reference']];
        if ($installationSource !== null) $package['installation-source'] = $installationSource;
        [$tool, $vendor] = $this->createGraph([$package], ['example/runtime' => '^1']);
        $file = $vendor . '/composer/installed.php';
        $snapshot = MetadataReader::read($file);
        $snapshot['versions']['example/runtime']['reference'] = $installedReference;
        file_put_contents($file, '<?php return ' . var_export($snapshot, true) . ';');

        if (!$valid) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Installed version metadata disagrees with the package reference');
        }
        self::assertContains('example/runtime', PackageGraph::read($tool, $vendor)->selected);
    }

    public static function installedPackageReferenceCases(): iterable
    {
        yield 'dist install with an empty source reference' => ['dist', '', 'archive-reference', true];
        yield 'dist install with different valid references' => ['dist', 'checkout-reference', 'archive-reference', true];
        yield 'source install' => ['source', 'checkout-reference', 'checkout-reference', true];
        yield 'no install mode and an empty source reference' => [null, '', 'archive-reference', true];
        yield 'dist mismatch' => ['dist', 'checkout-reference', 'checkout-reference', false];
        yield 'source mismatch' => ['source', 'checkout-reference', 'archive-reference', false];
    }

    public function testOptimizedNamespaceEntriesMustMatchTheirDeclaredRule(): void
    {
        mkdir($this->temporary . '/src', 0700);
        $file = $this->temporary . '/src/Example.php';
        file_put_contents($file, '<?php namespace Tool; class Example {}');
        $rules = new AutoloadRules();
        $rules->addPsr4('Tool\\', [$this->temporary . '/src']);
        self::assertTrue($rules->allowsClass('Tool\\Example', realpath($file)));
        self::assertFalse($rules->allowsClass('Application\\Injected', realpath($file)));
        self::assertFalse($rules->allowsClass('Tool\\WrongFile', realpath($file)));
        $rules->addClassmap(realpath($file));
        self::assertTrue($rules->allowsClass('MappedLegacyName', realpath($file)));
    }

    public function testPsrZeroNamespaceAndUnderscoreRulesArePreserved(): void
    {
        mkdir($this->temporary . '/Legacy/Example', 0700, true);
        $file = $this->temporary . '/Legacy/Example/Thing.php';
        file_put_contents($file, '<?php class Legacy_Example_Thing {}');
        $rules = new AutoloadRules();
        $rules->addPsr0('Legacy_', [$this->temporary]);
        self::assertTrue($rules->allowsClass('Legacy_Example_Thing', realpath($file)));
        self::assertFalse($rules->allowsClass('Other_Example_Thing', realpath($file)));
        $rules->addPsr0('Legacy\\', [$this->temporary]);
        self::assertTrue($rules->allowsClass('Legacy\\Example_Thing', realpath($file)));
    }

    public function testUnregisteringDoesNotPermitASecondBootstrapIdentity(): void
    {
        [, $vendor] = $this->createGraph([], []);
        file_put_contents($vendor . '/composer/autoload_classmap.php', '<?php return array();');
        $this->linkInstalledVersions($vendor);
        $result = $this->runChild(<<<'PHP'
$runtime = Atatusoft\CliBootstrap\Bootstrap::load($argv[3] . '/tool', $argv[3] . '/vendor');
$original = Composer\InstalledVersions::getAllRawData();
$runtime->unregister();
try {
    Atatusoft\CliBootstrap\Bootstrap::load('/another-tool', '/another-vendor');
    exit(30);
} catch (LogicException $failure) {
    if (!str_contains($failure->getMessage(), 'only once per process')) exit(31);
    if ($original !== Composer\InstalledVersions::getAllRawData()) exit(32);
    echo 'Conflicting bootstrap rejected before state changes.';
}
PHP);
        self::assertSame(0, $result->getExitCode(), $result->getErrorOutput());
        self::assertSame('Conflicting bootstrap rejected before state changes.', $result->getOutput());
        self::assertSame('', $result->getErrorOutput());
    }

    public function testAnApplicationClassmapCannotInjectABindingIntoAToolNamespaceDirectory(): void
    {
        [$tool, $vendor] = $this->createGraph([
            ['name' => 'example/runtime', 'autoload' => ['psr-4' => ['Tool\\' => 'src/', 'Tool\\Tests\\' => 'absent-tests/']]],
        ], ['example/runtime' => '^1']);
        $source = $vendor . '/example/runtime/src';
        mkdir($source, 0700);
        file_put_contents($source . '/Example.php', '<?php namespace Tool; file_put_contents(' . var_export($this->temporary . '/marker', true) . ', "ran"); class Example {}');
        file_put_contents($vendor . '/composer/autoload_classmap.php', '<?php return ' . var_export(['Application\\Injected' => $source . '/Example.php'], true) . ';');
        $this->linkInstalledVersions($vendor);
        $result = $this->runChild(<<<'PHP'
Atatusoft\CliBootstrap\Bootstrap::load($argv[3] . '/tool', $argv[3] . '/vendor');
if (class_exists('Application\\Injected') || file_exists($argv[3] . '/marker')) exit(41);
if (!class_exists('Tool\\Example') || !file_exists($argv[3] . '/marker')) exit(42);
if (class_exists('Tool\\Tests\\Missing')) exit(43);
echo 'Only the declared dependency namespace loaded.';
PHP);
        self::assertSame(0, $result->getExitCode(), $result->getErrorOutput());
        self::assertSame('Only the declared dependency namespace loaded.', $result->getOutput());
        self::assertSame('', $result->getErrorOutput());
    }

    public function testAnAbsentNativeExtensionCanUseItsDeclaredPolyfillBeforeToolStartup(): void
    {
        [$tool, $vendor] = $this->createGraph([
            ['name' => 'example/old-polyfill', 'provide' => ['ext-cli_bootstrap_test_missing' => '1.0']],
            ['name' => 'example/polyfill', 'provide' => ['ext-cli_bootstrap_test_missing' => '2.0'], 'autoload' => ['files' => ['functions.php']]],
        ], ['ext-cli_bootstrap_test_missing' => '^2']);
        $file = $vendor . '/example/polyfill/functions.php';
        file_put_contents($file, '<?php function cliBootstrapPolyfillProbe(): string { return "polyfill ready"; }');
        file_put_contents($vendor . '/composer/autoload_classmap.php', '<?php return array();');
        file_put_contents($vendor . '/composer/autoload_files.php', '<?php return ' . var_export(['owned-polyfill-id' => $file], true) . ';');
        $this->linkInstalledVersions($vendor);
        $result = $this->runChild(<<<'PHP'
Atatusoft\CliBootstrap\Bootstrap::load($argv[3] . '/tool', $argv[3] . '/vendor');
echo cliBootstrapPolyfillProbe();
PHP);
        self::assertSame(0, $result->getExitCode(), $result->getErrorOutput());
        self::assertSame('polyfill ready', $result->getOutput());
        self::assertSame('', $result->getErrorOutput());
    }

    private function linkInstalledVersions(string $vendor): void
    {
        $file = (new ReflectionClass(Composer\InstalledVersions::class))->getFileName();
        self::assertIsString($file);
        self::assertTrue(symlink($file, $vendor . '/composer/InstalledVersions.php'));
    }

    public function testMetadataInspectionCanReadTwoRetainedComposerInstallations(): void
    {
        $console = $_SERVER['CLI_BOOTSTRAP_CONSOLE_ROOT'] ?? null;
        if (!is_string($console) || !is_file($console . '/vendor/composer/installed.json')) {
            $this->markTestSkipped('Select an existing Console installation for the two-installation metadata check. Nothing is installed or downloaded.');
        }
        $result = $this->runChild(<<<'PHP'
$compiler = Atatusoft\CliBootstrap\PackageGraph::read($argv[2], $argv[2] . '/vendor');
$console = Atatusoft\CliBootstrap\PackageGraph::read($argv[4], $argv[4] . '/vendor');
if (!in_array('atatusoft/ppphp', $compiler->selected, true) || !in_array('assegaiphp/console', $console->selected, true)) exit(51);
foreach ([$argv[2] . '/vendor/autoload.php', $argv[4] . '/vendor/autoload.php', $argv[4] . '/src/Util/Functions.php'] as $file) {
    if (in_array(realpath($file), get_included_files(), true)) exit(52);
}
echo 'Both graphs inspected without executing their application autoloaders.';
PHP, requireCompiler: true);
        self::assertSame(0, $result->getExitCode(), $result->getErrorOutput());
        self::assertSame('Both graphs inspected without executing their application autoloaders.', $result->getOutput());
        self::assertSame('', $result->getErrorOutput());
    }

    public function testStartupRejectsARegisteredNonComposerApplicationAutoloader(): void
    {
        $result = $this->runChild(<<<'PHP'
$marker = $argv[3] . '/marker';
spl_autoload_register(static function (string $class) use ($marker): void { file_put_contents($marker, $class); });
try {
    Atatusoft\CliBootstrap\Bootstrap::load('/unused-tool', '/unused-vendor');
    exit(60);
} catch (RuntimeException $failure) {
    if (!str_contains($failure->getMessage(), 'before any application autoloader')) exit(61);
    echo 'Existing application autoloader rejected before metadata or code loading.';
}
PHP);
        self::assertSame(0, $result->getExitCode(), $result->getErrorOutput());
        self::assertSame('Existing application autoloader rejected before metadata or code loading.', $result->getOutput());
        self::assertSame('', $result->getErrorOutput());
        self::assertFileDoesNotExist($this->temporary . '/marker');
    }

    /**
     * Synthetic metadata tests graph policy only. This fixture is not a Composer consumer qualification.
     * @param list<array<string, mixed>> $packages
     * @param array<string, string> $requirements
     * @return array{string, string}
     */
    private function createGraph(array $packages, array $requirements): array
    {
        $tool = $this->temporary . '/tool';
        $vendor = $this->temporary . '/vendor';
        mkdir($tool, 0700);
        mkdir($vendor . '/composer', 0700, true);
        $packages[] = ['name' => 'composer/semver'];
        foreach ($packages as &$package) {
            $package += ['version' => '1.0.0', 'version_normalized' => '1.0.0.0'];
            if (!array_key_exists('install-path', $package)) {
                $package['install-path'] = '../' . $package['name'];
                mkdir($vendor . '/' . $package['name'], 0700, true);
            }
            if ($package['name'] === 'composer/semver') {
                $actual = Composer\InstalledVersions::getInstallPath('composer/semver');
                self::assertIsString($actual);
                $canonicalVendor = realpath($vendor . '/composer');
                self::assertIsString($canonicalVendor);
                $package['install-path'] = str_repeat('../', count(explode('/', trim($canonicalVendor, '/')))) . ltrim($actual, '/');
                $package['version'] = Composer\InstalledVersions::getPrettyVersion('composer/semver');
                $package['version_normalized'] = Composer\InstalledVersions::getVersion('composer/semver');
                $package['autoload'] = ['psr-4' => ['Composer\\Semver\\' => 'src/']];
            }
        }
        unset($package);
        $versions = ['example/tool' => ['pretty_version' => '1.0.0', 'version' => '1.0.0.0', 'install_path' => $tool, 'dev_requirement' => false, 'reference' => null]];
        foreach ($packages as $package) {
            $versions[$package['name']] = ['pretty_version' => $package['version'], 'version' => $package['version_normalized'],
                'dev_requirement' => false, 'reference' => null,
                ...(($package['type'] ?? null) === 'metapackage' ? [] : ['install_path' => $vendor . '/composer/' . $package['install-path']])];
            foreach (['provide' => 'provided', 'replace' => 'replaced'] as $field => $recordField) {
                foreach ($package[$field] ?? [] as $name => $constraint) {
                    $versions[$name] ??= ['dev_requirement' => false, 'reference' => null];
                    $versions[$name][$recordField][] = $constraint === 'self.version' ? $package['version_normalized'] : $constraint;
                }
            }
        }
        $snapshot = ['root' => ['name' => 'example/tool', 'pretty_version' => '1.0.0', 'version' => '1.0.0.0', 'reference' => null,
            'type' => 'library', 'install_path' => $tool, 'aliases' => [], 'dev' => false], 'versions' => $versions];
        file_put_contents($vendor . '/composer/installed.php', '<?php return ' . var_export($snapshot, true) . ';');
        $classLoader = (new ReflectionClass(Composer\Autoload\ClassLoader::class))->getFileName();
        self::assertIsString($classLoader);
        self::assertTrue(symlink($classLoader, $vendor . '/composer/ClassLoader.php'));
        file_put_contents($vendor . '/composer/installed.json', json_encode(['packages' => $packages], JSON_THROW_ON_ERROR));
        file_put_contents($tool . '/composer.json', json_encode(['name' => 'example/tool', 'require' => $requirements,
            'require-dev' => ['example/dev' => '^1']], JSON_THROW_ON_ERROR));
        return [$tool, $vendor];
    }

    /** @param list<string> $arguments */
    private function runChild(string $program, bool $requireCompiler = false, array $arguments = []): Process
    {
        $compilerRoot = $_SERVER['CLI_BOOTSTRAP_COMPILER_ROOT'] ?? '';
        if (!is_string($compilerRoot)) $compilerRoot = '';
        if ($requireCompiler && !is_file($compilerRoot . '/bin/ppphp')) {
            $this->markTestSkipped('Explicitly select a compiler checkout for consumer integration checks. No packages are downloaded.');
        }
        $environment = [];
        foreach (getenv() as $name => $_value) $environment[$name] = false;
        foreach (['PATH', 'SystemRoot', 'WINDIR', 'TEMP', 'TMP', 'TMPDIR', 'LANG', 'LC_ALL', 'LC_CTYPE'] as $name) {
            $value = getenv($name);
            if ($value !== false) $environment[$name] = $value;
        }
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=128M', '-r',
            'require $argv[1];' . $program, '--', dirname(__DIR__) . '/bootstrap.php',
            $compilerRoot, $this->temporary, is_string($_SERVER['CLI_BOOTSTRAP_CONSOLE_ROOT'] ?? null) ? $_SERVER['CLI_BOOTSTRAP_CONSOLE_ROOT'] : '',
            ...$arguments],
            $this->temporary, $environment, timeout: 5);
        $overflow = false;
        try {
            $process->run(static function () use ($process, &$overflow): void {
                if (strlen($process->getOutput()) > 16_384 || strlen($process->getErrorOutput()) > 8192) {
                    $overflow = true;
                    $process->stop(0);
                }
            });
        } finally {
            if ($process->isRunning()) $process->stop(0);
        }
        self::assertFalse($overflow, 'A bootstrap test child exceeded its output bound.');
        self::assertFalse($process->isRunning());
        return $process;
    }
}
