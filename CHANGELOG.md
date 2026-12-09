# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

- `Added` for new features.
- `Changed` for changes in existing functionality.
- `Deprecated` for soon-to-be removed features.
- `Removed` for now removed features.
- `Fixed` for any bug fixes.
- `Security` in case of vulnerabilities

## [2.1.0] - 2026.12.09

### Added

- Added tests, static analysis (PHPStan level 9) and a GitHub Actions workflow which runs both on PHP 8.2 to 8.5.
- Tested up to PHP v8.5.

### Changed

- Updated dependencies: `bayfrontmedia/php-string-helpers` to `^2.4` and `dragonmantank/cron-expression` to `^3.6`.
- Lock files are now locked with `flock()` while a job runs, so a lock file left by a process 
  which ended unexpectedly no longer blocks the job.
- Month methods now use `annually()` internally.
- Time strings passed to schedule methods may include surrounding whitespace.

### Removed

- **Breaking:** Removed support for PHP 8.0 and 8.1. PHP `^8.2` is now required, 
  as `dragonmantank/cron-expression` `^3.6` requires PHP 8.2.

### Fixed

- Output from `raw` and `php` jobs was not captured, returned or saved to output files.
- A job's `saveOutput` file was also used by later jobs without one.
- Lock files were not removed when a job, a `when` condition or an invalid cron expression threw an exception, 
  blocking those jobs from running again.
- Output buffers were left open when a job threw an exception.
- `getNextDate` and `getPreviousDate` did not find jobs by their original label.
- Calling a schedule or modifier method before adding a job created a job with an empty label.
- Output files whose name matched a parent directory name, or with no directory, could not be saved.
- Decimal and exponent values such as `1.5:00` were accepted as times, creating invalid cron expressions.
- The constructor accepted a writable file as the lock file path.
- Output files are now appended with an exclusive lock, and permissions are only set when a file is created.
- Documentation incorrectly stated that functions should return, not echo, output.

### Security

- Lock files are opened without truncating, and lock files which are symbolic links are never followed.

## [2.0.2] - 2024.12.23

### Added

- Tested up to PHP v8.4.
- Updated GitHub issue templates.

## [2.0.1] - 2023.08.15

### Fixed

- `.gitignore` bugfix

## [2.0.0] - 2023.01.26

### Added

- Added support for PHP 8.

## [1.1.0] - 2020.12.06

### Changed

- Changed `output` method to `saveOutput`.
- Updated vendor library `dragonmantank/cron-expression` to version `3.1.*`.

## [1.0.4] - 2020.11.24

### Fixed

- chmod bugfix.

## [1.0.3] - 2020.11.24

### Changed

- Changed chmod value to `0664` for any files created using `file_put_contents`.

## [1.0.2] - 2020.11.24

### Fixed

- Fixed bug where using `file_put_contents` was failing if a directory did not already exist.

## [1.0.1] - 2020.11.09

### Fixed

- Updated `_run` method to not save output to file if `NULL` or empty string.

## [1.0.0] - 2020.09.07

### Added

- Initial release.