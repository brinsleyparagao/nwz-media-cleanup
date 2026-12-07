# NIBWOZ Media Cleanup

Finds orphan files in the WordPress uploads folder, such as copies left by removed image converters, and removes them safely through a quarantine.

![License: GPL v2 or later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue) ![WordPress 7.0+](https://img.shields.io/badge/WordPress-7.0%2B-21759b) ![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777bb4)

## The problem

Image converters write extra files next to your originals: `photo.webp`, `photo.jpg.webp`, `photo-300x200.avif`. When the converter is removed, those files stay behind. The Media Library only knows the originals, so the leftovers keep using disk space and nobody can tell what is what.

## How it works

1. **Scan** (changes nothing): reads every Media Library item (original, sizes, `-scaled` original, formats in the metadata, image editor backups) and every address that points to the uploads folder in posts, Elementor data, custom fields, term and user data, widgets and options. Then it walks the uploads root and the year/month folders.
2. **Review**: orphan files are grouped as *converted copies*, *old sizes* or *unrelated files*, each tied to the registered image that explains it. Export as CSV if you want.
3. **Quarantine**: files move to a protected folder with a random name inside uploads. Each file is checked again (size and modification time) right before it moves.
4. **Restore or delete**: check the site, then restore a batch or delete it for good.

Built for maintenance work on client sites: everything runs from the dashboard, in short resumable steps, with no SSH or WP-CLI. In a local test (empty test files on a local disk), 40,000 files and 6,000 Media Library items were scanned in about 5 seconds; real hosting will be slower.

## Safety

- Moves are blocked while an image converter is active, while media is offloaded to external storage, on multisite, when WordPress cannot write files directly, and when anything was uploaded or saved after the scan.
- Folders other than the year/month folders (for example `elementor/` or plugin backups) are listed with size and owner plugin, never touched.
- No external requests, no telemetry, nothing sent anywhere.

## Requirements

WordPress 7.0 or newer, PHP 8.3 or newer, single site.

## Installation

Download `nibwoz-media-cleanup.zip` from the releases and upload it in **Plugins > Add New > Upload Plugin**. The screens are under **Tools > NWZ Media Cleanup**.

## License

GPL-2.0-or-later. Fonts (Manrope, Changa) under SIL Open Font License 1.1, with their licenses in `assets/nibwoz-ui/fonts/`.

Developed by [NIBWOZ](https://nibwoz.com/).
