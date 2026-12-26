=== Performant Slow Plugin Finder ===
Tags: slow plugin, plugin performance, profiler, database queries, site speed
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See which plugin adds database queries, load time, scripts, styles and autoloaded data to a page. Measured only when you ask, kept so you can compare.

== Description ==

Performant Slow Plugin Finder is in development and not yet released.

== Changelog ==

= 0.1.0 =
* In development.
* Diagnostics: a plain-text block (versions, active plugins, settings, result counts, problems found; no addresses or option values) and a matching section in Site Health → Info, for support requests. Nothing is sent anywhere.
* Fix: "Delete results" and "Delete all results" now ask for confirmation naming what will go. They failed with an error before, because the screen's script had no confirmation text.
* Privacy: Settings → Privacy gets suggested policy text saying the plugin stores no personal data and sends nothing off the site. No exporter or eraser is needed.
* Uninstall removes measurement tokens, and results unless "keep data" is ticked, on every site of a network. Activation stores nothing.
* The Tools → Slow Plugin Finder screen: enter an address on this site, press Measure and read a per-plugin table of queries, query time, load time, scripts, styles and autoloaded bytes, with how each figure was found. If no result arrives within 30 seconds, it says the likely cause and a fix.
* The same screen lists measured addresses, compares two runs of one address (before, after and the signed difference; "not active" for a missing plugin), deletes results for one address or all, and has a "Keep measurement results when the plugin is deleted" tick box.
* WP-CLI: `wp slow-plugin-finder measure <url> --user=<administrator>` measures one page of this site and prints the table (or `--format=json`).
* REST routes for the screen: start a measurement of a front-end address on this site, list results, delete results for one address or all. Administrators only (super admins on a network).
* Optional early loader: "Install early loader" on the screen writes one file to mu-plugins so plugins that load before this one are timed too; "Remove" deletes it. It does nothing unless a measurement was asked for, or once this plugin is deactivated. If the folder is not writable, the screen shows the file to create by hand. Uninstall removes the file if this plugin wrote it, even when "keep data" is ticked; a file of the same name it did not write is never touched.
* WP-CLI: `wp slow-plugin-finder list [--address=<path>]` and `wp slow-plugin-finder compare <run> <run>` print the stored results as the screen shows them, with `--format=table|json|csv`. They only read stored results. `wp slow-plugin-finder measure <url> --user=<administrator>` runs one measurement of a page on this site and prints the table; it requests the page from this same site only.
