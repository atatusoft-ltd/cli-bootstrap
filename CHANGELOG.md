# Changelog

All notable changes to this package are recorded here. Release dates are added only when a version is published.

## Unreleased

### Added

- Start a Composer-installed command-line tool with only its runtime dependencies, without running the consuming application's autoloader, plugins or scripts.

### Fixed

- Verify package references using Composer's recorded installation source. Tools can start when an installed distribution has a different reference from the package's source repository.
