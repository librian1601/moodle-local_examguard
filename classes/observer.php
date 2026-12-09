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
 * Event observer handlers for local_examguard.
 *
 * @package    local_examguard
 * @copyright  2026 Librian Yudhista Pambudi (https://librian.my.id)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examguard;

defined('MOODLE_INTERNAL') || die();

/**
 * Handles core Moodle lifecycle events relevant to ExamGuard.
 */
class observer {

    /**
     * Clean up orphaned per-quiz configuration rows when a quiz course module is deleted.
     *
     * @param \core\event\course_module_deleted $event course module deleted event.
     */
    public static function course_module_deleted(\core\event\course_module_deleted $event): void {
        global $DB;

        $modulename = $event->other['modulename'] ?? '';
        if ($modulename !== 'quiz') {
            return;
        }

        $quizid = (int) ($event->other['instanceid'] ?? 0);
        if ($quizid <= 0) {
            return;
        }

        $DB->delete_records('local_examguard_quiz', ['quizid' => $quizid]);
        $DB->delete_records('local_examguard_lateentry', ['quizid' => $quizid]);
    }

    /**
     * Catch direct POST bypasses to /mod/quiz/startattempt.php (or stale view.php tabs)
     * when a student starts a quiz attempt past the configured Late Entry Guard deadline.
     *
     * Records a pending block in local_examguard_lateentry so the immediately following
     * redirect to /mod/quiz/attempt.php routes the student to lateentry.php before any
     * question HTML is rendered.
     *
     * @param \mod_quiz\event\attempt_started $event attempt started event.
     */
    public static function attempt_started(\mod_quiz\event\attempt_started $event): void {
        global $DB;

        $attemptid = (int) $event->objectid;
        $userid = (int) $event->relateduserid;
        if ($userid <= 0) {
            $userid = (int) $event->userid;
        }
        if ($attemptid <= 0 || $userid <= 0 || is_siteadmin($userid)) {
            return;
        }
        if (!penalty_manager::setting_bool('enabled', true)) {
            return;
        }

        try {
            $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid]);
            if (!$attempt || !empty($attempt->preview)) {
                return;
            }
            $quizcfg = penalty_manager::get_quiz_config((int) $attempt->quiz);
            if ($quizcfg === null || (int) ($quizcfg->lateentryenabled ?? 0) !== 1) {
                return;
            }
            $quiz = $DB->get_record('quiz', ['id' => $attempt->quiz]);
            if (!$quiz) {
                return;
            }
            $cm = get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course, false, IGNORE_MISSING);
            if (!$cm) {
                return;
            }

            $now = time();
            $late = penalty_manager::evaluate_late_entry($quiz, (int) $cm->id, $userid, $quizcfg, $now, $attempt);
            if (!empty($late['blocked'])) {
                penalty_manager::record_late_entry_block(
                    $quiz,
                    $cm,
                    $userid,
                    (int) $late['lateseconds'],
                    $attemptid,
                    $now
                );
            }
        } catch (\Throwable $e) {
            debugging('local_examguard: attempt_started late-entry check failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Lock any active ExamGuard-monitored student attempt when a student logs out mid-exam.
     *
     * Closes direct /login/logout.php?sesskey=... bypasses where Moodle terminates the session
     * without rendering an HTML page (so before_http_headers is not invoked).
     *
     * @param \core\event\user_loggedout $event user logged out event.
     */
    public static function user_loggedout(\core\event\user_loggedout $event): void {
        global $DB;

        $userid = (int) $event->userid;
        if ($userid <= 0 || is_siteadmin($userid)) {
            return;
        }
        if (!penalty_manager::setting_bool('enabled', true)) {
            return;
        }

        $sql = "SELECT qa.*
                  FROM {quiz_attempts} qa
                  JOIN {local_examguard_quiz} eq ON eq.quizid = qa.quiz AND eq.enabled = 1
                 WHERE qa.userid = :userid
                   AND qa.state = :state
                   AND qa.preview = 0";
        $attempts = $DB->get_records_sql($sql, [
            'userid' => $userid,
            'state'  => 'inprogress',
        ]);
        if (empty($attempts)) {
            return;
        }

        foreach ($attempts as $attempt) {
            try {
                $quiz = $DB->get_record('quiz', ['id' => $attempt->quiz]);
                if (!$quiz) {
                    continue;
                }
                $cm = get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course, false, IGNORE_MISSING);
                if (!$cm) {
                    continue;
                }
                $context = \context_module::instance($cm->id);
                if (has_capability('mod/quiz:preview', $context, $userid)) {
                    continue;
                }
                if (hook_listener::is_attempt_expired($attempt, $quiz, (int) $cm->id)) {
                    continue;
                }
                penalty_manager::record_attempt_leave($attempt, $quiz, $cm, $userid, '/login/logout.php');
            } catch (\Throwable $e) {
                debugging('local_examguard: user_loggedout lock failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
    }
}
