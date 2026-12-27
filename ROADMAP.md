# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order (v0.1):** Milestone 1: `Lifecycle` and the lab (§12). Then the components of §9 in their listed order, each with the tests for the features it serves (§8): the logic before the screen that shows it. The admin screen, REST and WP-CLI follow the components they call. Copy diagnostics, the privacy tools, uninstall and the multisite suite come last. Anything in §6 Must never is tested in the same PR as the component it constrains.

**Then: v0.2** (SPEC §7 "Scope of v0.2", the **v0.2** parity rows in §4, features F10 to F12). v0.2 issues do not wait for a v0.1 release. They do depend on the v0.1 components they extend (`Capture\Session`, `Attribute\PathMapper`, `Attribute\Labeler`, `Report\RunStore`, `Report\Comparer`, `Admin\ReportScreen`, `Cli\Rows`), so each waits for that component to exist.

**Build order (v0.2):**
1. `Capture\HookReader` and F10, with `HookReaderTest`: the simplest reader (no new hook on the page, read at shutdown).
2. `Capture\HttpReader` and F11, with `HttpReaderTest`: the privacy test (host only) goes in the same PR.
3. `Capture\ErrorReader` and F12, with `ErrorReaderTest` (open question 8 settled on a fixture first).
4. The three columns in `Report\RunStore` (run version), `Report\Comparer`, `Admin\ReportScreen`, REST `GET /runs` and `Cli\Rows`, with the "not measured in this run" case for v0.1 runs.
5. The `frontend-zero` rerun and the §10 v0.2 budget lines, then the extended `measure.spec`.

**Next:** feedback from the first users, then the items under "Still not doing in v0.2" in SPEC §7 that users ask for, then the Pro candidates (in the Pro repo, once v0.1 ships).
