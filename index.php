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
 * ExamGuard proctor dashboard and violation recap for teachers and administrators.
 *
 * Supports three scopes seamlessly:
 * 1. Quiz module scope (?cmid=X) from the Quiz secondary navigation "ExamGuard" tab.
 * 2. Course scope (?courseid=X) from Course administration.
 * 3. Site-wide scope from Site administration.
 *
 * @package    local_examguard
 * @copyright  2026 Librian Yudhista Pambudi (https://librian.my.id)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/tablelib.php');

$cmid      = optional_param('cmid', 0, PARAM_INT);
$courseid  = optional_param('courseid', 0, PARAM_INT);
$quizid    = optional_param('quizid', 0, PARAM_INT);
$search    = optional_param('search', '', PARAM_TEXT);
$q         = optional_param('q', '', PARAM_TEXT);
$action    = optional_param('action', '', PARAM_ALPHA);
$logid     = optional_param('logid', 0, PARAM_INT);
$attemptid = optional_param('attemptid', 0, PARAM_INT);
$userid    = optional_param('userid', 0, PARAM_INT);

$perpage = \local_examguard\penalty_manager::setting_int('reportperpage', 50);
$perpage = max(10, min(500, $perpage));

// Resolve scope, login, context, capability and page navigation.
$course = null;
$cm = null;
$baseparams = [];

if ($cmid > 0) {
    list($course, $cm) = get_course_and_cm_from_cmid($cmid, 'quiz');
    $quizid = (int) $cm->instance;
    $courseid = (int) $course->id;
    require_login($course, false, $cm);
    $context = context_module::instance($cm->id);
    if (!has_capability('local/examguard:viewreport', $context)
            && !has_capability('local/examguard:manage', $context)) {
        require_capability('local/examguard:viewreport', $context);
    }
    $canmanage = has_capability('local/examguard:manage', $context);
    $baseparams = ['cmid' => $cmid];

    $PAGE->set_cm($cm, $course);
    $PAGE->set_context($context);
    $PAGE->set_pagelayout('incourse');
    $PAGE->set_title(format_string($cm->name) . ': ' . get_string('reporttitle', 'local_examguard'));
    $PAGE->set_heading(format_string($course->fullname));
    if (method_exists($PAGE, 'set_secondary_active_tab')) {
        $PAGE->set_secondary_active_tab('local_examguard_quizreport');
    }
} else if ($courseid > 0) {
    $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
    require_login($course);
    $context = context_course::instance($courseid);
    if (!has_capability('local/examguard:viewreport', $context)
            && !has_capability('local/examguard:manage', $context)) {
        require_capability('local/examguard:viewreport', $context);
    }
    $canmanage = has_capability('local/examguard:manage', $context);
    $baseparams = ['courseid' => $courseid];

    $PAGE->set_context($context);
    $PAGE->set_pagelayout('incourse');
    $PAGE->set_title(get_string('reporttitle', 'local_examguard'));
    $PAGE->set_heading(format_string($course->fullname));
} else {
    require_login();
    $context = context_system::instance();
    require_capability('local/examguard:viewall', $context);
    $canmanage = has_capability('local/examguard:manage', $context)
        || has_capability('moodle/site:config', $context);

    $PAGE->set_context($context);
    $PAGE->set_pagelayout('admin');
    $PAGE->set_title(get_string('reporttitle', 'local_examguard'));
    $PAGE->set_heading(get_string('reporttitle', 'local_examguard'));
}

// Preserve active query parameters for URLs and PRG redirects.
$stateparams = $baseparams;
if (!$cmid && $quizid > 0) {
    $stateparams['quizid'] = $quizid;
}
if ($search !== '') {
    $stateparams['search'] = $search;
}
if ($q !== '') {
    $stateparams['q'] = $q;
}
$pageurl = new moodle_url('/local/examguard/index.php', $stateparams);
$PAGE->set_url($pageurl);

// Handle POST proctor reset actions (strict CSRF + capability + PRG redirect).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $action !== '') {
    require_sesskey();

    if ($action === 'resetpenalty' && $attemptid > 0 && $userid > 0) {
        $targetstate = \local_examguard\penalty_manager::get_state($attemptid, $userid);
        if (!$targetstate) {
            \core\notification::error(get_string('resetpenalty_failed', 'local_examguard'));
            redirect($pageurl);
        }

        // Enforce strict course/quiz scope isolation when invoked from a scoped view.
        if (($courseid > 0 && (int) $targetstate->courseid !== $courseid)
                || ($cmid > 0 && (int) $targetstate->quizid !== $quizid)) {
            throw new \moodle_exception('errornopermission', 'local_examguard');
        }

        // Resolve target context strictly from the target record (cmid -> courseid -> system),
        // never falling back to the caller's URL context.
        $targetcontext = null;
        if (!empty($targetstate->cmid)) {
            $targetcontext = context_module::instance((int) $targetstate->cmid, IGNORE_MISSING) ?: null;
        }
        if (!$targetcontext && !empty($targetstate->courseid)) {
            $targetcontext = context_course::instance((int) $targetstate->courseid, IGNORE_MISSING) ?: null;
        }
        if (!$targetcontext) {
            $targetcontext = context_system::instance();
        }

        if (!has_capability('local/examguard:manage', $targetcontext)
                && !has_capability('moodle/site:config', context_system::instance())) {
            require_capability('local/examguard:manage', $targetcontext);
        }

        $userrec = $DB->get_record('user', ['id' => $userid]);
        $studentname = $userrec ? fullname($userrec) : ('#' . $userid);

        if (\local_examguard\penalty_manager::reset_attempt_penalty($attemptid, $userid, (int) $USER->id)) {
            \core\notification::success(get_string('resetpenalty_done', 'local_examguard', s($studentname)));
        } else {
            \core\notification::error(get_string('resetpenalty_failed', 'local_examguard'));
        }
        redirect($pageurl);
    }

    if ($action === 'resetallactive') {
        if (!has_capability('local/examguard:manage', $context)
                && !has_capability('moodle/site:config', context_system::instance())) {
            require_capability('local/examguard:manage', $context);
        }

        $resetcount = \local_examguard\penalty_manager::reset_all_active_penalties(
            $courseid,
            $quizid,
            (int) $USER->id
        );
        if ($resetcount > 0) {
            \core\notification::success(get_string('resetall_done', 'local_examguard', $resetcount));
        } else {
            \core\notification::info(get_string('resetall_none', 'local_examguard'));
        }
        redirect($pageurl);
    }

    if ($action === 'unlock' && $logid > 0) {
        $log = $DB->get_record('local_examguard_logs', ['id' => $logid]);
        if (!$log) {
            \core\notification::error(get_string('unlockfailed', 'local_examguard'));
            redirect($pageurl);
        }

        if (($courseid > 0 && (int) $log->courseid !== $courseid)
                || ($cmid > 0 && (int) $log->quizid !== $quizid)) {
            throw new \moodle_exception('errornopermission', 'local_examguard');
        }

        $logcontext = context_course::instance((int) $log->courseid, IGNORE_MISSING) ?: context_system::instance();
        if (!has_capability('local/examguard:manage', $logcontext)
                && !has_capability('moodle/site:config', context_system::instance())) {
            require_capability('local/examguard:manage', $logcontext);
        }

        if (\local_examguard\penalty_manager::unlock_from_log((int) $log->id, (int) $USER->id)) {
            \core\notification::success(get_string('unlockdone', 'local_examguard'));
        } else {
            \core\notification::error(get_string('unlockfailed', 'local_examguard'));
        }
        redirect($pageurl);
    }

    if ($action === 'rotatetoken') {
        $targetquizid = ($cmid > 0) ? $quizid : optional_param('quizid', 0, PARAM_INT);
        $targetquiz = ($targetquizid > 0) ? $DB->get_record('quiz', ['id' => $targetquizid]) : false;
        if (!$targetquiz) {
            throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
        }
        if ($courseid > 0 && (int) $targetquiz->course !== $courseid) {
            throw new \moodle_exception('errornopermission', 'local_examguard');
        }
        $targetcm = get_coursemodule_from_instance('quiz', $targetquiz->id, $targetquiz->course, false, IGNORE_MISSING);
        $targetctx = $targetcm
            ? context_module::instance($targetcm->id)
            : context_course::instance((int) $targetquiz->course);
        if (!has_capability('local/examguard:manage', $targetctx)
                && !has_capability('moodle/site:config', context_system::instance())) {
            require_capability('local/examguard:manage', $targetctx);
        }

        \local_examguard\penalty_manager::rotate_quiz_token_secret((int) $targetquiz->id);
        \core\notification::success(get_string('proctortoken_rotate_done', 'local_examguard'));
        redirect($pageurl);
    }

    if ($action === 'approvelateentry' && $userid > 0) {
        $latequizid = ($cmid > 0) ? $quizid : optional_param('latequizid', 0, PARAM_INT);
        $targetquiz = ($latequizid > 0) ? $DB->get_record('quiz', ['id' => $latequizid]) : false;
        if (!$targetquiz) {
            \core\notification::error(get_string('lateentry_approve_failed', 'local_examguard'));
            redirect($pageurl);
        }

        // Enforce strict course/quiz scope isolation when invoked from a scoped view.
        if (($courseid > 0 && (int) $targetquiz->course !== $courseid)
                || ($cmid > 0 && (int) $targetquiz->id !== $quizid)) {
            throw new \moodle_exception('errornopermission', 'local_examguard');
        }

        $targetcm = get_coursemodule_from_instance('quiz', $targetquiz->id, $targetquiz->course, false, IGNORE_MISSING);
        $targetctx = $targetcm
            ? context_module::instance($targetcm->id)
            : context_course::instance((int) $targetquiz->course);
        if (!has_capability('local/examguard:manage', $targetctx)
                && !has_capability('moodle/site:config', context_system::instance())) {
            require_capability('local/examguard:manage', $targetctx);
        }

        $userrec = $DB->get_record('user', ['id' => $userid]);
        $studentname = $userrec ? fullname($userrec) : ('#' . $userid);

        if (\local_examguard\penalty_manager::approve_late_entry(
                (int) $targetquiz->id,
                $userid,
                (int) $USER->id,
                (int) $targetquiz->course,
                $targetcm ? (int) $targetcm->id : 0)) {
            \core\notification::success(get_string('lateentry_approve_done', 'local_examguard', s($studentname)));
        } else {
            \core\notification::error(get_string('lateentry_approve_failed', 'local_examguard'));
        }
        redirect($pageurl);
    }
}

// Build the logs table early so download requests (CSV/Excel) send headers cleanly before HTML.
$table = new \local_examguard\table\logs_table('local_examguard_logs', [
    'cmid'     => $cmid,
    'courseid' => $courseid,
    'quizid'   => $quizid,
    'search'   => $search,
    'q'        => $q,
], $canmanage);
$table->define_baseurl($pageurl);

if ($table->is_downloading()) {
    $table->out($perpage, false);
    exit;
}

// Fetch active locked students for the top proctor panel.
$servernow = time();
$activelocks = \local_examguard\penalty_manager::get_active_locked_penalties($courseid, $quizid, $q);
$totalactivelocks = ($q !== '')
    ? \local_examguard\penalty_manager::count_active_locked_penalties($courseid, $quizid)
    : count($activelocks);

// Fetch students blocked by Late Entry Guard awaiting proctor attendance verification.
$pendinglate = \local_examguard\penalty_manager::get_pending_late_entries($courseid, $quizid, $q);
$totalpendinglate = ($q !== '')
    ? \local_examguard\penalty_manager::count_pending_late_entries($courseid, $quizid)
    : count($pendinglate);
$singlequizlateenabled = false;
if ($quizid > 0 && \local_examguard\penalty_manager::setting_bool('enabled', true)) {
    $singlequizcfg = \local_examguard\penalty_manager::get_quiz_config($quizid);
    $singlequizlateenabled = ($singlequizcfg !== null && (int) ($singlequizcfg->lateentryenabled ?? 0) === 1);
}

// Batch-preload leave / token-lock durations for all currently locked attempts (zero N+1).
$activelockdurations = ['by_attempt' => [], 'by_log' => []];
if (!empty($activelocks)) {
    $activeattemptids = [];
    foreach ($activelocks as $alock) {
        $activeattemptids[] = (int) $alock->attemptid;
    }
    $activelockdurations = \local_examguard\penalty_manager::get_token_lock_durations_for_attempts(
        $activeattemptids,
        $servernow
    );
}

// Filter dropdown options (only needed outside single-quiz cmid mode).
$courses = [];
$quizzes = [];
if (!$cmid) {
    if (!$courseid) {
        $courses = $DB->get_records_sql("SELECT DISTINCT c.id, c.fullname
                                           FROM {course} c
                                           JOIN {local_examguard_logs} l ON l.courseid = c.id
                                       ORDER BY c.fullname");
    } else {
        $quizzes = $DB->get_records_sql("SELECT DISTINCT q.id, q.name
                                           FROM {quiz} q
                                      LEFT JOIN {local_examguard_logs} l ON l.quizid = q.id
                                      LEFT JOIN {local_examguard_quiz} eq ON eq.quizid = q.id AND eq.enabled = 1
                                      LEFT JOIN {local_examguard_penalty} p ON p.quizid = q.id
                                      LEFT JOIN {local_examguard_lateentry} le ON le.quizid = q.id
                                          WHERE q.course = :courseid
                                            AND (l.id IS NOT NULL OR eq.id IS NOT NULL OR p.id IS NOT NULL OR le.id IS NOT NULL)
                                       ORDER BY q.name", ['courseid' => $courseid]);
    }
}

// Summary counters reuse the same scope/search conditions as the history table.
$summarywhere = '1 = 1';
$summaryparams = [];
if ($courseid) {
    $summarywhere .= ' AND l.courseid = :summarycourse';
    $summaryparams['summarycourse'] = $courseid;
}
if ($quizid) {
    $summarywhere .= ' AND l.quizid = :summaryquiz';
    $summaryparams['summaryquiz'] = $quizid;
}
if ($search !== '') {
    $summarysearch = '%' . $DB->sql_like_escape(trim($search)) . '%';
    $summarywhere .= ' AND (' . $DB->sql_like('u.username', ':searchuser', false)
        . ' OR ' . $DB->sql_like($DB->sql_fullname('u.firstname', 'u.lastname'), ':searchname', false)
        . ' OR ' . $DB->sql_like('u.email', ':searchemail', false)
        . ' OR ' . $DB->sql_like('u.idnumber', ':searchidnumber', false)
        . ')';
    $summaryparams['searchuser'] = $summarysearch;
    $summaryparams['searchname'] = $summarysearch;
    $summaryparams['searchemail'] = $summarysearch;
    $summaryparams['searchidnumber'] = $summarysearch;
}
$summaryparams['today'] = strtotime('today');

$summary = $DB->get_record_sql("SELECT COUNT(l.id) AS total,
                                       COUNT(DISTINCT l.userid) AS students,
                                       SUM(CASE WHEN l.timecreated >= :today THEN 1 ELSE 0 END) AS today
                                  FROM {local_examguard_logs} l
                                  JOIN {user} u ON u.id = l.userid
                                 WHERE $summarywhere", $summaryparams);

$totallogs     = $summary ? (int) $summary->total : 0;
$totalstudents = $summary ? (int) $summary->students : 0;
$totaltoday    = $summary ? (int) $summary->today : 0;

// Helper to render mm:ss or hh:mm:ss for active remaining seconds.
$formatremaining = function(int $secs): string {
    $secs = max(0, $secs);
    $h = (int) floor($secs / 3600);
    $m = (int) floor(($secs % 3600) / 60);
    $s = $secs % 60;
    if ($h > 0) {
        return sprintf('%02d:%02d:%02d', $h, $m, $s);
    }
    return sprintf('%02d:%02d', $m, $s);
};

// Build Proctor Live Re-entry Token Card (single-quiz context when ExamGuard + tokenenabled == 1).
$tokencard = '';
$tokencardjs = '';
if ($quizid > 0 && \local_examguard\penalty_manager::setting_bool('enabled', true)) {
    $tokenquizcfg = \local_examguard\penalty_manager::get_quiz_config($quizid);
    if ($tokenquizcfg !== null && (!isset($tokenquizcfg->tokenenabled) || (int) $tokenquizcfg->tokenenabled === 1)) {
        $tokencmid = $cmid;
        $tokenquizrec = $DB->get_record('quiz', ['id' => $quizid]);
        if ($tokencmid <= 0 && $tokenquizrec) {
            $tcm = get_coursemodule_from_instance('quiz', $tokenquizrec->id, $tokenquizrec->course, false, IGNORE_MISSING);
            $tokencmid = $tcm ? (int) $tcm->id : 0;
        }
        $tokenctx = ($tokencmid > 0)
            ? context_module::instance($tokencmid)
            : ($tokenquizrec ? context_course::instance((int) $tokenquizrec->course) : $context);
        $canviewtoken = has_capability('local/examguard:viewreport', $tokenctx)
            || has_capability('local/examguard:manage', $tokenctx);
        $canrotatetoken = has_capability('local/examguard:manage', $tokenctx)
            || has_capability('moodle/site:config', context_system::instance());

        if ($canviewtoken && $tokencmid > 0) {
            $tokeninfo = \local_examguard\penalty_manager::get_active_quiz_token($quizid);
            $intervaltext = format_time((int) $tokeninfo['interval']);

            $tokencard .= html_writer::start_div('card mb-4 border-primary shadow-sm examguard-proctor-token-card');
            $tokencard .= html_writer::start_div('card-header bg-primary text-white d-flex flex-wrap justify-content-between align-items-center gap-2');
            $tokencard .= html_writer::div(
                html_writer::tag('strong', get_string('proctortoken_heading', 'local_examguard'), ['class' => 'h5 mb-0 text-white'])
                . ' '
                . html_writer::span(
                    get_string('proctortoken_interval_badge', 'local_examguard', $intervaltext),
                    'badge badge-light bg-light text-dark ms-2'
                ),
                'd-flex align-items-center flex-wrap'
            );

            if ($canrotatetoken) {
                $rotateconfirm = get_string('proctortoken_rotate_confirm', 'local_examguard');
                $rotateform = html_writer::start_tag('form', [
                    'method'   => 'post',
                    'action'   => new moodle_url('/local/examguard/index.php'),
                    'class'    => 'd-inline mb-0',
                    'onsubmit' => 'return confirm(' . json_encode($rotateconfirm,
                        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');',
                ]);
                $rotateform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
                $rotateform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'rotatetoken']);
                if ($cmid > 0) {
                    $rotateform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'cmid', 'value' => $cmid]);
                } else {
                    if ($courseid > 0) {
                        $rotateform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
                    }
                    $rotateform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'quizid', 'value' => $quizid]);
                }
                if ($search !== '') {
                    $rotateform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'search', 'value' => $search]);
                }
                if ($q !== '') {
                    $rotateform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'q', 'value' => $q]);
                }
                $rotateform .= html_writer::empty_tag('input', [
                    'type'  => 'submit',
                    'class' => 'btn btn-warning btn-sm font-weight-bold fw-bold',
                    'value' => get_string('proctortoken_rotate_btn', 'local_examguard'),
                ]);
                $rotateform .= html_writer::end_tag('form');
                $tokencard .= $rotateform;
            }
            $tokencard .= html_writer::end_div(); // card-header.

            $tokencard .= html_writer::start_div('card-body d-flex flex-wrap justify-content-between align-items-center gap-3');
            $tokencard .= html_writer::start_div('');
            $tokencard .= html_writer::div(get_string('proctortoken_subtitle', 'local_examguard'), 'text-muted small mb-2');
            $tokencard .= html_writer::start_div('d-flex flex-wrap align-items-center gap-2');
            $tokencard .= html_writer::span(
                s($tokeninfo['code']),
                'd-inline-block px-3 py-2 bg-light border rounded font-weight-bold fw-bold text-primary me-2',
                [
                    'id'    => 'examguard-proctor-token-code',
                    'style' => 'font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;'
                        . 'font-size:2rem;letter-spacing:0.35rem;line-height:1.1;',
                ]
            );
            $tokencard .= html_writer::tag('button', get_string('proctortoken_copy', 'local_examguard'), [
                'type'  => 'button',
                'id'    => 'examguard-proctor-token-copy',
                'class' => 'btn btn-outline-primary btn-sm',
            ]);
            $tokencard .= html_writer::end_div();
            $tokencard .= html_writer::end_div();

            $countdownspan = html_writer::span(
                $formatremaining((int) $tokeninfo['remaining']),
                'font-weight-bold fw-bold text-dark',
                ['id' => 'examguard-proctor-token-clock', 'style' => 'font-variant-numeric:tabular-nums;']
            );
            $tokencard .= html_writer::div(
                html_writer::div(
                    get_string('proctortoken_countdown', 'local_examguard', $countdownspan),
                    'h6 mb-0'
                )
                . html_writer::div('', 'small text-danger mt-1 d-none', ['id' => 'examguard-proctor-token-error']),
                'text-md-end text-md-right'
            );

            $tokencard .= html_writer::end_div(); // card-body.
            $tokencard .= html_writer::end_div(); // card.

            $tokencfgjson = json_encode([
                'ajaxurl'     => (new moodle_url('/local/examguard/ajax.php'))->out(false),
                'sesskey'     => sesskey(),
                'quizid'      => $quizid,
                'cmid'        => $tokencmid,
                'expiresat'   => (int) $tokeninfo['expiresat'],
                'servernow'   => (int) $tokeninfo['servernow'],
                'copyLabel'   => get_string('proctortoken_copy', 'local_examguard'),
                'copiedLabel' => get_string('proctortoken_copied', 'local_examguard'),
                'errorLabel'  => get_string('proctortoken_refresh_error', 'local_examguard'),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

            $tokencardjs = "(function(){"
                . "var cfg=" . $tokencfgjson . ";"
                . "var codeEl=document.getElementById('examguard-proctor-token-code');"
                . "var clockEl=document.getElementById('examguard-proctor-token-clock');"
                . "var copyBtn=document.getElementById('examguard-proctor-token-copy');"
                . "var errEl=document.getElementById('examguard-proctor-token-error');"
                . "if(!codeEl||!clockEl){return;}"
                . "var offset=cfg.servernow-Math.floor(new Date().getTime()/1000);"
                . "var expiresAt=cfg.expiresat;"
                . "var fetching=false;"
                . "function pad(n){return n<10?'0'+n:String(n);}"
                . "function fmt(s){s=Math.max(0,Math.floor(s));var h=Math.floor(s/3600),m=Math.floor((s%3600)/60),r=s%60;"
                . "return h>0?pad(h)+':'+pad(m)+':'+pad(r):pad(m)+':'+pad(r);}"
                . "function fetchLatest(){"
                . "if(fetching){return;}"
                . "fetching=true;"
                . "var body='action=proctortoken&sesskey='+encodeURIComponent(cfg.sesskey)"
                . "+'&quizid='+encodeURIComponent(cfg.quizid)+'&cmid='+encodeURIComponent(cfg.cmid);"
                . "function onData(d){"
                . "fetching=false;"
                . "if(!d||d.status!=='ok'||!d.enabled||!d.code){"
                . "if(errEl){errEl.textContent=cfg.errorLabel;errEl.className='small text-danger mt-1';}"
                . "window.setTimeout(fetchLatest,5000);return;"
                . "}"
                . "codeEl.textContent=d.code;"
                . "offset=d.servernow-Math.floor(new Date().getTime()/1000);"
                . "expiresAt=d.expiresat;"
                . "if(errEl){errEl.textContent='';errEl.className='small text-danger mt-1 d-none';}"
                . "tick();"
                . "}"
                . "function onErr(){fetching=false;if(errEl){errEl.textContent=cfg.errorLabel;errEl.className='small text-danger mt-1';}"
                . "window.setTimeout(fetchLatest,5000);}"
                . "if(window.fetch){"
                . "window.fetch(cfg.ajaxurl,{method:'POST',credentials:'same-origin',"
                . "headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body:body})"
                . ".then(function(r){return r.json();}).then(onData).catch(onErr);"
                . "}else{"
                . "var xhr=new XMLHttpRequest();xhr.open('POST',cfg.ajaxurl,true);"
                . "xhr.setRequestHeader('Content-Type','application/x-www-form-urlencoded;charset=UTF-8');"
                . "xhr.onreadystatechange=function(){if(xhr.readyState!==4){return;}"
                . "try{onData(JSON.parse(xhr.responseText));}catch(e){onErr();}};"
                . "xhr.send(body);"
                . "}"
                . "}"
                . "function tick(){"
                . "var now=Math.floor(new Date().getTime()/1000)+offset;"
                . "var rem=expiresAt-now;"
                . "if(rem<=0){clockEl.textContent='00:00';fetchLatest();return;}"
                . "clockEl.textContent=fmt(rem);"
                . "}"
                . "if(copyBtn){"
                . "copyBtn.addEventListener('click',function(){"
                . "var txt=(codeEl.textContent||'').trim();"
                . "if(!txt){return;}"
                . "function markCopied(){copyBtn.textContent=cfg.copiedLabel;"
                . "window.setTimeout(function(){copyBtn.textContent=cfg.copyLabel;},1500);}"
                . "if(navigator.clipboard&&navigator.clipboard.writeText){"
                . "navigator.clipboard.writeText(txt).then(markCopied).catch(function(){});"
                . "}else{"
                . "var ta=document.createElement('textarea');ta.value=txt;ta.style.position='fixed';ta.style.opacity='0';"
                . "document.body.appendChild(ta);ta.select();try{document.execCommand('copy');markCopied();}catch(e){}"
                . "document.body.removeChild(ta);"
                . "}"
                . "});"
                . "}"
                . "tick();window.setInterval(tick,1000);"
                . "})();";
        }
    }
}

// Build Late Entry Pending Verification Panel (shown whenever pending students exist or
// when viewing a single quiz with Late Entry Guard enabled).
$latepanel = '';
if ($totalpendinglate > 0 || $singlequizlateenabled) {
    $latebadgeclass = $totalpendinglate > 0
        ? 'badge badge-danger bg-danger text-white ms-2'
        : 'badge badge-secondary bg-secondary text-white ms-2';

    $latepanel .= html_writer::start_div('card mb-4 border-warning shadow-sm examguard-lateentry-panel');
    $latepanel .= html_writer::start_div('card-header bg-warning text-dark d-flex flex-wrap justify-content-between align-items-center gap-2');
    $latepanel .= html_writer::div(
        html_writer::tag('strong', get_string('lateentry_panel_heading', 'local_examguard'), ['class' => 'h5 mb-0'])
        . ' '
        . html_writer::span(get_string('lateentry_panel_badge', 'local_examguard', $totalpendinglate), $latebadgeclass),
        'd-flex align-items-center flex-wrap'
    );
    $latepanel .= html_writer::link(
        $pageurl,
        get_string('activelocks_refresh', 'local_examguard'),
        ['class' => 'btn btn-outline-dark btn-sm']
    );
    $latepanel .= html_writer::end_div(); // card-header.

    $latepanel .= html_writer::start_div('card-body');
    if (empty($pendinglate)) {
        $latepanel .= html_writer::div(
            get_string('lateentry_panel_empty', 'local_examguard'),
            'text-muted mb-0'
        );
    } else {
        $latepanel .= html_writer::start_div('table-responsive');
        $latepanel .= html_writer::start_tag('table', ['class' => 'table table-sm table-striped table-hover mb-0']);
        $latepanel .= html_writer::start_tag('thead');
        $latepanel .= html_writer::start_tag('tr');
        $latepanel .= html_writer::tag('th', get_string('th_student', 'local_examguard'));
        if (!$cmid) {
            $latepanel .= html_writer::tag('th', get_string('th_quiz', 'local_examguard'));
        }
        $latepanel .= html_writer::tag('th', get_string('lateentry_th_delay', 'local_examguard'));
        $latepanel .= html_writer::tag('th', get_string('lateentry_th_recorded', 'local_examguard'));
        if ($canmanage) {
            $latepanel .= html_writer::tag('th', get_string('th_actions', 'local_examguard'));
        }
        $latepanel .= html_writer::end_tag('tr');
        $latepanel .= html_writer::end_tag('thead');
        $latepanel .= html_writer::start_tag('tbody');

        foreach ($pendinglate as $entry) {
            $studentname = fullname($entry);
            $meta = s($entry->username);
            if (!empty($entry->idnumber)) {
                $meta .= ' &middot; ' . s($entry->idnumber);
            }
            $studentcell = html_writer::link(
                new moodle_url('/user/profile.php', ['id' => (int) $entry->userid]),
                s($studentname),
                ['class' => 'font-weight-bold fw-bold']
            ) . html_writer::div($meta, 'examguard-muted');

            $delaycell = html_writer::span(
                format_time(max(1, (int) $entry->lateseconds)),
                'badge badge-danger bg-danger text-white'
            );
            $recordedcell = userdate((int) $entry->timecreated, get_string('strftimedatetimeshort', 'langconfig'));

            $latepanel .= html_writer::start_tag('tr');
            $latepanel .= html_writer::tag('td', $studentcell);
            if (!$cmid) {
                $quizlink = !empty($entry->cmid)
                    ? html_writer::link(new moodle_url('/local/examguard/index.php', ['cmid' => (int) $entry->cmid]),
                        format_string($entry->quizname))
                    : format_string($entry->quizname);
                $latepanel .= html_writer::tag('td', $quizlink);
            }
            $latepanel .= html_writer::tag('td', $delaycell);
            $latepanel .= html_writer::tag('td', $recordedcell);

            if ($canmanage) {
                $confirmmsg = get_string('lateentry_approve_confirm', 'local_examguard', $studentname);
                $approveform = html_writer::start_tag('form', [
                    'method'   => 'post',
                    'action'   => new moodle_url('/local/examguard/index.php'),
                    'class'    => 'd-inline',
                    'onsubmit' => 'return confirm(' . json_encode($confirmmsg,
                        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');',
                ]);
                $approveform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
                $approveform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'approvelateentry']);
                $approveform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'latequizid', 'value' => (int) $entry->quizid]);
                $approveform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'userid', 'value' => (int) $entry->userid]);
                if ($cmid > 0) {
                    $approveform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'cmid', 'value' => $cmid]);
                } else if ($courseid > 0) {
                    $approveform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
                }
                if (!$cmid && $quizid > 0) {
                    $approveform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'quizid', 'value' => $quizid]);
                }
                if ($search !== '') {
                    $approveform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'search', 'value' => $search]);
                }
                if ($q !== '') {
                    $approveform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'q', 'value' => $q]);
                }
                $approveform .= html_writer::empty_tag('input', [
                    'type'  => 'submit',
                    'class' => 'btn btn-success btn-sm font-weight-bold fw-bold',
                    'value' => get_string('lateentry_approve_btn', 'local_examguard'),
                ]);
                $approveform .= html_writer::end_tag('form');
                $latepanel .= html_writer::tag('td', $approveform);
            }
            $latepanel .= html_writer::end_tag('tr');
        }

        $latepanel .= html_writer::end_tag('tbody');
        $latepanel .= html_writer::end_tag('table');
        $latepanel .= html_writer::end_div(); // table-responsive.
    }
    $latepanel .= html_writer::end_div(); // card-body.
    $latepanel .= html_writer::end_div(); // card.
}

// Build Top Panel: "Sedang Terkunci Saat Ini" (Active Locks Panel).
$activepanel = html_writer::start_div('card mb-4 examguard-active-locks-panel');
$activepanel .= html_writer::start_div('card-header d-flex flex-wrap justify-content-between align-items-center gap-2');

$badgeclass = $totalactivelocks > 0 ? 'badge badge-danger bg-danger text-white ms-2' : 'badge badge-secondary bg-secondary text-white ms-2';
$activepanel .= html_writer::div(
    html_writer::tag('strong', get_string('activelocks_heading', 'local_examguard'), ['class' => 'h5 mb-0'])
    . ' '
    . html_writer::span(get_string('activelocks_badge', 'local_examguard', $totalactivelocks), $badgeclass),
    'd-flex align-items-center flex-wrap'
);

if ($canmanage && $totalactivelocks > 0) {
    $bulkconfirm = get_string('resetall_confirm', 'local_examguard', $totalactivelocks);
    $bulkform = html_writer::start_tag('form', [
        'method'   => 'post',
        'action'   => new moodle_url('/local/examguard/index.php'),
        'class'    => 'd-inline mb-0',
        'onsubmit' => 'return confirm(' . json_encode($bulkconfirm,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');',
    ]);
    $bulkform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    $bulkform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'resetallactive']);
    if ($cmid > 0) {
        $bulkform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'cmid', 'value' => $cmid]);
    } else if ($courseid > 0) {
        $bulkform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
    }
    if (!$cmid && $quizid > 0) {
        $bulkform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'quizid', 'value' => $quizid]);
    }
    if ($search !== '') {
        $bulkform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'search', 'value' => $search]);
    }
    if ($q !== '') {
        $bulkform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'q', 'value' => $q]);
    }
    $bulkform .= html_writer::empty_tag('input', [
        'type'  => 'submit',
        'class' => 'btn btn-danger btn-sm',
        'value' => get_string('resetall_btn', 'local_examguard'),
    ]);
    $bulkform .= html_writer::end_tag('form');
    $activepanel .= $bulkform;
}
$activepanel .= html_writer::end_div(); // card-header.

$activepanel .= html_writer::start_div('card-body');

// Quick search form (GET, param q) + Refresh button.
$quickform = html_writer::start_tag('form', [
    'method' => 'get',
    'action' => new moodle_url('/local/examguard/index.php'),
    'class'  => 'd-flex flex-wrap align-items-center mb-3 gap-2',
]);
if ($cmid > 0) {
    $quickform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'cmid', 'value' => $cmid]);
} else if ($courseid > 0) {
    $quickform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
}
if (!$cmid && $quizid > 0) {
    $quickform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'quizid', 'value' => $quizid]);
}
if ($search !== '') {
    $quickform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'search', 'value' => $search]);
}
$quickform .= html_writer::empty_tag('input', [
    'type'        => 'text',
    'name'        => 'q',
    'value'       => $q,
    'placeholder' => get_string('activelocks_search_placeholder', 'local_examguard'),
    'class'       => 'form-control form-control-sm me-2 mb-1',
    'style'       => 'max-width:360px;',
    'aria-label'  => get_string('activelocks_search_placeholder', 'local_examguard'),
]);
$quickform .= html_writer::empty_tag('input', [
    'type'  => 'submit',
    'class' => 'btn btn-primary btn-sm me-2 mb-1',
    'value' => get_string('activelocks_search_btn', 'local_examguard'),
]);
$quickform .= html_writer::link(
    $pageurl,
    get_string('activelocks_refresh', 'local_examguard'),
    ['class' => 'btn btn-outline-secondary btn-sm me-2 mb-1']
);
if ($q !== '') {
    $clearqparams = $stateparams;
    unset($clearqparams['q']);
    $quickform .= html_writer::link(
        new moodle_url('/local/examguard/index.php', $clearqparams),
        get_string('filterreset', 'local_examguard'),
        ['class' => 'btn btn-link btn-sm mb-1']
    );
}
$quickform .= html_writer::end_tag('form');
$activepanel .= $quickform;

if (empty($activelocks)) {
    $activepanel .= html_writer::div(
        get_string('activelocks_empty', 'local_examguard'),
        'text-muted mb-0'
    );
} else {
    $activepanel .= html_writer::start_div('table-responsive');
    $activepanel .= html_writer::start_tag('table', ['class' => 'table table-sm table-striped table-hover mb-0']);
    $activepanel .= html_writer::start_tag('thead');
    $activepanel .= html_writer::start_tag('tr');
    $activepanel .= html_writer::tag('th', get_string('th_student', 'local_examguard'));
    if (!$cmid) {
        $activepanel .= html_writer::tag('th', get_string('th_quiz', 'local_examguard'));
    }
    $activepanel .= html_writer::tag('th', get_string('th_lockstatus', 'local_examguard'));
    $activepanel .= html_writer::tag('th', get_string('th_totalviolations', 'local_examguard'));
    $activepanel .= html_writer::tag('th', get_string('th_frozen', 'local_examguard'));
    $activepanel .= html_writer::tag(
        'th',
        html_writer::span(
            s(get_string('th_tokenduration', 'local_examguard')) . ' &#9432;',
            '',
            [
                'title' => get_string('tokenduration_tooltip', 'local_examguard'),
                'style' => 'cursor:help;border-bottom:1px dotted currentColor;',
            ]
        )
    );
    if ($canmanage) {
        $activepanel .= html_writer::tag('th', get_string('th_actions', 'local_examguard'));
    }
    $activepanel .= html_writer::end_tag('tr');
    $activepanel .= html_writer::end_tag('thead');
    $activepanel .= html_writer::start_tag('tbody');

    foreach ($activelocks as $lock) {
        $studentname = fullname($lock);
        $meta = s($lock->username);
        if (!empty($lock->idnumber)) {
            $meta .= ' &middot; ' . s($lock->idnumber);
        }
        $studentcell = html_writer::link(
            new moodle_url('/user/profile.php', ['id' => (int) $lock->userid]),
            s($studentname),
            ['class' => 'font-weight-bold fw-bold']
        ) . html_writer::div($meta, 'examguard-muted');

        $statusparts = [];
        if (!empty($lock->tokenlocked)) {
            $statusparts[] = html_writer::span(
                get_string('activelocks_status_token', 'local_examguard'),
                'badge badge-warning bg-warning text-dark d-inline-block mb-1'
            );
        }
        if ((int) $lock->remaining > 0) {
            $clockhtml = html_writer::span(
                $formatremaining((int) $lock->remaining),
                'examguard-countdown-live text-white',
                ['data-examguard-until' => (int) $lock->penaltyuntil]
            );
            $statusparts[] = html_writer::span(
                get_string('activelocks_status_penalty', 'local_examguard', $clockhtml),
                'badge badge-danger bg-danger text-white d-inline-block'
            );
        }
        $remainingcell = html_writer::div(implode(' ', $statusparts), 'd-flex flex-wrap align-items-center gap-1');

        $frozencell = ((int) $lock->frozenseconds > 0) ? format_time((int) $lock->frozenseconds) : '-';

        $durinfo = $activelockdurations['by_attempt'][(int) $lock->attemptid] ?? null;
        $dursecs = $durinfo ? max(0, (int) $durinfo['seconds']) : 0;
        $duractive = $durinfo && !empty($durinfo['active']);
        $dursince = $durinfo ? (int) ($durinfo['active_since'] ?? 0) : 0;
        $durprev = ($duractive && $durinfo) ? max(0, $dursecs - (int) ($durinfo['active_secs'] ?? 0)) : $dursecs;
        if ($durinfo === null && !empty($lock->tokenlocked) && !empty($lock->tokenlocktime)) {
            $dursince = (int) $lock->tokenlocktime;
            $dursecs = max(0, $servernow - $dursince);
            $duractive = true;
            $durprev = 0;
        }
        $durtooltip = $duractive
            ? get_string('tokenduration_active_tooltip', 'local_examguard')
            : get_string('tokenduration_tooltip', 'local_examguard');
        $durformatted = \local_examguard\penalty_manager::format_duration_seconds($dursecs, true);
        if ($duractive && $dursince > 0) {
            $durcell = html_writer::span(
                s($durformatted),
                'font-weight-bold fw-bold',
                [
                    'title'                      => $durtooltip,
                    'data-examguard-elapsed-since' => $dursince,
                    'data-examguard-elapsed-prev'  => $durprev,
                    'style'                      => 'font-variant-numeric:tabular-nums;',
                ]
            ) . ' ' . html_writer::span(
                s(get_string('tokenduration_active_badge', 'local_examguard')),
                'badge badge-warning bg-warning text-dark',
                ['title' => $durtooltip]
            );
        } else if ($dursecs > 0) {
            $durcell = html_writer::span(s($durformatted), 'font-weight-bold fw-bold', ['title' => $durtooltip]);
        } else {
            $durcell = html_writer::span(s($durformatted), 'examguard-muted', ['title' => $durtooltip]);
        }

        $activepanel .= html_writer::start_tag('tr');
        $activepanel .= html_writer::tag('td', $studentcell);
        if (!$cmid) {
            $quizlink = !empty($lock->cmid)
                ? html_writer::link(new moodle_url('/local/examguard/index.php', ['cmid' => (int) $lock->cmid]),
                    format_string($lock->quizname))
                : format_string($lock->quizname);
            $activepanel .= html_writer::tag('td', $quizlink);
        }
        $activepanel .= html_writer::tag('td', $remainingcell);
        $activepanel .= html_writer::tag('td', (string) (int) $lock->violationcount);
        $activepanel .= html_writer::tag('td', $frozencell);
        $activepanel .= html_writer::tag('td', $durcell);

        if ($canmanage) {
            $confirmmsg = get_string('resetpenalty_confirm', 'local_examguard', $studentname);
            $rowform = html_writer::start_tag('form', [
                'method'   => 'post',
                'action'   => new moodle_url('/local/examguard/index.php'),
                'class'    => 'd-inline',
                'onsubmit' => 'return confirm(' . json_encode($confirmmsg,
                    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');',
            ]);
            $rowform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
            $rowform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'resetpenalty']);
            $rowform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'attemptid', 'value' => (int) $lock->attemptid]);
            $rowform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'userid', 'value' => (int) $lock->userid]);
            if ($cmid > 0) {
                $rowform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'cmid', 'value' => $cmid]);
            } else if ($courseid > 0) {
                $rowform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
            }
            if (!$cmid && $quizid > 0) {
                $rowform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'quizid', 'value' => $quizid]);
            }
            if ($search !== '') {
                $rowform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'search', 'value' => $search]);
            }
            if ($q !== '') {
                $rowform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'q', 'value' => $q]);
            }
            $rowform .= html_writer::empty_tag('input', [
                'type'  => 'submit',
                'class' => 'btn btn-warning btn-sm',
                'value' => get_string('resetpenalty', 'local_examguard'),
            ]);
            $rowform .= html_writer::end_tag('form');
            $activepanel .= html_writer::tag('td', $rowform);
        }
        $activepanel .= html_writer::end_tag('tr');
    }

    $activepanel .= html_writer::end_tag('tbody');
    $activepanel .= html_writer::end_tag('table');
    $activepanel .= html_writer::end_div(); // table-responsive.
}

$activepanel .= html_writer::end_div(); // card-body.
$activepanel .= html_writer::end_div(); // card.

// Filter form for historical logs table.
$filterhtml = html_writer::start_tag('form', [
    'method' => 'get',
    'action' => new moodle_url('/local/examguard/index.php'),
    'class'  => 'examguard-report-filters mb-3',
]);
$filterhtml .= html_writer::start_div('d-flex flex-wrap align-items-end');

if ($cmid > 0) {
    $filterhtml .= html_writer::empty_tag('input', [
        'type' => 'hidden', 'name' => 'cmid', 'value' => $cmid,
    ]);
} else if (!$courseid) {
    $courseoptions = [0 => get_string('allcourses', 'local_examguard')];
    foreach ($courses as $courserecord) {
        $courseoptions[$courserecord->id] = format_string($courserecord->fullname);
    }
    $filterhtml .= html_writer::start_div('me-2 mb-2');
    $filterhtml .= html_writer::label(get_string('filtercourse', 'local_examguard'), 'examguard-course',
        true, ['class' => 'd-block']);
    $filterhtml .= html_writer::select($courseoptions, 'courseid', $courseid, false,
        ['id' => 'examguard-course', 'class' => 'custom-select']);
    $filterhtml .= html_writer::end_div();
} else {
    $filterhtml .= html_writer::empty_tag('input', [
        'type' => 'hidden', 'name' => 'courseid', 'value' => $courseid,
    ]);
    if ($quizzes) {
        $quizoptions = [0 => get_string('allquizzes', 'local_examguard')];
        foreach ($quizzes as $quizrecord) {
            $quizoptions[$quizrecord->id] = format_string($quizrecord->name);
        }
        $filterhtml .= html_writer::start_div('me-2 mb-2');
        $filterhtml .= html_writer::label(get_string('filterquiz', 'local_examguard'), 'examguard-quiz',
            true, ['class' => 'd-block']);
        $filterhtml .= html_writer::select($quizoptions, 'quizid', $quizid, false,
            ['id' => 'examguard-quiz', 'class' => 'custom-select']);
        $filterhtml .= html_writer::end_div();
    }
}

if ($q !== '') {
    $filterhtml .= html_writer::empty_tag('input', [
        'type' => 'hidden', 'name' => 'q', 'value' => $q,
    ]);
}

$filterhtml .= html_writer::start_div('me-2 mb-2');
$filterhtml .= html_writer::label(get_string('filterstudent', 'local_examguard'), 'examguard-search',
    true, ['class' => 'd-block']);
$filterhtml .= html_writer::empty_tag('input', [
    'type'  => 'text',
    'name'  => 'search',
    'id'    => 'examguard-search',
    'value' => $search,
    'class' => 'form-control',
]);
$filterhtml .= html_writer::end_div();

$filterhtml .= html_writer::empty_tag('input', [
    'type'  => 'submit',
    'class' => 'btn btn-primary mb-2 me-2',
    'value' => get_string('filterapply', 'local_examguard'),
]);
$filterhtml .= html_writer::link(
    new moodle_url('/local/examguard/index.php', $baseparams),
    get_string('filterreset', 'local_examguard'),
    ['class' => 'btn btn-secondary mb-2']
);
$filterhtml .= html_writer::end_div();
$filterhtml .= html_writer::end_tag('form');

// Summary cards.
$summaryhtml = html_writer::start_div('examguard-report-summary');
$cards = [
    [get_string('summarytotal', 'local_examguard'), $totallogs],
    [get_string('summarystudents', 'local_examguard'), $totalstudents],
    [get_string('summarytoday', 'local_examguard'), $totaltoday],
];
foreach ($cards as $card) {
    $summaryhtml .= html_writer::div(
        html_writer::div((string) $card[1], 'h3 mb-0')
        . html_writer::div($card[0], 'examguard-muted'),
        'card card-body'
    );
}
$summaryhtml .= html_writer::end_div();

// Lightweight live countdown & elapsed leave-duration script for the Active Locks table (vanilla ES5).
$durshorttpl = json_encode(
    get_string('duration_seconds_short', 'local_examguard', '{$a}'),
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
);
$durclocktpl = json_encode(
    get_string('duration_seconds_clock', 'local_examguard', (object) ['seconds' => '{$s}', 'clock' => '{$c}']),
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
);
$countdownjs = "(function(){"
    . "var nodes=document.querySelectorAll('[data-examguard-until]');"
    . "var elapsed=document.querySelectorAll('[data-examguard-elapsed-since]');"
    . "if(!nodes.length&&!elapsed.length){return;}"
    . "var offset=" . $servernow . "-Math.floor(new Date().getTime()/1000);"
    . "var shortTpl=" . $durshorttpl . ";"
    . "var clockTpl=" . $durclocktpl . ";"
    . "function pad(n){return n<10?'0'+n:String(n);}"
    . "function fmt(s){"
    . "s=Math.max(0,Math.floor(s));"
    . "var h=Math.floor(s/3600),m=Math.floor((s%3600)/60),r=s%60;"
    . "return h>0?pad(h)+':'+pad(m)+':'+pad(r):pad(m)+':'+pad(r);"
    . "}"
    . "function fmtDur(s){"
    . "s=Math.max(0,Math.floor(s));"
    . "if(s===0){return shortTpl.split('{\$a}').join('0');}"
    . "return clockTpl.split('{\$s}').join(String(s)).split('{\$c}').join(fmt(s));"
    . "}"
    . "function tick(){"
    . "var now=Math.floor(new Date().getTime()/1000)+offset;"
    . "for(var i=0;i<nodes.length;i++){"
    . "var until=parseInt(nodes[i].getAttribute('data-examguard-until'),10)||0;"
    . "nodes[i].textContent=fmt(until-now);"
    . "}"
    . "for(var j=0;j<elapsed.length;j++){"
    . "var since=parseInt(elapsed[j].getAttribute('data-examguard-elapsed-since'),10)||0;"
    . "var prev=parseInt(elapsed[j].getAttribute('data-examguard-elapsed-prev'),10)||0;"
    . "if(since>0){elapsed[j].textContent=fmtDur(prev+Math.max(0,now-since));}"
    . "}"
    . "}"
    . "tick();window.setInterval(tick,1000);"
    . "})();";

$canexportgrades = false;
if ($courseid > 0) {
    $exportcontext = ($context instanceof \context_course) ? $context : context_course::instance($courseid);
    $canexportgrades = \local_examguard\grade_exporter::can_export($exportcontext);
}

$canmonitortokens = has_capability('local/examguard:viewreport', $context)
    || has_capability('local/examguard:manage', $context)
    || ($courseid === 0 && \local_examguard\penalty_manager::user_can_access_token_monitor((int) $USER->id, 0));

echo $OUTPUT->header();
if ($canmonitortokens || $canexportgrades) {
    $headeractions = '';
    if ($canmonitortokens) {
        $tokensparams = ($courseid > 0) ? ['courseid' => $courseid] : [];
        $tokensurl = new moodle_url('/local/examguard/tokens.php', $tokensparams);
        $headeractions .= html_writer::link(
            $tokensurl,
            get_string('tokenmonitor_btn', 'local_examguard'),
            ['class' => 'btn btn-outline-primary btn-sm']
        );
    }
    if ($canexportgrades) {
        $exporturl = new moodle_url('/local/examguard/export_grades.php', ['courseid' => $courseid]);
        $headeractions .= html_writer::link(
            $exporturl,
            get_string('exportgrades_btn', 'local_examguard'),
            ['class' => 'btn btn-outline-success btn-sm']
        );
    }
    echo html_writer::div($headeractions, 'd-flex flex-wrap justify-content-end gap-2 mb-3');
}
echo html_writer::div(get_string('reportintro', 'local_examguard'), 'alert alert-info');
if ($tokencard !== '') {
    echo $tokencard;
}
if ($latepanel !== '') {
    echo $latepanel;
}
echo $activepanel;
echo $summaryhtml;
echo html_writer::tag('h4', get_string('historylogs_heading', 'local_examguard'), ['class' => 'mt-3 mb-1']);
echo html_writer::div(s(get_string('tokenduration_note', 'local_examguard')), 'text-muted small mb-2');
echo $filterhtml;
$table->out($perpage, true);
if (!empty($activelocks)) {
    echo html_writer::tag('script', $countdownjs);
}
if ($tokencardjs !== '') {
    echo html_writer::tag('script', $tokencardjs);
}
$creditslink = html_writer::link(
    'https://librian.my.id',
    'https://librian.my.id',
    ['target' => '_blank', 'rel' => 'noopener noreferrer']
);
$credits = get_string('plugincredits', 'local_examguard', (object) [
    'author'  => 'Librian Yudhista Pambudi',
    'website' => $creditslink,
]);
echo html_writer::div($credits, 'text-muted small mt-4 border-top pt-2');
echo $OUTPUT->footer();
