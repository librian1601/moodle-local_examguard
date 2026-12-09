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
 * JSON endpoint handler for local_examguard.
 *
 * The browser never sends the penalty deadline. It only reports that an event
 * happened, everything else is calculated here from the server clock and the
 * database, so the client cannot shorten or skip a penalty.
 *
 * @package    local_examguard
 * @copyright  2026 Librian Yudhista Pambudi (https://librian.my.id)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examguard;

defined('MOODLE_INTERNAL') || die();

/**
 * Handles violation, heartbeat, status and pageload requests.
 */
class ajax_handler {

    /**
     * Entry point called from ajax.php.
     */
    public static function handle(): void {
        global $DB, $USER;

        $defaultlang = lang_helper::resolve_lang(null);
        $quizlang = $defaultlang;

        try {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                self::respond(405, self::error('wrongmethod', lang_helper::get_string('errorwrongmethod', $defaultlang)));
            }

            if (!isloggedin() || isguestuser()) {
                self::respond(403, self::error('requireslogin', lang_helper::get_string('errornopermission', $defaultlang)));
            }

            $sesskey = optional_param('sesskey', '', PARAM_RAW);
            if ($sesskey === '' || !confirm_sesskey($sesskey)) {
                self::respond(403, self::error('invalidsesskey', lang_helper::get_string('errornopermission', $defaultlang)));
            }

            $action = optional_param('action', '', PARAM_ALPHA);
            $attemptid = optional_param('attemptid', 0, PARAM_INT);
            $cmid = optional_param('cmid', 0, PARAM_INT);

            // Proctor-only endpoint: return the live rotating Re-entry Token for a quiz.
            if ($action === 'proctortoken') {
                $quizid = optional_param('quizid', 0, PARAM_INT);
                $payload = self::get_proctor_token_payload($quizid, $cmid);
                self::respond(200, $payload);
            }

            // Proctor-only batch endpoint: return all permitted active ExamGuard tokens.
            if ($action === 'proctortokens') {
                $courseid = optional_param('courseid', 0, PARAM_INT);
                $courseids = self::parse_courseids_param();
                $onlyongoing = (bool) optional_param('onlyongoing', 0, PARAM_BOOL);
                $payload = self::get_proctor_tokens_payload($courseid, $onlyongoing, $courseids);
                self::respond(200, $payload);
            }

            // Proctor-only manage endpoint: immediately rotate a single quiz's Re-entry Token.
            if ($action === 'rotatetoken') {
                $quizid = optional_param('quizid', 0, PARAM_INT);
                $payload = self::rotate_proctor_token_payload($quizid, $cmid);
                self::respond(200, $payload);
            }

            // Student status polling endpoint for Late Entry Guard gate (lateentry.php).
            if ($action === 'lateentrystatus') {
                $payload = self::get_late_entry_status_payload($cmid, $attemptid);
                self::respond(200, $payload);
            }

            if ($attemptid <= 0 || $action === '') {
                throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
            }

            $mustbeinprogress = ($action !== 'heartbeat' && $action !== 'status');
            list($attempt, $quiz, $cm) = self::load_attempt($attemptid, $cmid, $mustbeinprogress);

            // Release the PHP session write lock immediately after authentication and
            // capability checks so concurrent quiz navigation (processattempt.php) and
            // autosave requests are never blocked under high concurrency.
            \core\session\manager::write_close();

            $globalenabled = penalty_manager::setting_bool('enabled', true);
            $quizcfg = penalty_manager::get_quiz_config((int) $quiz->id);
            $quizlang = lang_helper::resolve_lang($quizcfg->lang ?? null);
            $isactive = $globalenabled && ($quizcfg !== null);

            $now = time();
            $state = penalty_manager::get_state($attemptid, (int) $USER->id);

            if (!in_array($action, ['violation', 'pageload', 'devtools', 'heartbeat', 'status'], true)) {
                self::respond(400, self::error('errorunknown', lang_helper::get_string('errorunknown', $quizlang)));
            }

            if (!$isactive) {
                $finished = ((string) $attempt->state !== 'inprogress');
                $timeleft = null;
                if (($action === 'heartbeat' || $action === 'status') && !$finished) {
                    $timeleft = penalty_manager::get_time_left((int) $cm->id, $attempt, $quiz);
                }
                $neutralstate = (object) [
                    'violationcount' => $state ? (int) $state->violationcount : 0,
                    'penaltyuntil'   => 0,
                    'frozenseconds'  => $state ? (int) $state->frozenseconds : 0,
                    'tokenlocked'    => 0,
                ];
                self::respond(200, self::payload(
                    $action,
                    $neutralstate,
                    $now,
                    ($action === 'violation'),
                    $timeleft,
                    $quiz,
                    $finished,
                    false
                ));
            }

            switch ($action) {
                case 'violation':
                    $rawevent = strtolower(optional_param('eventtype', penalty_manager::EVENT_TABSWITCH, PARAM_ALPHANUMEXT));
                    $clientallowed = [
                        penalty_manager::EVENT_TABSWITCH,
                        penalty_manager::EVENT_WINDOWBLUR,
                        penalty_manager::EVENT_OVERLAYREMOVED,
                    ];
                    $eventtype = in_array($rawevent, $clientallowed, true)
                        ? $rawevent
                        : penalty_manager::EVENT_TABSWITCH;

                    $meta = [];
                    $rawmeta = optional_param('meta', '', PARAM_RAW);
                    if ($rawmeta !== '' && strlen($rawmeta) <= 4096) {
                        $decoded = json_decode($rawmeta, true);
                        if (is_array($decoded)) {
                            $meta = $decoded;
                        }
                    }

                    $result = penalty_manager::record_violation($attempt, $eventtype, ['client' => $meta]);

                    // Re-read the attempt because the quiz timer may have been frozen.
                    $fresh = $DB->get_record('quiz_attempts', ['id' => $attemptid]);
                    if ($fresh) {
                        $attempt = $fresh;
                    }
                    $state = penalty_manager::get_state($attemptid, (int) $USER->id);
                    $timeleft = penalty_manager::get_time_left((int) $cm->id, $attempt, $quiz);

                    self::respond(200, self::payload('violation', $state, time(), $result->deduped,
                        $timeleft, $quiz, false, !empty($result->ignored_while_locked)));
                    break;

                case 'pageload':
                    $remaining = penalty_manager::get_remaining($state, $now);
                    penalty_manager::log_passive_event($attempt, penalty_manager::EVENT_PAGELOAD, [
                        'locked' => $remaining > 0 ? 1 : 0,
                    ]);
                    $timeleft = penalty_manager::get_time_left((int) $cm->id, $attempt, $quiz);
                    self::respond(200, self::payload('pageload', $state, $now, false, $timeleft, $quiz, false));
                    break;

                case 'devtools':
                    penalty_manager::log_passive_event($attempt, penalty_manager::EVENT_DEVTOOLS, []);
                    $timeleft = penalty_manager::get_time_left((int) $cm->id, $attempt, $quiz);
                    self::respond(200, self::payload('devtools', $state, $now, false, $timeleft, $quiz, false));
                    break;

                case 'heartbeat':
                    $finished = ((string) $attempt->state !== 'inprogress');
                    $remaining = $finished ? 0 : penalty_manager::get_remaining($state, $now);
                    // Only compute remaining quiz time once the penalty has ended (for timer resume)
                    // to avoid instantiating quiz_settings on every 6-second heartbeat while locked.
                    $timeleft = (!$finished && $remaining === 0)
                        ? penalty_manager::get_time_left((int) $cm->id, $attempt, $quiz)
                        : null;
                    self::respond(200, self::payload('heartbeat', $state, $now, false, $timeleft, $quiz, $finished));
                    break;

                case 'status':
                    $finished = ((string) $attempt->state !== 'inprogress');
                    $timeleft = $finished ? null : penalty_manager::get_time_left((int) $cm->id, $attempt, $quiz);
                    self::respond(200, self::payload('status', $state, $now, false, $timeleft, $quiz, $finished));
                    break;
            }
        } catch (\require_login_exception $e) {
            self::respond(403, self::error('requireslogin', lang_helper::get_string('errornopermission', $quizlang ?? $defaultlang)));
        } catch (\required_capability_exception $e) {
            self::respond(403, self::error('nopermission', lang_helper::get_string('errornopermission', $quizlang ?? $defaultlang)));
        } catch (\moodle_exception $e) {
            $qlang = $quizlang ?? $defaultlang;
            $message = lang_helper::get_string('errorinvalidattempt', $qlang);
            $code = 400;
            if ($e->errorcode === 'errorattemptfinished') {
                $message = lang_helper::get_string('errorattemptfinished', $qlang);
                $code = 409;
            } else if ($e->errorcode === 'nopermission') {
                $message = lang_helper::get_string('errornopermission', $qlang);
                $code = 403;
            } else if ($e->errorcode === 'errorunknown') {
                $message = lang_helper::get_string('errorunknown', $qlang);
                $code = 503;
            }
            self::respond($code, self::error($e->errorcode ?: 'errorunknown', $message));
        } catch (\Throwable $e) {
            debugging('local_examguard ajax error: ' . $e->getMessage(), DEBUG_DEVELOPER);
            self::respond(500, self::error('internalerror', lang_helper::get_string('errorunknown', $quizlang ?? $defaultlang)));
        }
    }

    /**
     * Validate the attempt, the course module and the capability of the current user.
     *
     * @param int $attemptid quiz attempt id.
     * @param int $cmid expected course module id, 0 to skip the check.
     * @param bool $mustbeinprogress whether the attempt must still be in progress.
     * @return array [attempt, quiz, cm]
     */
    protected static function load_attempt(int $attemptid, int $cmid, bool $mustbeinprogress): array {
        global $DB, $USER;

        $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid]);
        if (!$attempt || (int) $attempt->userid !== (int) $USER->id) {
            throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
        }

        $quiz = $DB->get_record('quiz', ['id' => $attempt->quiz]);
        if (!$quiz) {
            throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
        }

        $cm = get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course, false, IGNORE_MISSING);
        if (!$cm || ($cmid && (int) $cm->id !== $cmid)) {
            throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
        }

        $course = $DB->get_record('course', ['id' => $quiz->course], '*', MUST_EXIST);

        // Enrolment and session are validated by core, this throws on failure.
        // Disable wantsurl mutation and redirect because this is a read-only AJAX script.
        require_login($course, false, $cm, false, true);

        $context = \context_module::instance($cm->id);
        if (!empty($attempt->preview)) {
            require_capability('mod/quiz:preview', $context);
        } else {
            require_capability('mod/quiz:attempt', $context);
        }

        if ($mustbeinprogress && (string) $attempt->state !== 'inprogress') {
            throw new \moodle_exception('errorattemptfinished', 'local_examguard');
        }

        return [$attempt, $quiz, $cm];
    }

    /**
     * Authorise a proctor/teacher and build the live rotating Re-entry Token JSON payload.
     *
     * Strictly requires local/examguard:viewreport or local/examguard:manage on the quiz
     * module context; students are always rejected with required_capability_exception (HTTP 403).
     *
     * @param int $quizid quiz id (optional if $cmid is provided).
     * @param int $cmid course module id (optional if $quizid is provided).
     * @param int|null $now optional timestamp override for testing.
     * @return array JSON-ready payload.
     */
    public static function get_proctor_token_payload(int $quizid, int $cmid = 0, ?int $now = null): array {
        global $DB;

        $course = null;
        $cm = null;
        $quiz = null;

        if ($cmid > 0) {
            list($course, $cm) = get_course_and_cm_from_cmid($cmid, 'quiz');
            $quizid = (int) $cm->instance;
            $quiz = $DB->get_record('quiz', ['id' => $quizid]);
        } else if ($quizid > 0) {
            $quiz = $DB->get_record('quiz', ['id' => $quizid]);
            if ($quiz) {
                $cm = get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course, false, IGNORE_MISSING);
                $course = $DB->get_record('course', ['id' => $quiz->course]);
            }
        }

        if (!$quiz || !$cm || !$course) {
            throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
        }

        require_login($course, false, $cm, false, true);

        $context = \context_module::instance($cm->id);
        if (!has_capability('local/examguard:viewreport', $context)
                && !has_capability('local/examguard:manage', $context)) {
            require_capability('local/examguard:viewreport', $context);
        }

        \core\session\manager::write_close();

        $globalenabled = penalty_manager::setting_bool('enabled', true);
        $quizcfg = $globalenabled ? penalty_manager::get_quiz_config($quizid) : null;
        $tokenenabled = ($quizcfg !== null) && (!isset($quizcfg->tokenenabled) || (int) $quizcfg->tokenenabled === 1);

        if (!$tokenenabled) {
            return [
                'status'  => 'ok',
                'action'  => 'proctortoken',
                'enabled' => false,
                'quizid'  => $quizid,
            ];
        }

        $token = penalty_manager::get_active_quiz_token($quizid, $now);

        return [
            'status'    => 'ok',
            'action'    => 'proctortoken',
            'enabled'   => true,
            'quizid'    => $quizid,
            'cmid'      => (int) $cm->id,
            'code'      => $token['code'],
            'interval'  => $token['interval'],
            'bucket'    => $token['bucket'],
            'expiresat' => $token['expiresat'],
            'remaining' => $token['remaining'],
            'servernow' => $token['servernow'],
        ];
    }

    /**
     * Safely parse optional 'courseids' request parameter (either CSV string or int array).
     *
     * @return int[] deduplicated positive course IDs.
     */
    protected static function parse_courseids_param(): array {
        if (isset($_POST['courseids']) && is_array($_POST['courseids'])) {
            $raw = optional_param_array('courseids', [], PARAM_INT);
            return penalty_manager::normalise_course_ids($raw);
        }
        $csv = optional_param('courseids', '', PARAM_TEXT);
        if ($csv === '') {
            return [];
        }
        return penalty_manager::normalise_course_ids($csv);
    }

    /**
     * Authorise a proctor/teacher and build the batch multi-quiz Live Token Monitor payload.
     *
     * Rejects unauthenticated users and users without any viewreport/manage access (e.g. students)
     * with required_capability_exception (HTTP 403), ensuring zero token leakage.
     *
     * @param int $courseid optional single course filter (0 = all accessible courses).
     * @param bool $onlyongoing when true, return only exams in the ongoing window or with active attempts.
     * @param array $courseids optional array of course IDs to filter by.
     * @param int|null $now optional timestamp override for testing.
     * @return array JSON-ready payload.
     */
    public static function get_proctor_tokens_payload(int $courseid = 0, bool $onlyongoing = false,
            array $courseids = [], ?int $now = null): array {
        global $DB, $USER;

        if ($courseid < 0) {
            throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
        }

        $cleancourseids = penalty_manager::normalise_course_ids($courseids);

        if ($courseid > 0) {
            $course = $DB->get_record('course', ['id' => $courseid], '*', IGNORE_MISSING);
            if (!$course) {
                throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
            }
            require_login($course, false, null, false, true);
            $context = \context_course::instance($courseid);
            if (!has_capability('local/examguard:viewreport', $context)
                    && !has_capability('local/examguard:manage', $context)) {
                require_capability('local/examguard:viewreport', $context);
            }
        } else {
            require_login(null, false, null, false, true);
            $syscontext = \context_system::instance();
            if (!penalty_manager::user_can_access_token_monitor((int) $USER->id, 0)) {
                throw new \required_capability_exception(
                    $syscontext,
                    'local/examguard:viewreport',
                    'nopermissions',
                    ''
                );
            }
        }

        \core\session\manager::write_close();

        $ts = $now ?? time();
        $globalenabled = penalty_manager::setting_bool('enabled', true);
        $quizzes = $globalenabled
            ? penalty_manager::get_monitored_quizzes_with_tokens((int) $USER->id, $courseid, $onlyongoing, $cleancourseids, $ts)
            : [];

        return [
            'status'      => 'ok',
            'action'      => 'proctortokens',
            'enabled'     => $globalenabled,
            'courseid'    => $courseid,
            'courseids'   => $cleancourseids,
            'onlyongoing' => $onlyongoing,
            'servertime'  => $ts,
            'servernow'   => $ts,
            'quizzes'     => $quizzes,
        ];
    }

    /**
     * Authorise a proctor with manage capability and rotate a single quiz's Re-entry Token immediately.
     *
     * Students and viewreport-only users are rejected with required_capability_exception (HTTP 403).
     *
     * @param int $quizid quiz id (optional if $cmid is provided).
     * @param int $cmid course module id (optional if $quizid is provided).
     * @param int|null $now optional timestamp override for testing.
     * @return array JSON-ready payload containing the freshly rotated token.
     */
    public static function rotate_proctor_token_payload(int $quizid, int $cmid = 0, ?int $now = null): array {
        global $DB;

        $course = null;
        $cm = null;
        $quiz = null;

        if ($cmid > 0) {
            list($course, $cm) = get_course_and_cm_from_cmid($cmid, 'quiz');
            if ($quizid > 0 && (int) $cm->instance !== $quizid) {
                throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
            }
            $quizid = (int) $cm->instance;
            $quiz = $DB->get_record('quiz', ['id' => $quizid]);
        } else if ($quizid > 0) {
            $quiz = $DB->get_record('quiz', ['id' => $quizid]);
            if ($quiz) {
                $cm = get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course, false, IGNORE_MISSING);
                $course = $DB->get_record('course', ['id' => $quiz->course]);
            }
        }

        if (!$quiz || !$cm || !$course) {
            throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
        }

        require_login($course, false, $cm, false, true);

        $context = \context_module::instance($cm->id);
        if (!has_capability('local/examguard:manage', $context)
                && !has_capability('moodle/site:config', \context_system::instance())) {
            require_capability('local/examguard:manage', $context);
        }

        \core\session\manager::write_close();

        $globalenabled = penalty_manager::setting_bool('enabled', true);
        $quizcfg = $globalenabled ? penalty_manager::get_quiz_config($quizid) : null;
        $tokenenabled = ($quizcfg !== null) && (!isset($quizcfg->tokenenabled) || (int) $quizcfg->tokenenabled === 1);
        if (!$tokenenabled) {
            throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
        }

        penalty_manager::rotate_quiz_token_secret($quizid);
        $token = penalty_manager::get_active_quiz_token($quizid, $now);

        return [
            'status'     => 'ok',
            'action'     => 'rotatetoken',
            'enabled'    => true,
            'quizid'     => $quizid,
            'cmid'       => (int) $cm->id,
            'code'       => $token['code'],
            'interval'   => $token['interval'],
            'bucket'     => $token['bucket'],
            'expiresat'  => $token['expiresat'],
            'remaining'  => $token['remaining'],
            'servernow'  => $token['servernow'],
            'servertime' => $token['servernow'],
        ];
    }

    /**
     * Evaluate the current student's Late Entry Guard status for polling on lateentry.php.
     *
     * Releases the PHP session lock immediately after authentication and never exposes
     * data belonging to other users.
     *
     * @param int $cmid quiz course module id.
     * @param int $attemptid optional quiz attempt id.
     * @param int|null $now optional server timestamp override for testing.
     * @return array JSON-ready payload.
     */
    public static function get_late_entry_status_payload(int $cmid, int $attemptid = 0, ?int $now = null): array {
        global $DB, $USER;

        if ($cmid <= 0) {
            throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
        }

        list($course, $cm) = get_course_and_cm_from_cmid($cmid, 'quiz');
        $quiz = $DB->get_record('quiz', ['id' => (int) $cm->instance]);
        if (!$quiz) {
            throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
        }

        require_login($course, false, $cm, false, true);

        $context = \context_module::instance($cm->id);
        if (!has_capability('mod/quiz:preview', $context)) {
            require_capability('mod/quiz:attempt', $context);
        }

        \core\session\manager::write_close();

        $attempt = null;
        if ($attemptid > 0) {
            $rec = $DB->get_record('quiz_attempts', ['id' => $attemptid]);
            if ($rec && (int) $rec->userid === (int) $USER->id && (int) $rec->quiz === (int) $quiz->id) {
                $attempt = $rec;
            }
        }

        $ts = $now ?? time();
        $late = penalty_manager::evaluate_late_entry($quiz, (int) $cm->id, (int) $USER->id, null, $ts, $attempt);

        return [
            'status'      => 'ok',
            'action'      => 'lateentrystatus',
            'cmid'        => (int) $cm->id,
            'quizid'      => (int) $quiz->id,
            'enabled'     => !empty($late['enabled']),
            'blocked'     => !empty($late['blocked']),
            'approved'    => !empty($late['approved']),
            'deadline'    => (int) ($late['deadline'] ?? 0),
            'lateseconds' => (int) ($late['lateseconds'] ?? 0),
            'servernow'   => $ts,
        ];
    }

    /**
     * Build the JSON payload returned to the browser.
     *
     * @param string $action action name.
     * @param \stdClass|null $state penalty state row.
     * @param int $now server time.
     * @param bool $deduped whether the event was ignored as duplicate.
     * @param int|null $timeleft server side quiz time left.
     * @param \stdClass $quiz quiz row.
     * @param bool $finished whether the attempt is no longer in progress.
     * @return array
     */
    protected static function payload(string $action, ?\stdClass $state, int $now, bool $deduped,
            ?int $timeleft, \stdClass $quiz, bool $finished, bool $ignoredwhilelocked = false): array {
        $penaltyuntil = $state ? (int) $state->penaltyuntil : 0;
        $remaining = ($state && !$finished) ? max(0, $penaltyuntil - $now) : 0;
        $activeuntil = ($remaining > 0) ? $penaltyuntil : 0;
        $tokenlocked = ($state && !$finished && !empty($state->tokenlocked));

        return [
            'status' => 'ok',
            'action' => $action,
            'violationcount' => $state ? (int) $state->violationcount : 0,
            'penaltyuntil' => $activeuntil,
            'remaining' => $remaining,
            'frozenseconds' => $state ? (int) $state->frozenseconds : 0,
            'servernow' => $now,
            'deduped' => $deduped,
            'ignored_while_locked' => $ignoredwhilelocked,
            'timelimit' => (int) $quiz->timelimit,
            'timeleft' => $timeleft,
            'locked' => $remaining > 0,
            'tokenlocked' => $tokenlocked,
            'finished' => $finished,
        ];
    }

    /**
     * Build an error payload.
     *
     * @param string $code machine readable error code.
     * @param string $message human readable message.
     * @return array
     */
    protected static function error(string $code, string $message): array {
        return [
            'status' => 'error',
            'errorcode' => $code,
            'message' => $message,
        ];
    }

    /**
     * Send a JSON response and stop the request.
     *
     * @param int $status HTTP status code.
     * @param array $payload response payload.
     */
    protected static function respond(int $status, array $payload): void {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('X-Content-Type-Options: nosniff');
            http_response_code($status);
        }

        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        die();
    }
}
