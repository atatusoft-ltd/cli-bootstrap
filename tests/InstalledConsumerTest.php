<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Real Composer proxies only. Preparing/installing these disposable consumers is a separate operation. */
final class InstalledConsumerTest extends TestCase
{
    /** Bounds a hung or runaway child; these limits guard correctness, not performance. */
    private const float CHILD_TIMEOUT_SECONDS = 5.0;
    /** Cold fresh-project check, build and Composer configuration run full analysis; speed is tracked separately. */
    private const float FRESH_PROJECT_TIMEOUT_SECONDS = 20.0;

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function commands(): iterable
    {
        yield 'compiler version' => ['compiler', ['--version', '--no-ansi'], 'compiler-version'];
        yield 'development capabilities' => ['compiler', ['dev', '--capabilities', '--format=json'], 'development-capabilities'];
        yield 'test capabilities' => ['compiler', ['test', '--capabilities', '--format=json'], 'framework-test-capabilities'];
        yield 'native command capabilities' => ['compiler', ['app:command', '--capabilities', '--format=json'], 'framework-command-capabilities'];
        yield 'Console version' => ['console', ['--version', '--no-ansi'], 'console-version'];
        yield 'isolated native help' => ['console', ['serve', '--compiler=unselected-for-help', '--help', '--no-ansi'], 'native-help'];
        yield 'native development admission' => ['console', ['dev:plan'], 'native-rejection'];
        yield 'native test admission' => ['console', ['test:plan'], 'native-rejection'];
    }

    #[DataProvider('commands')]
    public function testInstalledProxyDoesNotExecuteApplicationAutoload(string $tool, array $arguments, string $expected): void
    {
        $root = $this->selectConsumer($tool);
        $neutral = $expected === 'console-version' ? $root . '/qualification-version-' . bin2hex(random_bytes(8)) : null;
        if ($neutral !== null) self::assertTrue(mkdir($neutral, 0700));
        try { $process = $this->runProxy($root, $tool, $arguments, $neutral); }
        finally { if ($neutral !== null) $this->removeOwnedProject($neutral); }
        if ($expected === 'native-rejection') {
            self::assertSame(1, $process->getExitCode());
            self::assertSame('', $process->getErrorOutput());
            $document = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $development = $arguments[0] === 'dev:plan';
            self::assertSame($development ? 'native-development-plan-error' : 'native-test-plan-error', $document['kind']);
            self::assertSame('assegai', $document['framework']);
            self::assertStringContainsString('--format=json', $document['message']);
            // Invalid native requests must be rejected before either application or shared CLI startup.
            self::assertStringNotContainsString('Unexpected application bootstrap', $process->getOutput() . $process->getErrorOutput());
        } else {
            self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
            self::assertSame('', $process->getErrorOutput());
            if ($expected === 'compiler-version') {
                $manifestPath = $root . '/vendor/atatusoft/ppphp/resources/release/manifest.json';
                self::assertFileExists($manifestPath);
                $manifest = json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
                self::assertIsString($manifest['version'] ?? null);
                self::assertSame('ppphp ' . $manifest['version'] . "\n", $process->getOutput());
            } elseif ($expected === 'console-version') {
                $manifest = json_decode(file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame('Assegai CLI ' . $manifest['require']['assegaiphp/console'] . "\n", $process->getOutput());
            }
            elseif ($expected === 'native-help') self::assertStringContainsString('--compiler', $process->getOutput());
            else {
                $document = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame($expected, $document['kind']);
                self::assertSame(['assegai', 'laravel'], $document['frameworks']);
            }
        }
        self::assertFileDoesNotExist($root . '/application-tripwire-ran');
    }

    public function testOrdinaryConsoleDiscoveryRetainsItsDeliberateApplicationLoading(): void
    {
        $root = $this->selectConsumer('console');
        try {
            $process = $this->runProxy($root, 'console', ['--version', '--no-ansi']);
            self::assertSame(1, $process->getExitCode());
            self::assertStringContainsString('Unexpected application bootstrap', $process->getOutput() . $process->getErrorOutput());
            self::assertSame('ran', file_get_contents($root . '/application-tripwire-ran'));
        } finally {
            $marker = $root . '/application-tripwire-ran';
            if (is_file($marker) && !is_link($marker) && file_get_contents($marker) === 'ran') unlink($marker);
        }
    }

    public function testInstalledConsoleReadsGeneratorInputsWithoutLoadingTheApplicationOrTemplate(): void
    {
        $consumer = $this->selectConsumer('console');
        $project = $consumer . '/qualification-schematics-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($project . '/schematics/feature', 0700, true));
        try {
            $documents = [
                'composer.json' => '{"name":"fixture/generation","autoload":{"files":["autoload-tripwire.php"]}}',
                'assegai.json' => '{"cli":{"schematics":{"paths":["schematics"]}}}',
                'autoload-tripwire.php' => '<?php throw new RuntimeException("The authored autoloader must not run.");',
                'schematics/feature/schematic.json' => '{"name":"feature","templates":[{"source":"controller.stub","target":"src/Generated.ppphp"}]}',
                'schematics/feature/controller.stub' => '<?php throw new RuntimeException("The template must stay data.");',
            ];
            foreach ($documents as $path => $contents) self::assertNotFalse(file_put_contents($project . '/' . $path, $contents));
            $process = $this->runProxy($consumer, 'console', ['compiled:inputs', '--root=' . $project], $project);
            self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
            self::assertSame('', $process->getErrorOutput());
            $document = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([
                'formatVersion' => 1,
                'kind' => 'compiled-generator-inputs',
                'files' => array_map(static fn (string $path): array => ['path' => $path,
                    'sha256' => 'sha256:' . hash('sha256', $documents[$path])],
                    ['schematics/feature/controller.stub', 'schematics/feature/schematic.json']),
            ], $document);
            self::assertFileDoesNotExist($consumer . '/application-tripwire-ran');
        } finally {
            $this->removeOwnedProject($project);
        }
    }

    public function testInstalledCompilerChecksBuildsAndRunsAFreshProjectWithoutApplicationAutoload(): void
    {
        $root = $this->selectConsumer('compiler');
        $project = $root . '/qualification-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($project, 0700));
        try {
            self::assertTrue(mkdir($project . '/src', 0700));
            self::assertNotFalse(file_put_contents($project . '/src/main.ppphp', '<?php int $number = 7; echo $number;'));
            self::assertNotFalse(file_put_contents($project . '/composer.json', json_encode([
                'name' => 'fixture/first-build', 'autoload' => ['psr-4' => ['Fixture\\App\\' => 'src/']],
            ], JSON_THROW_ON_ERROR)));
            self::assertNotFalse(file_put_contents($project . '/ppphp.json', json_encode([
                'source' => ['src'], 'output' => 'build', 'cache' => '.ppphp-cache', 'targetPhpVersion' => '8.4',
                'stubs' => [], 'exclude' => ['build', '.ppphp-cache'],
            ], JSON_THROW_ON_ERROR)));
            foreach ([['check'], ['build'], ['composer:configure', '--build-first']] as $command) {
                $process = $this->runProxy($root, 'compiler', [...$command, '--working-directory=' . $project, '--format=json'],
                    timeout: self::FRESH_PROJECT_TIMEOUT_SECONDS);
                self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
                self::assertSame('', $process->getErrorOutput());
                $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame([], array_filter($report['diagnostics'], static fn (array $diagnostic): bool => $diagnostic['severity'] === 'error'));
                self::assertFileDoesNotExist($root . '/application-tripwire-ran');
            }
            self::assertSame('composer-configure', $report['operation']['kind']);
            self::assertTrue($report['operation']['buildCompleteProject']);
            self::assertTrue($report['operation']['buildCommitted']);
            $manifest = json_decode(file_get_contents($project . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('build/', $manifest['autoload']['psr-4']['Fixture\\App\\']);
            self::assertFileExists($project . '/build/main.php');
            $run = $this->runChild([PHP_BINARY, '-d', 'memory_limit=128M', $project . '/build/main.php'], $project);
            self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
            self::assertSame('7', $run->getOutput());
            self::assertSame('', $run->getErrorOutput());
        } finally {
            $this->removeOwnedProject($project);
        }
    }

    private function selectConsumer(string $tool): string
    {
        $value = $_SERVER['CLI_BOOTSTRAP_' . strtoupper($tool) . '_CONSUMER'] ?? null;
        if (!is_string($value) || $value === '') {
            $this->markTestSkipped('Explicitly select an already installed disposable ' . $tool . ' consumer. Nothing is installed or downloaded.');
        }
        $temporary = realpath(sys_get_temp_dir());
        $root = str_contains($value, "\0") ? false : realpath($value);
        self::assertIsString($temporary);
        self::assertIsString($root);
        self::assertSame($value, $root);
        $systemTemporaryRoots = [$temporary];
        if (DIRECTORY_SEPARATOR !== '\\' && ($unixTemporary = realpath('/tmp')) !== false) $systemTemporaryRoots[] = $unixTemporary;
        self::assertTrue(array_any($systemTemporaryRoots, static fn (string $parent): bool => str_starts_with($root, $parent . DIRECTORY_SEPARATOR)),
            'Select a private disposable consumer inside an operating-system temporary directory.');
        self::assertSame(0, fileperms($root) & 0077);
        self::assertFileExists($root . '/vendor/composer/installed.json');
        self::assertFileExists($root . '/vendor/bin/' . ($tool === 'compiler' ? 'ppphp' : 'assegai'));
        $manifest = json_decode(file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('fixture/' . $tool . '-consumer', $manifest['name']);
        self::assertSame(['application-tripwire.php'], $manifest['autoload']['files']);
        self::assertSame("<?php file_put_contents(__DIR__ . '/application-tripwire-ran', 'ran'); throw new RuntimeException('Unexpected application bootstrap');\n",
            file_get_contents($root . '/application-tripwire.php'));
        self::assertFileDoesNotExist($root . '/application-tripwire-ran');
        return $root;
    }

    /** @param list<string> $arguments */
    private function runProxy(string $root, string $tool, array $arguments, ?string $directory = null,
        float $timeout = self::CHILD_TIMEOUT_SECONDS): Process
    {
        if (!in_array($arguments[0] ?? null, ['dev:plan', 'test:plan', 'compiled:inputs'], true)) $arguments[] = '--no-interaction';
        return $this->runChild([PHP_BINARY, '-d', 'memory_limit=128M', $root . '/vendor/bin/' . ($tool === 'compiler' ? 'ppphp' : 'assegai'),
            ...$arguments], $directory ?? $root, $timeout);
    }

    /** @param list<string> $arguments */
    private function runChild(array $arguments, string $directory, float $timeout = self::CHILD_TIMEOUT_SECONDS): Process
    {
        $environment = [];
        foreach (getenv() as $name => $_value) $environment[$name] = false;
        foreach (['PATH', 'SystemRoot', 'WINDIR', 'TEMP', 'TMP', 'TMPDIR', 'LANG', 'LC_ALL', 'LC_CTYPE'] as $name) {
            $value = getenv($name);
            if ($value !== false) $environment[$name] = $value;
        }
        // The native Console already owns this opt-out; consumer qualification must remain offline.
        $environment['ASSEGAI_NO_UPDATE_CHECK'] = '1';
        $process = new Process($arguments, $directory, $environment, timeout: $timeout);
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
        self::assertFalse($overflow, 'An installed consumer exceeded its output bound.');
        self::assertFalse($process->isRunning());
        return $process;
    }

    private function removeOwnedProject(string $project): void
    {
        if (!is_dir($project) || is_link($project)) return;
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($project, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) rmdir($entry->getPathname());
            else unlink($entry->getPathname());
        }
        rmdir($project);
    }
}
