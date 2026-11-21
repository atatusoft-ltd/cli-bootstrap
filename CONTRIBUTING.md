# Contributing

## Running The Tests

```bash
composer install
composer test
```

The test command runs PHPUnit with result-history files disabled. Tests use
PHPUnit and Symfony Process.

## Optional Consumer Checks

Some checks exercise real tools that use this library. Each runs only when its
selection is set, and is reported skipped otherwise. The library's own tests do
not depend on those tools' classes or infer a sibling checkout location.

- `CLI_BOOTSTRAP_COMPILER_ROOT` selects a ++PHP compiler checkout. These checks
  exercise development, framework testing and native commands for AssegaiPHP
  and Laravel, and Composer mapping recovery in a fresh process after project
  configuration is removed. The application autoloader must stay unexecuted,
  and recovery must restore the original Composer manifest.
- `CLI_BOOTSTRAP_CONSOLE_ROOT` selects a retained Assegai Console installation
  for the two-installation metadata inspection check.
- `CLI_BOOTSTRAP_COMPILER_CONSUMER` and `CLI_BOOTSTRAP_CONSOLE_CONSUMER` select
  separately prepared, private, disposable Composer consumers inside an
  operating-system temporary directory. These tests never install packages.

Each consumer needs the named fixture manifest (`fixture/compiler-consumer` or
`fixture/console-consumer`) and an `application-tripwire.php` autoload file.
The checks cover tool startup through the real Composer proxy, capability
queries, isolated native help, native query rejection and schematic input
discovery. The compiler consumer also checks, builds and projects a fresh
project and runs the emitted PHP. Ordinary Console discovery must still load
the application deliberately; Console version identity is checked from a
neutral directory.

Each child process has five seconds, 128 MiB of PHP memory and bounded output.
The fresh compiler project's check, build and Composer configuration steps
have twenty seconds each, because they run full analysis from a cold cache.
These limits catch hung children; they do not measure speed.
Console's update-check opt-out keeps these checks offline.
