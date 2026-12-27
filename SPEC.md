# SPEC: Performant Slow Plugin Finder

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-slow-plugin-finder` (free on WordPress.org: yes, checked 2026-12-24 by the API; recheck before submission). The factory file name stays `performant-plugin-cost-report` (the working name). |
| Status | approved 2026-12-25 |
| Category | site-health-performance |
| Last updated | 2026-12-25 |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-plugin-cost-report.md` (figures of 2026-12-24) |
| Prefix | `perfslow_` (options, hooks, tables); namespace `Performant\SlowPluginFinder`; REST `performant-slow-plugin-finder/v1`; CLI `wp slow-plugin-finder` |

## 1. One-liner

See which plugin adds database queries, load time, scripts, styles and autoloaded data to a page. Measured only when you ask, kept so you can compare.

(144 characters.)

## 2. The problem and who has it

A site feels slow and the owner, or the agency that got the "why is my site slow" message, does not know which plugin is the cause. The best-known free tool is a developer panel shown on every page view for the logged-in user, and some of its reviewers say it slowed the site. Nothing is kept between views, so "before and after an update" cannot be answered.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Site owner or agency | Find the plugins that cost the most on a page, and say how sure the answer is | A short per-plugin table they can read; the site is not slower for having it installed |
| Developer | Compare two runs of the same page (before and after a change) | Same page, two runs, side by side; honest labels on what is guessed |

## 3. Evidence: the pains we fix

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | A profiling tool made the site slower: "Activated and saw pages load 30 seconds longer", "slowed down my site" | [Query Monitor reviews, 1 star](https://wordpress.org/support/plugin/query-monitor/reviews/?filter=1) | Nothing runs unless an administrator asks for one measurement (F1, F8) |
| P2 | The useful views cost money: "Free version is indeed useless", "Waste of time (free version)" | [Code Profiler reviews, 1 star](https://wordpress.org/support/plugin/code-profiler/reviews/?filter=1) | All four columns in the free report (F2) |
| P3 | "Unreliable Data" | same | Every figure is labelled an estimate, with how it was found; unknown parts say "unattributed" (F3) |
| P4 | Nothing is kept: no way to compare a page before and after a change | gap in the competitors' pages (§4) | Results are kept per URL; two runs are shown side by side (F4) |

Not found: a forum thread asking for a plain-language version. Demand rests on the installs of the developer tool (§4), not on requests.

## 4. Competitors and our angle

Public facts from each plugin's own page, read 2026-12-24.

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [Query Monitor](https://wordpress.org/plugins/query-monitor/) | 200,000+ | 2026-12-08 | 4.9/5 (471) | Groups queries, hooks, HTTP calls, scripts and styles by plugin, theme or core, from the call stack; free | Shown on every view for the logged-in user; installs a `db.php` drop-in; nothing is kept between views; 10 of 471 ratings are 1 star, several about slowness |
| [Code Profiler](https://wordpress.org/plugins/code-profiler/) | 7,000+ | 2026-12-03 | 4.3/5 (37) | Profiles a request at PHP level; plugin and theme timing in the free version | Script, method, database, remote-connection and filter views are marked Pro in its readme; 7 of 37 ratings are 1–2 stars |
| [Plugin Load Filter](https://wordpress.org/plugins/plugin-load-filter/) | 7,000+ | 2026-04-20 | 4.8/5 (52) | Turns plugins off per page | Does not measure |
| [WP Plugin Manager](https://wordpress.org/plugins/wp-plugin-manager/) | 3,000+ | 2026-12-21 | 4.4/5 (23) | Turns plugins off per page | Does not measure |

**Our angle in one sentence:** a per-plugin report for one page that costs nothing until you ask, says how sure each figure is, and keeps the results so two runs can be compared.

**Parity with the closest competitor's free version** (Query Monitor, read 2026-12-24 from its readme; its other panels were not itemised, open question 5):

| Their free version | Ours (v0.1 / later / not doing) | Where (§ or F-number) |
| --- | --- | --- |
| Queries grouped by plugin, theme or core, from the call stack | v0.1 (count and time per plugin, with "unattributed") | F2, F3 |
| Scripts and styles grouped by plugin | v0.1 (count per plugin, by `src` path) | F2 |
| Hooks grouped by plugin | later | §7 |
| HTTP API calls grouped by plugin | later | §7 |
| Shown on every page view in a toolbar panel | not doing: this is the cost people complain about | §6 |
| Per-query detail (SQL text, stack) | not doing: a plugin-level table, not a developer panel | §7 |
| Kept results, comparison | v0.1 (it has none) | F4 |
| `db.php` drop-in | not doing: queries are read from `$wpdb->queries` on the measured request only | §9 |

**v0.2 parity rows** (the two **later** rows above, now scheduled; the rows above are unchanged):

| Their free version | Ours | Where |
| --- | --- | --- |
| Hooks grouped by plugin | **v0.2** (count of callbacks per plugin, not time inside them) | F10 |
| HTTP API calls grouped by plugin | **v0.2** (count, time and host per plugin; no URL path, query string or body) | F11 |
| PHP errors (its other panels were not itemised, open question 5) | **v0.2** (count per level per plugin, no message text) | F12 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | slow plugin finder |
| Tags (up to 5) | slow plugin, plugin performance, profiler, database queries, site speed |
| Other phrases for the readme | "which plugin is slowing my site", "slow wp-admin", "plugin load time", "autoloaded options" |

How these were chosen: the research notes that people search "slow plugin" and "plugin performance", not "cost". No keyword volume was measured (business file).

## 6. Must never

1. **Never add a query or any work to a request nobody asked to measure.** A request without a valid measurement token adds 0 queries and 0 bytes of output (F8).
2. **Never send anything off the site.** No telemetry, no outside service.
3. **Never store cookies, request bodies, headers, IP addresses or query strings.** URLs are stored as path only; the token is removed before anything is stored.
4. **Never present a guess as a measurement.** Every figure carries its method label (F3); what cannot be attributed is shown as "unattributed", never assigned to the nearest plugin.
5. **Never measure for anyone but a logged-in user with `manage_options`** (super admin on multisite).
6. **Never write outside our own screens' data without the owner's action.** The early loader file is written only when the owner presses the button (F6).
7. **Never change the page's output** on a measured request, and never change other plugins or their settings (STANDARDS N9).
8. **Never keep a token usable twice,** or for more than 5 minutes.

## 7. Scope

| Capability | In v0.1 |
| --- | --- |
| "Measure this page" for one address on this site, by an administrator | yes |
| Per plugin: database queries (count and time), load time (file include), scripts, styles, autoloaded option size | yes |
| Labels: every figure marked an estimate with its method; "unattributed" rows | yes |
| Results kept per URL (last 10 runs, up to 50 URLs); side-by-side compare of two runs | yes |
| Early loader (owner action) so plugins that load before ours are measured | yes |
| WP-CLI: `wp slow-plugin-finder measure <url>`, `list`, `compare` | yes |
| Copy diagnostics (CORE C8) | yes |

**Not doing (v1), and why:**
- Time inside hooks and callbacks: needs wrapping every callback, which is costly and distorts the figure. Later, if the load-time figure proves too coarse.
- HTTP calls, hooks and PHP errors per plugin: later, one at a time.
- Per-query SQL text and stacks: a developer panel; the competitors do it.
- Measuring wp-admin screens, AJAX and REST requests: v0.1 measures front-end addresses of this site only.
- Turning plugins off, per page or otherwise.
- A toolbar item or any output on normal pages.
- Scheduled measurements, alerts, export: not in the free spec.
- Pages served from a full-page cache (a measured request bypasses the cache; F7 says what happens if it cannot).

**Scope of v0.2** (the "later" lines above that fit §6 and need no outside connection, dependency or new personal data; nothing in the v0.1 table or list above is reworded):

| Capability | In v0.2 |
| --- | --- |
| **v0.2** Per plugin: hooks (callbacks registered, counted at the end of the measured request) | yes (F10) |
| **v0.2** Per plugin: HTTP API calls made during the measured request (count, time, host) | yes (F11) |
| **v0.2** Per plugin: PHP errors during the measured request (count per level) | yes (F12) |
| **v0.2** The three new columns in the report, compare, `list`, `compare` and `measure --format=json` | yes (F10 to F12) |

Still not doing in v0.2: time inside hooks and callbacks (v0.1 said "later, if the load-time figure proves too coarse"; no evidence yet that it is, so it waits for user feedback), per-query SQL text and stacks, wp-admin, AJAX and REST measuring, network-wide runs on multisite, scheduled measurements, alerts and export, turning plugins off.

## 8. User flows and acceptance criteria

1. **F1. Ask for a measurement.** Tools → Slow Plugin Finder → type an address on this site → "Measure".
   - [ ] Given an administrator and an address on this site, when they press Measure, then a one-time token is created and the page is requested by the administrator's own browser (a hidden frame) with the token; the page renders as usual and a result appears on the screen within 30 seconds.
   - [ ] Given an address on another site, then the screen refuses it and no request is made.
   - [ ] Given a user without `manage_options`, then the screen and route are refused.
2. **F2. Read the report.**
   - [ ] Given a finished run, then a table lists each active plugin, plus theme, core and "unattributed", with columns: queries (count, time), load time, scripts, styles, autoloaded options (bytes), each plugin sortable by each column.
   - [ ] Given a plugin with no scripts or queries, then its cells read 0, not blank.
   - [ ] Given a multisite network, then network-active plugins are listed once, and only a super admin can measure.
3. **F3. Honest labels.**
   - [ ] Given any figure, then the report shows its method: "queries: call stack", "load time: plugin file include, not hooks", "scripts and styles: file path", "autoload: option name prefix".
   - [ ] Given a query whose stack has no plugin path (core, or a helper shared by two plugins), then it is counted under "unattributed" (core) or the first plugin path in the stack, and the label says "first plugin in the call stack".
   - [ ] Given a script from a combined or minified cache file, then it is "unattributed".
   - [ ] Given an autoloaded option whose name matches no plugin, then it is "unknown", and the unknown total is shown.
4. **F4. Compare.**
   - [ ] Given two runs of one address, when the owner picks both, then each column shows both values and the difference.
   - [ ] Given 11 runs of one address, then the oldest is dropped; given 51 addresses, then the one least recently measured is dropped.
   - [ ] Given a plugin present in only one of two runs, then it shows "not active" for the other, not 0.
5. **F5. Delete results.**
   - [ ] Given the owner presses "Delete results" for one address or all, then the stored runs are removed.
6. **F6. Early loader.** Owner presses "Install early loader".
   - [ ] Given the press, then one file is written to `mu-plugins`, and "Remove" deletes it; given the folder is not writable, then the screen says so and shows the file contents to place by hand.
   - [ ] Given no loader, then load time for plugins that load before ours reads "not measured: install the early loader" and queries made before our plugin loaded are "unattributed".
   - [ ] Given uninstall, then the file is removed if we wrote it.
7. **F7. A measurement that fails.**
   - [ ] Given no result arrives (a page cache served the page, or the request failed), then after 30 seconds the screen says so and names the likely cause, with a fix.
   - [ ] Given an expired or reused token, then the page renders as normal and nothing is recorded.
8. **F8. Zero cost when idle.**
   - [ ] Given any request without the token parameter, then it adds 0 queries and 0 bytes of output, with the plugin active vs inactive (§10).
   - [ ] Given a request with a malformed token (not 32 hex characters), then it adds 0 queries.
   - [ ] Given a request with a well-formed but wrong token, then it adds at most 1 query (the token check) and records nothing.
9. **F9. WP-CLI.**
   - [ ] Given `wp slow-plugin-finder measure <url>`, then it runs one measurement and prints the table, with `--format=json`. It needs `--user=<administrator>`; the command itself requests the address (this site's host only) with a 5-minute logged-in cookie for that user, never stored, printed or logged.
   - [ ] Given `list` and `compare <run> <run>`, then they print what the screen shows.

**v0.2 features** (they continue the numbering; F1 to F9 are unchanged. Each new column follows F3: it carries a method label and an "unattributed" row).

10. **F10. Hooks per plugin (v0.2).**
   - [ ] Given a finished run, then the report has a "hooks" column: the number of callbacks registered on all hooks at the end of the measured request, per plugin, theme, core and "unattributed". Method label: "hooks: callback's file path; registered, not run time".
   - [ ] Given a closure, a method or a function, then it is mapped by the file where it is defined; given a callback whose file cannot be found (a built-in function, a broken reference), then it is "unattributed".
   - [ ] Given a plugin that registers no callbacks, then its cell reads 0, not blank.
   - [ ] Given a run stored by v0.1 (no hook figures), then compare shows "not measured in this run" for that column, not 0.
   - Empty state: a run with no callbacks for a plugin reads 0. Error state: if the hook list cannot be read, the column reads "not measured" with the reason, and the other columns are unaffected. Permission: as F1.
11. **F11. HTTP calls per plugin (v0.2).**
   - [ ] Given a measured request in which plugins call the WordPress HTTP API, then the report has an "HTTP calls" column per plugin: count and total time, with the hosts called listed (host name only, up to 20 per plugin per run). Method label: "HTTP calls: first plugin in the call stack".
   - [ ] Given a call made by core (an update check), then it is counted under core; given a call with no plugin in its stack, "unattributed".
   - [ ] Given any call, then nothing but the host is kept: no path, query string, headers, body or response, and the call itself is not changed, delayed or blocked.
   - [ ] Given a measured request that makes no HTTP calls, then every cell reads 0 and the column says "none made during this run".
   - [ ] Given a call that fails, then it is counted with its time; the error text is not kept.
   - Error state: if the calls cannot be observed (open question 7), the column reads "not measured" with the reason. Permission: as F1.
12. **F12. PHP errors per plugin (v0.2).**
   - [ ] Given a measured request that raises notices, warnings or deprecations, then the report has an "errors" column per plugin: a count per level, attributed by the file that raised it. Method label: "errors: file path of the error". No message text is kept.
   - [ ] Given the site's own error handler or `WP_DEBUG` settings, then they behave as before: the measurement only counts, and passes every error on to the handler that was set before it.
   - [ ] Given an error in a file that maps to no plugin, theme or core, then it is "unattributed".
   - [ ] Given no errors, then the cells read 0 and the column says "no errors during this run".
   - [ ] Given a fatal error during measurement, then nothing is stored (as §12 edge cases).
   - Permission: as F1.

## 9. Design

**Components** (CORE: C1 Bootstrap, C2 Settings, C3 Admin UI kit, C4 REST base, C8 Copy diagnostics, C12 Lifecycle used, not listed again):

| # | Component | Responsibility | Depends on |
| --- | --- | --- | --- |
| 1 | `Request\TokenGuard` | read the token parameter, check its format at once, check it against the stored hash after `init` | Token\Store |
| 2 | `Token\Store` | create, expire and consume one-time tokens (hash only, 5 minutes) | WordPress transients |
| 3 | `Capture\Session` | start and stop collection for one measured request; discard if the guard fails | TokenGuard |
| 4 | `Capture\LoadTimer` | record the gap before each `plugin_loaded` | Session |
| 5 | `Capture\QueryReader` | at shutdown, read `$wpdb->queries` | Session |
| 6 | `Capture\AssetReader` | at `wp_print_footer_scripts`/styles time, read the registered and printed handles | Session |
| 7 | `Capture\AutoloadReader` | one query at shutdown: autoloaded option names and sizes | Session |
| 8 | `Attribute\PathMapper` | map a file path or `src` URL to a plugin folder, the theme or core | none |
| 9 | `Attribute\Labeler` | attach the method label and "unattributed" to each figure | PathMapper |
| 10 | `Report\RunStore` | store runs per URL with the caps | WordPress options |
| 11 | `Report\Comparer` | two runs side by side | RunStore |
| 12 | `Admin\ReportScreen` | measure form, report table, compare, delete | RunStore, Comparer (compare table in `Admin\CompareTable`; Copy diagnostics panel in `Admin\DiagnosticsPanel`) |
| 13 | `Loader\MuInstaller` | write or remove the early-loader file | none |
| 14 | `Cli\Command` | `wp slow-plugin-finder` | RunStore, Session, Cli\Rows, Cli\Measurer |
| 15 | `Cli\Rows` | the rows and labels `list` and `compare` print | RunStore (its data), Labeler |
| 16 | `Cli\Measurer` | the request behind `measure`: picks the administrator, requests the address, waits for the run | RunStore, Token\Store |
| 17 | `Capture\HookReader` (**v0.2**) | at shutdown on a measured request, read the registered callbacks and find each one's defining file | Session, PathMapper |
| 18 | `Capture\HttpReader` (**v0.2**) | on a measured request only, observe HTTP API calls (count, time, host, caller from the stack) without changing them | Session, PathMapper |
| 19 | `Capture\ErrorReader` (**v0.2**) | on a measured request only, count PHP errors per level and file, then pass each to the previous handler | Session, PathMapper |

v0.2 adds no other component: the three new readers feed `Attribute\Labeler`, `Report\RunStore`, `Report\Comparer`, `Admin\ReportScreen` and `Cli\Rows`, which gain a column each (the stored run carries a version so older runs read "not measured in this run").

**How a measurement works.** The screen asks the server for a token (stored as a hash in a transient, tied to the user, valid 5 minutes, used once). The browser loads the address with `?perfslow_run=<token>`. On every request the only work is one check of `$_GET` for that name and a 32-hex-character pattern; no database access. If it matches, collection starts (timers and a flag that turns on query saving) and, after `init`, the token is checked and the user's capability confirmed; if either fails, collection stops and nothing is stored. At shutdown the run is stored without the token or any query string. The measured page is a normal page view: its output is not changed.

**Decision: how to run before other plugins load.** Chosen: an **early loader**, a small file in `mu-plugins` written only when the owner presses a button (F6), the same way a caching plugin writes its drop-in. It loads before every normal plugin, so every `plugin_loaded` gap and every early query can be seen. Not chosen: reordering `active_plugins`. It writes an option that WordPress and other plugins also rewrite, so another plugin's activation or an update could undo it, and a wrong write could change which plugins load. Without the loader the plugin still works for plugins that load after it, and the report says what it could not see (F6). Whether the directory accepts a `mu-plugins` file is open question 1.

**Estimates, in plain words.** Load time is the gap before each `plugin_loaded`, which is the time WordPress spent including that plugin's main file (not the hooks it runs later). Query time is from `$wpdb->queries`; a query is blamed on the first plugin path in its call stack. Scripts and styles are blamed by `src` path. Autoloaded options are grouped by name prefix and by the plugin's own option names where registered. Each is labelled (F3).

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Measurement tokens (hash, user, expiry) | transient, 5 minutes | none | yes |
| Runs: per URL (path only), time, per-plugin figures, method labels, WordPress and plugin versions | one option per URL, autoload **off**; at most 10 runs and 50 URLs | none | yes, unless "keep data" |
| Early-loader file | `mu-plugins/performant-slow-plugin-finder-loader.php` | not written | yes, if we wrote it |

No custom table: at most 50 small options (§12 tests the cap).

- **Hooks:** `plugin_loaded`, `init`, `shutdown`, `wp_print_footer_scripts`; filters `perfslow_max_runs`, `perfslow_max_urls`.
- **REST:** `POST /performant-slow-plugin-finder/v1/measure` (creates the token, returns the address to load), `GET /runs`, `DELETE /runs`, `GET /diagnostics` (the Copy diagnostics text, fetched on click); capability `manage_options`, nonce, schema-validated.
- **Admin UI:** one submenu under Tools; native list table; empty, loading and error states; each flagged plugin shows a cause and a fix with a link to the matching guide on performantweb.com.

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Request/TokenGuard`, `src/Token/Store` | F1, F7, F8 | administrator, visitor (negative tests) |
| `src/Capture/*` | F1, F2, F3 | administrator |
| `src/Attribute/*` | F2, F3 | administrator |
| `src/Report/RunStore` | F2, F4, F5 | administrator |
| `src/Report/Comparer` | F4 | administrator |
| `src/Admin/ReportScreen` | F1, F2, F4, F5, F7 | administrator, editor (refused) |
| `src/Loader/MuInstaller` | F6 | administrator |
| `src/Cli/Command` | F9 | WP-CLI |
| `src/Cli/Rows` | F9 | WP-CLI |
| `src/Cli/Measurer` | F9 | WP-CLI, administrator |
| `src/Capture/HookReader` (**v0.2**) | F10 | administrator |
| `src/Capture/HttpReader` (**v0.2**) | F11 | administrator |
| `src/Capture/ErrorReader` (**v0.2**) | F12 | administrator |

**v0.2 data and hooks.** Stored in the same per-URL run option (no new option, same caps of 10 runs and 50 URLs): per plugin a hook count, an HTTP call count, total time and up to 20 host names, and error counts per level. No message, URL path, query string, header or body. The `http_api_debug` and `pre_http_request` hooks and the error handler are added only after the token check passes, on the measured request, so F8 holds. REST `GET /runs` returns the new fields.

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page, no token (active vs inactive; with and without the early loader) | +0 queries, 0 bytes of our output (PR gate); time recorded, judged nightly | QUALITY.md §5 |
| The request where the product does its job: a measured request | the measurement itself is the work; adds at most 2 queries (token check, autoload read) beyond the page's own, which are listed in the report and left out of the counts; the report states that measuring slows the page | a test on that request |
| Our admin screen | at most 8 queries on a fixture of 50 URLs and 10 runs each | query count in a test |
| Background work | none; no cron events | leftover scan |
| **v0.2** Front-end page, no token (F10 to F12) | unchanged: +0 queries, 0 bytes; the three readers attach no hook and no error handler until the token check passes | the same `frontend-zero` test, run after the readers exist |
| **v0.2** A measured request with the three readers | still at most 2 queries beyond the page's own; the readers add no queries; their time is left out of the figures where it can be separated and the report says measuring slows the page | a test on that request |
| **v0.2** Our admin screen with three more columns | still at most 8 queries on the 50-URL, 10-run fixture; stored runs grow by at most the 20-host cap per plugin | query count and option size in a test |

## 11. Compatibility

- Versions: `research/PRODUCTION_PROFILE.md` floors and matrix.
- Runs alongside: Query Monitor (both may be active; the report notes it), object caches, and page caches (a measured request carries a query string, which most page caches bypass; not yet verified for each, open question 3).
- Multisite: a super admin measures a site from that site's screen; per-site results; network-wide runs are not in v0.1.
- Block editor, shortcodes, widgets: none used.
- WooCommerce: no dependency; HPOS and block checkout declared compatible (no order data touched).

## 12. Tests that prove it

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, F8 | PHPUnit with query counter and `frontend-zero` | 0 added queries and 0 bytes on a request with no token and on one with a malformed token |
| F8 | PHPUnit, `TokenGuardTest` | wrong token: at most 1 query, nothing stored |
| §6.8, F7 | PHPUnit, `TokenStoreTest` | a token works once, fails after 5 minutes, fails for a different user |
| §6.3 | PHPUnit, `RunStoreTest` and a store dump | stored data holds no query string, token, cookie or IP |
| P3, F3 | PHPUnit, `LabelerTest` | combined cache file → unattributed; core query → core; shared helper → first plugin in stack, labelled |
| F2 | PHPUnit, `PathMapperTest` | plugin folder, mu-plugin, theme and core paths map correctly, including a symlinked plugin folder |
| F2 | PHPUnit, `QueryReaderTest` with a fixture plugin that runs 7 known queries | 7 queries counted for that plugin |
| P4, F4 | PHPUnit, `ComparerTest` and `RunStoreTest` | caps of 10 and 50 hold; a plugin in one run shows "not active" in the other |
| F1, F2, F7 | Playwright, `measure.spec` (main flow only before release, row 111) | Measure shows a report; a cached page shows the failure message |
| F6 | PHPUnit, `MuInstallerTest` | file written and removed; unwritable folder handled |
| F5 | PHPUnit | delete removes the options |
| F9 | PHPUnit via WP-CLI | output matches the screen |
| §14 | upgrade and leftover scan | nothing remains after uninstall |
| **v0.2** F10 | PHPUnit, `HookReaderTest` with a fixture plugin that registers 5 known callbacks (function, closure, static and object method, one unresolvable) | 4 counted for the plugin, 1 "unattributed" |
| **v0.2** F11 | PHPUnit, `HttpReaderTest` with a fixture plugin making 3 calls through a stubbed transport | 3 calls, hosts only; stored run holds no path, query string, header or body; the call's result is unchanged |
| **v0.2** F12 | PHPUnit, `ErrorReaderTest` | a warning and a deprecation from a fixture plugin are counted by level; a previously set handler still receives both; no message stored |
| **v0.2** F8, §6.1 | PHPUnit, `frontend-zero` rerun | no token: no handler, hook or query added by the three readers |
| **v0.2** F4, F10 to F12 | PHPUnit, `ComparerTest` and `RunStoreTest` | a v0.1 run against a v0.2 run shows "not measured in this run"; caps still hold |
| **v0.2** F9, F10 to F12 | PHPUnit via WP-CLI | `list`, `compare` and `measure --format=json` print the three columns as the screen does |
| **v0.2** F10 to F12 | Playwright, `measure.spec` extended (main flow only) | the report shows the three columns for a fixture page |

Edge cases: a plugin in a symlinked folder; a plugin loaded by a must-use file; the same plugin in two folders; a plugin that deactivates itself; 100+ active plugins; a host with `SAVEQUERIES` already defined as false (open question 2); a measured page that redirects; a page that fatals during measurement (nothing stored); a user logs out mid-run; multisite; no object cache and a persistent one.

## 13. Privacy, security and outside connections

- **External requests: none.** The measured request is the administrator's own browser loading a page of the same site. Readme "External services": none.
- **Personal data:** none by design. Stored: path (no query string), times, counts, plugin folder names and versions, option names and sizes. Not stored: cookies, bodies, headers, IPs, user names, option values. No exporter or eraser is needed; the privacy-policy text says so.
- **Security:** `manage_options` on every screen, route and CLI-equivalent action; nonce on every route; the token is random, stored hashed, single use, tied to the user; all addresses are checked to be on this site; output escaped. Option names can look like secrets, so the autoload report shows names and sizes only, never values.

## 14. Install, upgrade, deactivate, uninstall

- **Install:** creates nothing but its screen; the loader is not written until the owner asks.
- **Upgrade:** versioned, idempotent migrations, tested from every released version.
- **Deactivate:** stops everything at once; tokens expire; results are kept; the loader file stays but does nothing when the plugin is inactive.
- **Uninstall:** removes results, tokens and the loader file we wrote, unless "keep data" is ticked.

## 15. Open questions

1. Does a `mu-plugins` file written at the owner's request pass the WordPress.org plugin review? Query Monitor and Health Check also write under `wp-content`; check against the current guidelines. If not, ship without the loader and keep the "not measured" label. Developer, before submission.
2. Can query saving be switched on late enough? `SAVEQUERIES` is read when each query runs, so defining it in a measured request should work; if the site defines it as false, read what we can and say so. Test on a fixture. Developer.
3. Which page caches bypass a request with a query string? Test with the cache plugins in the matrix; say which in the readme. Developer.
4. How well does the `plugin_loaded` gap track real cost with an opcode cache on and off? Measure on the test sites and write the result in the readme. Developer.
5. Read Query Monitor's free panels in full and fix the parity table. Developer, before the first issue.
6. **v0.2.** Is the callback's defining file a fair blame for a hook count? A plugin may register many callbacks cheaply and a core hook may be heavy. The label says "registered, not run time"; check that users do not read it as cost. Developer, after release.
7. **v0.2.** Does `http_api_debug` fire for every call, including ones short-circuited by `pre_http_request` and ones that fail before sending? Test on a fixture and say in the label what is missed. Developer. *Settled in #92:* the reader counts a call at `http_api_debug` (sent, success or `WP_Error`) or, when another `pre_http_request` filter answered it, at that filter's end; a call blocked by `WP_HTTP_BLOCK_EXTERNAL` fires neither and is not counted.
8. **v0.2.** Can an error handler be chained without changing what the site's logger or `WP_DEBUG` display does, including `@`-suppressed errors? Test on a fixture. Developer.

## 16. Sources

All read 2026-12-24. Details in factory `research/performant-plugin-cost-report.md`.
- WordPress.org plugin pages and `api.wordpress.org` data for the plugins in §4.
- Reviews: https://wordpress.org/support/plugin/query-monitor/reviews/?filter=1 and https://wordpress.org/support/plugin/code-profiler/reviews/?filter=1
- Core action `plugin_loaded`, the `SAVEQUERIES` constant, `$wpdb->queries`: developer.wordpress.org (recalled, not re-read; open questions 2 and 4).
