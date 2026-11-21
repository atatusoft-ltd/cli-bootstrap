# Changelog

All notable changes to this package are recorded here. Release dates are added only when a version is published.

## Unreleased

### Added

- Start a Composer-installed command-line tool with only its runtime dependencies, without running the consuming application's autoloader, plugins or scripts.

### Changed

- The installed-consumer check widens the fresh compiler project's check, build and Composer configuration child limit from 5 to 20 seconds. Other children keep 5 seconds.
