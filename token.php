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
 * Student Re-entry Token gate for attempts locked after leaving the active exam page.
 *
 * @package    local_examguard
 * @copyright  2026 Librian Yudhista Pambudi (https://librian.my.id)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examguard\lang_helper;
use local_examguard\penalty_manager;

$attemptid = required_param('attempt', PARAM_INT);
$cmid      = optional_param('cmid', 0, PARAM_INT);
$page      = max(0, optional_param('page', 0, PARAM_INT));

$attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid]);
if (!$attempt) {
    throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
}

$quiz = $DB->get_record('quiz', ['id' => $attempt->quiz]);
if (!$quiz) {
    throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
}

$cm = get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course, false, MUST_EXIST);
if ($cmid > 0 && (int) $cm->id !== $cmid) {
    throw new \moodle_exception('errorinvalidattempt', 'local_examguard');
}
$cmid = (int) $cm->id;

$course = $DB->get_record('course', ['id' => $quiz->course], '*', MUST_EXIST);
require_login($course, false, $cm);

if ((int) $attempt->userid !== (int) $USER->id || !empty($attempt->preview)) {
    throw new \moodle_exception('errornopermission', 'local_examguard');
}

$context = context_module::instance($cmid);
require_capability('mod/quiz:attempt', $context);

$quizviewurl = new moodle_url('/mod/quiz/view.php', ['id' => $cmid]);
if ((string) $attempt->state !== 'inprogress') {
    unset($SESSION->local_examguard_active);
    redirect($quizviewurl);
}

$attempturl = new moodle_url('/mod/quiz/attempt.php', [
    'attempt' => $attemptid,
    'cmid'    => $cmid,
    'page'    => $page,
]);

$globalenabled = penalty_manager::setting_bool('enabled', true);
$quizcfg = $globalenabled ? penalty_manager::get_quiz_config((int) $quiz->id) : null;
if ($quizcfg === null) {
    unset($SESSION->local_examguard_active);
    redirect($attempturl);
}

$quizlang = lang_helper::resolve_lang($quizcfg->lang ?? null);
$state = penalty_manager::get_state($attemptid, (int) $USER->id);

// Keep the active attempt tracked in session while locked so escaping token.php returns here.
$SESSION->local_examguard_active = [
    'attemptid' => $attemptid,
    'cmid'      => $cmid,
    'quizid'    => (int) $quiz->id,
    'page'      => $page,
    'timestart' => (int) $attempt->timestart,
];

// If no longer tokenlocked (e.g., proctor clicked Reset Penalty), resume the exam immediately.
if (!$state || (int) ($state->tokenlocked ?? 0) !== 1) {
    redirect($attempturl);
}

// Session-scoped brute-force rate limiting: max 5 failed tries per 60s -> 30s cooldown.
if (!isset($SESSION->local_examguard_token_rl) || !is_array($SESSION->local_examguard_token_rl)) {
    $SESSION->local_examguard_token_rl = [];
}
if (!isset($SESSION->local_examguard_token_rl[$attemptid])
        || !is_array($SESSION->local_examguard_token_rl[$attemptid])) {
    $SESSION->local_examguard_token_rl[$attemptid] = [
        'fails'        => [],
        'blockeduntil' => 0,
    ];
}

$now = time();
$rl = &$SESSION->local_examguard_token_rl[$attemptid];
$rl['fails'] = array_values(array_filter(
    (array) ($rl['fails'] ?? []),
    static function($ts) use ($now): bool {
        return ((int) $ts) >= ($now - 60);
    }
));
$blockeduntil = (int) ($rl['blockeduntil'] ?? 0);
$errormessage = '';
$enteredcode = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_sesskey();

    $enteredcode = strtoupper(trim(optional_param('tokencode', '', PARAM_RAW_TRIMMED)));

    if ($blockeduntil > $now) {
        $wait = max(1, $blockeduntil - $now);
        $errormessage = lang_helper::get_string('tokengate_ratelimited', $quizlang, $wait);
    } else if ($enteredcode === '') {
        $errormessage = lang_helper::get_string('tokengate_empty', $quizlang);
    } else {
        $result = penalty_manager::unlock_attempt_with_token($attemptid, (int) $USER->id, $enteredcode, $now);
        if (!empty($result['unlocked'])) {
            unset($SESSION->local_examguard_token_rl[$attemptid]);
            redirect($attempturl);
        }

        $rl['fails'][] = $now;
        if (count($rl['fails']) >= 5) {
            $rl['fails'] = [];
            $rl['blockeduntil'] = $now + 30;
            $blockeduntil = $rl['blockeduntil'];
            $errormessage = lang_helper::get_string('tokengate_ratelimited', $quizlang, 30);
        } else {
            $errormessage = lang_helper::get_string('tokengate_invalid', $quizlang);
        }
    }
} else if ($blockeduntil > $now) {
    $wait = max(1, $blockeduntil - $now);
    $errormessage = lang_helper::get_string('tokengate_ratelimited', $quizlang, $wait);
}

$pageurl = new moodle_url('/local/examguard/token.php', [
    'attempt' => $attemptid,
    'cmid'    => $cmid,
    'page'    => $page,
]);

$PAGE->set_url($pageurl);
$PAGE->set_context($context);
$PAGE->set_cm($cm, $course);
$PAGE->set_pagelayout('secure');
$PAGE->set_title(lang_helper::get_string('tokengate_title', $quizlang));
$PAGE->set_heading(format_string($quiz->name));

$violationcount = $state ? (int) $state->violationcount : 1;
$studentinfo = (object) [
    'fullname' => fullname($USER),
    'username' => $USER->username,
];

$ajaxurl = (new moodle_url('/local/examguard/ajax.php'))->out(false);
$isratelimited = ($blockeduntil > $now);

$rendernow = time();
$since = penalty_manager::get_active_token_lock_since($attemptid, (int) $USER->id, $state, $rendernow);
$elapsed = max(0, $rendernow - $since);
$initialaway = sprintf('%02d:%02d', intdiv($elapsed, 60), $elapsed % 60);

echo $OUTPUT->header();

// Hide residual chrome if theme ignores secure layout elements.
echo html_writer::tag(
    'style',
    '#page-navbar,.breadcrumb,.drawer-left,.drawer-left-toggle,#theme_boost-drawers-courseindex,#page-footer{display:none !important;}'
    . '.examguard-tokengate-wrap{max-width:560px;margin:24px auto;padding:0 12px;box-sizing:border-box;}'
    . '.examguard-tokengate-away{background:#fff3cd;border:1px solid #ffe69c;border-left:4px solid #f59e0b;'
    . 'color:#664d03;border-radius:6px;padding:12px 14px;font-size:0.95rem;line-height:1.45;}'
    . '#examguard-away-timer{font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;'
    . 'font-variant-numeric:tabular-nums;font-weight:700;font-size:1.05em;color:#b45309;}'
    . '.examguard-tokengate-input{font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;'
    . 'font-size:28px;font-weight:700;letter-spacing:8px;text-transform:uppercase;text-align:center;}'
);

echo html_writer::start_div('examguard-tokengate-wrap');
echo html_writer::start_div('card shadow-sm border-danger');

echo html_writer::start_div('card-header bg-danger text-white');
echo html_writer::tag('h4', s(lang_helper::get_string('tokengate_title', $quizlang)), ['class' => 'mb-0 h5']);
echo html_writer::end_div();

echo html_writer::start_div('card-body');
echo html_writer::tag('p', s(lang_helper::get_string('tokengate_desc', $quizlang)), ['class' => 'mb-3']);

echo html_writer::start_div('alert alert-light border small mb-3');
echo html_writer::div(s(lang_helper::get_string('tokengate_student', $quizlang, $studentinfo)), 'fw-bold font-weight-bold');
echo html_writer::div(s(lang_helper::get_string('tokengate_violations', $quizlang, $violationcount)), 'text-danger mt-1');
echo html_writer::end_div();

$awaytimerspan = html_writer::span(
    $initialaway,
    '',
    [
        'id'         => 'examguard-away-timer',
        'data-since' => $since,
    ]
);
echo html_writer::div(
    lang_helper::get_string('tokengate_away_warning', $quizlang, $awaytimerspan),
    'examguard-tokengate-away mb-3',
    ['role' => 'status', 'aria-live' => 'off']
);

if ($errormessage !== '') {
    echo html_writer::div(s($errormessage), 'alert alert-danger', ['role' => 'alert']);
}

echo html_writer::start_tag('form', [
    'method' => 'post',
    'action' => $pageurl,
    'autocomplete' => 'off',
]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'attempt', 'value' => $attemptid]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'cmid', 'value' => $cmid]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'page', 'value' => $page]);

echo html_writer::start_div('mb-3');
echo html_writer::label(
    s(lang_helper::get_string('tokengate_label', $quizlang)),
    'examguard-tokencode',
    true,
    ['class' => 'form-label fw-bold font-weight-bold d-block']
);
$inputattrs = [
    'type'           => 'text',
    'name'           => 'tokencode',
    'id'             => 'examguard-tokencode',
    'value'          => $enteredcode,
    'maxlength'      => '10',
    'autocomplete'   => 'off',
    'autocapitalize' => 'characters',
    'spellcheck'     => 'false',
    'autofocus'      => 'autofocus',
    'placeholder'    => lang_helper::get_string('tokengate_placeholder', $quizlang),
    'class'          => 'form-control form-control-lg examguard-tokengate-input',
];
if ($isratelimited) {
    $inputattrs['disabled'] = 'disabled';
}
echo html_writer::empty_tag('input', $inputattrs);
echo html_writer::end_div();

$submitattrs = [
    'type'  => 'submit',
    'class' => 'btn btn-primary btn-lg w-100 btn-block',
];
if ($isratelimited) {
    $submitattrs['disabled'] = 'disabled';
}
echo html_writer::tag('button', s(lang_helper::get_string('tokengate_submit', $quizlang)), $submitattrs);
echo html_writer::end_tag('form');

echo html_writer::tag(
    'p',
    s(lang_helper::get_string('tokengate_autounlock_hint', $quizlang)),
    ['class' => 'text-muted small mt-3 mb-0']
);

echo html_writer::end_div(); // card-body.
echo html_writer::end_div(); // card.
echo html_writer::end_div(); // wrap.

// Lightweight vanilla ES5 runtime:
// 1) Updates #examguard-away-timer every 1 second from server-anchored lock epoch (zero extra requests).
// 2) Polls status every 5 seconds so proctor Reset Penalty resumes the exam automatically.
$pollcfg = json_encode([
    'ajaxurl'    => $ajaxurl,
    'sesskey'    => sesskey(),
    'attemptid'  => $attemptid,
    'cmid'       => $cmid,
    'attempturl' => $attempturl->out(false),
    'viewurl'    => $quizviewurl->out(false),
    'since'      => $since,
    'servernow'  => $rendernow,
], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

$polljs = "(function(){"
    . "var cfg=" . $pollcfg . ";"
    . "var inp=document.getElementById('examguard-tokencode');"
    . "if(inp){inp.addEventListener('input',function(){this.value=this.value.toUpperCase().replace(/[^A-Z0-9]/g,'');});}"
    . "var awayEl=document.getElementById('examguard-away-timer');"
    . "var sinceEpoch=parseInt(cfg.since,10)||0;"
    . "var nowMs=Date.now?Date.now():new Date().getTime();"
    . "var srvOffset=(parseInt(cfg.servernow,10)||0)-Math.floor(nowMs/1000);"
    . "function pad2(n){return n<10?'0'+n:String(n);}"
    . "function updateAwayTimer(){"
    . "if(!awayEl||sinceEpoch<=0){return;}"
    . "var curSec=((Date.now?Date.now():new Date().getTime())/1000)+srvOffset;"
    . "var elapsed=Math.max(0,Math.floor(curSec-sinceEpoch));"
    . "var mins=Math.floor(elapsed/60);"
    . "var secs=elapsed%60;"
    . "awayEl.textContent=pad2(mins)+':'+pad2(secs);"
    . "}"
    . "if(awayEl&&sinceEpoch>0){updateAwayTimer();window.setInterval(updateAwayTimer,1000);}"
    . "var inflight=false;"
    . "function poll(){"
    . "if(inflight){return;}"
    . "inflight=true;"
    . "var body='action=status&sesskey='+encodeURIComponent(cfg.sesskey)"
    . "+'&attemptid='+encodeURIComponent(cfg.attemptid)"
    . "+'&cmid='+encodeURIComponent(cfg.cmid);"
    . "if(window.fetch){"
    . "window.fetch(cfg.ajaxurl,{method:'POST',credentials:'same-origin',"
    . "headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body:body})"
    . ".then(function(r){return r.json();})"
    . ".then(function(d){"
    . "inflight=false;"
    . "if(!d||d.status!=='ok'){return;}"
    . "if(d.finished){window.location.replace(cfg.viewurl);return;}"
    . "if(d.tokenlocked===false){window.location.replace(cfg.attempturl);}"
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
    . "if(!d||d.status!=='ok'){return;}"
    . "if(d.finished){window.location.replace(cfg.viewurl);return;}"
    . "if(d.tokenlocked===false){window.location.replace(cfg.attempturl);}"
    . "}catch(e){}"
    . "};"
    . "xhr.send(body);"
    . "}"
    . "}"
    . "window.setInterval(poll,5000);"
    . "})();";

echo html_writer::tag('script', $polljs);
echo $OUTPUT->footer();
