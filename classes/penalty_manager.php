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
 * Server side penalty timer and violation logging for local_examguard.
 *
 * All timing decisions are made here using the server clock and the database.
 * The browser only ever receives the result, it never decides when a penalty
 * ends, so refreshing the page, clearing the browser storage or changing the
 * device clock cannot remove a penalty.
 *
 * @package    local_examguard
 * @copyright  2026 Librian Yudhista Pambudi (https://librian.my.id)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examguard;

defined('MOODLE_INTERNAL') || die();

/**
 * Penalty timer and violation log manager.
 */
class penalty_manager {

    /** @var string Event type: tab, application or window switch. */
    const EVENT_TABSWITCH = 'tabswitch';

    /** @var string Event type: browser window lost focus. */
    const EVENT_WINDOWBLUR = 'windowblur';

    /** @var string Event type: attempt page loaded while a penalty was active. */
    const EVENT_PAGELOAD = 'pageload';

    /** @var string Event type: penalty overlay was removed or altered. */
    const EVENT_OVERLAYREMOVED = 'overlayremoved';

    /** @var string Event type: developer tools shortcut detected. */
    const EVENT_DEVTOOLS = 'devtools';

    /** @var string Event type: a teacher removed the penalty manually. */
    const EVENT_MANUALUNLOCK = 'manualunlock';

    /** @var string Event type: a teacher/proctor reset an active penalty while keeping audit history. */
    const EVENT_MANUALRESET = 'manualreset';

    /** @var string Event type: student left the active exam page (caught by server-side escape guard). */
    const EVENT_ATTEMPTLEAVE = 'attemptleave';

    /** @var string Event type: student unlocked a token-locked attempt with a valid rotating Re-entry Token. */
    const EVENT_TOKENUNLOCK = 'tokenunlock';

    /** @var string Event type: student attempted to enter an exam past the configured late-entry deadline. */
    const EVENT_LATEENTRY = 'lateentry';

    /** @var string Event type: proctor/teacher unlocked late-entry access after attendance verification. */
    const EVENT_LATEENTRYALLOW = 'lateentryallow';

    /** @var int Default penalty duration in seconds. */
    const DEFAULT_PENALTYSECONDS = 120;

    /** @var int Default hard cap for maximum active penalty screen duration in seconds. */
    const DEFAULT_MAXPENALTYSECONDS = 600;

    /** @var int Default duplicate event window in seconds. */
    const DEFAULT_DEDUPEWINDOW = 3;

    /** @var int Default maximum frozen quiz seconds per attempt. */
    const DEFAULT_FREEZEMAX = 600;

    /** @var int Default log retention in days. */
    const DEFAULT_RETENTIONDAYS = 90;

    /** @var int Default rotating Re-entry Token interval in seconds (5 minutes). */
    const DEFAULT_TOKENINTERVAL = 300;

    /** @var int Minimum allowed Re-entry Token rotation interval in seconds. */
    const MIN_TOKENINTERVAL = 60;

    /** @var string Safe uppercase alphanumeric alphabet without ambiguous characters (0, 1, I, L, O). */
    const TOKEN_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** @var int Number of characters in each generated Re-entry Token. */
    const TOKEN_LENGTH = 6;

    /** @var int Grace window in seconds at the start of a new bucket accepting the previous bucket's token. */
    const TOKEN_GRACE_SECONDS = 20;

    /** @var int Default allowed late-entry window after quiz opens, in minutes. */
    const DEFAULT_LATEENTRYMINUTES = 10;

    /** @var int Minimum allowed late-entry window in minutes. */
    const MIN_LATEENTRYMINUTES = 1;

    /**
     * Read an integer setting with a default that also works before the settings page was saved.
     *
     * @param string $name setting name without the component prefix.
     * @param int $default fallback value.
     * @return int
     */
    public static function setting_int(string $name, int $default): int {
        $value = get_config('local_examguard', $name);
        if ($value === false || $value === null || $value === '') {
            return $default;
        }
        return (int) $value;
    }

    /**
     * Read a boolean setting with a default that also works before the settings page was saved.
     *
     * @param string $name setting name without the component prefix.
     * @param bool $default fallback value.
     * @return bool
     */
    public static function setting_bool(string $name, bool $default): bool {
        $value = get_config('local_examguard', $name);
        if ($value === false || $value === null) {
            return $default;
        }
        return (bool) (int) $value;
    }

    /**
     * Read a float setting with a default that also works before the settings page was saved.
     *
     * @param string $name setting name without the component prefix.
     * @param float $default fallback value.
     * @return float
     */
    public static function setting_float(string $name, float $default): float {
        $value = get_config('local_examguard', $name);
        if ($value === false || $value === null || $value === '') {
            return $default;
        }
        return (float) $value;
    }

    /**
     * Return the per-quiz ExamGuard configuration row.
     *
     * Returns null when the quiz has no row in local_examguard_quiz or when
     * enabled is 0, which is the signal to skip all ExamGuard activity for
     * that quiz entirely.
     *
     * @param int $quizid quiz id.
     * @return \stdClass|null configuration row, or null when ExamGuard is inactive.
     */
    public static function get_quiz_config(int $quizid): ?\stdClass {
        global $DB;

        if ($quizid <= 0) {
            return null;
        }

        $cfg = $DB->get_record('local_examguard_quiz', ['quizid' => $quizid]);
        if (!$cfg || !(int) $cfg->enabled) {
            return null;
        }

        return $cfg;
    }

    /**
     * Determine whether the ExamGuard tab should appear in a quiz's secondary navigation.
     *
     * Shown if ExamGuard is enabled for the quiz OR if historical logs/penalties exist.
     *
     * @param int $quizid quiz id.
     * @return bool
     */
    public static function should_show_quiz_tab(int $quizid): bool {
        global $DB;

        if ($quizid <= 0) {
            return false;
        }

        $cfg = $DB->get_record('local_examguard_quiz', ['quizid' => $quizid]);
        if ($cfg && (int) $cfg->enabled === 1) {
            return true;
        }
        if ($DB->record_exists('local_examguard_logs', ['quizid' => $quizid])) {
            return true;
        }
        if ($DB->record_exists('local_examguard_penalty', ['quizid' => $quizid])) {
            return true;
        }
        if ($DB->record_exists('local_examguard_lateentry', ['quizid' => $quizid])) {
            return true;
        }

        return false;
    }

    /**
     * Check if an active penalty exists for the given attempt.
     *
     * @param int $attemptid quiz attempt id.
     * @param int $userid user id that owns the attempt.
     * @param int|null $timenow server time to use, defaults to time().
     * @return bool true if penalty is currently active.
     */
    public static function is_penalty_active(int $attemptid, int $userid, ?int $timenow = null): bool {
        $state = self::get_state($attemptid, $userid);
        return self::get_remaining($state, $timenow) > 0;
    }

    /**
     * Return the penalty state row for an attempt, if any.
     *
     * @param int $attemptid quiz attempt id.
     * @param int $userid user id that owns the attempt.
     * @return \stdClass|null
     */
    public static function get_state(int $attemptid, int $userid): ?\stdClass {
        global $DB;

        $state = $DB->get_record('local_examguard_penalty', [
            'attemptid' => $attemptid,
            'userid' => $userid,
        ]);

        return $state ?: null;
    }

    /**
     * Remaining penalty seconds for a state row.
     *
     * @param \stdClass|null $state penalty state row.
     * @param int|null $timenow server time to use, defaults to time().
     * @return int
     */
    public static function get_remaining(?\stdClass $state, ?int $timenow = null): int {
        if (!$state) {
            return 0;
        }
        if ($timenow === null) {
            $timenow = time();
        }
        return max(0, (int) $state->penaltyuntil - $timenow);
    }

    /**
     * Server side remaining quiz time for a timed quiz.
     *
     * Uses the mod_quiz access manager when available so time close dates and
     * user overrides are honoured, and falls back to the plain time limit
     * calculation used by the timelimit access rule.
     *
     * @param int $cmid course module id of the quiz.
     * @param \stdClass $attempt quiz_attempts row.
     * @param \stdClass $quiz quiz row.
     * @return int|null remaining seconds, or null when the quiz has no timer.
     */
    public static function get_time_left(int $cmid, \stdClass $attempt, \stdClass $quiz): ?int {
        if (empty($quiz->timelimit)) {
            return null;
        }

        $timenow = time();

        if (class_exists('\mod_quiz\quiz_settings')) {
            try {
                $quizobj = \mod_quiz\quiz_settings::create_for_cmid($cmid, (int) $attempt->userid);
                $timeleft = $quizobj->get_access_manager($timenow)->get_time_left_display($attempt, $timenow);
                if ($timeleft === false) {
                    return null;
                }
                return max(0, (int) $timeleft);
            } catch (\Throwable $e) {
                // Fall through to the plain calculation below.
                debugging('local_examguard: access manager unavailable: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }

        $end = (int) $attempt->timestart + (int) $quiz->timelimit;
        if (!empty($quiz->timeclose)) {
            $end = min($end, (int) $quiz->timeclose);
        }

        return max(0, $end - $timenow);
    }

    /**
     * Normalise an incoming event type to one of the supported values.
     *
     * @param string $eventtype raw event type.
     * @return string
     */
    protected static function normalise_event_type(string $eventtype): string {
        $eventtype = strtolower(clean_param($eventtype, PARAM_ALPHANUMEXT));
        $allowed = [
            self::EVENT_TABSWITCH,
            self::EVENT_WINDOWBLUR,
            self::EVENT_PAGELOAD,
            self::EVENT_OVERLAYREMOVED,
            self::EVENT_DEVTOOLS,
            self::EVENT_MANUALUNLOCK,
            self::EVENT_MANUALRESET,
            self::EVENT_ATTEMPTLEAVE,
            self::EVENT_TOKENUNLOCK,
            self::EVENT_LATEENTRY,
            self::EVENT_LATEENTRYALLOW,
        ];

        return in_array($eventtype, $allowed, true) ? $eventtype : self::EVENT_TABSWITCH;
    }

    /**
     * Acquire a cluster-safe distributed lock for a specific attempt/user pair.
     *
     * Prevents multi-node race conditions on penalty state updates, quiz timer
     * freezing, and concurrent proctor resets.
     *
     * @param int $attemptid quiz attempt id.
     * @param int $userid student user id.
     * @param int $timeout lock wait timeout in seconds.
     * @return \core\lock\lock acquired lock instance.
     * @throws \moodle_exception if the lock cannot be acquired in time.
     */
    protected static function acquire_attempt_lock(int $attemptid, int $userid, int $timeout = 5): \core\lock\lock {
        $lockfactory = \core\lock\lock_config::get_lock_factory('local_examguard');
        $lock = $lockfactory->get_lock('attempt_' . $attemptid . '_' . $userid, $timeout);
        if (!$lock) {
            throw new \moodle_exception('errorunknown', 'local_examguard');
        }
        return $lock;
    }

    /**
     * Record a violation, extend the penalty and freeze quiz time when configured.
     *
     * @param \stdClass $attempt quiz_attempts row.
     * @param string $eventtype event type.
     * @param array $extra additional client meta data.
     * @param bool $retry internal flag used once when a concurrent request inserted the state row first.
     * @return \stdClass result containing violationcount, penaltyuntil, remaining, servernow and deduped.
     */
    public static function record_violation(\stdClass $attempt, string $eventtype, array $extra = [],
            bool $retry = false): \stdClass {
        try {
            return self::do_record_violation($attempt, $eventtype, $extra);
        } catch (\dml_write_exception $e) {
            if ($retry) {
                throw $e;
            }
            // Retry once after clean rollback if an unexpected write conflict occurs.
            return self::record_violation($attempt, $eventtype, $extra, true);
        }
    }

    /**
     * Perform the actual violation write inside a distributed lock and single transaction.
     *
     * @param \stdClass $attempt quiz_attempts row.
     * @param string $eventtype event type.
     * @param array $extra additional client meta data.
     * @return \stdClass
     */
    protected static function do_record_violation(\stdClass $attempt, string $eventtype, array $extra): \stdClass {
        global $DB;

        $now = time();
        $attemptid = (int) $attempt->id;
        $userid = (int) $attempt->userid;
        $eventtype = self::normalise_event_type($eventtype);

        $quiz = $DB->get_record('quiz', ['id' => $attempt->quiz]);
        if (!$quiz) {
            throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
        }

        // Enforce global master switch and per-quiz config; abort silently if inactive.
        $quizcfg = self::setting_bool('enabled', true) ? self::get_quiz_config((int) $quiz->id) : null;
        if ($quizcfg === null) {
            $nullstate = (object) [
                'violationcount' => 0,
                'penaltyuntil'   => 0,
                'frozenseconds'  => 0,
                'lastpenalty'    => 0,
            ];
            return self::build_result($nullstate, $now, true);
        }

        $penaltyseconds = max(1, (int) $quizcfg->penaltyseconds);
        $maxpenalty = max(
            $penaltyseconds,
            (int) ($quizcfg->maxpenaltyseconds ?? self::setting_int('maxpenaltyseconds', self::DEFAULT_MAXPENALTYSECONDS))
        );
        $dedupewindow = max(0, self::setting_int('dedupewindow', self::DEFAULT_DEDUPEWINDOW));

        $cm = get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course, false, IGNORE_MISSING);
        $cmid = $cm ? (int) $cm->id : 0;

        $lock = self::acquire_attempt_lock($attemptid, $userid, 5);
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $now = time();
                $state = self::get_state($attemptid, $userid);

                // LOCK-PAUSE RULE: While a penalty is actively locking the screen, ignore normal
                // focus/tab violations so idle tabs or background tabs cannot snowball the lock.
                // Only DevTools overlay tampering ('overlayremoved') is allowed to extend while locked.
                if ($state && (int) $state->penaltyuntil > $now) {
                    if ($eventtype !== self::EVENT_OVERLAYREMOVED) {
                        $transaction->allow_commit();
                        return self::build_result($state, $now, true, true);
                    }
                    if (($now - (int) $state->lastpenalty) <= $dedupewindow) {
                        $transaction->allow_commit();
                        return self::build_result($state, $now, true, false);
                    }
                }

                $attemptstate = $DB->get_field('quiz_attempts', 'state', ['id' => $attemptid]);
                if ($attemptstate === false) {
                    throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
                }
                if ((string) $attemptstate !== 'inprogress') {
                    throw new \moodle_exception('errorattemptfinished', 'local_examguard');
                }

                $violationcount = ($state ? (int) $state->violationcount : 0) + 1;
                $olduntil = $state ? (int) $state->penaltyuntil : 0;
                $baseuntil = max($now, $olduntil);
                $rawnewuntil = $baseuntil + $penaltyseconds;

                // HARD CAP MAX PENALTY SCREEN: Penalty deadline may never exceed now + maxpenaltyseconds.
                $maxuntil = $now + $maxpenalty;
                $penaltyuntil = min($rawnewuntil, $maxuntil);
                $actualadded = max(0, $penaltyuntil - $baseuntil);

                $frozenseconds = $state ? (int) $state->frozenseconds : 0;

                $granted = 0;
                // Use per-quiz freezetimermax (0 = unlimited) synced with actualAdded penalty time.
                $maxfrozen = (int) $quizcfg->freezetimermax;
                if ($actualadded > 0 && !empty($quiz->timelimit) && self::setting_bool('freezetimer', true)) {
                    $room = ($maxfrozen > 0) ? max(0, $maxfrozen - $frozenseconds) : $actualadded;
                    $granted = (int) min($actualadded, $room);
                    $frozenseconds += $granted;
                }

                $cleanextra = self::clean_extra($extra);
                $cleanextra['actual_added'] = $actualadded;
                $cleanextra['capped'] = ($rawnewuntil > $maxuntil) ? 1 : 0;
                $cleanextra['frozen_granted'] = $granted;
                $cleanextra['frozen_total'] = $frozenseconds;

                if ($granted > 0) {
                    // The quiz timer is computed as timestart + timelimit, so shifting timestart freezes it.
                    $DB->execute("UPDATE {quiz_attempts}
                                     SET timestart = timestart + :grant
                                   WHERE id = :attemptid AND state = :attemptstate",
                        ['grant' => $granted, 'attemptid' => $attemptid, 'attemptstate' => 'inprogress']);
                }

                self::insert_log($attempt, $quiz, $cmid, $eventtype, $violationcount, $penaltyuntil, $cleanextra, $now);

                if ($state) {
                    $state->violationcount = $violationcount;
                    $state->penaltyuntil = $penaltyuntil;
                    $state->frozenseconds = $frozenseconds;
                    $state->lastpenalty = $now;
                    $state->timemodified = $now;
                    $DB->update_record('local_examguard_penalty', $state);
                } else {
                    $state = (object) [
                        'userid' => $userid,
                        'courseid' => (int) $quiz->course,
                        'cmid' => $cmid,
                        'quizid' => (int) $quiz->id,
                        'attemptid' => $attemptid,
                        'violationcount' => $violationcount,
                        'penaltyuntil' => $penaltyuntil,
                        'frozenseconds' => $frozenseconds,
                        'firstpenalty' => $now,
                        'lastpenalty' => $now,
                        'tokenlocked' => 0,
                        'tokenlocktime' => 0,
                        'timecreated' => $now,
                        'timemodified' => $now,
                    ];
                    $state->id = $DB->insert_record('local_examguard_penalty', $state);
                }

                $transaction->allow_commit();
                return self::build_result($state, $now, false);
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Insert one row into the violation log table.
     *
     * @param \stdClass $attempt quiz_attempts row.
     * @param \stdClass $quiz quiz row.
     * @param int $cmid course module id.
     * @param string $eventtype normalised event type.
     * @param int $violationcount cumulative violation count.
     * @param int $penaltyuntil penalty end timestamp.
     * @param array $extra extra meta data.
     * @param int $now server time.
     * @return int new log id.
     */
    protected static function insert_log(\stdClass $attempt, \stdClass $quiz, int $cmid, string $eventtype,
            int $violationcount, int $penaltyuntil, array $extra, int $now): int {
        global $DB;

        $useragent = '';
        if (!empty($_SERVER['HTTP_USER_AGENT'])) {
            $useragent = \core_text::substr(clean_param($_SERVER['HTTP_USER_AGENT'], PARAM_TEXT), 0, 512);
        }

        $log = (object) [
            'userid' => (int) $attempt->userid,
            'courseid' => (int) $quiz->course,
            'cmid' => $cmid,
            'quizid' => (int) $quiz->id,
            'attemptid' => (int) $attempt->id,
            'eventtype' => $eventtype,
            'violationcount' => $violationcount,
            'penaltyuntil' => $penaltyuntil,
            'ipaddress' => getremoteaddr(),
            'useragent' => $useragent,
            'extra' => json_encode($extra, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'timecreated' => $now,
        ];

        return (int) $DB->insert_record('local_examguard_logs', $log);
    }

    /**
     * Sanitise the extra meta data before it is stored as JSON.
     *
     * @param array $extra raw meta data.
     * @return array
     */
    protected static function clean_extra(array $extra): array {
        $clean = [];
        foreach ($extra as $key => $value) {
            $key = clean_param((string) $key, PARAM_ALPHANUMEXT);
            if ($key === '') {
                continue;
            }
            if (is_array($value) || is_object($value)) {
                $value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            if (is_bool($value)) {
                $value = $value ? 1 : 0;
            }
            if ($value !== null && !is_scalar($value)) {
                continue;
            }
            $maxlen = ($key === 'client') ? 1024 : 255;
            $clean[$key] = is_string($value) ? \core_text::substr($value, 0, $maxlen) : $value;
        }
        return $clean;
    }

    /**
     * Build the JSON friendly result object for the browser.
     *
     * @param \stdClass $state penalty state row.
     * @param int $now server time.
     * @param bool $deduped whether the event was ignored as a duplicate.
     * @param bool $ignoredwhilelocked whether the event was ignored because a penalty is already active.
     * @return \stdClass
     */
    protected static function build_result(\stdClass $state, int $now, bool $deduped,
            bool $ignoredwhilelocked = false): \stdClass {
        $remaining = max(0, (int) $state->penaltyuntil - $now);
        return (object) [
            'violationcount'       => (int) $state->violationcount,
            'penaltyuntil'         => ($remaining > 0) ? (int) $state->penaltyuntil : 0,
            'remaining'            => $remaining,
            'frozenseconds'        => (int) $state->frozenseconds,
            'servernow'            => $now,
            'deduped'              => $deduped,
            'ignored_while_locked' => $ignoredwhilelocked,
        ];
    }

    /**
     * Log an event that must not extend the penalty, such as an attempt page
     * reload while the penalty is already active.
     *
     * @param \stdClass $attempt quiz_attempts row.
     * @param string $eventtype one of pageload or devtools.
     * @param array $extra extra meta data.
     * @return bool true when a log row was created.
     */
    public static function log_passive_event(\stdClass $attempt, string $eventtype, array $extra = []): bool {
        global $DB;

        if (!self::setting_bool('enabled', true)) {
            return false;
        }

        $eventtype = self::normalise_event_type($eventtype);
        if (!in_array($eventtype, [self::EVENT_PAGELOAD, self::EVENT_DEVTOOLS], true)) {
            return false;
        }

        $quiz = $DB->get_record('quiz', ['id' => $attempt->quiz]);
        if (!$quiz || self::get_quiz_config((int) $quiz->id) === null) {
            return false;
        }

        $now = time();
        $last = $DB->get_field_sql("SELECT MAX(timecreated)
                                      FROM {local_examguard_logs}
                                     WHERE attemptid = :attemptid AND eventtype = :eventtype",
            ['attemptid' => (int) $attempt->id, 'eventtype' => $eventtype]);

        // Avoid flooding the log when a student keeps reloading the page.
        if ($last && ($now - (int) $last) < 30) {
            return false;
        }

        $cm = get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course, false, IGNORE_MISSING);
        $state = self::get_state((int) $attempt->id, (int) $attempt->userid);

        self::insert_log($attempt, $quiz, $cm ? (int) $cm->id : 0, $eventtype,
            $state ? (int) $state->violationcount : 0,
            $state ? (int) $state->penaltyuntil : 0,
            self::clean_extra($extra), $now);

        return true;
    }

    /**
     * Generate a cryptographically secure random hex secret for a quiz's rotating Re-entry Token.
     *
     * @return string 32-character lowercase hex secret.
     */
    public static function generate_token_secret(): string {
        return bin2hex(random_bytes(16));
    }

    /**
     * Acquire a cluster-safe distributed lock for per-quiz token secret initialisation or rotation.
     *
     * @param int $quizid quiz id.
     * @param int $timeout lock timeout in seconds.
     * @return \core\lock\lock
     */
    protected static function acquire_quiz_secret_lock(int $quizid, int $timeout = 5): \core\lock\lock {
        $lockfactory = \core\lock\lock_config::get_lock_factory('local_examguard');
        $lock = $lockfactory->get_lock('quiz_secret_' . $quizid, $timeout);
        if (!$lock) {
            throw new \moodle_exception('errorunknown', 'local_examguard');
        }
        return $lock;
    }

    /**
     * Ensure the quiz's local_examguard_quiz row has a non-empty tokensecret and return it.
     *
     * Uses a distributed lock on first initialisation so multiple load-balanced nodes
     * always converge on the exact same secret.
     *
     * @param int $quizid quiz id.
     * @return string secret string, or empty string if no quiz config row exists.
     */
    public static function ensure_quiz_token_secret(int $quizid): string {
        global $DB;

        if ($quizid <= 0) {
            return '';
        }

        $cfg = $DB->get_record('local_examguard_quiz', ['quizid' => $quizid]);
        if (!$cfg) {
            return '';
        }
        if (!empty($cfg->tokensecret)) {
            return (string) $cfg->tokensecret;
        }

        $lock = self::acquire_quiz_secret_lock($quizid, 5);
        try {
            $cfg = $DB->get_record('local_examguard_quiz', ['quizid' => $quizid]);
            if (!$cfg) {
                return '';
            }
            if (!empty($cfg->tokensecret)) {
                return (string) $cfg->tokensecret;
            }
            $cfg->tokensecret = self::generate_token_secret();
            $cfg->timemodified = time();
            $DB->update_record('local_examguard_quiz', $cfg);
            return (string) $cfg->tokensecret;
        } finally {
            $lock->release();
        }
    }

    /**
     * Immediately rotate a quiz's tokensecret in the database so all prior tokens become invalid across all LB nodes.
     *
     * @param int $quizid quiz id.
     * @return string newly generated secret, or empty string if no quiz config row exists.
     */
    public static function rotate_quiz_token_secret(int $quizid): string {
        global $DB;

        if ($quizid <= 0) {
            return '';
        }

        $lock = self::acquire_quiz_secret_lock($quizid, 5);
        try {
            $cfg = $DB->get_record('local_examguard_quiz', ['quizid' => $quizid]);
            if (!$cfg) {
                return '';
            }
            $cfg->tokensecret = self::generate_token_secret();
            $cfg->timemodified = time();
            $DB->update_record('local_examguard_quiz', $cfg);
            return (string) $cfg->tokensecret;
        } finally {
            $lock->release();
        }
    }

    /**
     * Compute a deterministic 6-character Re-entry Token for a specific quiz, secret, and time bucket.
     *
     * Uses HMAC-SHA256 mapped onto TOKEN_ALPHABET (no ambiguous 0/1/I/L/O characters),
     * ensuring identical tokens across all load-balanced nodes without any cron job.
     *
     * @param int $quizid quiz id.
     * @param string $secret per-quiz token secret.
     * @param int $bucket floor(now / interval).
     * @return string 6-character uppercase token.
     */
    public static function compute_token_for_bucket(int $quizid, string $secret, int $bucket): string {
        $hmac = hash_hmac('sha256', $quizid . ':' . $bucket, $secret, true);
        $alphabet = self::TOKEN_ALPHABET;
        $alphalen = strlen($alphabet);
        $code = '';

        for ($i = 0; $i < self::TOKEN_LENGTH; $i++) {
            $offset = $i * 2;
            $val = (ord($hmac[$offset]) << 8) | ord($hmac[$offset + 1]);
            $code .= $alphabet[$val % $alphalen];
        }

        return $code;
    }

    /**
     * Return the currently active rotating Re-entry Token metadata for a quiz.
     *
     * @param int $quizid quiz id.
     * @param int|null $now optional server timestamp override (defaults to time()).
     * @return array{code:string,interval:int,bucket:int,expiresat:int,remaining:int,servernow:int}
     */
    public static function get_active_quiz_token(int $quizid, ?int $now = null): array {
        global $DB;

        $now = $now ?? time();
        $cfg = $DB->get_record('local_examguard_quiz', ['quizid' => $quizid]);
        $defaultinterval = max(
            self::MIN_TOKENINTERVAL,
            self::setting_int('tokeninterval', self::DEFAULT_TOKENINTERVAL)
        );
        $interval = ($cfg && isset($cfg->tokeninterval) && (int) $cfg->tokeninterval >= self::MIN_TOKENINTERVAL)
            ? (int) $cfg->tokeninterval
            : $defaultinterval;

        $secret = self::ensure_quiz_token_secret($quizid);
        $bucket = intdiv($now, $interval);
        $expiresat = ($bucket + 1) * $interval;
        $remaining = max(1, $expiresat - $now);
        $code = ($secret !== '') ? self::compute_token_for_bucket($quizid, $secret, $bucket) : '';

        return [
            'code'      => $code,
            'interval'  => $interval,
            'bucket'    => $bucket,
            'expiresat' => $expiresat,
            'remaining' => $remaining,
            'servernow' => $now,
        ];
    }

    /**
     * Verify a student-submitted Re-entry Token against the quiz's active bucket (and 20s boundary grace).
     *
     * Accepts the previous bucket ONLY during the first TOKEN_GRACE_SECONDS (20s) of a new bucket
     * so students finishing typing right at the rotation boundary are not rejected. Because manual
     * rotation replaces tokensecret, manually rotated tokens become invalid immediately even within
     * those 20 seconds.
     *
     * @param int $quizid quiz id.
     * @param string $inputcode raw user input.
     * @param int|null $now optional server timestamp override (defaults to time()).
     * @return bool true if the token is valid.
     */
    public static function verify_quiz_token(int $quizid, string $inputcode, ?int $now = null): bool {
        global $DB;

        $normalised = strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', $inputcode));
        if (strlen($normalised) !== self::TOKEN_LENGTH) {
            return false;
        }

        $cfg = $DB->get_record('local_examguard_quiz', ['quizid' => $quizid]);
        if (!$cfg || !(int) $cfg->enabled) {
            return false;
        }

        $secret = self::ensure_quiz_token_secret($quizid);
        if ($secret === '') {
            return false;
        }

        $now = $now ?? time();
        $defaultinterval = max(
            self::MIN_TOKENINTERVAL,
            self::setting_int('tokeninterval', self::DEFAULT_TOKENINTERVAL)
        );
        $interval = (isset($cfg->tokeninterval) && (int) $cfg->tokeninterval >= self::MIN_TOKENINTERVAL)
            ? (int) $cfg->tokeninterval
            : $defaultinterval;

        $bucket = intdiv($now, $interval);
        $currentcode = self::compute_token_for_bucket($quizid, $secret, $bucket);
        if (hash_equals($currentcode, $normalised)) {
            return true;
        }

        if (($now % $interval) < self::TOKEN_GRACE_SECONDS && $bucket > 0) {
            $prevcode = self::compute_token_for_bucket($quizid, $secret, $bucket - 1);
            if (hash_equals($prevcode, $normalised)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Record a server-side escape violation when a student leaves an active ExamGuard quiz page.
     *
     * Wrapped in a per-attempt distributed lock and delegated transaction (AUD-01).
     * Anti-snowball: if the attempt is already tokenlocked = 1, returns immediately without
     * incrementing violationcount or writing duplicate log rows.
     *
     * @param \stdClass $attempt quiz_attempts row.
     * @param \stdClass $quiz quiz row.
     * @param \stdClass $cm course module record.
     * @param int $userid student user id.
     * @param string $escapedto normalised destination path the student navigated to.
     * @param array $requestdiag optional HTTP request diagnostics (script, req_uri, method, sec_fetch_*).
     * @return array result metadata (recorded, already_locked, tokenlocked, tokenenabled, violationcount, penaltyuntil).
     */
    public static function record_attempt_leave(\stdClass $attempt, \stdClass $quiz, \stdClass $cm,
            int $userid, string $escapedto, array $requestdiag = []): array {
        global $DB;

        if (!self::setting_bool('enabled', true)) {
            return [
                'recorded'       => false,
                'already_locked' => false,
                'tokenlocked'    => false,
                'tokenenabled'   => false,
                'violationcount' => 0,
                'penaltyuntil'   => 0,
            ];
        }

        $quizcfg = self::get_quiz_config((int) $quiz->id);
        if ($quizcfg === null) {
            return [
                'recorded'       => false,
                'already_locked' => false,
                'tokenlocked'    => false,
                'tokenenabled'   => false,
                'violationcount' => 0,
                'penaltyuntil'   => 0,
            ];
        }

        $attemptid = (int) $attempt->id;
        $tokenenabled = !isset($quizcfg->tokenenabled) || ((int) $quizcfg->tokenenabled === 1);

        // Ensure the quiz has a token secret before acquiring the attempt lock to avoid nested locks.
        if ($tokenenabled) {
            self::ensure_quiz_token_secret((int) $quiz->id);
        }

        $cleanpath = \core_text::substr(clean_param($escapedto, PARAM_RAW_TRIMMED), 0, 255);

        $lock = self::acquire_attempt_lock($attemptid, $userid, 5);
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $now = time();
                $attemptstate = $DB->get_field('quiz_attempts', 'state', ['id' => $attemptid]);
                if ($attemptstate === false || (string) $attemptstate !== 'inprogress') {
                    $transaction->allow_commit();
                    return [
                        'recorded'       => false,
                        'already_locked' => false,
                        'tokenlocked'    => false,
                        'tokenenabled'   => $tokenenabled,
                        'violationcount' => 0,
                        'penaltyuntil'   => 0,
                    ];
                }

                $state = self::get_state($attemptid, $userid);

                // Anti-snowball: if already locked awaiting a Re-entry Token, never increment or spam logs.
                if ($state && (int) $state->tokenlocked === 1) {
                    $transaction->allow_commit();
                    return [
                        'recorded'       => false,
                        'already_locked' => true,
                        'tokenlocked'    => true,
                        'tokenenabled'   => $tokenenabled,
                        'violationcount' => (int) $state->violationcount,
                        'penaltyuntil'   => (int) $state->penaltyuntil,
                    ];
                }

                // Fallback mode without token: honour lock-pause if white-screen penalty is already active.
                if (!$tokenenabled && $state && (int) $state->penaltyuntil > $now) {
                    $transaction->allow_commit();
                    return [
                        'recorded'       => false,
                        'already_locked' => true,
                        'tokenlocked'    => false,
                        'tokenenabled'   => false,
                        'violationcount' => (int) $state->violationcount,
                        'penaltyuntil'   => (int) $state->penaltyuntil,
                    ];
                }

                $newcount = ($state ? (int) $state->violationcount : 0) + 1;
                $frozenseconds = $state ? (int) $state->frozenseconds : 0;
                $penaltyuntil = $state ? (int) $state->penaltyuntil : 0;
                $newtokenlocked = 0;
                $newtokenlocktime = 0;
                $diag = !empty($requestdiag) ? $requestdiag : hook_listener::collect_request_diagnostics();
                $extra = [
                    'escaped_to'     => $cleanpath,
                    'tokenlocked'    => 0,
                    'script'         => (string) ($diag['script'] ?? ''),
                    'req_uri'        => (string) ($diag['req_uri'] ?? ''),
                    'method'         => (string) ($diag['method'] ?? ''),
                    'sec_fetch_dest' => (string) ($diag['sec_fetch_dest'] ?? ''),
                    'sec_fetch_mode' => (string) ($diag['sec_fetch_mode'] ?? ''),
                    'sec_purpose'    => (string) ($diag['sec_purpose'] ?? ''),
                ];

                if ($tokenenabled) {
                    // Token gate mode: lock behind Re-entry Token without adding extra white-screen duration
                    // (preserving any existing penaltyuntil if one was already active).
                    $newtokenlocked = 1;
                    $newtokenlocktime = $now;
                    $extra['tokenlocked'] = 1;
                } else {
                    // Fallback mode when per-quiz tokenenabled == 0: apply standard white-screen penalty.
                    $penaltyseconds = max(1, (int) $quizcfg->penaltyseconds);
                    $maxpenalty = max(
                        $penaltyseconds,
                        (int) ($quizcfg->maxpenaltyseconds ?? self::setting_int('maxpenaltyseconds', self::DEFAULT_MAXPENALTYSECONDS))
                    );
                    $baseuntil = max($now, $penaltyuntil);
                    $rawnewuntil = $baseuntil + $penaltyseconds;
                    $maxuntil = $now + $maxpenalty;
                    $penaltyuntil = min($rawnewuntil, $maxuntil);
                    $actualadded = max(0, $penaltyuntil - $baseuntil);

                    $granted = 0;
                    $maxfrozen = (int) $quizcfg->freezetimermax;
                    if ($actualadded > 0 && !empty($quiz->timelimit) && self::setting_bool('freezetimer', true)) {
                        $room = ($maxfrozen > 0) ? max(0, $maxfrozen - $frozenseconds) : $actualadded;
                        $granted = (int) min($actualadded, $room);
                        $frozenseconds += $granted;
                    }
                    if ($granted > 0) {
                        $DB->execute("UPDATE {quiz_attempts}
                                         SET timestart = timestart + :grant
                                       WHERE id = :attemptid AND state = :attemptstate",
                            ['grant' => $granted, 'attemptid' => $attemptid, 'attemptstate' => 'inprogress']);
                    }
                    $extra['actual_added'] = $actualadded;
                    $extra['frozen_granted'] = $granted;
                }

                if ($state) {
                    $state->violationcount = $newcount;
                    $state->penaltyuntil = $penaltyuntil;
                    $state->frozenseconds = $frozenseconds;
                    $state->tokenlocked = $newtokenlocked;
                    $state->tokenlocktime = $newtokenlocktime;
                    $state->lastpenalty = $now;
                    $state->timemodified = $now;
                    $DB->update_record('local_examguard_penalty', $state);
                } else {
                    $state = (object) [
                        'userid'         => $userid,
                        'courseid'       => (int) $quiz->course,
                        'cmid'           => (int) $cm->id,
                        'quizid'         => (int) $quiz->id,
                        'attemptid'      => $attemptid,
                        'violationcount' => $newcount,
                        'penaltyuntil'   => $penaltyuntil,
                        'frozenseconds'  => $frozenseconds,
                        'firstpenalty'   => $now,
                        'lastpenalty'    => $now,
                        'tokenlocked'    => $newtokenlocked,
                        'tokenlocktime'  => $newtokenlocktime,
                        'timecreated'    => $now,
                        'timemodified'   => $now,
                    ];
                    $state->id = $DB->insert_record('local_examguard_penalty', $state);
                }

                self::insert_log(
                    $attempt,
                    $quiz,
                    (int) $cm->id,
                    self::EVENT_ATTEMPTLEAVE,
                    $newcount,
                    $penaltyuntil,
                    self::clean_extra($extra),
                    $now
                );

                $transaction->allow_commit();
                return [
                    'recorded'       => true,
                    'already_locked' => false,
                    'tokenlocked'    => (bool) $newtokenlocked,
                    'tokenenabled'   => $tokenenabled,
                    'violationcount' => $newcount,
                    'penaltyuntil'   => $penaltyuntil,
                ];
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Unlock a token-locked attempt after verifying the rotating Re-entry Token.
     *
     * Logs an audit row with eventtype = 'tokenunlock' without incrementing violationcount.
     *
     * @param int $attemptid quiz attempt id.
     * @param int $userid student user id.
     * @param string $inputcode user-entered Re-entry Token.
     * @param int|null $now optional server timestamp override (defaults to time()).
     * @return array{unlocked:bool,reason:string,already_unlocked?:bool}
     */
    public static function unlock_attempt_with_token(int $attemptid, int $userid, string $inputcode,
            ?int $now = null): array {
        global $DB;

        if ($attemptid <= 0 || $userid <= 0) {
            return ['unlocked' => false, 'reason' => 'invalidattempt'];
        }

        $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid]);
        if (!$attempt || (int) $attempt->userid !== $userid || (string) $attempt->state !== 'inprogress') {
            return ['unlocked' => false, 'reason' => 'invalidattempt'];
        }

        if (!self::verify_quiz_token((int) $attempt->quiz, $inputcode, $now)) {
            return ['unlocked' => false, 'reason' => 'invalidtoken'];
        }

        $quiz = $DB->get_record('quiz', ['id' => $attempt->quiz]);
        if (!$quiz) {
            return ['unlocked' => false, 'reason' => 'invalidattempt'];
        }

        $lock = self::acquire_attempt_lock($attemptid, $userid, 5);
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $ts = $now ?? time();
                $state = self::get_state($attemptid, $userid);
                if (!$state || (int) $state->tokenlocked !== 1) {
                    $transaction->allow_commit();
                    return ['unlocked' => true, 'reason' => 'ok', 'already_unlocked' => true];
                }

                $state->tokenlocked = 0;
                $state->tokenlocktime = 0;
                $state->timemodified = $ts;
                $DB->update_record('local_examguard_penalty', $state);

                $cmid = !empty($state->cmid) ? (int) $state->cmid : 0;
                if ($cmid <= 0) {
                    $cm = get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course, false, IGNORE_MISSING);
                    $cmid = $cm ? (int) $cm->id : 0;
                }

                self::insert_log(
                    $attempt,
                    $quiz,
                    $cmid,
                    self::EVENT_TOKENUNLOCK,
                    (int) $state->violationcount,
                    (int) $state->penaltyuntil,
                    ['action' => 'tokenunlock'],
                    $ts
                );

                $transaction->allow_commit();
                return ['unlocked' => true, 'reason' => 'ok', 'already_unlocked' => false];
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Check whether a user has permission to open the Live Token Monitor page/API.
     *
     * @param int $userid user id to check.
     * @param int $courseid optional course id (0 for multi-course system view).
     * @return bool true if the user is allowed to monitor tokens in the given scope.
     */
    public static function user_can_access_token_monitor(int $userid, int $courseid = 0): bool {
        if ($userid <= 0 || isguestuser($userid)) {
            return false;
        }
        if (is_siteadmin($userid)) {
            return true;
        }

        if ($courseid > 0) {
            $coursecontext = \context_course::instance($courseid, IGNORE_MISSING);
            if (!$coursecontext) {
                return false;
            }
            return has_capability('local/examguard:viewreport', $coursecontext, $userid)
                || has_capability('local/examguard:manage', $coursecontext, $userid);
        }

        $syscontext = \context_system::instance();
        if (has_capability('local/examguard:viewall', $syscontext, $userid)
                || has_capability('local/examguard:viewreport', $syscontext, $userid)
                || has_capability('local/examguard:manage', $syscontext, $userid)) {
            return true;
        }

        $viewcourses = get_user_capability_course('local/examguard:viewreport', $userid, true, '', '', 1);
        if (!empty($viewcourses)) {
            return true;
        }
        $managecourses = get_user_capability_course('local/examguard:manage', $userid, true, '', '', 1);
        if (!empty($managecourses)) {
            return true;
        }

        // Fallback for module-level capability overrides on any active monitored quiz.
        $monitored = self::get_monitored_quizzes_with_tokens($userid, 0, false);
        return !empty($monitored);
    }

    /**
     * Sanitise a CSV string, single integer, or array of course IDs into unique positive integers.
     *
     * @param array|string|int|null $raw raw course IDs input.
     * @return int[] list of unique positive course IDs.
     */
    public static function normalise_course_ids($raw): array {
        if (is_int($raw)) {
            return ($raw > 0) ? [$raw] : [];
        }
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') {
                return [];
            }
            $parts = explode(',', $raw);
        } else if (is_array($raw)) {
            $parts = $raw;
        } else {
            return [];
        }

        $clean = [];
        foreach ($parts as $val) {
            if (is_int($val)) {
                $id = $val;
            } else if (is_string($val)) {
                $trimmed = trim($val);
                if ($trimmed === '' || !ctype_digit($trimmed)) {
                    continue;
                }
                $id = (int) $trimmed;
            } else {
                continue;
            }
            if ($id > 0) {
                $clean[$id] = $id;
            }
        }

        return array_values($clean);
    }

    /**
     * Fetch all active ExamGuard token-enabled quizzes that a user is permitted to monitor,
     * enriched with live rotating token metadata and real-time locked/in-progress counts.
     *
     * Strictly checks per-quiz module capabilities (local/examguard:viewreport or
     * local/examguard:manage, or site admin) so students and teachers from other courses
     * never receive tokens outside their authorised scope.
     *
     * @param int $userid user id requesting the monitored quiz list.
     * @param int $courseid optional single course filter (0 = all permitted courses).
     * @param bool $onlyongoing when true, limit to quizzes within the active exam window or with in-progress attempts.
     * @param array $courseids optional list of course IDs to filter by (empty = no multi-course restriction).
     * @param int|null $now optional server timestamp override (defaults to time()).
     * @return array list of associative arrays describing each permitted monitored quiz.
     */
    public static function get_monitored_quizzes_with_tokens(int $userid, int $courseid = 0,
            bool $onlyongoing = false, array $courseids = [], ?int $now = null): array {
        global $DB;

        if ($userid <= 0 || isguestuser($userid)) {
            return [];
        }
        if (!self::setting_bool('enabled', true)) {
            return [];
        }

        $filtercourseids = self::normalise_course_ids($courseids);
        if ($courseid > 0) {
            if (!empty($filtercourseids) && !in_array($courseid, $filtercourseids, true)) {
                return [];
            }
            $filtercourseids = [$courseid];
        }

        $now = $now ?? time();
        $params = [
            'modname' => 'quiz',
        ];
        $where = "eq.enabled = 1
                  AND eq.tokenenabled = 1
                  AND c.visible = 1
                  AND cm.visible = 1
                  AND cm.deletioninprogress = 0";

        $courseidset = null;
        if (!empty($filtercourseids)) {
            $courseidset = array_fill_keys($filtercourseids, true);
            if (count($filtercourseids) === 1) {
                $where .= " AND q.course = :courseid";
                $params['courseid'] = $filtercourseids[0];
            } else if (count($filtercourseids) <= 500) {
                list($cinsql, $cinparams) = $DB->get_in_or_equal($filtercourseids, SQL_PARAMS_NAMED, 'fcid');
                $where .= " AND q.course $cinsql";
                $params = array_merge($params, $cinparams);
            }
        }

        if ($onlyongoing) {
            $where .= " AND (
                ((q.timeopen = 0 OR q.timeopen <= :openwindow) AND (q.timeclose = 0 OR q.timeclose >= :closewindow))
                OR EXISTS (
                    SELECT 1
                      FROM {quiz_attempts} qa
                     WHERE qa.quiz = q.id
                       AND qa.state = :inprogressstate
                       AND qa.preview = 0
                )
            )";
            $params['openwindow'] = $now + 900;
            $params['closewindow'] = $now - 300;
            $params['inprogressstate'] = 'inprogress';
        }

        $sql = "SELECT cm.id AS cmid,
                       q.id AS quizid,
                       q.name AS quizname,
                       q.timeopen,
                       q.timeclose,
                       c.id AS courseid,
                       c.fullname AS coursename,
                       c.shortname AS course_shortname
                  FROM {local_examguard_quiz} eq
                  JOIN {quiz} q ON q.id = eq.quizid
                  JOIN {course} c ON c.id = q.course
                  JOIN {modules} m ON m.name = :modname
                  JOIN {course_modules} cm ON cm.module = m.id
                                          AND cm.instance = q.id
                                          AND cm.course = q.course
                 WHERE $where
              ORDER BY c.fullname ASC, q.name ASC, q.id ASC";

        $rows = $DB->get_records_sql($sql, $params);
        if (empty($rows)) {
            return [];
        }

        $issiteadmin = is_siteadmin($userid);
        $permitted = [];
        $quizids = [];

        foreach ($rows as $row) {
            if ($courseidset !== null && !isset($courseidset[(int) $row->courseid])) {
                continue;
            }

            $cmid = (int) $row->cmid;
            $modcontext = \context_module::instance($cmid, IGNORE_MISSING);
            if (!$modcontext) {
                continue;
            }

            $canmanage = $issiteadmin || has_capability('local/examguard:manage', $modcontext, $userid);
            $canview = $canmanage || has_capability('local/examguard:viewreport', $modcontext, $userid);
            if (!$canview) {
                continue;
            }

            $row->modcontext = $modcontext;
            $row->canmanage = $canmanage;
            $permitted[] = $row;
            $quizids[] = (int) $row->quizid;
        }

        if (empty($permitted)) {
            return [];
        }

        $lockedcounts = [];
        $activecounts = [];

        foreach (array_chunk(array_values(array_unique($quizids)), 500) as $idchunk) {
            list($lockinsql, $lockinparams) = $DB->get_in_or_equal($idchunk, SQL_PARAMS_NAMED, 'lqid');
            $lockinparams['locknow'] = $now;
            $locksql = "SELECT p.quizid, COUNT(DISTINCT p.userid) AS cnt
                          FROM {local_examguard_penalty} p
                         WHERE p.quizid $lockinsql
                           AND (p.penaltyuntil > :locknow OR p.tokenlocked = 1)
                      GROUP BY p.quizid";
            $lockrows = $DB->get_records_sql($locksql, $lockinparams);
            foreach ($lockrows as $lr) {
                $lockedcounts[(int) $lr->quizid] = (int) $lr->cnt;
            }

            list($actinsql, $actinparams) = $DB->get_in_or_equal($idchunk, SQL_PARAMS_NAMED, 'aqid');
            $actinparams['actstate'] = 'inprogress';
            $actsql = "SELECT qa.quiz AS quizid, COUNT(qa.id) AS cnt
                         FROM {quiz_attempts} qa
                        WHERE qa.quiz $actinsql
                          AND qa.state = :actstate
                          AND qa.preview = 0
                     GROUP BY qa.quiz";
            $actrows = $DB->get_records_sql($actsql, $actinparams);
            foreach ($actrows as $ar) {
                $activecounts[(int) $ar->quizid] = (int) $ar->cnt;
            }
        }

        $result = [];
        foreach ($permitted as $row) {
            $qid = (int) $row->quizid;
            $cid = (int) $row->courseid;
            $coursecontext = \context_course::instance($cid, IGNORE_MISSING) ?: $row->modcontext;
            $token = self::get_active_quiz_token($qid, $now);

            $result[] = [
                'cmid'               => (int) $row->cmid,
                'quizid'             => $qid,
                'quizname'           => format_string($row->quizname, true, ['context' => $row->modcontext]),
                'courseid'           => $cid,
                'coursename'         => format_string($row->coursename, true, ['context' => $coursecontext]),
                'course_shortname'   => format_string($row->course_shortname, true, ['context' => $coursecontext]),
                'timeopen'           => (int) $row->timeopen,
                'timeclose'          => (int) $row->timeclose,
                'code'               => $token['code'],
                'interval'           => (int) $token['interval'],
                'intervaltext'       => format_time((int) $token['interval']),
                'bucket'             => (int) $token['bucket'],
                'expiresat'          => (int) $token['expiresat'],
                'remaining'          => (int) $token['remaining'],
                'servernow'          => (int) $token['servernow'],
                'lockedcount'        => $lockedcounts[$qid] ?? 0,
                'activeattemptcount' => $activecounts[$qid] ?? 0,
                'canmanage'          => (bool) $row->canmanage,
            ];
        }

        return $result;
    }

    /**
     * Format a duration in seconds into a human-readable string such as "120 dtk (02:00)" or "0 dtk".
     *
     * @param int $seconds duration in seconds (negative values are clamped to 0).
     * @param bool $withclock whether to append the MM:SS (or HH:MM:SS) representation when > 0.
     * @param string|null $lang optional explicit language ('id' or 'en'); null uses active Moodle language.
     * @return string localised formatted duration.
     */
    public static function format_duration_seconds(int $seconds, bool $withclock = true, ?string $lang = null): string {
        $secs = max(0, $seconds);
        if ($secs === 0 || !$withclock) {
            return ($lang !== null)
                ? lang_helper::get_string('duration_seconds_short', $lang, $secs)
                : get_string('duration_seconds_short', 'local_examguard', $secs);
        }

        $h = (int) floor($secs / 3600);
        $m = (int) floor(($secs % 3600) / 60);
        $s = $secs % 60;
        $clock = ($h > 0)
            ? sprintf('%02d:%02d:%02d', $h, $m, $s)
            : sprintf('%02d:%02d', $m, $s);

        $a = (object) [
            'seconds' => $secs,
            'clock'   => $clock,
        ];
        return ($lang !== null)
            ? lang_helper::get_string('duration_seconds_clock', $lang, $a)
            : get_string('duration_seconds_clock', 'local_examguard', $a);
    }

    /**
     * Compute per-attempt and per-log page-leave / token-lock durations in bulk (no N+1).
     *
     * Pairs each 'attemptleave' log row chronologically with the next 'tokenunlock' log
     * (or a 'manualreset' log that cleared a token lock) on the same attempt. If the attempt
     * is still tokenlocked = 1, the active lock duration is calculated up to $now using
     * penalty.tokenlocktime (falling back safely to the unpaired attemptleave.timecreated
     * when tokenlocktime is empty/0).
     *
     * @param int[] $attemptids list of quiz attempt IDs.
     * @param int|null $now optional server timestamp override (defaults to time()).
     * @return array{by_attempt:array<int,array>,by_log:array<int,array>}
     */
    public static function get_token_lock_durations_for_attempts(array $attemptids, ?int $now = null): array {
        global $DB;

        $cleanids = array_values(array_unique(array_filter(array_map('intval', $attemptids), static function(int $id): bool {
            return $id > 0;
        })));
        if (empty($cleanids)) {
            return ['by_attempt' => [], 'by_log' => []];
        }

        $now = $now ?? time();
        $logsbykey = [];
        $penaltiesbykey = [];
        $eventtypes = [self::EVENT_ATTEMPTLEAVE, self::EVENT_TOKENUNLOCK, self::EVENT_MANUALRESET];

        foreach (array_chunk($cleanids, 500) as $idchunk) {
            list($attinsql, $attparams) = $DB->get_in_or_equal($idchunk, SQL_PARAMS_NAMED, 'datt');
            list($evinsql, $evparams) = $DB->get_in_or_equal($eventtypes, SQL_PARAMS_NAMED, 'devt');

            $logsql = "SELECT id, userid, quizid, attemptid, eventtype, extra, timecreated
                         FROM {local_examguard_logs}
                        WHERE attemptid $attinsql
                          AND eventtype $evinsql
                     ORDER BY attemptid ASC, userid ASC, timecreated ASC, id ASC";
            $logrs = $DB->get_recordset_sql($logsql, array_merge($attparams, $evparams));
            try {
                foreach ($logrs as $rec) {
                    $key = (int) $rec->attemptid . ':' . (int) $rec->userid;
                    $logsbykey[$key][] = $rec;
                }
            } finally {
                $logrs->close();
            }

            list($peninsql, $penparams) = $DB->get_in_or_equal($idchunk, SQL_PARAMS_NAMED, 'dpen');
            $pensql = "SELECT id, userid, quizid, attemptid, tokenlocked, tokenlocktime
                         FROM {local_examguard_penalty}
                        WHERE attemptid $peninsql";
            $penrs = $DB->get_recordset_sql($pensql, $penparams);
            try {
                foreach ($penrs as $pen) {
                    $key = (int) $pen->attemptid . ':' . (int) $pen->userid;
                    $penaltiesbykey[$key] = $pen;
                }
            } finally {
                $penrs->close();
            }
        }

        $computed = self::compute_token_lock_durations_from_groups($logsbykey, $penaltiesbykey, $now);

        $byattempt = [];
        foreach ($computed['by_attempt_user'] as $entry) {
            $aid = (int) $entry['attemptid'];
            if (!isset($byattempt[$aid])) {
                $byattempt[$aid] = [
                    'seconds'      => (int) $entry['seconds'],
                    'events'       => (int) $entry['events'],
                    'active'       => (bool) $entry['active'],
                    'active_since' => (int) $entry['active_since'],
                    'active_secs'  => (int) $entry['active_secs'],
                ];
            } else {
                $byattempt[$aid]['seconds'] += (int) $entry['seconds'];
                $byattempt[$aid]['events'] += (int) $entry['events'];
                if (!empty($entry['active'])) {
                    $byattempt[$aid]['active'] = true;
                    $byattempt[$aid]['active_since'] = (int) $entry['active_since'];
                    $byattempt[$aid]['active_secs'] = (int) $entry['active_secs'];
                }
            }
        }

        return [
            'by_attempt' => $byattempt,
            'by_log'     => $computed['by_log'],
        ];
    }

    /**
     * Resolve the server epoch timestamp when the current Re-entry Token lock began for an attempt.
     *
     * Priority order:
     * 1. Latest 'attemptleave' log timecreated for this attempt/user (if available).
     * 2. Penalty state tokenlocktime (if > 0).
     * 3. Current server time ($now / time()) as safe fallback.
     *
     * @param int $attemptid quiz attempt ID.
     * @param int $userid student user ID.
     * @param \stdClass|null $state optional already-loaded local_examguard_penalty row.
     * @param int|null $now optional server timestamp override (defaults to time()).
     * @return int server UNIX timestamp representing when the active lock began.
     */
    public static function get_active_token_lock_since(int $attemptid, int $userid,
            ?\stdClass $state = null, ?int $now = null): int {
        global $DB;

        $ts = $now ?? time();
        if ($attemptid <= 0 || $userid <= 0) {
            return $ts;
        }

        // 1. Latest 'attemptleave' log timecreated for this attempt and user.
        $latestleave = $DB->get_field_sql(
            "SELECT MAX(timecreated)
               FROM {local_examguard_logs}
              WHERE attemptid = :attemptid
                AND userid = :userid
                AND eventtype = :eventtype",
            [
                'attemptid' => $attemptid,
                'userid'    => $userid,
                'eventtype' => self::EVENT_ATTEMPTLEAVE,
            ]
        );
        if ($latestleave !== false && $latestleave !== null && (int) $latestleave > 0) {
            return (int) $latestleave;
        }

        // 2. Fallback to tokenlocktime in local_examguard_penalty.
        if ($state === null) {
            $state = self::get_state($attemptid, $userid);
        }
        if ($state && !empty($state->tokenlocktime) && (int) $state->tokenlocktime > 0) {
            return (int) $state->tokenlocktime;
        }

        // 3. Final fallback to current server time.
        return $ts;
    }

    /**
     * Convenience helper returning token-lock duration summary for a single quiz attempt.
     *
     * @param int $attemptid quiz attempt ID.
     * @param int|null $now optional server timestamp override (defaults to time()).
     * @return array{seconds:int,events:int,active:bool,active_since:int,active_secs:int}
     */
    public static function get_attempt_token_lock_duration(int $attemptid, ?int $now = null): array {
        if ($attemptid <= 0) {
            return [
                'seconds'      => 0,
                'events'       => 0,
                'active'       => false,
                'active_since' => 0,
                'active_secs'  => 0,
            ];
        }

        $data = self::get_token_lock_durations_for_attempts([$attemptid], $now);
        return $data['by_attempt'][$attemptid] ?? [
            'seconds'      => 0,
            'events'       => 0,
            'active'       => false,
            'active_since' => 0,
            'active_secs'  => 0,
        ];
    }

    /**
     * Bulk-aggregate page-leave / token-lock durations keyed by [userid][quizid] (no N+1).
     *
     * Intended for Excel export and course-wide summaries. Sums all closed lock intervals
     * (attemptleave -> tokenunlock / token-clearing manualreset) plus any currently active
     * tokenlocked = 1 interval (counted up to $now) across all attempts of a student in a quiz.
     *
     * @param int[] $quizids list of quiz IDs.
     * @param int[] $userids optional list of user IDs to restrict the scan (empty = all users).
     * @param int $courseid optional course ID filter (0 = all courses).
     * @param int|null $now optional server timestamp override (defaults to time()).
     * @return array<int, array<int, array{seconds:int,events:int,active:bool}>>
     */
    public static function get_token_lock_durations_by_user_quiz(array $quizids, array $userids = [],
            int $courseid = 0, ?int $now = null): array {
        global $DB;

        $cleanquizids = array_values(array_unique(array_filter(array_map('intval', $quizids), static function(int $id): bool {
            return $id > 0;
        })));
        if (empty($cleanquizids)) {
            return [];
        }

        $cleanuserids = array_values(array_unique(array_filter(array_map('intval', $userids), static function(int $id): bool {
            return $id > 0;
        })));
        $userchunks = !empty($cleanuserids) ? array_chunk($cleanuserids, 500) : [null];

        $now = $now ?? time();
        $logsbykey = [];
        $penaltiesbykey = [];
        $eventtypes = [self::EVENT_ATTEMPTLEAVE, self::EVENT_TOKENUNLOCK, self::EVENT_MANUALRESET];

        foreach (array_chunk($cleanquizids, 500) as $quizchunk) {
            list($qinsql, $qparams) = $DB->get_in_or_equal($quizchunk, SQL_PARAMS_NAMED, 'dqz');
            list($evinsql, $evparams) = $DB->get_in_or_equal($eventtypes, SQL_PARAMS_NAMED, 'dqev');

            foreach ($userchunks as $uchunk) {
                $logwhere = "quizid $qinsql AND eventtype $evinsql";
                $logparams = array_merge($qparams, $evparams);
                if ($courseid > 0) {
                    $logwhere .= " AND courseid = :dqcourse";
                    $logparams['dqcourse'] = $courseid;
                }
                if ($uchunk !== null) {
                    list($uinsql, $uparams) = $DB->get_in_or_equal($uchunk, SQL_PARAMS_NAMED, 'dqu');
                    $logwhere .= " AND userid $uinsql";
                    $logparams = array_merge($logparams, $uparams);
                }

                $logsql = "SELECT id, userid, quizid, attemptid, eventtype, extra, timecreated
                             FROM {local_examguard_logs}
                            WHERE $logwhere
                         ORDER BY userid ASC, quizid ASC, attemptid ASC, timecreated ASC, id ASC";
                $logrs = $DB->get_recordset_sql($logsql, $logparams);
                try {
                    foreach ($logrs as $rec) {
                        $key = (int) $rec->attemptid . ':' . (int) $rec->userid;
                        $logsbykey[$key][] = $rec;
                    }
                } finally {
                    $logrs->close();
                }

                list($pqinsql, $pqparams) = $DB->get_in_or_equal($quizchunk, SQL_PARAMS_NAMED, 'dpqz');
                $penwhere = "quizid $pqinsql AND (tokenlocked = 1 OR tokenlocktime > 0)";
                $penparams = $pqparams;
                if ($courseid > 0) {
                    $penwhere .= " AND courseid = :dpcourse";
                    $penparams['dpcourse'] = $courseid;
                }
                if ($uchunk !== null) {
                    list($puinsql, $puparams) = $DB->get_in_or_equal($uchunk, SQL_PARAMS_NAMED, 'dpqu');
                    $penwhere .= " AND userid $puinsql";
                    $penparams = array_merge($penparams, $puparams);
                }

                $pensql = "SELECT id, userid, quizid, attemptid, tokenlocked, tokenlocktime
                             FROM {local_examguard_penalty}
                            WHERE $penwhere";
                $penrs = $DB->get_recordset_sql($pensql, $penparams);
                try {
                    foreach ($penrs as $pen) {
                        $key = (int) $pen->attemptid . ':' . (int) $pen->userid;
                        $penaltiesbykey[$key] = $pen;
                    }
                } finally {
                    $penrs->close();
                }
            }
        }

        $computed = self::compute_token_lock_durations_from_groups($logsbykey, $penaltiesbykey, $now);

        $summary = [];
        foreach ($computed['by_attempt_user'] as $entry) {
            $uid = (int) $entry['userid'];
            $qid = (int) $entry['quizid'];
            if ($uid <= 0 || $qid <= 0) {
                continue;
            }
            if (!isset($summary[$uid][$qid])) {
                $summary[$uid][$qid] = [
                    'seconds' => 0,
                    'events'  => 0,
                    'active'  => false,
                ];
            }
            $summary[$uid][$qid]['seconds'] += (int) $entry['seconds'];
            $summary[$uid][$qid]['events'] += (int) $entry['events'];
            if (!empty($entry['active'])) {
                $summary[$uid][$qid]['active'] = true;
            }
        }

        return $summary;
    }

    /**
     * Core deterministic state machine pairing attemptleave -> tokenunlock / manualreset
     * and active tokenlocked intervals from grouped log & penalty records.
     *
     * @param array<string, \stdClass[]> $logsbykey logs keyed by "attemptid:userid" in chronological order.
     * @param array<string, \stdClass> $penaltiesbykey penalty rows keyed by "attemptid:userid".
     * @param int $now server timestamp used for currently active token locks.
     * @return array{by_attempt_user:array<string,array>,by_log:array<int,array>}
     */
    protected static function compute_token_lock_durations_from_groups(array $logsbykey,
            array $penaltiesbykey, int $now): array {
        $allkeys = array_values(array_unique(array_merge(array_keys($logsbykey), array_keys($penaltiesbykey))));
        $byattemptuser = [];
        $bylog = [];

        foreach ($allkeys as $key) {
            $logs = $logsbykey[$key] ?? [];
            $pen = $penaltiesbykey[$key] ?? null;

            $attemptid = 0;
            $userid = 0;
            $quizid = 0;
            if ($pen) {
                $attemptid = (int) $pen->attemptid;
                $userid = (int) $pen->userid;
                $quizid = (int) $pen->quizid;
            } else if (!empty($logs)) {
                $attemptid = (int) $logs[0]->attemptid;
                $userid = (int) $logs[0]->userid;
                $quizid = (int) $logs[0]->quizid;
            }

            $totalseconds = 0;
            $events = 0;
            $isactive = false;
            $activesince = 0;
            $activesecs = 0;
            $openleave = null;

            foreach ($logs as $log) {
                $evtype = (string) $log->eventtype;
                $logid = (int) $log->id;
                $ts = (int) $log->timecreated;
                $extra = null;
                if (!empty($log->extra) && is_string($log->extra)) {
                    $decoded = json_decode($log->extra, true);
                    if (is_array($decoded)) {
                        $extra = $decoded;
                    }
                }

                if ($evtype === self::EVENT_ATTEMPTLEAVE) {
                    // Skip fallback non-token leaves that explicitly recorded tokenlocked = 0.
                    if (is_array($extra) && array_key_exists('tokenlocked', $extra) && (int) $extra['tokenlocked'] === 0) {
                        $bylog[$logid] = [
                            'seconds' => 0,
                            'active'  => false,
                            'start'   => $ts,
                            'end'     => 0,
                        ];
                        continue;
                    }
                    if ($openleave === null) {
                        $openleave = $log;
                    }
                } else if ($evtype === self::EVENT_TOKENUNLOCK) {
                    if ($openleave !== null) {
                        $start = (int) $openleave->timecreated;
                        $dur = max(0, $ts - $start);
                        $bylog[(int) $openleave->id] = [
                            'seconds' => $dur,
                            'active'  => false,
                            'start'   => $start,
                            'end'     => $ts,
                        ];
                        $bylog[$logid] = [
                            'seconds' => $dur,
                            'active'  => false,
                            'start'   => $start,
                            'end'     => $ts,
                        ];
                        $totalseconds += $dur;
                        $events++;
                        $openleave = null;
                    } else {
                        $bylog[$logid] = [
                            'seconds' => 0,
                            'active'  => false,
                            'start'   => 0,
                            'end'     => $ts,
                        ];
                    }
                } else if ($evtype === self::EVENT_MANUALRESET) {
                    $clearedtoken = is_array($extra) && !empty($extra['cleared_tokenlock']);
                    if ($clearedtoken && $openleave !== null) {
                        $start = (int) $openleave->timecreated;
                        $dur = max(0, $ts - $start);
                        $bylog[(int) $openleave->id] = [
                            'seconds' => $dur,
                            'active'  => false,
                            'start'   => $start,
                            'end'     => $ts,
                        ];
                        $bylog[$logid] = [
                            'seconds' => $dur,
                            'active'  => false,
                            'start'   => $start,
                            'end'     => $ts,
                        ];
                        $totalseconds += $dur;
                        $events++;
                        $openleave = null;
                    }
                }
            }

            // Handle currently active token lock (tokenlocked = 1).
            if ($pen && (int) ($pen->tokenlocked ?? 0) === 1) {
                $penstart = (int) ($pen->tokenlocktime ?? 0);
                if ($penstart > 0) {
                    $start = $penstart;
                } else if ($openleave !== null) {
                    $start = (int) $openleave->timecreated;
                } else {
                    $start = 0;
                }

                if ($start > 0) {
                    $activesecs = max(0, $now - $start);
                    $totalseconds += $activesecs;
                    $events++;
                    $isactive = true;
                    $activesince = $start;
                    if ($openleave !== null) {
                        $bylog[(int) $openleave->id] = [
                            'seconds' => $activesecs,
                            'active'  => true,
                            'start'   => $start,
                            'end'     => $now,
                        ];
                        $openleave = null;
                    }
                }
            }

            // Safe fallback when an attemptleave has no tokenunlock partner and is no longer locked.
            if ($openleave !== null) {
                $bylog[(int) $openleave->id] = [
                    'seconds' => 0,
                    'active'  => false,
                    'start'   => (int) $openleave->timecreated,
                    'end'     => 0,
                ];
            }

            $byattemptuser[$key] = [
                'attemptid'    => $attemptid,
                'userid'       => $userid,
                'quizid'       => $quizid,
                'seconds'      => $totalseconds,
                'events'       => $events,
                'active'       => $isactive,
                'active_since' => $activesince,
                'active_secs'  => $activesecs,
            ];
        }

        return [
            'by_attempt_user' => $byattemptuser,
            'by_log'          => $bylog,
        ];
    }

    /**
     * Fetch all currently locked attempts (penaltyuntil > time()) with user and quiz info.
     *
     * Supports filtering by courseid, quizid and case-insensitive search against
     * full name, username, email or idnumber.
     *
     * @param int $courseid optional course filter (0 = all).
     * @param int $quizid optional quiz filter (0 = all).
     * @param string $search optional text search.
     * @return array list of active lock records.
     */
    public static function get_active_locked_penalties(int $courseid = 0, int $quizid = 0, string $search = ''): array {
        global $DB;

        $now = time();
        $where = '(p.penaltyuntil > :now OR p.tokenlocked = 1)';
        $params = ['now' => $now];

        if ($courseid > 0) {
            $where .= ' AND p.courseid = :courseid';
            $params['courseid'] = $courseid;
        }
        if ($quizid > 0) {
            $where .= ' AND p.quizid = :quizid';
            $params['quizid'] = $quizid;
        }
        $search = trim($search);
        if ($search !== '') {
            $like = '%' . $DB->sql_like_escape($search) . '%';
            $where .= ' AND ('
                . $DB->sql_like($DB->sql_fullname('u.firstname', 'u.lastname'), ':qfullname', false)
                . ' OR ' . $DB->sql_like('u.username', ':qusername', false)
                . ' OR ' . $DB->sql_like('u.email', ':qemail', false)
                . ' OR ' . $DB->sql_like('u.idnumber', ':qidnumber', false)
                . ')';
            $params['qfullname'] = $like;
            $params['qusername'] = $like;
            $params['qemail'] = $like;
            $params['qidnumber'] = $like;
        }

        $sql = "SELECT p.id, p.attemptid, p.userid, p.courseid, p.cmid, p.quizid,
                       p.violationcount, p.penaltyuntil, p.frozenseconds, p.lastpenalty,
                       p.tokenlocked, p.tokenlocktime,
                       u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic,
                       u.middlename, u.alternatename, u.username, u.email, u.idnumber,
                       q.name AS quizname, c.fullname AS coursename
                  FROM {local_examguard_penalty} p
                  JOIN {user} u ON u.id = p.userid
                  JOIN {quiz} q ON q.id = p.quizid
                  JOIN {course} c ON c.id = p.courseid
                 WHERE $where
              ORDER BY p.tokenlocked DESC, p.penaltyuntil DESC, p.tokenlocktime DESC, u.lastname ASC, u.firstname ASC";

        $records = $DB->get_records_sql($sql, $params);
        $result = [];
        foreach ($records as $record) {
            $record->remaining = max(0, (int) $record->penaltyuntil - $now);
            $record->tokenlocked = (int) ($record->tokenlocked ?? 0);
            $record->tokenlocktime = (int) ($record->tokenlocktime ?? 0);
            $result[] = $record;
        }

        return $result;
    }

    /**
     * Count all currently locked attempts (white-screen penalty OR awaiting Re-entry Token)
     * matching the optional courseid/quizid filter.
     *
     * Uses a lightweight indexed COUNT query without joining user/quiz/course tables.
     *
     * @param int $courseid optional course filter (0 = all).
     * @param int $quizid optional quiz filter (0 = all).
     * @return int number of currently active locks.
     */
    public static function count_active_locked_penalties(int $courseid = 0, int $quizid = 0): int {
        global $DB;

        $where = '(penaltyuntil > :now OR tokenlocked = 1)';
        $params = ['now' => time()];

        if ($courseid > 0) {
            $where .= ' AND courseid = :courseid';
            $params['courseid'] = $courseid;
        }
        if ($quizid > 0) {
            $where .= ' AND quizid = :quizid';
            $params['quizid'] = $quizid;
        }

        return (int) $DB->count_records_select('local_examguard_penalty', $where, $params);
    }

    /**
     * Reset an active penalty and/or Re-entry Token lock for an attempt while preserving
     * violationcount, frozenseconds and historical logs.
     *
     * Sets penaltyuntil = 0, tokenlocked = 0, tokenlocktime = 0 inside a per-attempt distributed
     * lock and transaction, and appends one 'manualreset' audit log row with the preserved
     * historical violationcount.
     *
     * @param int $attemptid quiz attempt id.
     * @param int $userid student user id.
     * @param int $actorid proctor/teacher user id performing the reset.
     * @return bool true if a penalty or token lock was reset.
     */
    public static function reset_attempt_penalty(int $attemptid, int $userid, int $actorid): bool {
        global $DB;

        if ($attemptid <= 0 || $userid <= 0) {
            return false;
        }

        $lock = self::acquire_attempt_lock($attemptid, $userid, 5);
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $now = time();
                $state = self::get_state($attemptid, $userid);
                $haspenalty = $state && ((int) $state->penaltyuntil > $now);
                $hastokenlock = $state && ((int) ($state->tokenlocked ?? 0) === 1);
                if (!$state || (!$haspenalty && !$hastokenlock)) {
                    $transaction->allow_commit();
                    return false;
                }

                // Preserve violationcount and frozenseconds untouched for audit history.
                $state->penaltyuntil = 0;
                $state->tokenlocked = 0;
                $state->tokenlocktime = 0;
                $state->timemodified = $now;
                $DB->update_record('local_examguard_penalty', $state);

                $resetlog = (object) [
                    'userid' => (int) $state->userid,
                    'courseid' => (int) $state->courseid,
                    'cmid' => (int) $state->cmid,
                    'quizid' => (int) $state->quizid,
                    'attemptid' => (int) $state->attemptid,
                    'eventtype' => self::EVENT_MANUALRESET,
                    'violationcount' => (int) $state->violationcount,
                    'penaltyuntil' => 0,
                    'ipaddress' => getremoteaddr(),
                    'useragent' => '',
                    'extra' => json_encode([
                        'actorid'           => $actorid,
                        'action'            => 'manualreset',
                        'cleared_penalty'   => $haspenalty ? 1 : 0,
                        'cleared_tokenlock' => $hastokenlock ? 1 : 0,
                    ], JSON_UNESCAPED_SLASHES),
                    'timecreated' => $now,
                ];
                $DB->insert_record('local_examguard_logs', $resetlog);

                $transaction->allow_commit();
                return true;
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Reset all currently active penalties and Re-entry Token locks matching the optional courseid/quizid filter.
     *
     * @param int $courseid optional course filter (0 = all).
     * @param int $quizid optional quiz filter (0 = all).
     * @param int $actorid proctor/teacher user id performing the reset.
     * @return int number of attempts reset.
     */
    public static function reset_all_active_penalties(int $courseid = 0, int $quizid = 0, int $actorid = 0): int {
        global $DB;

        $where = '(penaltyuntil > :now OR tokenlocked = 1)';
        $params = ['now' => time()];
        if ($courseid > 0) {
            $where .= ' AND courseid = :courseid';
            $params['courseid'] = $courseid;
        }
        if ($quizid > 0) {
            $where .= ' AND quizid = :quizid';
            $params['quizid'] = $quizid;
        }

        $rows = $DB->get_records_select('local_examguard_penalty', $where, $params, '', 'id, attemptid, userid');
        $count = 0;
        foreach ($rows as $row) {
            if (self::reset_attempt_penalty((int) $row->attemptid, (int) $row->userid, $actorid)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Remove an active penalty after a teacher confirmed it in the report page.
     *
     * Delegates to reset_attempt_penalty() so violation history and audit logging
     * remain consistent across all reset entry points.
     *
     * @param int $logid id of a log row that identifies the attempt.
     * @param int $teacherid id of the teacher performing the action.
     * @return bool true when a penalty was active and is now removed.
     */
    public static function unlock_from_log(int $logid, int $teacherid): bool {
        global $DB;

        $log = $DB->get_record('local_examguard_logs', ['id' => $logid]);
        if (!$log) {
            return false;
        }

        return self::reset_attempt_penalty((int) $log->attemptid, (int) $log->userid, $teacherid);
    }

    /**
     * Acquire a cluster-safe distributed lock for per-quiz/user late-entry updates.
     *
     * @param int $quizid quiz id.
     * @param int $userid student user id.
     * @param int $timeout lock wait timeout in seconds.
     * @return \core\lock\lock
     */
    protected static function acquire_late_entry_lock(int $quizid, int $userid, int $timeout = 5): \core\lock\lock {
        $lockfactory = \core\lock\lock_config::get_lock_factory('local_examguard');
        $lock = $lockfactory->get_lock('lateentry_' . $quizid . '_' . $userid, $timeout);
        if (!$lock) {
            throw new \moodle_exception('errorunknown', 'local_examguard');
        }
        return $lock;
    }

    /**
     * Resolve effective quiz open and close timestamps for a student, honouring Moodle
     * User Overrides and Group Overrides.
     *
     * @param \stdClass $quiz quiz row.
     * @param int $userid student user id.
     * @return array{timeopen:int,timeclose:int}
     */
    public static function get_effective_quiz_schedule(\stdClass $quiz, int $userid): array {
        global $CFG;

        $timeopen = (int) ($quiz->timeopen ?? 0);
        $timeclose = (int) ($quiz->timeclose ?? 0);

        if ($userid > 0 && !empty($quiz->id) && !empty($quiz->course)) {
            try {
                if (!function_exists('quiz_update_effective_access')
                        && file_exists($CFG->dirroot . '/mod/quiz/lib.php')) {
                    require_once($CFG->dirroot . '/mod/quiz/lib.php');
                }
                if (function_exists('quiz_update_effective_access')) {
                    $effective = quiz_update_effective_access(clone $quiz, $userid);
                    $timeopen = (int) ($effective->timeopen ?? $timeopen);
                    $timeclose = (int) ($effective->timeclose ?? $timeclose);
                }
            } catch (\Throwable $e) {
                debugging('local_examguard: could not resolve effective quiz schedule: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }

        return [
            'timeopen'  => $timeopen,
            'timeclose' => $timeclose,
        ];
    }

    /**
     * Check whether the student already has a finished real attempt or an attempt started on time.
     *
     * Compensates for ExamGuard timer freezing (frozenseconds) so an on-time student whose
     * attempt timestart was shifted forward by a penalty freeze is never falsely flagged.
     *
     * @param int $quizid quiz id.
     * @param int $userid student user id.
     * @param int $deadline allowed entry deadline epoch.
     * @return bool
     */
    public static function user_has_ontime_or_finished_attempt(int $quizid, int $userid, int $deadline): bool {
        global $DB;

        if ($quizid <= 0 || $userid <= 0) {
            return false;
        }

        $sql = "SELECT qa.id, qa.state, qa.timestart, COALESCE(p.frozenseconds, 0) AS frozenseconds
                  FROM {quiz_attempts} qa
             LEFT JOIN {local_examguard_penalty} p
                    ON p.attemptid = qa.id AND p.userid = qa.userid
                 WHERE qa.quiz = :quizid
                   AND qa.userid = :userid
                   AND qa.preview = 0";
        $attempts = $DB->get_records_sql($sql, [
            'quizid' => $quizid,
            'userid' => $userid,
        ]);

        foreach ($attempts as $att) {
            if ((string) $att->state === 'finished') {
                return true;
            }
            $truestart = max(0, (int) $att->timestart - (int) $att->frozenseconds);
            if ($truestart > 0 && $truestart <= $deadline) {
                return true;
            }
        }

        return false;
    }

    /**
     * Evaluate whether a student should be blocked by the per-quiz Late Entry Guard.
     *
     * Honours site-wide switch, per-quiz toggle, Moodle User/Group Overrides, teachers/proctors,
     * proctor attendance approvals, closed quizzes, and existing on-time/finished attempts.
     *
     * @param \stdClass $quiz quiz row.
     * @param int $cmid course module id.
     * @param int $userid student user id.
     * @param \stdClass|null $quizcfg optional preloaded local_examguard_quiz row.
     * @param int|null $now optional server timestamp override for testing.
     * @param \stdClass|null $attempt optional specific quiz_attempts row being accessed.
     * @return array{blocked:bool,enabled:bool,approved:bool,timeopen:int,timeclose:int,deadline:int,minutes:int,lateseconds:int,record:\stdClass|null}
     */
    public static function evaluate_late_entry(\stdClass $quiz, int $cmid, int $userid,
            ?\stdClass $quizcfg = null, ?int $now = null, ?\stdClass $attempt = null): array {
        global $DB;

        $now = $now ?? time();
        $result = [
            'blocked'     => false,
            'enabled'     => false,
            'approved'    => false,
            'timeopen'    => (int) ($quiz->timeopen ?? 0),
            'timeclose'   => (int) ($quiz->timeclose ?? 0),
            'deadline'    => 0,
            'minutes'     => 0,
            'lateseconds' => 0,
            'record'      => null,
        ];

        if ($userid <= 0 || is_siteadmin($userid) || !self::setting_bool('enabled', true)) {
            return $result;
        }

        if ($quizcfg === null) {
            $quizcfg = self::get_quiz_config((int) $quiz->id);
        }
        if ($quizcfg === null || (int) ($quizcfg->lateentryenabled ?? 0) !== 1) {
            return $result;
        }

        // Teachers, previewers and proctors are never blocked by Late Entry Guard.
        if ($cmid > 0) {
            $modctx = \context_module::instance($cmid, IGNORE_MISSING);
            if ($modctx && (has_capability('mod/quiz:preview', $modctx, $userid)
                    || has_capability('local/examguard:viewreport', $modctx, $userid)
                    || has_capability('local/examguard:manage', $modctx, $userid))) {
                return $result;
            }
        }

        $minutes = max(
            self::MIN_LATEENTRYMINUTES,
            (int) ($quizcfg->lateentryminutes ?? self::setting_int('lateentryminutes', self::DEFAULT_LATEENTRYMINUTES))
        );
        $schedule = self::get_effective_quiz_schedule($quiz, $userid);
        $timeopen = (int) $schedule['timeopen'];
        $timeclose = (int) $schedule['timeclose'];

        $result['enabled'] = true;
        $result['timeopen'] = $timeopen;
        $result['timeclose'] = $timeclose;
        $result['minutes'] = $minutes;

        // Without an open time configured on the quiz (or user/group override), cannot calculate lateness.
        if ($timeopen <= 0) {
            return $result;
        }

        $deadline = $timeopen + ($minutes * 60);
        $result['deadline'] = $deadline;

        $record = $DB->get_record('local_examguard_lateentry', [
            'quizid' => (int) $quiz->id,
            'userid' => $userid,
        ]);
        if ($record) {
            $result['record'] = $record;
            if ((int) $record->status === 1) {
                $result['approved'] = true;
                return $result;
            }
        }

        // Evaluating a specific attempt (attempt.php, summary.php, view.php with inprogress attempt, or attempt_started).
        if ($attempt !== null) {
            if (!empty($attempt->preview) || (string) ($attempt->state ?? '') === 'finished') {
                return $result;
            }
            $state = self::get_state((int) $attempt->id, $userid);
            $frozen = $state ? (int) $state->frozenseconds : 0;
            $truestart = max(0, (int) $attempt->timestart - $frozen);
            if ($truestart > $deadline) {
                $result['blocked'] = true;
                $result['lateseconds'] = max(1, $truestart - $deadline);
            }
            return $result;
        }

        // Quiz has already closed: let Moodle show its standard closed notice instead of creating late-entry blocks.
        if ($timeclose > 0 && $now > $timeclose) {
            return $result;
        }

        // Still within allowed entry window (or quiz has not opened yet).
        if ($now <= $deadline) {
            return $result;
        }

        // Student already entered on time or already finished the exam.
        if (self::user_has_ontime_or_finished_attempt((int) $quiz->id, $userid, $deadline)) {
            return $result;
        }

        $result['blocked'] = true;
        $result['lateseconds'] = max(1, $now - $deadline);
        return $result;
    }

    /**
     * Record (idempotently) a pending Late Entry Guard block for a student on a quiz.
     *
     * Inserts one 'lateentry' audit log row on the initial block; subsequent page reloads
     * update attemptid/timemodified without spamming the audit log or overwriting approvals.
     *
     * @param \stdClass $quiz quiz row.
     * @param \stdClass $cm course module row.
     * @param int $userid student user id.
     * @param int $lateseconds seconds past the allowed entry deadline.
     * @param int $attemptid optional attempt id if an attempt was created via bypass.
     * @param int|null $now optional server timestamp override.
     * @return \stdClass persisted local_examguard_lateentry row.
     */
    public static function record_late_entry_block(\stdClass $quiz, \stdClass $cm, int $userid,
            int $lateseconds, int $attemptid = 0, ?int $now = null): \stdClass {
        global $DB;

        $now = $now ?? time();
        $quizid = (int) $quiz->id;
        $courseid = (int) $quiz->course;
        $cmid = (int) $cm->id;
        $lateseconds = max(1, $lateseconds);

        $lock = self::acquire_late_entry_lock($quizid, $userid, 5);
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $existing = $DB->get_record('local_examguard_lateentry', [
                    'quizid' => $quizid,
                    'userid' => $userid,
                ]);

                if ($existing) {
                    if ((int) $existing->status === 1) {
                        $transaction->allow_commit();
                        return $existing;
                    }
                    $dirty = false;
                    if ($attemptid > 0 && (int) $existing->attemptid !== $attemptid) {
                        $existing->attemptid = $attemptid;
                        $dirty = true;
                    }
                    if ($cmid > 0 && (int) $existing->cmid !== $cmid) {
                        $existing->cmid = $cmid;
                        $dirty = true;
                    }
                    if ((int) $existing->lateseconds <= 0) {
                        $existing->lateseconds = $lateseconds;
                        $dirty = true;
                    }
                    if ($dirty) {
                        $existing->timemodified = $now;
                        $DB->update_record('local_examguard_lateentry', $existing);
                    }
                    $transaction->allow_commit();
                    return $existing;
                }

                $rec = (object) [
                    'userid'       => $userid,
                    'courseid'     => $courseid,
                    'cmid'         => $cmid,
                    'quizid'       => $quizid,
                    'attemptid'    => max(0, $attemptid),
                    'status'       => 0,
                    'lateseconds'  => $lateseconds,
                    'approvedby'   => 0,
                    'timeapproved' => 0,
                    'timecreated'  => $now,
                    'timemodified' => $now,
                ];
                $rec->id = (int) $DB->insert_record('local_examguard_lateentry', $rec);

                $useragent = '';
                if (!empty($_SERVER['HTTP_USER_AGENT'])) {
                    $useragent = \core_text::substr(clean_param($_SERVER['HTTP_USER_AGENT'], PARAM_TEXT), 0, 512);
                }

                $log = (object) [
                    'userid'         => $userid,
                    'courseid'       => $courseid,
                    'cmid'           => $cmid,
                    'quizid'         => $quizid,
                    'attemptid'      => max(0, $attemptid),
                    'eventtype'      => self::EVENT_LATEENTRY,
                    'violationcount' => 0,
                    'penaltyuntil'   => 0,
                    'ipaddress'      => getremoteaddr(),
                    'useragent'      => $useragent,
                    'extra'          => json_encode([
                        'lateseconds' => $lateseconds,
                        'source'      => ($attemptid > 0) ? 'attempt' : 'view',
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'timecreated'    => $now,
                ];
                $DB->insert_record('local_examguard_logs', $log);

                $transaction->allow_commit();
                return $rec;
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Approve (unlock) late exam entry for a student after proctor attendance verification.
     *
     * Sets status = 1 in local_examguard_lateentry and writes a 'lateentryallow' audit log row.
     *
     * @param int $quizid quiz id.
     * @param int $userid student user id.
     * @param int $actorid proctor/teacher user id performing the approval.
     * @param int $courseid optional course id override.
     * @param int $cmid optional cmid override.
     * @param int|null $now optional server timestamp override.
     * @return bool true on success.
     */
    public static function approve_late_entry(int $quizid, int $userid, int $actorid,
            int $courseid = 0, int $cmid = 0, ?int $now = null): bool {
        global $DB;

        if ($quizid <= 0 || $userid <= 0) {
            return false;
        }

        $now = $now ?? time();
        $lock = self::acquire_late_entry_lock($quizid, $userid, 5);
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $existing = $DB->get_record('local_examguard_lateentry', [
                    'quizid' => $quizid,
                    'userid' => $userid,
                ]);

                if ($courseid <= 0 || $cmid <= 0) {
                    if ($existing) {
                        $courseid = $courseid > 0 ? $courseid : (int) $existing->courseid;
                        $cmid = $cmid > 0 ? $cmid : (int) $existing->cmid;
                    }
                    if ($courseid <= 0 || $cmid <= 0) {
                        $quiz = $DB->get_record('quiz', ['id' => $quizid]);
                        if ($quiz) {
                            $courseid = $courseid > 0 ? $courseid : (int) $quiz->course;
                            if ($cmid <= 0) {
                                $cm = get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course, false, IGNORE_MISSING);
                                $cmid = $cm ? (int) $cm->id : 0;
                            }
                        }
                    }
                }

                $attemptid = $existing ? (int) $existing->attemptid : 0;
                $lateseconds = $existing ? (int) $existing->lateseconds : 0;

                if ($existing) {
                    if ((int) $existing->status === 1) {
                        $transaction->allow_commit();
                        return true;
                    }
                    $existing->status = 1;
                    $existing->approvedby = $actorid;
                    $existing->timeapproved = $now;
                    $existing->timemodified = $now;
                    if ($cmid > 0 && empty($existing->cmid)) {
                        $existing->cmid = $cmid;
                    }
                    $DB->update_record('local_examguard_lateentry', $existing);
                } else {
                    $rec = (object) [
                        'userid'       => $userid,
                        'courseid'     => $courseid,
                        'cmid'         => $cmid,
                        'quizid'       => $quizid,
                        'attemptid'    => 0,
                        'status'       => 1,
                        'lateseconds'  => 0,
                        'approvedby'   => $actorid,
                        'timeapproved' => $now,
                        'timecreated'  => $now,
                        'timemodified' => $now,
                    ];
                    $DB->insert_record('local_examguard_lateentry', $rec);
                }

                $log = (object) [
                    'userid'         => $userid,
                    'courseid'       => $courseid,
                    'cmid'           => $cmid,
                    'quizid'         => $quizid,
                    'attemptid'      => $attemptid,
                    'eventtype'      => self::EVENT_LATEENTRYALLOW,
                    'violationcount' => 0,
                    'penaltyuntil'   => 0,
                    'ipaddress'      => getremoteaddr(),
                    'useragent'      => '',
                    'extra'          => json_encode([
                        'actorid'     => $actorid,
                        'action'      => 'lateentryallow',
                        'lateseconds' => $lateseconds,
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'timecreated'    => $now,
                ];
                $DB->insert_record('local_examguard_logs', $log);

                $transaction->allow_commit();
                return true;
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Fetch students currently blocked by Late Entry Guard (status = 0) awaiting proctor verification.
     *
     * @param int $courseid optional course filter (0 = all).
     * @param int $quizid optional quiz filter (0 = all).
     * @param string $search optional search string matching student name, username, email or idnumber.
     * @return array list of pending late-entry records.
     */
    public static function get_pending_late_entries(int $courseid = 0, int $quizid = 0, string $search = ''): array {
        global $DB;

        $where = 'le.status = 0 AND u.deleted = 0';
        $params = [];

        if ($courseid > 0) {
            $where .= ' AND le.courseid = :courseid';
            $params['courseid'] = $courseid;
        }
        if ($quizid > 0) {
            $where .= ' AND le.quizid = :quizid';
            $params['quizid'] = $quizid;
        }
        $search = trim($search);
        if ($search !== '') {
            $like = '%' . $DB->sql_like_escape($search) . '%';
            $where .= ' AND ('
                . $DB->sql_like($DB->sql_fullname('u.firstname', 'u.lastname'), ':lefullname', false)
                . ' OR ' . $DB->sql_like('u.username', ':leusername', false)
                . ' OR ' . $DB->sql_like('u.email', ':leemail', false)
                . ' OR ' . $DB->sql_like('u.idnumber', ':leidnumber', false)
                . ')';
            $params['lefullname'] = $like;
            $params['leusername'] = $like;
            $params['leemail'] = $like;
            $params['leidnumber'] = $like;
        }

        $sql = "SELECT le.id, le.userid, le.courseid, le.cmid, le.quizid, le.attemptid,
                       le.status, le.lateseconds, le.timecreated, le.timemodified,
                       u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic,
                       u.middlename, u.alternatename, u.username, u.email, u.idnumber,
                       q.name AS quizname, c.fullname AS coursename
                  FROM {local_examguard_lateentry} le
                  JOIN {user} u ON u.id = le.userid
                  JOIN {quiz} q ON q.id = le.quizid
                  JOIN {course} c ON c.id = le.courseid
                 WHERE $where
              ORDER BY le.timecreated DESC, u.lastname ASC, u.firstname ASC";

        return array_values($DB->get_records_sql($sql, $params));
    }

    /**
     * Count pending Late Entry Guard blocks (status = 0) matching the optional courseid/quizid filter.
     *
     * @param int $courseid optional course filter (0 = all).
     * @param int $quizid optional quiz filter (0 = all).
     * @return int
     */
    public static function count_pending_late_entries(int $courseid = 0, int $quizid = 0): int {
        global $DB;

        $where = 'status = 0';
        $params = [];
        if ($courseid > 0) {
            $where .= ' AND courseid = :courseid';
            $params['courseid'] = $courseid;
        }
        if ($quizid > 0) {
            $where .= ' AND quizid = :quizid';
            $params['quizid'] = $quizid;
        }

        return (int) $DB->count_records_select('local_examguard_lateentry', $where, $params);
    }

    /**
     * Delete old logs, stale penalty state and any legacy penalty user preferences.
     *
     * @param int $retentiondays number of days to keep.
     * @return array counters with keys logs, states and preferences.
     */
    public static function cleanup(int $retentiondays): array {
        global $DB;

        $days = max(1, $retentiondays);
        $cutoff = time() - ($days * DAYSECS);

        $logs = (int) $DB->count_records_select('local_examguard_logs', 'timecreated < ?', [$cutoff]);
        if ($logs > 0) {
            $DB->delete_records_select('local_examguard_logs', 'timecreated < ?', [$cutoff]);
        }

        // Single scan to collect stale penalty rows (both count and attemptids for legacy preference cleanup).
        $stalerows = $DB->get_records_select(
            'local_examguard_penalty',
            'penaltyuntil < ? AND timemodified < ?',
            [$cutoff, $cutoff],
            '',
            'id, attemptid'
        );
        $states = count($stalerows);
        if ($states > 0) {
            $staleids = array_keys($stalerows);
            foreach (array_chunk($staleids, 500) as $idchunk) {
                list($insql, $inparams) = $DB->get_in_or_equal($idchunk, SQL_PARAMS_NAMED);
                $DB->delete_records_select('local_examguard_penalty', "id $insql", $inparams);
            }
        }

        // Batch-remove any legacy local_examguard_penalty_<attemptid> user preferences in chunks of 500.
        $prefs = 0;
        $prefnames = [];
        foreach ($stalerows as $row) {
            $prefnames['local_examguard_penalty_' . (int) $row->attemptid] = true;
        }
        foreach (array_chunk(array_keys($prefnames), 500) as $namechunk) {
            list($insql, $inparams) = $DB->get_in_or_equal($namechunk, SQL_PARAMS_NAMED);
            $prefs += (int) $DB->count_records_select('user_preferences', "name $insql", $inparams);
            $DB->delete_records_select('user_preferences', "name $insql", $inparams);
        }

        $lateentries = (int) $DB->count_records_select('local_examguard_lateentry', 'timemodified < ?', [$cutoff]);
        if ($lateentries > 0) {
            $DB->delete_records_select('local_examguard_lateentry', 'timemodified < ?', [$cutoff]);
        }

        return ['logs' => $logs, 'states' => $states, 'preferences' => $prefs, 'lateentries' => $lateentries];
    }
}
