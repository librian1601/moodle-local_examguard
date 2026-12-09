<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Page injection logic for local_examguard.
 *
 * Works on Moodle 3.9 to 4.5: the legacy callbacks in lib.php call the
 * get_head_html() and get_footer_html() helpers, while db/hooks.php registers
 * the same helpers as hook callbacks on Moodle 4.4 and above. Core skips the
 * legacy callback once the hook is registered, and the static guards below
 * make sure the assets are never injected twice.
 *
 * @package    local_examguard
 * @copyright  2026 Librian Yudhista Pambudi (https://librian.my.id)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examguard;

defined('MOODLE_INTERNAL') || die();

/**
 * Injects the ExamGuard assets into quiz attempt pages only.
 */
class hook_listener {

    /** @var bool Whether the head HTML was already produced. */
    protected static $headinjected = false;

    /** @var bool Whether the footer HTML was already produced. */
    protected static $footerinjected = false;

    /** @var bool Whether the attempt context was already resolved. */
    protected static $contextchecked = false;

    /** @var \stdClass|null Cached attempt context. */
    protected static $context = null;

    /**
     * Hook callback for core\hook\output\before_http_headers: Server-Side Escape Guard.
     *
     * Tracks active ExamGuard-monitored student quiz attempts in $SESSION and intercepts
     * genuine top-level document navigation away from the exam (breadcrumb, Back, Course Index,
     * URL bar, logout, or closing the tab and returning via "Continue your attempt") BEFORE
     * HTML is rendered, while ignoring non-document sub-resources and speculative prefetches.
     *
     * @param \core\hook\output\before_http_headers $hook
     */
    public static function enforce_active_attempt_guard(\core\hook\output\before_http_headers $hook): void {
        global $PAGE;

        if (CLI_SCRIPT || AJAX_SCRIPT || WS_SERVER || (defined('NO_MOODLE_COOKIES') && NO_MOODLE_COOKIES)) {
            return;
        }
        if (self::is_non_document_navigation_request($_SERVER)) {
            return;
        }

        try {
            $rawpath = self::resolve_current_path($PAGE);
            $decision = self::evaluate_active_attempt_guard($rawpath, [], null, $_SERVER);
            if (($decision['action'] ?? 'allow') === 'redirect' && !empty($decision['url'])) {
                redirect($decision['url']);
            }
        } catch (\moodle_exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            debugging('local_examguard: escape guard error: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Detect non-document sub-resource, probe, or speculative prefetch/prerender requests.
     *
     * Prevents false-positive attemptleave locks when a browser requests /favicon.ico, broken
     * images, stylesheets, scripts, source maps, XHR/fetch calls, or Speculation Rules
     * prefetches that fall through web-server 404 handlers to /index.php -> /my/index.php.
     *
     * When Sec-Fetch-* headers are absent (older browsers or CLI tests), returns false so
     * security checks continue normally without creating a bypass.
     *
     * @param array|null $server server superglobal array (defaults to $_SERVER).
     * @return bool true if the request is NOT a real top-level document navigation.
     */
    public static function is_non_document_navigation_request(?array $server = null): bool {
        $srv = ($server !== null) ? $server : $_SERVER;

        // 1. Ignore HEAD and OPTIONS probes.
        $method = strtoupper(trim((string) ($srv['REQUEST_METHOD'] ?? '')));
        if ($method === 'HEAD' || $method === 'OPTIONS') {
            return true;
        }

        // 2. Ignore speculative prefetch / prerender / preview requests.
        $purposeheaders = [
            (string) ($srv['HTTP_SEC_PURPOSE'] ?? ''),
            (string) ($srv['HTTP_PURPOSE'] ?? ''),
            (string) ($srv['HTTP_X_MOZ'] ?? ''),
        ];
        foreach ($purposeheaders as $purpose) {
            if ($purpose !== '' && preg_match('/prefetch|prerender|preview/i', $purpose)) {
                return true;
            }
        }

        // 3. When Sec-Fetch-Dest is sent, only top-level 'document' loads may trigger escape guard.
        $dest = strtolower(trim((string) ($srv['HTTP_SEC_FETCH_DEST'] ?? '')));
        if ($dest !== '' && $dest !== 'document') {
            return true;
        }

        // 4. When Sec-Fetch-Mode is sent, only 'navigate' loads may trigger escape guard.
        $mode = strtolower(trim((string) ($srv['HTTP_SEC_FETCH_MODE'] ?? '')));
        if ($mode !== '' && $mode !== 'navigate') {
            return true;
        }

        // 5. Fallback for older browsers without Sec-Fetch-*: ignore static asset URIs rewritten via 404.
        $requri = (string) ($srv['REQUEST_URI'] ?? '');
        if ($requri !== '') {
            $reqpath = parse_url($requri, PHP_URL_PATH);
            if (is_string($reqpath) && preg_match(
                    '/\.(?:ico|png|jpe?g|gif|svg|webp|css|js|map|woff2?|ttf|eot|otf|mp3|mp4|webm|ogg|webmanifest)$/i',
                    $reqpath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Collect compact, safe HTTP request diagnostics to attach to attemptleave logs.
     *
     * @param array|null $server server superglobal array (defaults to $_SERVER).
     * @return array
     */
    public static function collect_request_diagnostics(?array $server = null): array {
        $srv = ($server !== null) ? $server : $_SERVER;
        $purpose = trim((string) ($srv['HTTP_SEC_PURPOSE'] ?? ''));
        if ($purpose === '') {
            $purpose = trim((string) ($srv['HTTP_PURPOSE'] ?? ''));
        }
        if ($purpose === '') {
            $purpose = trim((string) ($srv['HTTP_X_MOZ'] ?? ''));
        }

        return [
            'script'         => \core_text::substr((string) ($srv['SCRIPT_NAME'] ?? ''), 0, 128),
            'req_uri'        => \core_text::substr((string) ($srv['REQUEST_URI'] ?? ''), 0, 200),
            'method'         => strtoupper(trim((string) ($srv['REQUEST_METHOD'] ?? ''))),
            'sec_fetch_dest' => strtolower(trim((string) ($srv['HTTP_SEC_FETCH_DEST'] ?? ''))),
            'sec_fetch_mode' => strtolower(trim((string) ($srv['HTTP_SEC_FETCH_MODE'] ?? ''))),
            'sec_purpose'    => \core_text::substr($purpose, 0, 64),
        ];
    }

    /**
     * Normalise a request path relative to Moodle's wwwroot path prefix.
     *
     * Handles subdirectory installs, duplicate slashes, and trailing slashes consistently.
     *
     * @param string $rawpath URL or path string.
     * @return string path starting with '/'.
     */
    public static function normalise_moodle_path(string $rawpath): string {
        global $CFG;

        $path = parse_url($rawpath, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            $path = '/';
        }

        $path = preg_replace('#/+#', '/', $path);

        $basepath = parse_url((string) ($CFG->wwwroot ?? ''), PHP_URL_PATH);
        if (is_string($basepath) && $basepath !== '' && $basepath !== '/') {
            $basepath = rtrim(preg_replace('#/+#', '/', $basepath), '/');
            if ($path === $basepath || $path === $basepath . '/') {
                $path = '/';
            } else if (strpos($path, $basepath . '/') === 0) {
                $path = substr($path, strlen($basepath));
            }
        }

        if ($path === '' || $path[0] !== '/') {
            $path = '/' . ltrim($path, '/');
        }
        if (strlen($path) > 1) {
            $path = rtrim($path, '/');
        }

        return $path;
    }

    /**
     * Resolve the current request's Moodle-relative path from $PAGE->url or $_SERVER.
     *
     * @param \moodle_page|null $page current page.
     * @return string
     */
    protected static function resolve_current_path(?\moodle_page $page): string {
        if ($page && $page->has_set_url()) {
            $url = $page->url;
            if ($url instanceof \moodle_url) {
                $urlpath = method_exists($url, 'get_path') ? $url->get_path(false) : $url->out(false);
                if (is_string($urlpath) && $urlpath !== '') {
                    return self::normalise_moodle_path($urlpath);
                }
            }
        }
        $uri = $_SERVER['SCRIPT_NAME'] ?? ($_SERVER['REQUEST_URI'] ?? '/');
        return self::normalise_moodle_path((string) $uri);
    }

    /**
     * Resolve an integer request parameter from explicit overrides, request input, or $PAGE->url.
     *
     * @param string $name parameter name.
     * @param array $params explicit parameter overrides.
     * @return int
     */
    protected static function resolve_int_param(string $name, array $params): int {
        global $PAGE;

        if (array_key_exists($name, $params)) {
            return (int) $params[$name];
        }

        $val = optional_param($name, 0, PARAM_INT);
        if ($val > 0) {
            return $val;
        }

        if ($PAGE && $PAGE->has_set_url() && $PAGE->url instanceof \moodle_url) {
            $fromurl = $PAGE->url->get_param($name);
            if ($fromurl !== null && $fromurl !== '') {
                return (int) $fromurl;
            }
        }

        return $val;
    }

    /**
     * Check whether an in-progress quiz attempt has already expired (time limit or time close).
     *
     * @param \stdClass $attempt quiz_attempts row.
     * @param \stdClass $quiz quiz row.
     * @param int $cmid course module id.
     * @param int|null $now optional server timestamp override.
     * @return bool true if expired.
     */
    public static function is_attempt_expired(\stdClass $attempt, \stdClass $quiz, int $cmid = 0, ?int $now = null): bool {
        $now = $now ?? time();

        if (!empty($quiz->timelimit)) {
            if ($cmid > 0 && $now === time()) {
                $timeleft = penalty_manager::get_time_left($cmid, $attempt, $quiz);
                if ($timeleft !== null && $timeleft <= 0) {
                    return true;
                }
                return false;
            }
            $end = (int) $attempt->timestart + (int) $quiz->timelimit;
            if (!empty($quiz->timeclose)) {
                $end = min($end, (int) $quiz->timeclose);
            }
            return ($end <= $now);
        }

        if (!empty($quiz->timeclose) && $now > (int) $quiz->timeclose) {
            if ($cmid > 0 && class_exists('\mod_quiz\quiz_settings')) {
                try {
                    $quizobj = \mod_quiz\quiz_settings::create_for_cmid($cmid, (int) $attempt->userid);
                    $effclose = (int) ($quizobj->get_quiz()->timeclose ?? 0);
                    return ($effclose > 0 && $now > $effclose);
                } catch (\Throwable $e) {
                    return true;
                }
            }
            return true;
        }

        return false;
    }

    /**
     * Check whether a Moodle-relative path is a static/asset or non-interactive helper endpoint.
     *
     * @param string $path normalised Moodle path.
     * @return bool
     */
    protected static function is_static_or_helper_path(string $path): bool {
        if ($path === '/local/examguard/token.php'
                || $path === '/local/examguard/lateentry.php'
                || $path === '/local/examguard/ajax.php'
                || $path === '/mod/quiz/autosave.ajax.php'
                || $path === '/pluginfile.php'
                || $path === '/draftfile.php') {
            return true;
        }
        $prefixes = [
            '/lib/ajax/',
            '/webservice/',
            '/theme/',
            '/lib/',
            '/filter/',
            '/question/',
            '/media/',
            '/pix/',
        ];
        foreach ($prefixes as $prefix) {
            if (strpos($path, $prefix) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Core decision logic for the Server-Side Escape Guard (purely testable without exit/redirect).
     *
     * Returns ['action' => 'allow'] or ['action' => 'redirect', 'url' => moodle_url, ...].
     *
     * @param string $rawpath current request path (e.g. '/course/view.php').
     * @param array $params optional query parameter overrides (e.g. ['attempt' => 5, 'id' => 10]).
     * @param int|null $now optional server timestamp override.
     * @param array|null $server optional server headers array override (defaults to $_SERVER).
     * @return array
     */
    public static function evaluate_active_attempt_guard(string $rawpath, array $params = [],
            ?int $now = null, ?array $server = null): array {
        global $DB, $SESSION, $USER;

        $now = $now ?? time();
        $srv = ($server !== null) ? $server : $_SERVER;

        // Immediately ignore HEAD/OPTIONS, browser prefetches/prerenders, and non-document sub-resources.
        if (self::is_non_document_navigation_request($srv)) {
            return ['action' => 'allow', 'reason' => 'non_document_request'];
        }

        if (!isloggedin() || isguestuser() || is_siteadmin()) {
            return ['action' => 'allow'];
        }
        if (!penalty_manager::setting_bool('enabled', true)) {
            return ['action' => 'allow'];
        }

        $path = self::normalise_moodle_path($rawpath);

        // Static assets, AJAX/webservice helpers, and token.php itself must never trigger escape or redirect loops.
        if (self::is_static_or_helper_path($path)) {
            return ['action' => 'allow'];
        }

        $reqattempt = self::resolve_int_param('attempt', $params);
        $reqpage = max(0, self::resolve_int_param('page', $params));
        $reqid = self::resolve_int_param('id', $params);

        $hasactive = !empty($SESSION->local_examguard_active) && is_array($SESSION->local_examguard_active);

        // Branch 1: Active attempt already tracked in $SESSION.
        if ($hasactive) {
            $active = $SESSION->local_examguard_active;
            $activeattemptid = (int) ($active['attemptid'] ?? 0);
            $activepage = max(0, (int) ($active['page'] ?? 0));

            $attempt = ($activeattemptid > 0)
                ? $DB->get_record('quiz_attempts', ['id' => $activeattemptid])
                : false;
            $quizcfg = ($attempt && (int) $attempt->userid === (int) $USER->id
                    && empty($attempt->preview) && (string) $attempt->state === 'inprogress')
                ? penalty_manager::get_quiz_config((int) $attempt->quiz)
                : null;
            $quiz = $quizcfg ? $DB->get_record('quiz', ['id' => $attempt->quiz]) : false;
            $cm = $quiz
                ? get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course, false, IGNORE_MISSING)
                : false;

            if (!$attempt || !$quizcfg || !$quiz || !$cm
                    || has_capability('mod/quiz:preview', \context_module::instance($cm->id))
                    || self::is_attempt_expired($attempt, $quiz, (int) $cm->id, $now)) {
                unset($SESSION->local_examguard_active);
                $hasactive = false;
            } else {
                $tokenenabled = !isset($quizcfg->tokenenabled) || ((int) $quizcfg->tokenenabled === 1);
                $state = penalty_manager::get_state($activeattemptid, (int) $USER->id);
                $istokenlocked = ($state && (int) ($state->tokenlocked ?? 0) === 1);

                // Whitelist legitimate exam pages for THIS active attempt (never calls record_attempt_leave).
                if (($path === '/mod/quiz/attempt.php' || $path === '/mod/quiz/summary.php')
                        && $reqattempt === $activeattemptid) {
                    if ($path === '/mod/quiz/attempt.php') {
                        $SESSION->local_examguard_active['page'] = $reqpage;
                        $activepage = $reqpage;
                    }
                    if ($istokenlocked && $tokenenabled) {
                        return [
                            'action' => 'redirect',
                            'reason' => 'tokenlocked',
                            'url'    => new \moodle_url('/local/examguard/token.php', [
                                'attempt' => $activeattemptid,
                                'cmid'    => (int) $cm->id,
                                'page'    => $activepage,
                            ]),
                        ];
                    }
                    return ['action' => 'allow'];
                }

                // Always permit quiz form processing (GET or POST) and startattempt transitions.
                if ($path === '/mod/quiz/processattempt.php' || $path === '/mod/quiz/startattempt.php') {
                    return ['action' => 'allow'];
                }

                // Any other genuine document navigation URL (including /course/view.php, /course/section.php,
                // /mod/quiz/view.php, another quiz attempt, /my/, /user/, /index.php, or /login/logout.php)
                // is an escape!
                $leaveresult = penalty_manager::record_attempt_leave(
                    $attempt,
                    $quiz,
                    $cm,
                    (int) $USER->id,
                    $path,
                    self::collect_request_diagnostics($srv)
                );

                // Allow logout to proceed after locking the attempt in DB so logout cannot clear lock state.
                if ($path === '/login/logout.php') {
                    return [
                        'action' => 'allow',
                        'reason' => 'logout_locked',
                        'result' => $leaveresult,
                    ];
                }

                $targeturl = !empty($leaveresult['tokenenabled'])
                    ? new \moodle_url('/local/examguard/token.php', [
                        'attempt' => $activeattemptid,
                        'cmid'    => (int) $cm->id,
                        'page'    => $activepage,
                    ])
                    : new \moodle_url('/mod/quiz/attempt.php', [
                        'attempt' => $activeattemptid,
                        'cmid'    => (int) $cm->id,
                        'page'    => $activepage,
                    ]);

                return [
                    'action' => 'redirect',
                    'reason' => 'attemptleave',
                    'url'    => $targeturl,
                    'result' => $leaveresult,
                ];
            }
        }

        // Branch 2: No active session flag yet — check attempt.php / summary.php (fresh session or cross-device).
        if (($path === '/mod/quiz/attempt.php' || $path === '/mod/quiz/summary.php') && $reqattempt > 0) {
            $attempt = $DB->get_record('quiz_attempts', ['id' => $reqattempt]);
            if (!$attempt || (int) $attempt->userid !== (int) $USER->id
                    || !empty($attempt->preview) || (string) $attempt->state !== 'inprogress') {
                return ['action' => 'allow'];
            }
            $quizcfg = penalty_manager::get_quiz_config((int) $attempt->quiz);
            if ($quizcfg === null) {
                return ['action' => 'allow'];
            }
            $quiz = $DB->get_record('quiz', ['id' => $attempt->quiz]);
            $cm = $quiz
                ? get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course, false, IGNORE_MISSING)
                : false;
            if (!$quiz || !$cm || has_capability('mod/quiz:preview', \context_module::instance($cm->id))) {
                return ['action' => 'allow'];
            }
            if (self::is_attempt_expired($attempt, $quiz, (int) $cm->id, $now)) {
                return ['action' => 'allow'];
            }

            // Server-side Late Entry Guard on attempt.php / summary.php (catches direct startattempt bypasses
            // BEFORE setting $SESSION->local_examguard_active or exposing any question HTML).
            $late = penalty_manager::evaluate_late_entry($quiz, (int) $cm->id, (int) $USER->id, $quizcfg, $now, $attempt);
            if (!empty($late['blocked'])) {
                penalty_manager::record_late_entry_block(
                    $quiz,
                    $cm,
                    (int) $USER->id,
                    (int) $late['lateseconds'],
                    (int) $attempt->id,
                    $now
                );
                return [
                    'action' => 'redirect',
                    'reason' => 'lateentry',
                    'url'    => new \moodle_url('/local/examguard/lateentry.php', [
                        'cmid'    => (int) $cm->id,
                        'attempt' => (int) $attempt->id,
                    ]),
                ];
            }

            $SESSION->local_examguard_active = [
                'attemptid' => (int) $attempt->id,
                'cmid'      => (int) $cm->id,
                'quizid'    => (int) $quiz->id,
                'page'      => ($path === '/mod/quiz/attempt.php') ? $reqpage : (int) ($attempt->currentpage ?? 0),
                'timestart' => (int) $attempt->timestart,
            ];

            $tokenenabled = !isset($quizcfg->tokenenabled) || ((int) $quizcfg->tokenenabled === 1);
            $state = penalty_manager::get_state((int) $attempt->id, (int) $USER->id);
            if ($tokenenabled && $state && (int) ($state->tokenlocked ?? 0) === 1) {
                return [
                    'action' => 'redirect',
                    'reason' => 'tokenlocked',
                    'url'    => new \moodle_url('/local/examguard/token.php', [
                        'attempt' => (int) $attempt->id,
                        'cmid'    => (int) $cm->id,
                        'page'    => $SESSION->local_examguard_active['page'],
                    ]),
                ];
            }

            return ['action' => 'allow'];
        }

        // Branch 3: Session flag empty and student directly navigates to /mod/quiz/view.php
        // (e.g. closed tab/browser and reopened the quiz to click "Continue your attempt").
        // Non-document / prefetch requests were already filtered out above.
        if ($path === '/mod/quiz/view.php' && $reqid > 0) {
            $cm = get_coursemodule_from_id('quiz', $reqid, 0, false, IGNORE_MISSING);
            if (!$cm || has_capability('mod/quiz:preview', \context_module::instance($cm->id))) {
                return ['action' => 'allow'];
            }
            $quizcfg = penalty_manager::get_quiz_config((int) $cm->instance);
            if ($quizcfg === null) {
                return ['action' => 'allow'];
            }

            $quiz = $DB->get_record('quiz', ['id' => (int) $cm->instance]);
            if (!$quiz) {
                return ['action' => 'allow'];
            }

            $attempt = $DB->get_record_sql(
                "SELECT *
                   FROM {quiz_attempts}
                  WHERE quiz = :quizid
                    AND userid = :userid
                    AND state = :state
                    AND preview = 0
               ORDER BY attempt DESC",
                [
                    'quizid' => (int) $cm->instance,
                    'userid' => (int) $USER->id,
                    'state'  => 'inprogress',
                ],
                IGNORE_MULTIPLE
            );
            if (!$attempt) {
                // Server-side Late Entry Guard before student can start a new attempt on view.php.
                $late = penalty_manager::evaluate_late_entry($quiz, (int) $cm->id, (int) $USER->id, $quizcfg, $now, null);
                if (!empty($late['blocked'])) {
                    penalty_manager::record_late_entry_block(
                        $quiz,
                        $cm,
                        (int) $USER->id,
                        (int) $late['lateseconds'],
                        0,
                        $now
                    );
                    return [
                        'action' => 'redirect',
                        'reason' => 'lateentry',
                        'url'    => new \moodle_url('/local/examguard/lateentry.php', [
                            'cmid' => (int) $cm->id,
                        ]),
                    ];
                }
                return ['action' => 'allow'];
            }

            if (self::is_attempt_expired($attempt, $quiz, (int) $cm->id, $now)) {
                return ['action' => 'allow'];
            }

            // If this in-progress attempt was started past the late-entry deadline and is still
            // unapproved, route to lateentry.php rather than triggering a false attemptleave lock.
            $late = penalty_manager::evaluate_late_entry($quiz, (int) $cm->id, (int) $USER->id, $quizcfg, $now, $attempt);
            if (!empty($late['blocked'])) {
                penalty_manager::record_late_entry_block(
                    $quiz,
                    $cm,
                    (int) $USER->id,
                    (int) $late['lateseconds'],
                    (int) $attempt->id,
                    $now
                );
                return [
                    'action' => 'redirect',
                    'reason' => 'lateentry',
                    'url'    => new \moodle_url('/local/examguard/lateentry.php', [
                        'cmid'    => (int) $cm->id,
                        'attempt' => (int) $attempt->id,
                    ]),
                ];
            }

            $tokenenabled = !isset($quizcfg->tokenenabled) || ((int) $quizcfg->tokenenabled === 1);
            $activepage = max(0, (int) ($attempt->currentpage ?? 0));
            $state = penalty_manager::get_state((int) $attempt->id, (int) $USER->id);

            // If proctor just approved late entry for an attempt that never triggered any penalty yet,
            // allow clean continuation via view.php without firing a false reentry_from_view lock.
            if (!empty($late['approved']) && !empty($late['record'])
                    && (int) $late['record']->timeapproved >= ($now - 60) && !$state) {
                return ['action' => 'allow'];
            }

            $SESSION->local_examguard_active = [
                'attemptid' => (int) $attempt->id,
                'cmid'      => (int) $cm->id,
                'quizid'    => (int) $quiz->id,
                'page'      => $activepage,
                'timestart' => (int) $attempt->timestart,
            ];

            if ($tokenenabled && $state && (int) ($state->tokenlocked ?? 0) === 1) {
                return [
                    'action' => 'redirect',
                    'reason' => 'tokenlocked',
                    'url'    => new \moodle_url('/local/examguard/token.php', [
                        'attempt' => (int) $attempt->id,
                        'cmid'    => (int) $cm->id,
                        'page'    => $activepage,
                    ]),
                ];
            }

            if ((int) $attempt->timestart < ($now - 15)) {
                $leaveresult = penalty_manager::record_attempt_leave(
                    $attempt,
                    $quiz,
                    $cm,
                    (int) $USER->id,
                    $path,
                    self::collect_request_diagnostics($srv)
                );
                $targeturl = !empty($leaveresult['tokenenabled'])
                    ? new \moodle_url('/local/examguard/token.php', [
                        'attempt' => (int) $attempt->id,
                        'cmid'    => (int) $cm->id,
                        'page'    => $activepage,
                    ])
                    : new \moodle_url('/mod/quiz/attempt.php', [
                        'attempt' => (int) $attempt->id,
                        'cmid'    => (int) $cm->id,
                        'page'    => $activepage,
                    ]);
                return [
                    'action' => 'redirect',
                    'reason' => 'reentry_from_view',
                    'url'    => $targeturl,
                    'result' => $leaveresult,
                ];
            }
        }

        // All other pages with no active attempt session flag: 0 DB overhead.
        return ['action' => 'allow'];
    }

    /**
     * Hook callback for core\hook\output\before_http_headers.
     *
     * Promotes the ExamGuard secondary navigation tab on quiz module pages so it
     * stays visible alongside Quiz | Settings | Questions | Results | Question bank
     * instead of being pushed into the "More" dropdown by MAX_DISPLAYED_NAV_NODES.
     *
     * @param \core\hook\output\before_http_headers $hook
     */
    public static function promote_quiz_secondary_tab(\core\hook\output\before_http_headers $hook): void {
        global $PAGE;

        if (CLI_SCRIPT || AJAX_SCRIPT || WS_SERVER) {
            return;
        }
        try {
            if (!$PAGE || !$PAGE->has_secondary_navigation()) {
                return;
            }
            // Assign magic properties $PAGE->context and $PAGE->cm to local variables
            // before testing because moodle_page lacks __isset() for magic getters.
            $context = $PAGE->context;
            $cm = $PAGE->cm;
            if (!($context instanceof \context_module) || !$cm || $cm->modname !== 'quiz') {
                return;
            }
            self::ensure_quiz_secondary_tab_visible($PAGE);
        } catch (\Throwable $e) {
            debugging('local_examguard: could not promote secondary tab: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Promote the ExamGuard node in $page->secondarynav out of the "More" menu
     * and place it directly after the main quiz tabs (e.g. Question bank).
     *
     * @param \moodle_page $page Moodle page instance.
     */
    public static function ensure_quiz_secondary_tab_visible(\moodle_page $page): void {
        $secondarynav = $page->secondarynav;
        if (!$secondarynav) {
            return;
        }
        $tab = $secondarynav->get('local_examguard_quizreport');
        if (!$tab) {
            return;
        }

        $isactive = !empty($tab->isactive)
            || (method_exists($page, 'get_secondary_active_tab')
                && $page->get_secondary_active_tab() === 'local_examguard_quizreport');

        $beforekey = null;
        foreach ($secondarynav->children as $child) {
            if ($child->key !== 'local_examguard_quizreport' && !empty($child->forceintomoremenu)) {
                $beforekey = $child->key;
                break;
            }
        }

        if ($beforekey !== null) {
            $moved = clone $tab;
            if (method_exists($moved, 'set_force_into_more_menu')) {
                $moved->set_force_into_more_menu(false);
            } else {
                $moved->forceintomoremenu = false;
            }
            $tab->remove();
            $secondarynav->add_node($moved, $beforekey);
            if ($isactive) {
                $moved->make_active();
            }
        } else {
            if (method_exists($tab, 'set_force_into_more_menu')) {
                $tab->set_force_into_more_menu(false);
            } else {
                $tab->forceintomoremenu = false;
            }
            if ($isactive) {
                $tab->make_active();
            }
        }
    }

    /**
     * Hook callback for core\hook\output\before_standard_head_html_generation.
     *
     * @param \core\hook\output\before_standard_head_html_generation $hook
     */
    public static function inject_head(\core\hook\output\before_standard_head_html_generation $hook): void {
        $hook->add_html(self::get_head_html());
    }

    /**
     * Hook callback for core\hook\output\before_footer_html_generation.
     *
     * @param \core\hook\output\before_footer_html_generation $hook
     */
    public static function inject_footer(\core\hook\output\before_footer_html_generation $hook): void {
        $hook->add_html(self::get_footer_html());
    }

    /**
     * Return the head HTML for the current page, empty when not applicable.
     *
     * @return string
     */
    public static function get_head_html(): string {
        if (self::$headinjected) {
            return '';
        }
        self::$headinjected = true;

        $context = self::get_attempt_context();
        if ($context === null || $context->remaining <= 0) {
            return '';
        }
        if (!penalty_manager::setting_bool('headlock', true)) {
            return '';
        }

        return self::build_head_lock_html();
    }

    /**
     * Return the footer HTML for the current page, empty when not applicable.
     *
     * @return string
     */
    public static function get_footer_html(): string {
        if (self::$footerinjected) {
            return '';
        }
        self::$footerinjected = true;

        $context = self::get_attempt_context();
        if ($context === null) {
            return '';
        }

        return self::build_footer_html($context);
    }

    /**
     * Resolve and cache the quiz attempt context for the current request.
     *
     * @return \stdClass|null
     */
    protected static function get_attempt_context(): ?\stdClass {
        global $PAGE, $USER, $DB;

        if (self::$contextchecked) {
            return self::$context;
        }
        self::$contextchecked = true;
        self::$context = null;

        if (!penalty_manager::setting_bool('enabled', true)) {
            return null;
        }
        if (CLI_SCRIPT || AJAX_SCRIPT || WS_SERVER) {
            return null;
        }
        $cm = null;
        try {
            $cm = $PAGE->cm;
        } catch (\Throwable $e) {
            return null;
        }
        if (!$cm || $cm->modname !== 'quiz') {
            return null;
        }

        $url = $PAGE->url ? $PAGE->url->out(false) : '';
        $isattemptpage = ($PAGE->pagetype === 'mod-quiz-attempt' || strpos($url, '/mod/quiz/attempt.php') !== false);
        $issummarypage = ($PAGE->pagetype === 'mod-quiz-summary' || strpos($url, '/mod/quiz/summary.php') !== false);
        if (!$isattemptpage && !$issummarypage) {
            return null;
        }

        try {
            $attemptid = optional_param('attempt', 0, PARAM_INT);
            if (!$attemptid) {
                return null;
            }

            $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid]);
            if (!$attempt || (int) $attempt->userid !== (int) $USER->id) {
                return null;
            }
            if ((string) $attempt->state !== 'inprogress') {
                return null;
            }
            if ((int) $attempt->quiz !== (int) $PAGE->cm->instance) {
                return null;
            }

            $preview = !empty($attempt->preview);
            if ($preview && !penalty_manager::setting_bool('applytoteachers', false)) {
                return null;
            }

            $context = \context_module::instance($PAGE->cm->id);
            if (!$preview && !has_capability('mod/quiz:attempt', $context)) {
                return null;
            }

            // Per-quiz guard: abort if ExamGuard is not enabled for this specific quiz.
            $quizcfg = penalty_manager::get_quiz_config((int) $PAGE->cm->instance);
            if ($quizcfg === null) {
                return null;
            }

            $quiz = $DB->get_record('quiz', ['id' => $attempt->quiz], '*', MUST_EXIST);
            $state = penalty_manager::get_state($attemptid, (int) $USER->id);
            $now = time();

            self::$context = (object) [
                'attempt'   => $attempt,
                'quiz'      => $quiz,
                'cmid'      => (int) $PAGE->cm->id,
                'state'     => $state,
                'remaining' => penalty_manager::get_remaining($state, $now),
                'timeleft'  => penalty_manager::get_time_left((int) $PAGE->cm->id, $attempt, $quiz),
                'timenow'   => $now,
                'quizcfg'   => $quizcfg,
                'preview'   => $preview,
                'issummary' => $issummarypage,
            ];
        } catch (\Throwable $e) {
            debugging('local_examguard: ' . $e->getMessage(), DEBUG_DEVELOPER);
            self::$context = null;
        }

        return self::$context;
    }

    /**
     * Build the anti-flash lock CSS and bootstrap script.
     *
     * @return string
     */
    protected static function build_head_lock_html(): string {
        $css = 'html.examguard-lock #page,html.examguard-lock #page-footer{visibility:hidden !important}'
            . 'html.examguard-lock body{background:#fff !important}';

        $bootstrap = "(function(){"
            . "var d=document.documentElement;"
            . "d.className+=' examguard-lock';"
            . "window.__examguardFailsafe=window.setTimeout(function(){"
            . "if(!window.__examguardReady){"
            . "d.className=d.className.replace(/(^|\\s)examguard-lock(\\s|$)/g,' ');"
            . "}},10000);"
            . "})();";

        return \html_writer::tag('style', $css, ['id' => 'examguard-lock-css'])
            . \html_writer::tag('script', $bootstrap, ['id' => 'examguard-bootstrap']);
    }

    /**
     * Build the configuration JSON, the root container and the script tag.
     *
     * @param \stdClass $context attempt context.
     * @return string
     */
    protected static function build_footer_html(\stdClass $context): string {
        $config = self::build_js_config($context);
        $json = json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $jsurl = new \moodle_url('/local/examguard/js/guard.js', ['v' => self::plugin_version()]);

        return \html_writer::tag('script', $json, ['type' => 'application/json', 'id' => 'examguard-config'])
            . \html_writer::tag('div', '', ['id' => 'examguard-root', 'aria-hidden' => 'true'])
            . \html_writer::tag('script', '', [
                'src' => $jsurl->out(false),
                'defer' => 'defer',
                'id' => 'examguard-js',
            ]);
    }

    /**
     * Current installed version of the plugin, used to bust the browser cache.
     *
     * @return string
     */
    protected static function plugin_version(): string {
        $version = get_config('local_examguard', 'version');
        if ($version === false || $version === '') {
            $info = \core_plugin_manager::instance()->get_plugin_info('local_examguard');
            $version = $info ? $info->versiondb : 0;
        }
        return (string) $version;
    }

    /**
     * Build the JSON configuration handed to js/guard.js.
     *
     * @param \stdClass $context attempt context.
     * @return array
     */
    protected static function build_js_config(\stdClass $context): array {
        global $USER;

        $attempt = $context->attempt;
        $quiz    = $context->quiz;
        $state   = $context->state;
        $quizcfg = $context->quizcfg;

        $identity = (object) [
            'fullname' => fullname($USER),
            'username' => $USER->username,
            'ip'       => getremoteaddr(),
        ];

        $quizlang = lang_helper::resolve_lang($quizcfg->lang ?? null);

        $strings = [
            'penaltyheading'        => lang_helper::get_string('js_penaltyheading', $quizlang),
            'penaltybody'           => lang_helper::get_string('js_penaltybody', $quizlang),
            'penaltycount'          => lang_helper::get_string('js_penaltycount', $quizlang),
            'penaltyremaining'      => lang_helper::get_string('js_penaltyremaining', $quizlang),
            'penaltyidentity'       => lang_helper::get_string('js_penaltyidentity', $quizlang, $identity),
            'penaltynotice'         => lang_helper::get_string('js_penaltynotice', $quizlang),
            'penaltytamper'         => lang_helper::get_string('js_penaltytamper', $quizlang),
            'penaltychecking'       => lang_helper::get_string('js_penaltychecking', $quizlang),
            'ajaxerror'             => lang_helper::get_string('js_ajaxerror', $quizlang),
            'printblocked'          => lang_helper::get_string('js_printblocked', $quizlang),
            'domswap_placeholder'   => lang_helper::get_string('domswap_placeholder', $quizlang),
            'duplicatetab_title'    => lang_helper::get_string('duplicatetab_title', $quizlang),
            'duplicatetab_desc'     => lang_helper::get_string('duplicatetab_desc', $quizlang),
            'duplicatetab_takeover' => lang_helper::get_string('duplicatetab_takeover', $quizlang),
        ];

        $traptext = get_config('local_examguard', 'traptext');
        if ($traptext === false || trim((string) $traptext) === '') {
            $traptext = get_string('defaulttraptext', 'local_examguard');
        }

        // Per-quiz values override the global defaults.
        $penaltyseconds    = max(1, (int) $quizcfg->penaltyseconds);
        $maxpenaltyseconds = max(
            $penaltyseconds,
            (int) ($quizcfg->maxpenaltyseconds ?? penalty_manager::setting_int(
                'maxpenaltyseconds',
                penalty_manager::DEFAULT_MAXPENALTYSECONDS
            ))
        );
        $freezetimermax    = (int) $quizcfg->freezetimermax;
        $watermark         = ((int) ($quizcfg->watermark ?? 1) === 1);
        // Freeze timer toggle remains a global setting; the per-quiz
        // freezetimermax (0 = unlimited) controls the cap, not the toggle.
        $freezetimer = penalty_manager::setting_bool('freezetimer', true);

        $now = (int) $context->timenow;
        $remaining = (int) $context->remaining;
        $isactive = ($remaining > 0 && $state && (int) $state->penaltyuntil > $now);
        $penaltyuntil = $isactive ? (int) $state->penaltyuntil : 0;

        return [
            'ajaxurl'        => (new \moodle_url('/local/examguard/ajax.php'))->out(false),
            'sesskey'        => sesskey(),
            'attemptid'      => (int) $attempt->id,
            'cmid'           => (int) $context->cmid,
            'quizid'         => (int) $quiz->id,
            'courseid'       => (int) $quiz->course,
            'preview'        => !empty($context->preview),
            'issummary'      => !empty($context->issummary),
            'lang'           => $quizlang,
            'user'           => $identity,
            'servernow'      => $now,
            'penaltyuntil'   => $penaltyuntil,
            'remaining'      => $remaining,
            'violationcount' => $state ? (int) $state->violationcount : 0,
            'frozenseconds'  => $state ? (int) $state->frozenseconds : 0,
            'timelimit'      => (int) $quiz->timelimit,
            'timeleft'       => $context->timeleft,
            'watermark'      => $watermark,
            'settings'       => [
                'lang'              => $quizlang,
                'penaltyseconds'    => $penaltyseconds,
                'maxpenaltyseconds' => $maxpenaltyseconds,
                'dedupewindow'      => max(0, penalty_manager::setting_int('dedupewindow', 3)),
                'trapenabled'       => penalty_manager::setting_bool('trapenabled', true),
                'traptext'          => (string) $traptext,
                'zwspenabled'       => penalty_manager::setting_bool('zwspenabled', true),
                'blockcopy'         => penalty_manager::setting_bool('blockcopy', true),
                'blockdevtools'     => penalty_manager::setting_bool('blockdevtools', false),
                'watermark'         => $watermark,
                'watermarkenabled'  => $watermark,
                'watermarkopacity'  => max(0.02, min(0.6,
                    penalty_manager::setting_float('watermarkopacity', 0.12))),
                'freezetimer'       => $freezetimer,
                'freezetimermax'    => $freezetimermax,
            ],
            'strings'        => $strings,
        ];
    }
}

