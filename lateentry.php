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
 * Student Late Entry Guard gate shown when a student attempts to enter a quiz
 * past the allowed entry window without proctor attendance verification.
 *
 * @package    local_examguard
 * @copyright  2026 Librian Yudhista Pambudi (https://librian.my.id)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examguard\lang_helper;
use local_examguard\penalty_manager;

$cmid      = required_param('cmid', PARAM_INT);
$attemptid = optional_param('attempt', 0, PARAM_INT);

list($course, $cm) = get_course_and_cm_from_cmid($cmid, 'quiz');
$quiz = $DB->get_record('quiz', ['id' => (int) $cm->instance], '*', MUST_EXIST);

require_login($course, false, $cm);

$context = context_module::instance($cm->id);
$quizviewurl = new moodle_url('/mod/quiz/view.php', ['id' => (int) $cm->id]);
$courseurl = new moodle_url('/course/view.php', ['id' => (int) $course->id]);

// Teachers, previewers and proctors are never blocked by Late Entry Guard.
if (is_siteadmin()
        || has_capability('mod/quiz:preview', $context)
        || has_capability('local/examguard:viewreport', $context)
        || has_capability('local/examguard:manage', $context)) {
    redirect($quizviewurl);
}

require_capability('mod/quiz:attempt', $context);

$attempt = null;
if ($attemptid > 0) {
    $rec = $DB->get_record('quiz_attempts', ['id' => $attemptid]);
    if ($rec && (int) $rec->userid === (int) $USER->id
            && (int) $rec->quiz === (int) $quiz->id
            && empty($rec->preview)
            && (string) $rec->state === 'inprogress') {
        $attempt = $rec;
    } else {
        $attemptid = 0;
    }
}

$resumeurl = ($attempt !== null)
    ? new moodle_url('/mod/quiz/attempt.php', [
        'attempt' => (int) $attempt->id,
        'cmid'    => (int) $cm->id,
        'page'    => max(0, (int) ($attempt->currentpage ?? 0)),
    ])
    : $quizviewurl;

$globalenabled = penalty_manager::setting_bool('enabled', true);
$quizcfg = $globalenabled ? penalty_manager::get_quiz_config((int) $quiz->id) : null;
if ($quizcfg === null || (int) ($quizcfg->lateentryenabled ?? 0) !== 1) {
    redirect($resumeurl);
}

$now = time();
$late = penalty_manager::evaluate_late_entry($quiz, (int) $cm->id, (int) $USER->id, $quizcfg, $now, $attempt);
if (empty($late['blocked'])) {
    redirect($resumeurl);
}

// Ensure the pending block record exists (idempotent; does not duplicate logs).
$laterecord = penalty_manager::record_late_entry_block(
    $quiz,
    $cm,
    (int) $USER->id,
    (int) $late['lateseconds'],
    $attemptid,
    $now
);

$quizlang = lang_helper::resolve_lang($quizcfg->lang ?? null);
$pageparams = ['cmid' => (int) $cm->id];
if ($attemptid > 0) {
    $pageparams['attempt'] = $attemptid;
}
$pageurl = new moodle_url('/local/examguard/lateentry.php', $pageparams);

$PAGE->set_url($pageurl);
$PAGE->set_context($context);
$PAGE->set_cm($cm, $course);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(lang_helper::get_string('lateentry_title', $quizlang));
$PAGE->set_heading(format_string($quiz->name));

$studentinfo = (object) [
    'fullname' => fullname($USER),
    'username' => $USER->username,
];
$deadlinetext = !empty($late['deadline'])
    ? userdate((int) $late['deadline'], get_string('strftimedatetimeshort', 'langconfig'))
    : '-';
$delaysecs = max((int) ($laterecord->lateseconds ?? 0), (int) ($late['lateseconds'] ?? 0));
$delaytext = format_time($delaysecs);
$ajaxurl = (new moodle_url('/local/examguard/ajax.php'))->out(false);

echo $OUTPUT->header();

echo html_writer::tag(
    'style',
    '.examguard-lateentry-wrap{max-width:620px;margin:24px auto;padding:0 12px;box-sizing:border-box;}'
    . '.examguard-lateentry-alert{background:#f8d7da;border:1px solid #f1aeb5;border-left:5px solid #dc3545;'
    . 'color:#58151c;border-radius:6px;padding:16px 18px;font-size:1.05rem;font-weight:600;line-height:1.55;}'
);

echo html_writer::start_div('examguard-lateentry-wrap');
echo html_writer::start_div('card shadow-sm border-danger');

echo html_writer::start_div('card-header bg-danger text-white');
echo html_writer::tag('h4', s(lang_helper::get_string('lateentry_title', $quizlang)), ['class' => 'mb-0 h5']);
echo html_writer::end_div();

echo html_writer::start_div('card-body');

echo html_writer::div(
    s(lang_helper::get_string('lateentry_alert', $quizlang)),
    'examguard-lateentry-alert mb-3',
    ['role' => 'alert']
);

echo html_writer::start_div('alert alert-light border small mb-3');
echo html_writer::div(
    s(lang_helper::get_string('tokengate_student', $quizlang, $studentinfo)),
    'fw-bold font-weight-bold'
);
echo html_writer::div(
    s(lang_helper::get_string('lateentry_deadline_info', $quizlang, $deadlinetext)),
    'mt-1 text-muted'
);
echo html_writer::div(
    s(lang_helper::get_string('lateentry_delay_info', $quizlang, $delaytext)),
    'mt-1 text-danger fw-bold font-weight-bold'
);
echo html_writer::end_div();

echo html_writer::start_div('d-flex flex-wrap gap-2');
echo html_writer::link(
    $pageurl,
    s(lang_helper::get_string('lateentry_check_btn', $quizlang)),
    ['class' => 'btn btn-primary me-2 mb-1']
);
echo html_writer::link(
    $courseurl,
    s(lang_helper::get_string('lateentry_back_course', $quizlang)),
    ['class' => 'btn btn-outline-secondary mb-1']
);
echo html_writer::end_div();

echo html_writer::tag(
    'p',
    s(lang_helper::get_string('lateentry_autounlock_hint', $quizlang)),
    ['class' => 'text-muted small mt-3 mb-0']
);

echo html_writer::end_div(); // card-body.
echo html_writer::end_div(); // card.
echo html_writer::end_div(); // wrap.

// Strict vanilla ES5 polling: automatically redirects into the exam once proctor unlocks access.
$pollcfg = json_encode([
    'ajaxurl'   => $ajaxurl,
    'sesskey'   => sesskey(),
    'cmid'      => (int) $cm->id,
    'attemptid' => $attemptid,
    'resumeurl' => $resumeurl->out(false),
], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

$polljs = "(function(){"
    . "var cfg=" . $pollcfg . ";"
    . "var inflight=false;"
    . "function poll(){"
    . "if(inflight){return;}"
    . "inflight=true;"
    . "var body='action=lateentrystatus&sesskey='+encodeURIComponent(cfg.sesskey)"
    . "+'&cmid='+encodeURIComponent(cfg.cmid)"
    . "+'&attemptid='+encodeURIComponent(cfg.attemptid);"
    . "if(window.fetch){"
    . "window.fetch(cfg.ajaxurl,{method:'POST',credentials:'same-origin',"
    . "headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body:body})"
    . ".then(function(r){return r.json();})"
    . ".then(function(d){"
    . "inflight=false;"
    . "if(d&&d.status==='ok'&&d.blocked===false){window.location.replace(cfg.resumeurl);}"
    . "}).catch(function(){inflight=false;});"
    . "}else{"
    . "var xhr=new XMLHttpRequest();"
    . "xhr.open('POST',cfg.ajaxurl,true);"
    . "xhr.setRequestHeader('Content-Type','application/x-www-form-urlencoded;charset=UTF-8');"
    . "xhr.onreadystatechange=function(){"
    . "if(xhr.readyState!==4){return;}"
    . "inflight=false;"
    . "try{"
    . "var d=JSON.parse(xhr.responseText);"
    . "if(d&&d.status==='ok'&&d.blocked===false){window.location.replace(cfg.resumeurl);}"
    . "}catch(e){}"
    . "};"
    . "xhr.send(body);"
    . "}"
    . "}"
    . "window.setInterval(poll,5000);"
    . "})();";

echo html_writer::tag('script', $polljs);
echo $OUTPUT->footer();
