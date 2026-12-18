# NIBWOZ Media Cleanup

Finds orphan files in the uploads folder, such as copies left by removed image converters, and removes them safely through a quarantine.

![Latest release](https://img.shields.io/github/v/release/brinsleyparagao/nwz-media-cleanup?label=release) ![WordPress 7.0+](https://img.shields.io/badge/WordPress-7.0%2B-21759b) ![Tested up to 7.2](https://img.shields.io/badge/tested%20up%20to-7.2-21759b) ![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777bb4) ![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)

## The problem

Image converters and optimizers write extra files next to the originals: `photo.webp`, `photo.jpg.webp`, `photo-300x200.avif`. When the converter is removed, those files stay behind. The Media Library only knows the originals, so the leftovers keep using disk space and nobody can tell which files are still needed.

## How it works

1. **Scan** (changes nothing): reads every Media Library item (original, sizes, `-scaled` original, formats in the metadata, image editor backups) and every address that points to the uploads folder in posts, Elementor data, custom fields, term and user data, widgets and options. Then it checks the files in the uploads root and in the year/month folders, in short resumable steps.
2. **Review**: orphan files are grouped as *converted copies*, *old sizes* or *unrelated files*, each tied to the registered image that explains it. The list can be exported as CSV.
3. **Quarantine**: selected files move to a protected folder with a random name inside uploads. Each file is checked again (size and modification time) right before it moves.
4. **Restore or delete**: after checking the site, restore a batch to its original place or delete it permanently.
5. **Thumbnails** (separate screen): analyze every size (files, space, use in content, missing files), switch off unused or repeated sizes by block or one by one, recreate the sizes of every image, optionally delete the files of sizes no longer created, and fix image records whose size files are missing, in 1 to 4 parallel threads.

The screens are under **Tools > NWZ Media Cleanup**.

## Security and privacy

- Moves are blocked on multisite, when the uploads folder is not writable, when WordPress cannot write files directly, while media is offloaded to external storage and when anything was uploaded or saved after the scan.
- Converted copies cannot be moved while an image converter is active (EWWW Image Optimizer, WebP Express, ShortPixel, Imagify, Converter for Media, Smush, WP-Optimize, LiteSpeed Cache, TinyPNG, Robin and Optimole are detected).
- Deleting old thumbnails needs a current scan and keeps every file that appears in content. Deleted thumbnails do not go to quarantine: back up the uploads folder first.
- Folders other than the year/month folders (for example `elementor/` or plugin backups) are listed with their size and owner plugin, never changed.
- The quarantine folder answers 403 to visitors on servers that read `.htaccess`, and has an empty `index.php`. Permanent deletion asks for an explicit confirmation.
- Data: three tables (`{prefix}nwzmc_refs`, `{prefix}nwzmc_files`, `{prefix}nwzmc_quarantine`) and `nwzmc_*` options in the site database. The switched-off sizes and the last thumbnails job are stored in the `nwzmc_settings`, `nwzmc_thumbs_job`, `nwzmc_thumbs_w0` to `nwzmc_thumbs_w3` and `nwzmc_thumbs_analysis` options.
- External requests: none. No telemetry, nothing is sent to NIBWOZ.
- Deactivating keeps everything. Uninstalling deletes the plugin data only when **Delete all data on uninstall** is on (**Tools > NWZ Media Cleanup > About**). Quarantined files are never deleted by uninstalling, and their record is kept while files are held.
- Source strings in English, with a bundled Brazilian Portuguese (pt_BR) translation and the POT file in `languages/`.
- To report a vulnerability, see [SECURITY.md](SECURITY.md).

## Requirements

| Requirement | Version |
|---|---|
| WordPress | 7.0 or later (tested up to 7.2) |
| PHP | 8.3 or later |
| Site type | Single site, multisite not supported |
| Latest release | 1.2.0 |

## Installation

1. Download `nibwoz-media-cleanup.zip` from the [latest release](../../releases/latest).
2. In WordPress, go to **Plugins > Add New Plugin > Upload Plugin**, choose the ZIP file and click **Install Now**, then **Activate**.
3. Open **Tools > NWZ Media Cleanup**, check the **Diagnostics** screen and start a scan on the **Scan** screen.

Main features:
- **Resumable scan**: Media Library, content and files, without SSH or WP-CLI (**Tools > NWZ Media Cleanup > Scan**).
- **Classified results**: converted copies, old sizes and unrelated files, with CSV export (**Tools > NWZ Media Cleanup > Results**).
- **Quarantine**: move selected files, one type or every orphan file at once; restore or delete by batch (**Tools > NWZ Media Cleanup > Quarantine**).
- **Thumbnails**: size analysis, sizes on or off by block, recreate in parallel threads, delete old sizes and fix records (**Tools > NWZ Media Cleanup > Thumbnails**).
- **Safety checks**: active converters, media offload, file access and other folders in uploads (**Tools > NWZ Media Cleanup > Diagnostics**).

## License

NIBWOZ Media Cleanup is free software: you can redistribute it and/or modify it under the terms of the [GNU General Public License](LICENSE) as published by the Free Software Foundation, either version 2 of the License, or (at your option) any later version (GPL-2.0-or-later). It is distributed in the hope that it will be useful, but without any warranty.

The bundled Manrope and Changa fonts are under the SIL Open Font License 1.1, compatible with the GPL; their license texts are in `assets/nibwoz-ui/fonts/`.

Copyright © 2026 Brinsley Aragão / NIBWOZ.

## Company

**NIBWOZ**: hosting, WordPress, domains, development and technical support.

- Website: [nibwoz.com](https://nibwoz.com/) · [About the company](https://nibwoz.com/sobre/)
- E-mail: [falecom@nibwoz.com](mailto:falecom@nibwoz.com)
- Support: [Knowledge base](https://central.nibwoz.com/knowledgebase) · [Open a ticket](https://central.nibwoz.com/submitticket.php?step=2&deptid=1)
- [Privacy policy](https://nibwoz.com/politica-de-privacidade/)

## Author

**Brinsley Aragão**, developer at NIBWOZ.

- GitHub: [@brinsleyparagao](https://github.com/brinsleyparagao)
