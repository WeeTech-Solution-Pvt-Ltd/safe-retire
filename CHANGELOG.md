# Changelog

All notable changes to Safe Retire are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Changed
- Tested up to WordPress 7.2.
- Added divyaweetech to the readme contributors.
- Linked the GitHub repository from the readme.

### Fixed
- `readme.txt`: rejoined the "Why was an item blocked?" FAQ answer, which was split by a stray blank line.

## [1.0.0]

First release on WordPress.org.

### Added
- Reference check when posts and pages move to Trash: stored content links, block navigation links, classic menu items and custom menu URLs.
- Fail-closed blocking on references found, query failure, the 1,000-candidate limit or the 5-second inspection budget.
- Bulk Trash summary notice (moved, blocked, locked, failed) with the referencing content for each blocked item.
- HTTP 409 response for blocked REST API Trash requests.
- `Safe_Retire::scan()`, `Safe_Retire::allow_once()` and `wp safe-retire check <id>`.
- Rolling local log of 200 decisions, removed on uninstall.
