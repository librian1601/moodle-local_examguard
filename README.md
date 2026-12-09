# ExamGuard (`local_examguard`)

**Version:** 1.4.0 | **Compatibility:** Moodle 4.4 – 4.5 | **License:** GNU GPL v3.0 or later

ExamGuard is a server-enforced anti-cheating, rotating re-entry token, and proctoring monitor for Moodle quiz attempts. It activates strictly for quizzes where ExamGuard is enabled, and ships as plain PHP, CSS, and vanilla ES5 JavaScript — no Node/Grunt build step is required.

---

## Key Features

### 1. Focus, Tab-Switch & Browser AI Detection
- **Instant Tab-Switch & Minimize Detection:** Authoritatively catches tab switches and window minimization (even fast switches `< 120ms`) and locks the page immediately.
- **Browser AI Side-Panel Watchdog (e.g. Chrome "Ask Gemini"):** A 200ms `document.hasFocus()` watchdog detects focus leaving the quiz document to browser chrome/side panels while ignoring legitimate internal focus inside Essay editors (TinyMCE / Atto).
- **DOM Question Swapping:** Replaces `.qtext` content with a localized security placeholder the instant focus or visibility is lost, preventing AI sidebars from scraping question text, and restores it automatically once focus returns and the page is unlocked.
- **Navigation-Safe Pagination:** Narrowed Moodle quiz navigation selectors and short-lived cross-page markers ensure normal `Multiple Choice ↔ Essay` pagination produces zero false positives.

### 2. Server-Enforced Penalty Engine (Anti-Snowball)
- **Authoritative Server Deadlines:** All penalty deadlines are calculated and stored server-side (`local_examguard_penalty`). Refreshing the page, clearing browser storage, or changing the device clock cannot bypass an active lock.
- **Anti-Flash Head Lock (`headlock`):** Hides quiz content before first paint when a locked attempt page is reloaded, backed by a 10-second failsafe.
- **Lock-Pause Rule & Edge-Triggered Watchdog:** Normal `windowblur` / `tabswitch` events are ignored while the screen is already locked, preventing idle or background windows from snowballing penalties indefinitely.
- **Hard Cap (`maxpenaltyseconds`):** Caps the maximum active white-screen countdown (default `600s`) even under repeated DevTools overlay tampering (`overlayremoved`).
- **Synced Quiz Timer Freeze:** For timed quizzes, shifts `quiz_attempts.timestart` by the actual added penalty duration (capped by `freezetimermax`) so students do not lose exam time while locked, and automatically resumes the Moodle countdown upon unlock.

### 3. Single-Tab Guard
- Prevents a student from keeping the same quiz attempt open across multiple browser tabs simultaneously using `BroadcastChannel` + `localStorage` lease coordination.
- Secondary tabs enter a non-penalty duplicate mode (questions hidden, zero violation spam) with a **"Continue in This Tab"** takeover button that cleanly transfers ownership and demotes the previous tab.
- Normal in-tab pagination releases the lease on `beforeunload`/`pagehide` so page transitions never trigger false duplicate warnings.

### 4. Content Protection, AI Traps & Watermark
- **Hidden AI Prompt Traps & ZWSP Obfuscation:** Injects hidden adversarial instructions (`clip-path: inset(50%)`) and optional zero-width spaces into question text (automatically skipping math markup, drag-and-drop placeholders, code blocks, and form inputs).
- **Clipboard, Print & DevTools Deterrence:** Blocks copy, cut, paste, drag, right-click, text selection, printing, and common clipboard/DevTools shortcuts.
- **Per-Quiz Traceable Watermark:** Optional diagonal overlay displaying the student's full name, username, IP address, and live server timestamp.

### 5. Independent Per-Quiz Language
- Configure student-facing warnings, lock overlays, countdown labels, DOM swap placeholders, and duplicate-tab prompts independently per quiz: **Bahasa Indonesia (`id`)**, **English (`en`)**, or **Follow Moodle language (`auto`)** — works even when the Indonesian language pack is not installed in `moodledata/lang/`.

### 6. Rotating Re-entry Token & Server-Side Escape Guard
- **Deterministic Rotating Tokens (Zero Cron):** Generates a 6-character safe-alphabet Re-entry Token per quiz using HMAC-SHA256 (`tokeninterval`, default `300s` / 5 minutes, minimum `60s`) with a 20-second boundary grace window, ensuring identical codes across load-balanced nodes and instant manual invalidation on rotation.
- **Server-Side Escape Guard & Logout Lock:** Detects when a student leaves an active exam page via browser Back, URL bar, breadcrumb, tab close/reopen, or mid-exam logout (`user_loggedout` observer) while ignoring non-document/AJAX/prefetch requests, locking the attempt behind `/local/examguard/token.php` (`attemptleave`).
- **Student Token Gate (`token.php`):** Enforces session-scoped brute-force rate limiting (5 failed tries per 60s → 30s cooldown), displays a live server-anchored away-duration warning (`#examguard-away-timer` in `MM:SS`), and automatically resumes the exam if an invigilator resets the lock.

### 7. Proctor Dashboard, Live Token Monitor & Excel Export
- **Direct Quiz Tab:** Automatically adds an **ExamGuard** tab in Moodle 4.5 quiz secondary navigation (`Quiz | Settings | Questions | Results | Question bank | ExamGuard`) whenever ExamGuard is enabled on the quiz or historical logs exist (hidden from students).
- **Centralized Live Token Monitor (`/local/examguard/tokens.php`):** Lets authorised proctors monitor and rotate active tokens across multiple concurrent quizzes from one responsive screen (1–3 columns), featuring multi-course checkbox filtering (`?courseids=1,2,3` + per-user/site `localStorage` persistence), instant client-side quiz search, ongoing-window filter, live locked/in-progress counters, and a high-contrast **Projector / Fullscreen Mode**.
- **Active Locks Panel & Leave/Token Duration:** Displays a live count badge, real-time penalty countdowns, server-timestamp leave/token-lock duration (`attemptleave` → `tokenunlock` / proctor reset or active live timer), fast search, and one-click **Reset Penalty** (individual or bulk) with full `manualreset` audit trails.
- **Bulk Excel Grade & Violation Exporter (`/local/examguard/export_grades.php`):** Exports `.xlsx` workbooks combining quiz grades, ExamGuard violation counts, optional frozen seconds, and optional per-quiz/total leave & token-lock durations (`write_number` for participants, `'-'` for non-participants), supporting adjacent/grouped layouts, Moodle groups, and class (`lastname`) filters without N+1 queries.

---

## Requirements

- Moodle **4.4** or **4.5** (`$plugin->requires = 2024042200`)
- Standard Moodle `mod_quiz` module

---

## Installation & Upgrade

1. Upload the release ZIP via **Site administration > Plugins > Install plugins**, or copy the `examguard/` directory to `<moodle>/local/examguard/`.
2. Run the database upgrade via **Site administration > Notifications** or CLI:
   ```bash
   php admin/cli/upgrade.php --non-interactive
   ```
3. Purge Moodle caches so `styles.css`, hooks, and language strings are registered:
   ```bash
   php admin/cli/purge_caches.php
   ```
4. Review global defaults at **Site administration > Plugins > Local plugins > ExamGuard**.
5. Enable protection per quiz under **Quiz > Settings > ExamGuard Security**.

---

## Configuration

### Global Settings (`Site administration > Plugins > Local plugins > ExamGuard`)

| Setting | Default | Description |
|---|---|---|
| `enabled` | On (`1`) | Master switch for the entire site. |
| `defaultlang` | `id` | Default student UI language (`id`, `en`, or `auto`). |
| `applytoteachers` | Off (`0`) | Also monitor teacher preview attempts. |
| `penaltyseconds` | `120` | Default lock duration (seconds) per violation. |
| `maxpenaltyseconds` | `600` | Default hard cap (seconds) on active lock countdown. |
| `dedupewindow` | `3` | Minimum seconds between duplicate events. |
| `freezetimer` | On (`1`) | Pause/extend timed quiz countdown during penalties. |
| `freezetimermax` | `600` | Default max cumulative frozen seconds per attempt (`0` = unlimited). |
| `headlock` | On (`1`) | Hide quiz content before JS loads when reloading a locked attempt. |
| `tokenenabled` | On (`1`) | Default toggle requiring a rotating Re-entry Token when leaving an active exam page. |
| `tokeninterval` | `300` | Default Re-entry Token rotation interval in seconds (minimum `60`). |
| `lateentryenabled` | Off (`0`) | Default toggle enforcing a late-entry cutoff after quiz open time. |
| `lateentryminutes` | `10` | Default allowed entry window in minutes after quiz open time (minimum `1`). |
| `trapenabled` / `traptext` | On | Inject hidden adversarial AI prompt traps inside `.qtext`. |
| `zwspenabled` | On (`1`) | Obfuscate question text with zero-width spaces. |
| `blockcopy` | On (`1`) | Block copy, cut, paste, drag, selection, and right-click. |
| `blockdevtools` | Off (`0`) | Deter F12 and DevTools keyboard shortcuts. |
| `watermarkenabled` / `watermarkopacity` | On / `0.12` | Default watermark toggle and opacity (`0.02`–`0.60`). |
| `retentiondays` | `90` | Days before old logs/states are purged by the daily scheduled task. |
| `reportperpage` | `50` | Number of rows per page in the violation history table. |

### Per-Quiz Settings (`Quiz > Settings > ExamGuard Security`)

| Field | Default | Description |
|---|---|---|
| `examguard_enabled` | No (`0`) | Enables ExamGuard for this specific quiz. |
| `examguard_penaltyseconds` | `120` | Lock duration (seconds) per violation in this quiz. |
| `examguard_maxpenaltyseconds` | Global (`600`) | Hard cap (seconds) on active penalty countdown (`>= penaltyseconds`). |
| `examguard_freezetimermax` | `600` | Max frozen seconds per attempt (`0` = unlimited). |
| `examguard_watermark` | Global (`1`) | Show or hide the traceable watermark for this quiz. |
| `examguard_lang` | Global (`id`) | Display language for student alerts/overlays (`id`, `en`, `auto`). |
| `examguard_tokenenabled` | Global (`1`) | Require rotating Re-entry Token when leaving the exam page in this quiz. |
| `examguard_tokeninterval` | Global (`300`) | Re-entry Token rotation interval in seconds (`>= 60`) for this quiz. |
| `examguard_lateentryenabled` | Global (`0`) | Enable Late Entry Guard to block students entering past the allowed window after quiz open time. |
| `examguard_lateentryminutes` | Global (`10`) | Maximum minutes after quiz open time (`>= 1`) a student may enter without proctor approval. |

---

## Proctor Dashboard & Capabilities

Proctors and administrators can open the dashboard and tools from multiple scopes:
- **Quiz level:** **ExamGuard** tab inside the quiz's secondary navigation (`/local/examguard/index.php?cmid=<id>`).
- **Course level:** Course administration > **ExamGuard violation report** (`/local/examguard/index.php?courseid=<id>`), **Live Token Monitor** (`/local/examguard/tokens.php?courseid=<id>`), and **ExamGuard grade & violation export** (`/local/examguard/export_grades.php?courseid=<id>`).
- **Site / Multi-course level:** Site administration > Plugins > Local plugins > **ExamGuard violation report** (`/local/examguard/index.php`) and **Live Token Monitor** (`/local/examguard/tokens.php`, with optional `?courseids=1,2,3`).

| Capability | Context | Default Roles | Purpose |
|---|---|---|---|
| `local/examguard:viewreport` | Course | Teacher, Editing teacher, Manager | View quiz/course violation reports and active locks. |
| `local/examguard:manage` | Course | Editing teacher, Manager | Reset/unlock active penalties (individual and bulk). |
| `local/examguard:viewall` | System | Manager | View site-wide violation reports across all courses. |

---

## Architecture

1. **`db/hooks.php`, `classes/hook_listener.php` & `classes/observer.php`** — Registers Moodle 4.4+ hooks (`before_http_headers` for server-side Escape Guard and quiz secondary navigation tab promotion; `before_standard_head_html_generation` and `before_footer_html_generation` for `headlock` CSS, Exam UI lockdown, localized JSON config, and `js/guard.js`) plus `user_loggedout` and `course_module_deleted` observers. Legacy callbacks in `lib.php` remain for compatibility.
2. **`js/guard.js`** — Self-contained vanilla ES5 client monitor managing focus/visibility detection, DocumentFragment DOM Question Swapping, Single-Tab Guard, anti-tamper overlay enforcement, 6-second heartbeat sync, and watermark rendering.
3. **`ajax.php` & `classes/ajax_handler.php`** — `READ_ONLY_SESSION` authenticated JSON endpoint validating `POST`, `sesskey`, attempt ownership, and capabilities for student actions (`violation`, `heartbeat`, `status`, `pageload`, `devtools`) and proctor token endpoints (`proctortoken`, `proctortokens`, `rotatetoken`).
4. **`classes/penalty_manager.php`** — Transactional server-side engine enforcing distributed locks, Lock-Pause, `maxpenaltyseconds` hard cap, freeze-timer shifts (`quiz_attempts.timestart`), HMAC-SHA256 rotating Re-entry Tokens, multi-quiz token monitoring with per-quiz capability checks, zero-N+1 leave/token-lock duration calculators, and audit-preserving resets (`manualreset`).
5. **`token.php`** — Student Re-entry Token gate with brute-force rate limiting, server-anchored live away-duration alert (`#examguard-away-timer`), and automatic unlock polling.
6. **`tokens.php`** — Centralized multi-quiz Live Token Monitor with searchable multi-course selection popover, `localStorage` persistence, instant AJAX token rotation, and Projector / Fullscreen mode.
7. **`classes/lang_helper.php`** — Direct string loader enabling per-quiz `id`/`en`/`auto` switching without requiring Moodle language packs.
8. **`index.php` & `classes/table/logs_table.php`** — Multi-scope proctor dashboard with live Re-entry Token card, Active Locks panel, leave/token-lock duration column, and downloadable history table.
9. **`export_grades.php` & `classes/grade_exporter.php`** — Bulk `.xlsx` exporter combining quiz grades, violation totals, frozen seconds, and leave/token-lock durations without N+1 queries.
10. **`classes/task/cleanup_logs.php`** — Daily scheduled task removing expired logs, stale penalty states, and `user_preferences` mirrors.

---

## Testing Checklist

1. **Tab Switch & Ask Gemini:** Switch tabs or click Chrome's AI side panel during an attempt — question text swaps out immediately, white lock overlay appears, and countdown begins.
2. **Reload Persistence:** Reload the page while locked — `headlock` hides questions before paint and the countdown resumes from server time.
3. **DevTools Tamper & Hard Cap:** Remove `#examguard-penalty-overlay` via DevTools — overlay returns immediately, `overlayremoved` is logged, and the countdown never exceeds `maxpenaltyseconds`.
4. **Anti-Snowball (Idle):** Leave the browser unfocused while locked — no additional violations or lock extensions accumulate.
5. **Single-Tab Guard:** Open the same attempt in a second tab — Tab B shows the duplicate-tab screen with hidden questions and sends 0 violations; clicking **Continue in This Tab** transfers ownership and demotes Tab A.
6. **Normal Pagination:** Navigate `Multiple Choice ↔ Essay` within one tab — 0 violations and no duplicate-tab prompt.
7. **Proctor Reset Penalty:** Click **Reset Penalty** in the quiz's **ExamGuard** tab — student unlocks automatically within ~6 seconds, questions and timer resume, and `violationcount` remains intact with a `manualreset` audit row.
8. **Scheduled Cleanup:** Run manually via CLI:
   ```bash
   php admin/cli/scheduled_task.php --execute='\local_examguard\task\cleanup_logs'
   ```

---

## Known Limitations

- Operating-system screenshots and external cameras cannot be blocked by a browser; the diagonal watermark makes leaks traceable and disrupts OCR.
- Browser AI assistants may choose to ignore hidden adversarial prompts; prompt traps act as an additional deterrent alongside DOM Question Swapping and focus detection.
- With JavaScript disabled, client-side monitoring is inactive, though any already-recorded penalties remain enforced server-side.
- The official Moodle mobile app does not execute web page JavaScript plugins.
- Timer freezing shifts `quiz_attempts.timestart` forward on the server; every shift is recorded in `local_examguard_logs.extra` and accumulated in `local_examguard_penalty.frozenseconds` for auditing.

---

## Changelog

### v1.4.0 (Build: 20261210)
- **Dynamic Per-Quiz Late Entry Guard (`lib.php`, `settings.php`, `db/install.xml`, `db/upgrade.php`, `backup/moodle2/`):** Added optional per-quiz toggle (`examguard_lateentryenabled`, default Off) and customizable entry window (`examguard_lateentryminutes`, default 10 minutes, min 1) with global defaults, Moodle 2 backup/restore support, and Privacy API coverage (`local_examguard_lateentry`).
- **Server-Side Anti-Bypass Enforcement (`classes/penalty_manager.php`, `classes/hook_listener.php`, `classes/observer.php`):** Enforces late-entry cutoff on `/mod/quiz/view.php`, `/mod/quiz/attempt.php`, `/mod/quiz/summary.php`, and `\mod_quiz\event\attempt_started` (blocking stale-tab or direct `startattempt.php` bypasses before any question HTML renders), while automatically honouring Moodle **User/Group Overrides** (`quiz_update_effective_access`), existing on-time/finished attempts (with `frozenseconds` compensation), closed quizzes, and teachers/proctors.
- **Student Gate & Proctor Attendance Unlock (`lateentry.php`, `index.php`, `classes/ajax_handler.php`, `classes/table/logs_table.php`):** Displays a clear warning alert instructing late students to report to the invigilator to match the attendance list, adds a **"Terlambat Masuk Ujian (Menunggu Verifikasi Pengawas)"** panel with 1-click **Buka Akses** (`approvelateentry`) on `index.php` plus `lateentry`/`lateentryallow` audit badges, and polls `action=lateentrystatus` every 5 seconds (strict vanilla ES5) to redirect students into the exam automatically once unlocked.

### v1.3.6 (Build: 20261204)
- **Excel Export Exam Start & Finish Columns (`export_grades.php` & `classes/grade_exporter.php`):** Added per-quiz **Start** and **Finish** timestamp columns (`YYYY-MM-DD HH:MM:SS`, sortable chronologically in Excel) to help teachers spot staggered entry and fast-finish patterns without extra SQL queries; automatically compensates `quiz_attempts.timestart` by subtracting ExamGuard's `frozenseconds` shift to preserve true exam start times, shows localized `In progress` / `Sedang mengerjakan` for active attempts, and writes `'-'` for non-participants.

### v1.3.5 (Build: 20261204)
- **Live Student Away-Duration Timer (`token.php`):** Added `penalty_manager::get_active_token_lock_since()` resolving lock start time with deterministic priority (`MAX(timecreated)` of `attemptleave` logs → `local_examguard_penalty.tokenlocktime` → `time()` fallback).
- **Student Token Gate Warning Banner:** Added a responsive localized warning banner (`tokengate_away_warning` in EN & ID) showing `<span id="examguard-away-timer">MM:SS</span>` updated every 1 second via vanilla ES5 using server-time offset without extra server requests or leaking sensitive internal data.

### v1.3.4 (Build: 20261204)
- **Server-Side Leave & Token-Lock Duration Engine (`classes/penalty_manager.php`):** Added bulk zero-N+1 duration helpers (`get_token_lock_durations_for_attempts()`, `get_attempt_token_lock_duration()`, `get_token_lock_durations_by_user_quiz()`, `format_duration_seconds()`) pairing chronological `attemptleave` → `tokenunlock` (and token-clearing `manualreset`) timestamps, or calculating elapsed time up to `time()` when still `tokenlocked = 1` (with safe fallback from empty `tokenlocktime` to `attemptleave.timecreated` and clamping to `>= 0`).
- **Recap Dashboard Duration Column (`index.php` & `classes/table/logs_table.php`):** Added the **Leave / Token duration** column (`120 dtk (02:00)` / `0 dtk`) with server-timestamp estimation tooltips, a live elapsed counter in the Active Locks panel, and zero-N+1 page preloading via `logs_table::query_db()`.
- **Excel Export Duration Columns (`export_grades.php` & `classes/grade_exporter.php`):** Added checkboxes for per-quiz and cross-quiz total leave/token-lock duration (seconds) across both `adjacent` and `grouped` layouts, outputting numeric seconds (`write_number`) for participants and `'-'` for non-participants with 100% EN/ID language parity.

### v1.3.3 (Build: 20261204)
- **Multi-Course Filter in Live Token Monitor (`tokens.php`):** Replaced the single-course dropdown with a searchable **"Filter Courses" / "Pilih Mata Pelajaran"** checkbox popover featuring **Select All**, **Clear All**, **Apply**, and **Reset Filter** actions, live selected-course count indicators, and a dedicated empty state with quick recovery buttons when 0 courses are selected.
- **Persistence & URL Support:** Persisted course selections in `localStorage` under a site- and user-isolated key and added `?courseids=1,2,3` URL query support.
- **Backend Multi-Course Filtering (`penalty_manager.php` & `ajax_handler.php`):** Extended `get_monitored_quizzes_with_tokens()` and AJAX action `proctortokens` to accept validated `courseids` arrays/CSV alongside single `courseid` while preserving strict per-quiz capability isolation.

### v1.3.2 (Build: 20261204)
- **Centralized Live Token Monitor (`/local/examguard/tokens.php`):** Added a unified proctor screen to monitor and rotate rotating Re-entry Tokens across multiple concurrent exams without opening multiple tabs, featuring a responsive 1–3 column card grid, course filter, instant client-side quiz search, ongoing exam window toggle, live locked/active attempt badges, visual progress bars, server-offset countdowns, 25-second anti-overlap batch sync, and high-contrast **Projector / Fullscreen Mode**.
- **Batch & Instant Rotation Backend (`penalty_manager.php` & `ajax_handler.php`):** Added `get_monitored_quizzes_with_tokens()`, `user_can_access_token_monitor()`, and authenticated AJAX actions `proctortokens` and `rotatetoken` enforcing strict per-quiz `viewreport`/`manage` permissions (HTTP 403 for students and non-`manage` users).
- **Navigation Integration (`index.php` & `lib.php`):** Added a **Monitor All Active Tokens** header button on the ExamGuard report page and a **Live Token Monitor** link in Course Administration navigation.

### v1.3.1 (Build: 20261204)
- **5-Minute Rotating Re-entry Token System:** Added deterministic HMAC-SHA256 6-character safe-alphabet tokens (`tokenenabled`, `tokeninterval`, `tokensecret`, `tokenlocked`, `tokenlocktime`, 20-second boundary grace window, cluster-safe secret locks) with the student token gate (`/local/examguard/token.php`, brute-force rate limiting, 5-second auto-unlock polling) and proctor live token card with instant manual rotation on `index.php` and `ajax_handler.php` (`proctortoken`).
- **Server-Side Escape Guard & Logout Lock:** Added `before_http_headers` escape detection with non-document/AJAX/prefetch request filtering (`Sec-Fetch-*`, `Sec-Purpose`, static assets) plus `user_loggedout` observer locking so students leaving an active exam page or logging out mid-exam are locked immediately (`attemptleave`) without snowballing.
- **Exam UI Lockdown & Quiz Navigation Hardening:** Locked down distracting Moodle chrome during active attempts, hardened quiz navigation detection in `js/guard.js`, and updated Moodle 2 backup/restore and Privacy API metadata for token fields.

### v1.2.3 (Build: 20261202)
- **Per-Course Excel Grade & Violation Exporter (`export_grades.php` & `classes/grade_exporter.php`):** Added bulk zero-N+1 `.xlsx` export combining Moodle quiz grades with ExamGuard violation counts and optional frozen timer seconds, supporting `adjacent` and `grouped` column layouts, Moodle course groups (`SEPARATEGROUPS` aware), optional class (`lastname`) partial filter, Excel formula-injection sanitization, and dual capability checks (`local/examguard:viewreport`/`manage` + `moodle/grade:viewall`).
- **Report Table Sorting Hardening (`classes/table/logs_table.php`):** Added explicit `get_sql_sort()` table-qualified column mapping to prevent cross-DB SQL ambiguity across MySQL, MariaDB, and PostgreSQL.

### v1.2.2 (Build: 20261202)
- **Multi-Node Load Balancer & Concurrency Hardening:** Added `READ_ONLY_SESSION` + early `\core\session\manager::write_close()` in `ajax.php`/`ajax_handler.php` so ExamGuard requests never block `processattempt.php` or quiz autosave; wrapped `record_violation()` and `reset_attempt_penalty()` in Moodle distributed per-attempt locks (`\core\lock\lock_config`) with proper delegated transaction rollback; added hot-query database indexes (`quizid_timecreated`, `courseid_timecreated`, `quizid_penaltyuntil`, `courseid_penaltyuntil`, `timemodified`).
- **Security & Access Control:** Enforced strict client `eventtype` whitelisting (blocking forged `manualreset`/`manualunlock` events), enforced global/per-quiz `enabled` switches across all AJAX endpoints, hardened `resetpenalty` scope & context fallback, escaped `fullname()` consistently, and capped `meta` payload size while widening stored client diagnostics to 1024 chars.
- **Backup/Restore & Lifecycle:** Added Moodle 2 backup/restore plugins (`backup/moodle2/`) so duplicating, importing, or restoring a quiz preserves `local_examguard_quiz` settings, plus `course_module_deleted` observer cleanup and fixed 7 missing `*_help` strings and global default propagation (`penaltyseconds`, `freezetimermax`).
- **Frontend Anti-Bypass & Mobile Hardening (`js/guard.js`):** Closed the 10-second `touchstart`/`mousedown` drag-cancel navigation bypass and restricted `<a>` nav matching strictly to internal quiz links; closed the offline/Airplane Mode provisional-lock queue drop bypass; migrated DOM Question Swapping to live `DocumentFragment` detachment (preserving inline inputs, `ddwtos`, MathJax, and media) with idempotent ZWSP obfuscation; hardened BFCache (`pageshow`) and cancelled `beforeunload` lease recovery; added memoized iPadOS (`Macintosh` + `maxTouchPoints > 1`) detection; eliminated 1-second watermark MutationObserver churn and fixed 4K/ultrawide watermark scaling.

### v1.2.1 (Build: 20261202)
- Fixed mobile auto-relock loop after countdown unlock by making `windowblur` strictly edge-triggered (`wasFocused` + `hasUserInteracted`), disabling the 200ms focus watchdog on mobile browsers while keeping `visibilitychange` (`tabswitch`) 100% strict, and extending slow load-balancer navigation tolerance (`FORM_NAV_GRACE_MS = 8000ms` cleared on `document.readyState === 'complete'`).

### v1.2.0 (Build: 20261126)
- Added anti-snowball penalty protection (Lock-Pause rule, edge-triggered focus watchdog, and `maxpenaltyseconds` hard cap synced with freeze timer).
- Added Single-Tab Guard (`BroadcastChannel` + `localStorage` lease) with non-penalty duplicate overlay and safe tab takeover.
- Added direct **ExamGuard** tab in Moodle 4.5 quiz secondary navigation.
- Upgraded proctor dashboard (`index.php`) with a live "Currently Locked Students" panel, quick search, 6-second auto-unlock heartbeat, and per-student/bulk **Reset Penalty** preserving audit history.

### v1.1.x
- Added independent per-quiz language selector (`id` / `en` / `auto`).
- Added per-quiz watermark On/Off toggle.
- Hardened Chrome Ask Gemini detection, DOM Question Swapping, and `Multiple Choice ↔ Essay` pagination grace handling.

---

## Author & License

- **Author:** Librian Yudhista Pambudi
- **Website:** https://librian.my.id
- **License:** [GNU General Public License v3.0 or later](https://www.gnu.org/copyleft/gpl.html)
