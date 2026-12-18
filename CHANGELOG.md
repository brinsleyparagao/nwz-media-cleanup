# Changelog

All notable changes to NIBWOZ Media Cleanup. Versions follow the `Version` header of the plugin.

## [1.2.0] - 2026-12-18
### Added
- Size analysis: for every size, the images that have it, the files on disk, the space they use, the files that appear in content and the missing files, plus the sizes left by removed themes or plugins.
- Image sizes grouped in blocks (WordPress sizes, then small, medium, large and extra large), each with a box that switches the whole block on or off; single switches still work.
- Analyzing, recreating and fixing run in 1 to 4 parallel threads.

## [1.1.0] - 2026-12-18
### Added
- Thumbnails screen: switch off unused or repeated image sizes, recreate the sizes of every image, optionally delete the files of sizes no longer created (files used in content are kept), and fix image records whose size files are missing.

### Fixed
- The Stop button on the Scan screen stays hidden until a scan runs.

## [1.0.7] - 2026-12-18
### Added
- The All view of Results has a button that moves every orphan file to quarantine, on every page and of every type.

### Changed
- The permanent deletion button in Quarantine is labeled "Delete permanently" (pt_BR: "Apagar para sempre").

## [1.0.6] - 2026-12-16
### Added
- GitHub releases are published automatically from the version tag, with the installation package attached.

## [1.0.5] - 2026-12-16
### Changed
- README and security policy follow the NIBWOZ standard.
- Plugin header declares the license as GPL-2.0-or-later.

### Fixed
- LICENSE contained unfilled template fields; it now has the unmodified GNU GPL version 2 text.

## [1.0.4] - 2026-12-16
### Fixed
- The page title block started lower than the side menu: the empty message area took space above it. The message area now sits right below the title and takes no space while empty.

## [1.0.3] - 2026-12-16
### Changed
- The plugin row on the Plugins screen links to the plugin screens with "Settings", like the other NIBWOZ plugins.
- Messages about scans, moves, restores and deletions appear right below the page title, and the page scrolls to an error message.

### Fixed
- The "All" view of Results did not show the active image converter warning when converted copies were listed.

## [1.0.2] - 2026-12-15
### Changed
- Tested up to WordPress 7.2.

## [1.0.1] - 2026-12-07
### Added
- Recognized plugin folders in uploads: Rank Math, Redux Framework, WP Popular Posts and Contact Form 7.

## [1.0.0] - 2026-12-07
### Added
- Resumable scan of the Media Library, the content (Elementor data included) and the files in the uploads root and year/month folders.
- Orphan files classified as converted copies, old sizes or unrelated files, each tied to the registered image that explains it.
- Quarantine in a protected folder, with restore and permanent deletion by batch.
- Safety checks: active image converters, media offload, multisite, direct file access and out-of-date scans.
- CSV export of the results.
- English source strings with a bundled Brazilian Portuguese translation.

[1.2.0]: ../../releases/tag/v1.2.0
[1.1.0]: ../../releases/tag/v1.1.0
[1.0.7]: ../../releases/tag/v1.0.7
[1.0.6]: ../../releases/tag/v1.0.6
[1.0.5]: ../../releases/tag/v1.0.5
[1.0.4]: ../../releases/tag/v1.0.4
[1.0.3]: ../../releases/tag/v1.0.3
[1.0.2]: ../../releases/tag/v1.0.2
[1.0.1]: ../../releases/tag/v1.0.1
[1.0.0]: ../../releases/tag/v1.0.0
