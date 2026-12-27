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

Performant Slow Plugin Finder shows which plugin adds to a page's load time. For one address on your site it lists, per plugin: database queries, query time, load time, scripts, styles and autoloaded bytes. Each figure says how it was found, so you can tell a measured number from an estimate.

Measured only when you ask. Nothing runs on normal page loads: a visit to your site adds no queries and no output. You start a measurement from Tools → Slow Plugin Finder, by entering an address on your own site and pressing Measure.

Kept so you can compare. The results of the last 10 runs are kept for each of up to 50 addresses. Compare two runs of one address to see the signed difference for each plugin before and after a change. A plugin that is not active in one of the runs is marked "not active".

Honest labels. Figures that could not be measured exactly are labelled as estimates, in plain words, and the screen says why. Where a query's call stack held more than one plugin, it says "first plugin in the call stack".

Optional early loader. Plugins that load before this one are not timed unless you install the early loader from the screen. It writes one file to mu-plugins and does nothing unless a measurement was asked for. "Remove" deletes it.

WP-CLI. `wp slow-plugin-finder measure <url> --user=<administrator>` measures one page of this site and prints the table. `wp slow-plugin-finder list` and `wp slow-plugin-finder compare <run> <run>` print stored results. Add `--format=json` or `--format=csv` for other formats.

Measuring slows the measured page. That is the cost of the measurement, and the screen says so while it runs. Compare results from the same conditions.

Works with Query Monitor. Both may be active; the report notes when Query Monitor's own work is included in the figures.

== Frequently Asked Questions ==

= No result arrived within 30 seconds. What now? =

A page cache served this page without running WordPress. Fix: exclude addresses containing `perfslow_run` from the page cache, or clear it and measure again. Or the page failed or redirected. Fix: open the address in a browser and check it loads.

= What does "not measured" mean? =

not measured: install the early loader

Plugins that load before Performant Slow Plugin Finder are not timed until you install the early loader from the Tools → Slow Plugin Finder screen. If the mu-plugins folder is not writable, the screen shows the file to create by hand.

= Why does a note say queries could not be read? =

This site sets SAVEQUERIES to false, so queries could not be read. Fix: remove that line from wp-config.php while measuring.

= Why does a note say the autoloaded options may be incomplete? =

The autoloaded options could not be read, so the Autoloaded column may be incomplete. Fix: measure again.

= Why does a note say the hooks could not be read? =

The registered hooks could not be read, so the Hooks column is not measured. Fix: measure again.

= Why does a note say HTTP calls could not be observed? =

HTTP calls could not be observed, so the HTTP calls column is not measured. Fix: measure again.

= Why does a note say PHP errors could not be counted? =

PHP errors could not be counted, so the Errors column is not measured. Fix: measure again.

= Does Query Monitor change the figures? =

Query Monitor is active; its own work is included in the figures.

= Does it slow my site? =

No. Nothing runs unless an administrator asks for a measurement. Only the measured page is slower, and only during that measurement.

= Can I use it with a page cache? =

Yes. A measured address carries a `perfslow_run` query string, which most page caches skip. If yours does not, exclude addresses containing `perfslow_run` from the cache, as the message above says.

= Who can measure? =

Only a logged-in administrator (`manage_options`; a super admin on a network). Results are stored per site.

== External services ==

None. The measured page is loaded by your own browser from your own site.

== Privacy ==

Performant Slow Plugin Finder stores no personal data. When an administrator measures a page of this site, it stores the page's path without any query string, times, counts, plugin folder names and versions, and option names and sizes. It does not store cookies, request bodies, headers, IP addresses, user names or option values, and it sends nothing off this site.

Uninstalling removes its stored results and measurement tokens, unless you tick "Keep measurement results when the plugin is deleted". The early loader file is removed in every case if the plugin wrote it.

== Changelog ==

= 0.1.0 =
* In development.
* Measuring: HTTP API calls made during the measured page are counted per plugin (count, time, host only; never the address path, query string, headers or body). No screen column yet.
* Measuring: PHP notices, warnings and deprecations raised during the measured page are counted per plugin, theme and core by the file that raised them (count per level only; never the message, file or line). Every error is passed on unchanged to the site's own handling. No screen column yet.
* Diagnostics: a plain-text block (versions, active plugins, settings, result counts, problems found; no addresses or option values) and a matching section in Site Health → Info, for support requests. Nothing is sent anywhere.
* Copy diagnostics button on the Slow Plugin Finder screen: copies the support block to the clipboard. Nothing is sent anywhere.
* Fix: "Delete results" and "Delete all results" now ask for confirmation naming what will go. They failed with an error before, because the screen's script had no confirmation text.
* Privacy: Settings → Privacy gets suggested policy text saying the plugin stores no personal data and sends nothing off the site. No exporter or eraser is needed.
* WP-CLI: `list` takes `--address=<path>` (WP-CLI keeps `--path` for itself); `measure` takes `--format=table|json`.
* Uninstall removes measurement tokens, and results unless "keep data" is ticked, on every site of a network. Activation stores nothing.
* The Tools → Slow Plugin Finder screen: enter an address on this site, press Measure and read a per-plugin table of queries, query time, load time, scripts, styles and autoloaded bytes, with how each figure was found. If no result arrives within 30 seconds, it says the likely cause and a fix.
* The same screen lists measured addresses, compares two runs of one address (before, after and the signed difference; "not active" for a missing plugin), deletes results for one address or all, and has a "Keep measurement results when the plugin is deleted" tick box.
* WP-CLI: `wp slow-plugin-finder measure <url> --user=<administrator>` measures one page of this site and prints the table (or `--format=json`).
* REST routes for the screen: start a measurement of a front-end address on this site, list results, delete results for one address or all. Administrators only (super admins on a network).
* Optional early loader: "Install early loader" on the screen writes one file to mu-plugins so plugins that load before this one are timed too; "Remove" deletes it. It does nothing unless a measurement was asked for, or once this plugin is deactivated. If the folder is not writable, the screen shows the file to create by hand. Uninstall removes the file if this plugin wrote it, even when "keep data" is ticked; a file of the same name it did not write is never touched.
* WP-CLI: `wp slow-plugin-finder list [--address=<path>]` and `wp slow-plugin-finder compare <run> <run>` print the stored results as the screen shows them, with `--format=table|json|csv`. They only read stored results. `wp slow-plugin-finder measure <url> --user=<administrator>` runs one measurement of a page on this site and prints the table; it requests the page from this same site only.
