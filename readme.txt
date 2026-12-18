=== NIBWOZ Media Cleanup ===
Contributors: brinsleyparagao
Tags: media cleanup, orphan files, unused images, webp, uploads
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Finds orphan files in the uploads folder, such as copies left by removed image converters, and removes them safely through a quarantine.

== Description ==

Image converters and optimizers often write extra files next to your originals: `photo.webp`, `photo.jpg.webp`, `photo-300x200.avif`. When the plugin is removed, those files stay behind. The Media Library only knows the originals, so the leftovers keep using disk space and nobody can tell what is what.

NIBWOZ Media Cleanup compares the files in your uploads folder with everything WordPress knows about them and lists the files nothing refers to. You review them, move them to a protected quarantine, check the site, and only then delete them permanently.

**What counts as "in use" (always kept)**

* Every file of every Media Library item: the original, all sizes, the original image before scaling (`-scaled`), extra formats stored in the attachment metadata and backups made by the image editor.
* Every file whose address appears in posts and pages, Elementor data, custom fields, term and user data, widgets and options. Escaped addresses (JSON), URL-encoded names, `srcset` lists and CSS `url()` values are recognized.

**How orphan files are classified**

* Converted copy: another format of a registered image (`photo.webp`, `photo.jpg.webp`, `photo-300x200.avif`).
* Old size: a resized copy in the original format that is no longer in the attachment metadata, usually from a previous theme.
* Unrelated file: nothing registered explains it. These deserve the closest look.

**Built for real sites**

* Works entirely from the dashboard; no SSH or WP-CLI needed.
* Runs in short steps (8 seconds by default, never more than a third of `max_execution_time`) and resumes where it stopped if the page closes or a request is cut.
* Reads the database once and compares files in batches of 400 against an indexed table, instead of searching the database once per file.
* Only the uploads root and the year/month folders are checked. Other folders (such as `elementor/` or plugin backups) are listed with their size and owner plugin, and never touched.
* Every file is checked again (size and modification time) right before it is moved. A new upload or a saved post after the scan blocks moves until a new scan runs.
* Moves are blocked while an image converter is active, while media is offloaded to external storage, on multisite networks, or when WordPress cannot write files directly.
* Results can be exported as CSV.

**Thumbnails**

* Analyzes every size: images that have it, files on disk, space used, files that appear in content, missing files and sizes left by removed themes or plugins.
* Lists the image sizes registered by WordPress, the theme and plugins in blocks (WordPress sizes, then by size), marks repeated sizes (same dimensions under different names) and lets you switch off a whole block or single sizes. The thumbnail size the Media Library needs is always kept.
* Recreates the sizes of every image from its original file, in 1 to 4 parallel threads and short steps that resume where they stopped.
* Optionally deletes the files of sizes that are no longer created. Files that appear in content are kept, which needs a current scan. Deleted files do not go to quarantine, so back up the uploads folder first.
* "Fix records only" removes from each image record the sizes whose files no longer exist, without creating or deleting files.

= Privacy and external requests =

NIBWOZ Media Cleanup does not collect personal data, does not use cookies, sends no telemetry and makes no requests to external services. Everything happens on your server.

Scan results are stored in three database tables created by the plugin (`{prefix}nwzmc_refs`, `{prefix}nwzmc_files`, `{prefix}nwzmc_quarantine`). The sizes you switch off and the last thumbnails job are stored in the `nwzmc_settings`, `nwzmc_thumbs_job`, `nwzmc_thumbs_w0` to `nwzmc_thumbs_w3` and `nwzmc_thumbs_analysis` options. Quarantined files stay inside your uploads folder, in a folder with a random name protected by `.htaccess` and an `index.php` file.

The About screen links to the NIBWOZ website, knowledge base and privacy policy; these links only open when you click them.

== Installation ==

1. Upload the plugin through Plugins > Add New > Upload Plugin, or copy the `nibwoz-media-cleanup` folder to `wp-content/plugins/`.
2. Activate it from the Plugins screen.
3. Back up the site (files and database).
4. Open Tools > NWZ Media Cleanup and check the Diagnostics screen.
5. On the Scan screen, click "Start scan" and keep the screen open until it finishes.
6. Review the Results, move files to quarantine, check the site, and then restore or delete each batch on the Quarantine screen.

== Frequently Asked Questions ==

= Does the scan change anything? =

No. The scan only reads the database and the file list. Files are moved only when you click a quarantine button.

= Are deleted files gone right away? =

No. Files first go to quarantine, where they can be restored at any time. They are deleted only when you choose "Delete permanently" on a batch and confirm that you checked the site.

= Does it work with Elementor? =

Yes. Image addresses inside Elementor data are read, including the escaped form Elementor stores. The `uploads/elementor/` folder itself is never touched.

= What does it not see? =

Images referenced only inside theme or plugin files (PHP, CSS, JavaScript) and images loaded by other sites or apps. Keep files in quarantine while you check pages with custom designs, and look closely at unrelated files.

= Why are converted copies blocked? =

While an image converter such as WebP Express, EWWW, ShortPixel, Imagify, Converter for Media, Smush or LiteSpeed Cache is active, its files may be delivered to visitors through rewrite rules without any database reference. Deactivate the converter first.

= Can I use it on a multisite network? =

Not in this version. Moves are blocked on multisite.

= What happens on uninstall? =

By default, nothing is removed. If you turn on "Delete all data on uninstall" (About screen), the plugin tables and options are removed. Files still in quarantine are never deleted by uninstalling, and their records are kept so they can still be found.

== Changelog ==

= 1.2.0 =
* Size analysis: for every size, the images that have it, the files on disk, the space they use, the files that appear in content and the missing files, plus the sizes left by removed themes or plugins.
* Image sizes grouped in blocks (WordPress sizes, then small, medium, large and extra large), each with a box that switches the whole block on or off; single switches still work.
* Analyzing, recreating and fixing run in 1 to 4 parallel threads.

= 1.1.0 =
* Thumbnails screen: switch off unused or repeated image sizes, recreate the sizes of every image, optionally delete the files of sizes no longer created (files used in content are kept), and fix image records whose size files are missing.
* The Stop button on the Scan screen stays hidden until a scan runs.

= 1.0.7 =
* The All view of Results has a button that moves every orphan file to quarantine, on every page and of every type.
* The permanent deletion button in Quarantine is labeled "Delete permanently" (pt_BR: "Apagar para sempre").

= 1.0.6 =
* GitHub releases are published automatically from the version tag, with the installation package attached.

= 1.0.5 =
* License text in LICENSE is the unmodified GNU GPL version 2; the plugin header declares GPL-2.0-or-later.
* Repository files: README and security policy follow the NIBWOZ standard.

= 1.0.4 =
* The page title block lines up with the side menu again: the message area sits right below the title and takes no space while empty.

= 1.0.3 =
* The plugin row on the Plugins screen links to the plugin screens with "Settings", like the other NIBWOZ plugins.
* Messages about scans, moves, restores and deletions appear right below the page title, and the page scrolls to an error message.
* The "All" view of Results shows the active image converter warning when converted copies are listed.

= 1.0.2 =
* Tested up to WordPress 7.2.

= 1.0.1 =
* Recognizes more plugin folders in uploads: Rank Math, Redux Framework (used by themes), WP Popular Posts and Contact Form 7.

= 1.0.0 =
* First release: resumable scan of the Media Library, content (Elementor included) and uploads files; classification of orphan files; quarantine with restore and permanent deletion; safety checks; CSV export; English and Brazilian Portuguese.

== Upgrade Notice ==

= 1.2.0 =
Size analysis, size blocks and parallel threads on the Thumbnails screen. Settings, scan results and quarantined files are kept.

= 1.1.0 =
New Thumbnails screen. Back up the uploads folder before deleting old thumbnails. Scan results and quarantined files are kept.

= 1.0.7 =
Move every orphan file at once from the All view. Scan results and quarantined files are kept.

= 1.0.6 =
Release process update. No functional changes; scan results and quarantined files are kept.

= 1.0.5 =
License and documentation update. No functional changes; scan results and quarantined files are kept.

= 1.0.4 =
Layout fix for the page title block. Scan results and quarantined files are kept.

= 1.0.3 =
Interface adjustments: "Settings" link, messages near the page title and the converter warning in the "All" view. Scan results and quarantined files are kept.

= 1.0.2 =
Tested up to WordPress 7.2. No code changes.

= 1.0.1 =
Recognizes more plugin folders in uploads. No change to scanning or file handling.

= 1.0.0 =
First release.
