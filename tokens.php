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
 * Centralized Live Token Monitor for proctors and invigilators.
 *
 * Allows authorised teachers, proctors and administrators to monitor and rotate
 * active Re-entry Tokens across multiple concurrent quizzes from a single screen,
 * with multi-course filtering and a high-contrast Projector / Fullscreen display mode.
 *
 * @package    local_examguard
 * @copyright  2026 Librian Yudhista Pambudi (https://librian.my.id)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_examguard\penalty_manager;

$courseid = optional_param('courseid', 0, PARAM_INT);
$rawcourseids = optional_param('courseids', '', PARAM_TEXT);
$urlcourseids = penalty_manager::normalise_course_ids($rawcourseids);
$ongoing = optional_param('ongoing', 1, PARAM_INT);
$onlyongoing = ($ongoing !== 0);

$urlhascourseid = ($courseid > 0);
$urlhascourseids = (trim($rawcourseids) !== '');

$course = null;
$urlparams = [];
if ($courseid > 0) {
    $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
    require_login($course);
    $context = context_course::instance($courseid);
    if (!has_capability('local/examguard:viewreport', $context)
            && !has_capability('local/examguard:manage', $context)) {
        require_capability('local/examguard:viewreport', $context);
    }
    $urlparams['courseid'] = $courseid;
    $PAGE->set_context($context);
    $PAGE->set_pagelayout('incourse');
    $PAGE->set_title(get_string('tokenmonitor_title', 'local_examguard'));
    $PAGE->set_heading(format_string($course->fullname));
} else {
    require_login();
    $context = context_system::instance();
    $PAGE->set_context($context);
    if (!penalty_manager::user_can_access_token_monitor((int) $USER->id, 0)) {
        throw new \required_capability_exception(
            $context,
            'local/examguard:viewreport',
            'nopermissions',
            ''
        );
    }
    $PAGE->set_pagelayout('standard');
    $PAGE->set_title(get_string('tokenmonitor_title', 'local_examguard'));
    $PAGE->set_heading(get_string('tokenmonitor_title', 'local_examguard'));
}

if (!empty($urlcourseids)) {
    $urlparams['courseids'] = implode(',', $urlcourseids);
}
if (!$onlyongoing) {
    $urlparams['ongoing'] = 0;
}
$pageurl = new moodle_url('/local/examguard/tokens.php', $urlparams);
$PAGE->set_url($pageurl);

$now = time();
$globalenabled = penalty_manager::setting_bool('enabled', true);

// Collect all courses accessible to this proctor that have active ExamGuard token quizzes.
$allpermitted = $globalenabled
    ? penalty_manager::get_monitored_quizzes_with_tokens((int) $USER->id, 0, false, [], $now)
    : [];

$availablecourses = [];
foreach ($allpermitted as $item) {
    $cid = (int) $item['courseid'];
    if (!isset($availablecourses[$cid])) {
        $availablecourses[$cid] = [
            'id'        => $cid,
            'name'      => $item['coursename'],
            'shortname' => $item['course_shortname'],
            'quizcount' => 0,
        ];
    }
    $availablecourses[$cid]['quizcount']++;
}
if ($courseid > 0 && $course && !isset($availablecourses[$courseid])) {
    $availablecourses[$courseid] = [
        'id'        => $courseid,
        'name'      => format_string($course->fullname, true, ['context' => $context]),
        'shortname' => format_string($course->shortname, true, ['context' => $context]),
        'quizcount' => 0,
    ];
}
uasort($availablecourses, static function(array $a, array $b): int {
    return strnatcasecmp($a['name'], $b['name']);
});
$availablecourses = array_values($availablecourses);
$availablecourseidset = [];
foreach ($availablecourses as $ac) {
    $availablecourseidset[(int) $ac['id']] = true;
}
$totalavailablecourses = count($availablecourses);

// Resolve initial selected courses from URL query (?courseids=1,2,3 or ?courseid=1).
$initialfiltermode = 'all';
$initialselectedids = [];
if ($urlhascourseids) {
    if (!empty($urlcourseids)) {
        $scopedids = ($courseid > 0)
            ? array_values(array_intersect([$courseid], $urlcourseids))
            : $urlcourseids;
        $validselected = [];
        foreach ($scopedids as $sid) {
            if (isset($availablecourseidset[$sid])) {
                $validselected[] = $sid;
            }
        }
        if ($totalavailablecourses > 0 && count($validselected) === $totalavailablecourses
                && count($scopedids) === $totalavailablecourses) {
            $initialfiltermode = 'all';
            $initialselectedids = [];
        } else {
            $initialfiltermode = 'selected';
            $initialselectedids = $scopedids;
        }
    } else {
        $initialfiltermode = 'all';
        $initialselectedids = [];
    }
} else if ($urlhascourseid) {
    if ($totalavailablecourses > 1 || !isset($availablecourseidset[$courseid])) {
        $initialfiltermode = 'selected';
        $initialselectedids = [$courseid];
    } else {
        $initialfiltermode = 'all';
        $initialselectedids = [];
    }
}

// Initial quiz list matching current filters for immediate server-rendered first paint.
if (!$globalenabled) {
    $initialquizzes = [];
} else if ($initialfiltermode === 'selected') {
    $initialquizzes = empty($initialselectedids)
        ? []
        : penalty_manager::get_monitored_quizzes_with_tokens(
            (int) $USER->id,
            0,
            $onlyongoing,
            $initialselectedids,
            $now
        );
} else {
    $initialquizzes = penalty_manager::get_monitored_quizzes_with_tokens(
        (int) $USER->id,
        0,
        $onlyongoing,
        [],
        $now
    );
}

$initialselectedmap = array_fill_keys($initialselectedids, true);
if ($initialfiltermode === 'selected') {
    $initialcoursebadge = get_string('tokenmonitor_filtercourses_selected', 'local_examguard', count($initialselectedids));
} else {
    $initialcoursebadge = get_string('tokenmonitor_filtercourses_all', 'local_examguard', $totalavailablecourses);
}

$formatclock = function(int $secs): string {
    $secs = max(0, $secs);
    $h = (int) floor($secs / 3600);
    $m = (int) floor(($secs % 3600) / 60);
    $s = $secs % 60;
    if ($h > 0) {
        return sprintf('%02d:%02d:%02d', $h, $m, $s);
    }
    return sprintf('%02d:%02d', $m, $s);
};

$recapbase = (new moodle_url('/local/examguard/index.php'))->out(false);
$ajaxurl = (new moodle_url('/local/examguard/ajax.php'))->out(false);
$tokensbase = (new moodle_url('/local/examguard/tokens.php'))->out(false);
$storagekey = 'examguard_tm_courses_v1_' . substr(sha1((string) $CFG->wwwroot), 0, 12) . '_u' . (int) $USER->id;
$reportbackurl = ($courseid > 0)
    ? new moodle_url('/local/examguard/index.php', ['courseid' => $courseid])
    : (has_capability('local/examguard:viewall', context_system::instance())
        ? new moodle_url('/local/examguard/index.php')
        : null);

$isolatedcss = '
.examguard-tm-shell {
    position: relative;
}
.examguard-tm-topheader {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 14px;
}
.examguard-tm-intro {
    color: #495057;
    font-size: 0.94rem;
    margin: 0;
}
.examguard-tm-toolbar {
    background: #f8f9fa;
    border: 1px solid #dee2e6;
    border-radius: 10px;
    padding: 14px 16px;
    margin-bottom: 16px;
}
.examguard-tm-toolbar-row {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    justify-content: space-between;
    gap: 12px;
}
.examguard-tm-filters {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 12px;
    flex: 1 1 560px;
}
.examguard-tm-field {
    display: flex;
    flex-direction: column;
    min-width: 200px;
    flex: 1 1 210px;
}
.examguard-tm-field > label {
    font-size: 0.8rem;
    font-weight: 600;
    color: #495057;
    margin-bottom: 4px;
}
.examguard-tm-coursepicker {
    position: relative;
    min-width: 240px;
    flex: 1 1 250px;
}
.examguard-tm-picker-trigger-row {
    display: flex;
    align-items: center;
    gap: 6px;
}
.examguard-tm-courses-btn {
    display: inline-flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    width: 100%;
    min-height: 38px;
    background: #ffffff;
    border: 1px solid #ced4da;
    color: #212529;
    font-weight: 600;
    font-size: 0.88rem;
    padding: 6px 12px;
    border-radius: 6px;
    text-align: left;
}
.examguard-tm-courses-btn:hover,
.examguard-tm-courses-btn:focus {
    background: #ffffff;
    border-color: #0f6cbf;
    color: #0b3d91;
}
.examguard-tm-courses-btn.is-filtered {
    border-color: #0f6cbf;
    background: #f0f6ff;
}
.examguard-tm-courses-btn.is-empty {
    border-color: #dc3545;
    background: #fff5f5;
}
.examguard-tm-courses-btn-main {
    display: inline-flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
    min-width: 0;
}
.examguard-tm-courses-btn-badge {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 999px;
    font-size: 0.74rem;
    font-weight: 700;
    background: #e9ecef;
    color: #212529;
    white-space: nowrap;
}
.examguard-tm-courses-btn.is-filtered .examguard-tm-courses-btn-badge {
    background: #0f6cbf;
    color: #ffffff;
}
.examguard-tm-courses-btn.is-empty .examguard-tm-courses-btn-badge {
    background: #dc3545;
    color: #ffffff;
}
.examguard-tm-caret {
    font-size: 0.8rem;
    color: #6c757d;
    flex: 0 0 auto;
}
.examguard-tm-reset-inline {
    white-space: nowrap;
    padding-left: 4px;
    padding-right: 4px;
    font-weight: 600;
    text-decoration: none;
}
.examguard-tm-courses-panel {
    position: absolute;
    top: calc(100% + 6px);
    left: 0;
    z-index: 1050;
    width: 360px;
    max-width: calc(100vw - 32px);
    background: #ffffff;
    border: 1px solid #ced4da;
    border-radius: 10px;
    box-shadow: 0 12px 32px rgba(15, 23, 42, 0.16);
    overflow: hidden;
}
.examguard-tm-cp-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 10px 14px;
    background: #f8f9fa;
    border-bottom: 1px solid #e9ecef;
}
.examguard-tm-cp-title {
    font-size: 0.88rem;
    font-weight: 700;
    color: #1d2125;
}
.examguard-tm-cp-close {
    border: 0;
    background: transparent;
    color: #6c757d;
    font-size: 1.25rem;
    line-height: 1;
    padding: 0 4px;
    cursor: pointer;
}
.examguard-tm-cp-close:hover {
    color: #212529;
}
.examguard-tm-cp-search-wrap {
    padding: 10px 14px 8px;
    border-bottom: 1px solid #f1f3f5;
}
.examguard-tm-cp-quick {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 8px 14px;
    background: #fafbfc;
    border-bottom: 1px solid #e9ecef;
}
.examguard-tm-cp-quick-btns {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}
.examguard-tm-cp-draftcount {
    font-size: 0.78rem;
    font-weight: 600;
    color: #495057;
}
.examguard-tm-cp-list {
    max-height: 260px;
    overflow-y: auto;
    padding: 6px 8px;
}
.examguard-tm-course-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 7px 8px;
    margin: 0;
    border-radius: 6px;
    cursor: pointer;
    user-select: none;
    transition: background-color 0.12s ease;
}
.examguard-tm-course-item:hover {
    background: #f1f5f9;
}
.examguard-tm-course-item-left {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
    flex: 1 1 auto;
}
.examguard-tm-course-item input[type="checkbox"] {
    width: 16px;
    height: 16px;
    margin: 0;
    flex: 0 0 auto;
    cursor: pointer;
}
.examguard-tm-course-item-name {
    font-size: 0.86rem;
    font-weight: 500;
    color: #212529;
    line-height: 1.25;
    word-break: break-word;
}
.examguard-tm-course-item-meta {
    flex: 0 0 auto;
    font-size: 0.74rem;
    font-weight: 600;
    color: #5c6770;
    background: #eef1f4;
    border-radius: 999px;
    padding: 2px 8px;
    white-space: nowrap;
}
.examguard-tm-cp-nomatch {
    padding: 18px 14px;
    text-align: center;
    font-size: 0.84rem;
    color: #6c757d;
}
.examguard-tm-cp-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 10px 14px;
    background: #f8f9fa;
    border-top: 1px solid #e9ecef;
}
.examguard-tm-toggle-wrap {
    display: flex;
    align-items: center;
    gap: 8px;
    min-height: 38px;
    padding: 4px 10px;
    background: #ffffff;
    border: 1px solid #ced4da;
    border-radius: 6px;
    cursor: pointer;
    user-select: none;
}
.examguard-tm-toggle-wrap input[type="checkbox"] {
    width: 16px;
    height: 16px;
    margin: 0;
    cursor: pointer;
}
.examguard-tm-toggle-wrap span {
    font-size: 0.88rem;
    font-weight: 600;
    color: #212529;
}
.examguard-tm-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}
.examguard-tm-statusbar {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    margin-top: 12px;
    padding-top: 10px;
    border-top: 1px solid #e9ecef;
    font-size: 0.84rem;
    color: #5c6770;
}
.examguard-tm-status-left {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}
.examguard-tm-mode-pill {
    display: inline-block;
    padding: 2px 10px;
    border-radius: 999px;
    background: #e7f1ff;
    color: #0b5ed7;
    font-weight: 600;
    font-size: 0.78rem;
}
.examguard-tm-count-pill {
    display: inline-block;
    padding: 2px 10px;
    border-radius: 999px;
    background: #e9ecef;
    color: #212529;
    font-weight: 600;
    font-size: 0.78rem;
}
.examguard-tm-course-pill {
    display: inline-block;
    padding: 2px 10px;
    border-radius: 999px;
    background: #eef4fb;
    color: #0b3d91;
    border: 1px solid #cfe2ff;
    font-weight: 600;
    font-size: 0.78rem;
}
.examguard-tm-course-pill.is-empty {
    background: #fde8e8;
    color: #b91c1c;
    border-color: #f8b4b4;
}
.examguard-tm-projector-bar {
    display: none;
}
.examguard-tm-sync-error {
    margin-bottom: 14px;
}
.examguard-tm-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 18px;
}
@media (min-width: 768px) {
    .examguard-tm-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
@media (min-width: 1200px) {
    .examguard-tm-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}
.examguard-tm-card {
    background: #ffffff;
    border: 1px solid #d5dce3;
    border-top: 4px solid #0f6cbf;
    border-radius: 12px;
    box-shadow: 0 3px 10px rgba(15, 23, 42, 0.06);
    display: flex;
    flex-direction: column;
    overflow: hidden;
    transition: box-shadow 0.2s ease, border-color 0.2s ease;
}
.examguard-tm-card.examguard-tm-has-locks {
    border-top-color: #dc3545;
}
.examguard-tm-card.examguard-tm-flash {
    box-shadow: 0 0 0 3px rgba(15, 108, 191, 0.35), 0 6px 16px rgba(15, 23, 42, 0.12);
}
.examguard-tm-card-head {
    padding: 14px 16px 10px;
    border-bottom: 1px solid #eef1f4;
}
.examguard-tm-course-badge {
    display: inline-block;
    max-width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    background: #eef4fb;
    color: #0b5ed7;
    border: 1px solid #cfe2ff;
    border-radius: 999px;
    padding: 2px 10px;
    font-size: 0.76rem;
    font-weight: 700;
    margin-bottom: 6px;
}
.examguard-tm-quiz-title {
    margin: 0;
    font-size: 1.06rem;
    font-weight: 700;
    color: #1d2125;
    line-height: 1.3;
    word-break: break-word;
}
.examguard-tm-card-body {
    padding: 14px 16px;
    flex: 1 1 auto;
    display: flex;
    flex-direction: column;
    gap: 12px;
}
.examguard-tm-token-box {
    background: #f4f7fb;
    border: 1px solid #d8e3f0;
    border-radius: 10px;
    padding: 12px 14px;
    text-align: center;
}
.examguard-tm-token-label {
    font-size: 0.75rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: #5c6770;
    margin-bottom: 6px;
}
.examguard-tm-token-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: center;
    gap: 10px;
}
.examguard-tm-token-code {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
    font-size: 2.15rem;
    font-weight: 800;
    letter-spacing: 0.34rem;
    padding-left: 0.34rem;
    line-height: 1.1;
    color: #0b3d91;
    user-select: all;
}
.examguard-tm-copy-btn {
    white-space: nowrap;
}
.examguard-tm-timer-block {
    display: flex;
    flex-direction: column;
    gap: 6px;
}
.examguard-tm-timer-meta {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 8px;
    font-size: 0.85rem;
    color: #495057;
}
.examguard-tm-countdown {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-variant-numeric: tabular-nums;
    font-weight: 700;
    font-size: 1rem;
    color: #1d2125;
}
.examguard-tm-countdown.is-warning {
    color: #b45309;
}
.examguard-tm-countdown.is-danger {
    color: #dc2626;
}
.examguard-tm-interval-hint {
    font-size: 0.78rem;
    color: #6c757d;
}
.examguard-tm-progress-track {
    width: 100%;
    height: 8px;
    background: #e9ecef;
    border-radius: 999px;
    overflow: hidden;
}
.examguard-tm-progress-fill {
    height: 100%;
    background: #0f6cbf;
    border-radius: 999px;
    transition: width 0.35s linear, background-color 0.25s ease;
}
.examguard-tm-progress-fill.is-warning {
    background: #f59e0b;
}
.examguard-tm-progress-fill.is-danger {
    background: #dc2626;
}
.examguard-tm-stats {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
.examguard-tm-stat-badge {
    display: inline-flex;
    align-items: center;
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 0.8rem;
    font-weight: 700;
    border: 1px solid transparent;
}
.examguard-tm-stat-locked {
    background: #f1f3f5;
    color: #495057;
    border-color: #dee2e6;
}
.examguard-tm-stat-locked.is-alert {
    background: #fde8e8;
    color: #b91c1c;
    border-color: #f8b4b4;
}
.examguard-tm-stat-active {
    background: #f1f3f5;
    color: #495057;
    border-color: #dee2e6;
}
.examguard-tm-stat-active.is-live {
    background: #e6f4ea;
    color: #137333;
    border-color: #b7dfc1;
}
.examguard-tm-card-error {
    font-size: 0.8rem;
    color: #b91c1c;
    background: #fef2f2;
    border: 1px solid #fecaca;
    border-radius: 6px;
    padding: 6px 10px;
}
.examguard-tm-card-foot {
    padding: 12px 16px;
    background: #fafbfc;
    border-top: 1px solid #eef1f4;
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
}
.examguard-tm-empty {
    background: #f8f9fa;
    border: 2px dashed #ced4da;
    border-radius: 12px;
    padding: 42px 24px;
    text-align: center;
    color: #5c6770;
    font-size: 1rem;
}
.examguard-tm-empty-actions {
    margin-top: 14px;
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: 8px;
}
.examguard-tm-hidden {
    display: none !important;
}

/* Projector / Fullscreen Mode */
body.examguard-tm-projector {
    overflow: hidden !important;
}
body.examguard-tm-projector .examguard-tm-shell {
    position: fixed;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
    z-index: 100000;
    background: #0f172a;
    color: #f8fafc;
    padding: 20px 28px 28px;
    overflow-y: auto;
    box-sizing: border-box;
}
body.examguard-tm-projector .examguard-tm-topheader,
body.examguard-tm-projector .examguard-tm-toolbar,
body.examguard-tm-projector .examguard-tm-credits {
    display: none !important;
}
body.examguard-tm-projector .examguard-tm-projector-bar {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 22px;
    padding-bottom: 14px;
    border-bottom: 1px solid rgba(148, 163, 184, 0.28);
}
body.examguard-tm-projector .examguard-tm-projector-title {
    margin: 0;
    font-size: 1.5rem;
    font-weight: 800;
    color: #ffffff;
}
body.examguard-tm-projector .examguard-tm-projector-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
    font-size: 0.95rem;
    color: #cbd5e1;
}
body.examguard-tm-projector .examguard-tm-grid.examguard-tm-count-1 {
    grid-template-columns: minmax(0, 760px);
    justify-content: center;
}
body.examguard-tm-projector .examguard-tm-grid.examguard-tm-count-2 {
    grid-template-columns: repeat(2, minmax(0, 1fr));
}
body.examguard-tm-projector .examguard-tm-card {
    border-color: #334155;
    box-shadow: 0 12px 30px rgba(0, 0, 0, 0.35);
}
body.examguard-tm-projector .examguard-tm-quiz-title {
    font-size: 1.45rem;
}
body.examguard-tm-projector .examguard-tm-course-badge {
    font-size: 0.92rem;
    padding: 4px 12px;
}
body.examguard-tm-projector .examguard-tm-token-box {
    padding: 20px 18px;
}
body.examguard-tm-projector .examguard-tm-token-code {
    font-size: 3.6rem;
    letter-spacing: 0.5rem;
    padding-left: 0.5rem;
    color: #0b3d91;
}
body.examguard-tm-projector .examguard-tm-grid.examguard-tm-count-1 .examguard-tm-token-code {
    font-size: 4.8rem;
    letter-spacing: 0.65rem;
    padding-left: 0.65rem;
}
body.examguard-tm-projector .examguard-tm-countdown {
    font-size: 1.35rem;
}
body.examguard-tm-projector .examguard-tm-progress-track {
    height: 12px;
}
body.examguard-tm-projector .examguard-tm-stat-badge {
    font-size: 0.95rem;
    padding: 6px 12px;
}
body.examguard-tm-projector .examguard-tm-empty {
    background: rgba(30, 41, 59, 0.85);
    border-color: #475569;
    color: #e2e8f0;
}
';

echo $OUTPUT->header();
echo html_writer::tag('style', $isolatedcss);

echo html_writer::start_div('examguard-tm-shell', ['id' => 'examguard-tm-shell']);

// Minimal bar shown only while Projector / Fullscreen mode is active.
echo html_writer::start_div('examguard-tm-projector-bar', ['id' => 'examguard-tm-projector-bar']);
echo html_writer::tag('h2', s(get_string('tokenmonitor_title', 'local_examguard')), [
    'class' => 'examguard-tm-projector-title',
]);
echo html_writer::start_div('examguard-tm-projector-meta');
echo html_writer::span(
    $initialcoursebadge,
    'badge badge-light bg-light text-dark',
    ['id' => 'examguard-tm-proj-courses']
);
echo html_writer::span(
    get_string('tokenmonitor_quizcount', 'local_examguard', count($initialquizzes)),
    'badge badge-info bg-info text-dark',
    ['id' => 'examguard-tm-proj-count']
);
echo html_writer::span(
    get_string('tokenmonitor_lastupdated', 'local_examguard', userdate($now, '%H:%M:%S')),
    '',
    ['id' => 'examguard-tm-proj-synced']
);
echo html_writer::tag('button', s(get_string('tokenmonitor_refresh', 'local_examguard')), [
    'type'  => 'button',
    'id'    => 'examguard-tm-proj-refresh',
    'class' => 'btn btn-outline-light btn-sm',
]);
echo html_writer::tag('button', s(get_string('tokenmonitor_exit_projector', 'local_examguard')), [
    'type'  => 'button',
    'id'    => 'examguard-tm-proj-exit',
    'class' => 'btn btn-warning btn-sm font-weight-bold fw-bold',
]);
echo html_writer::end_div();
echo html_writer::end_div(); // projector-bar.

// Normal page top header row.
echo html_writer::start_div('examguard-tm-topheader');
echo html_writer::tag('p', s(get_string('tokenmonitor_intro', 'local_examguard')), [
    'class' => 'examguard-tm-intro',
]);
if ($reportbackurl !== null) {
    echo html_writer::link(
        $reportbackurl,
        get_string('exportgrades_back', 'local_examguard'),
        ['class' => 'btn btn-outline-secondary btn-sm']
    );
}
echo html_writer::end_div();

if (!$globalenabled) {
    echo html_writer::div(
        s(get_string('tokenmonitor_disabled', 'local_examguard')),
        'alert alert-warning mb-3'
    );
}

// Filter & action toolbar.
echo html_writer::start_tag('form', [
    'method' => 'get',
    'action' => $tokensbase,
    'id'     => 'examguard-tm-filterform',
    'class'  => 'examguard-tm-toolbar',
]);
echo html_writer::start_div('examguard-tm-toolbar-row');

echo html_writer::start_div('examguard-tm-filters');

// Multi-course selector popover.
echo html_writer::start_div('examguard-tm-field examguard-tm-coursepicker', ['id' => 'examguard-tm-coursepicker']);
echo html_writer::label(
    get_string('tokenmonitor_filtercourse', 'local_examguard'),
    'examguard-tm-courses-btn'
);
echo html_writer::start_div('examguard-tm-picker-trigger-row');
$btnstatecls = ($initialfiltermode === 'selected') ? ' is-filtered' : '';
echo html_writer::tag(
    'button',
    html_writer::span(
        html_writer::span(s(get_string('tokenmonitor_filtercourses_btn', 'local_examguard')), 'examguard-tm-courses-btn-label')
        . html_writer::span(s($initialcoursebadge), 'examguard-tm-courses-btn-badge', ['id' => 'examguard-tm-courses-badge']),
        'examguard-tm-courses-btn-main'
    )
    . html_writer::span('&#9662;', 'examguard-tm-caret', ['aria-hidden' => 'true']),
    [
        'type'          => 'button',
        'id'            => 'examguard-tm-courses-btn',
        'class'         => 'examguard-tm-courses-btn' . $btnstatecls,
        'aria-expanded' => 'false',
        'aria-controls' => 'examguard-tm-courses-panel',
    ]
);
$inlineresetcls = 'btn btn-link btn-sm examguard-tm-reset-inline'
    . (($initialfiltermode === 'all') ? ' examguard-tm-hidden' : '');
echo html_writer::tag('button', s(get_string('tokenmonitor_filtercourses_reset', 'local_examguard')), [
    'type'  => 'button',
    'id'    => 'examguard-tm-courses-reset-inline',
    'class' => $inlineresetcls,
]);
echo html_writer::end_div(); // picker-trigger-row.

// Popover panel containing searchable multi-course checkboxes.
echo html_writer::start_div('examguard-tm-courses-panel examguard-tm-hidden', [
    'id'         => 'examguard-tm-courses-panel',
    'role'       => 'dialog',
    'aria-label' => get_string('tokenmonitor_filtercourses_title', 'local_examguard'),
]);
echo html_writer::start_div('examguard-tm-cp-head');
echo html_writer::tag('strong', s(get_string('tokenmonitor_filtercourses_title', 'local_examguard')), [
    'class' => 'examguard-tm-cp-title',
]);
echo html_writer::tag('button', '&times;', [
    'type'       => 'button',
    'id'         => 'examguard-tm-courses-close',
    'class'      => 'examguard-tm-cp-close',
    'aria-label' => 'Close',
]);
echo html_writer::end_div();

echo html_writer::start_div('examguard-tm-cp-search-wrap');
echo html_writer::empty_tag('input', [
    'type'         => 'search',
    'id'           => 'examguard-tm-courses-search',
    'class'        => 'form-control form-control-sm',
    'placeholder'  => get_string('tokenmonitor_filtercourses_search', 'local_examguard'),
    'autocomplete' => 'off',
]);
echo html_writer::end_div();

echo html_writer::start_div('examguard-tm-cp-quick');
echo html_writer::start_div('examguard-tm-cp-quick-btns');
echo html_writer::tag('button', s(get_string('tokenmonitor_filtercourses_selectall', 'local_examguard')), [
    'type'  => 'button',
    'id'    => 'examguard-tm-courses-selectall',
    'class' => 'btn btn-outline-primary btn-sm',
]);
echo html_writer::tag('button', s(get_string('tokenmonitor_filtercourses_clearall', 'local_examguard')), [
    'type'  => 'button',
    'id'    => 'examguard-tm-courses-clearall',
    'class' => 'btn btn-outline-secondary btn-sm',
]);
echo html_writer::end_div();
echo html_writer::span(
    s($initialcoursebadge),
    'examguard-tm-cp-draftcount',
    ['id' => 'examguard-tm-courses-draftcount']
);
echo html_writer::end_div();

echo html_writer::start_div('examguard-tm-cp-list', ['id' => 'examguard-tm-courses-list']);
foreach ($availablecourses as $ac) {
    $acid = (int) $ac['id'];
    $checked = ($initialfiltermode === 'all') || isset($initialselectedmap[$acid]);
    $coursesearch = core_text::strtolower($ac['name'] . ' ' . $ac['shortname']);
    echo html_writer::start_tag('label', [
        'class'            => 'examguard-tm-course-item',
        'data-course-id'   => $acid,
        'data-course-text' => $coursesearch,
    ]);
    echo html_writer::start_span('examguard-tm-course-item-left');
    $cbattrs = [
        'type'  => 'checkbox',
        'class' => 'examguard-tm-course-cb',
        'value' => $acid,
    ];
    if ($checked) {
        $cbattrs['checked'] = 'checked';
    }
    echo html_writer::empty_tag('input', $cbattrs);
    echo html_writer::span(s($ac['name']), 'examguard-tm-course-item-name');
    echo html_writer::end_span();
    echo html_writer::span(
        s(get_string('tokenmonitor_filtercourses_quizzes', 'local_examguard', (int) $ac['quizcount'])),
        'examguard-tm-course-item-meta'
    );
    echo html_writer::end_tag('label');
}
echo html_writer::end_div(); // cp-list.

echo html_writer::div(
    s(get_string('tokenmonitor_filtercourses_nomatch', 'local_examguard')),
    'examguard-tm-cp-nomatch examguard-tm-hidden',
    ['id' => 'examguard-tm-courses-nomatch']
);

echo html_writer::start_div('examguard-tm-cp-foot');
echo html_writer::tag('button', s(get_string('tokenmonitor_filtercourses_reset', 'local_examguard')), [
    'type'  => 'button',
    'id'    => 'examguard-tm-courses-reset',
    'class' => 'btn btn-outline-secondary btn-sm',
]);
echo html_writer::tag('button', s(get_string('tokenmonitor_filtercourses_apply', 'local_examguard')), [
    'type'  => 'button',
    'id'    => 'examguard-tm-courses-apply',
    'class' => 'btn btn-primary btn-sm',
]);
echo html_writer::end_div();

echo html_writer::end_div(); // courses-panel.
echo html_writer::end_div(); // coursepicker field.

// Instant client-side quiz search.
echo html_writer::start_div('examguard-tm-field');
echo html_writer::label(
    get_string('tokenmonitor_search_label', 'local_examguard'),
    'examguard-tm-search'
);
echo html_writer::empty_tag('input', [
    'type'         => 'search',
    'id'           => 'examguard-tm-search',
    'class'        => 'form-control',
    'placeholder'  => get_string('tokenmonitor_search_placeholder', 'local_examguard'),
    'autocomplete' => 'off',
]);
echo html_writer::end_div();

// Ongoing window toggle.
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'ongoing', 'value' => '0']);
echo html_writer::start_tag('label', [
    'for'   => 'examguard-tm-ongoing',
    'class' => 'examguard-tm-toggle-wrap mb-0',
]);
$ongoingattrs = [
    'type'  => 'checkbox',
    'id'    => 'examguard-tm-ongoing',
    'name'  => 'ongoing',
    'value' => '1',
];
if ($onlyongoing) {
    $ongoingattrs['checked'] = 'checked';
}
echo html_writer::empty_tag('input', $ongoingattrs);
echo html_writer::span(s(get_string('tokenmonitor_onlyongoing', 'local_examguard')));
echo html_writer::end_tag('label');

echo html_writer::end_div(); // filters.

// Toolbar action buttons.
echo html_writer::start_div('examguard-tm-actions');
echo html_writer::tag('button', s(get_string('tokenmonitor_refresh', 'local_examguard')), [
    'type'  => 'button',
    'id'    => 'examguard-tm-refresh',
    'class' => 'btn btn-primary btn-sm',
]);
echo html_writer::tag('button', s(get_string('tokenmonitor_projector', 'local_examguard')), [
    'type'  => 'button',
    'id'    => 'examguard-tm-projector',
    'class' => 'btn btn-dark btn-sm',
]);
echo html_writer::end_div(); // actions.

echo html_writer::end_div(); // toolbar-row.

// Toolbar status footer.
echo html_writer::start_div('examguard-tm-statusbar');
echo html_writer::start_div('examguard-tm-status-left');
echo html_writer::span(
    get_string('tokenmonitor_quizcount', 'local_examguard', count($initialquizzes)),
    'examguard-tm-count-pill',
    ['id' => 'examguard-tm-count']
);
echo html_writer::span(
    s($initialcoursebadge),
    'examguard-tm-course-pill',
    ['id' => 'examguard-tm-course-pill']
);
echo html_writer::span(
    $onlyongoing
        ? get_string('tokenmonitor_onlyongoing', 'local_examguard')
        : get_string('tokenmonitor_showall', 'local_examguard'),
    'examguard-tm-mode-pill',
    ['id' => 'examguard-tm-mode']
);
echo html_writer::end_div();
echo html_writer::span(
    get_string('tokenmonitor_lastupdated', 'local_examguard', userdate($now, '%H:%M:%S')),
    '',
    ['id' => 'examguard-tm-synced']
);
echo html_writer::end_div(); // statusbar.
echo html_writer::end_tag('form');

// Sync error alert (hidden until an AJAX poll fails).
echo html_writer::div(
    s(get_string('tokenmonitor_sync_error', 'local_examguard')),
    'alert alert-danger examguard-tm-sync-error examguard-tm-hidden',
    ['id' => 'examguard-tm-sync-error', 'role' => 'alert']
);

// Empty state box with quick recovery actions when course filter hides everything.
$emptyclasses = empty($initialquizzes)
    ? 'examguard-tm-empty'
    : 'examguard-tm-empty examguard-tm-hidden';
$emptyactionscls = 'examguard-tm-empty-actions'
    . (($initialfiltermode === 'selected' && empty($initialquizzes)) ? '' : ' examguard-tm-hidden');
echo html_writer::start_div($emptyclasses, ['id' => 'examguard-tm-empty']);
echo html_writer::div(
    s(get_string('tokenmonitor_empty', 'local_examguard')),
    '',
    ['id' => 'examguard-tm-empty-msg']
);
echo html_writer::start_div($emptyactionscls, ['id' => 'examguard-tm-empty-actions']);
echo html_writer::tag('button', s(get_string('tokenmonitor_filtercourses_selectall', 'local_examguard')), [
    'type'  => 'button',
    'id'    => 'examguard-tm-empty-selectall',
    'class' => 'btn btn-primary btn-sm',
]);
echo html_writer::tag('button', s(get_string('tokenmonitor_filtercourses_reset', 'local_examguard')), [
    'type'  => 'button',
    'id'    => 'examguard-tm-empty-reset',
    'class' => 'btn btn-outline-secondary btn-sm',
]);
echo html_writer::end_div();
echo html_writer::end_div();

// Responsive card grid (server-rendered for immediate paint, kept live via ES5 JS).
$gridcountclass = '';
if (count($initialquizzes) === 1) {
    $gridcountclass = ' examguard-tm-count-1';
} else if (count($initialquizzes) === 2) {
    $gridcountclass = ' examguard-tm-count-2';
}
echo html_writer::start_div('examguard-tm-grid' . $gridcountclass, ['id' => 'examguard-tm-grid']);

foreach ($initialquizzes as $item) {
    $qid = (int) $item['quizid'];
    $itemcmid = (int) $item['cmid'];
    $itemcid = (int) $item['courseid'];
    $expiresat = (int) $item['expiresat'];
    $interval = max(1, (int) $item['interval']);
    $remaining = max(0, (int) $item['remaining']);
    $pct = max(0, min(100, (int) round(($remaining / $interval) * 100)));
    $lockedcount = (int) $item['lockedcount'];
    $activecount = (int) $item['activeattemptcount'];
    $canmanagecard = !empty($item['canmanage']);

    $cardclass = 'examguard-tm-card' . ($lockedcount > 0 ? ' examguard-tm-has-locks' : '');
    $timerstate = ($remaining <= 10) ? ' is-danger' : (($remaining <= 30) ? ' is-warning' : '');
    $searchblob = core_text::strtolower(
        $item['quizname'] . ' ' . $item['coursename'] . ' ' . $item['course_shortname']
    );

    echo html_writer::start_div($cardclass, [
        'data-quizid'    => $qid,
        'data-cmid'      => $itemcmid,
        'data-courseid'  => $itemcid,
        'data-expiresat' => $expiresat,
        'data-interval'  => $interval,
        'data-search'    => $searchblob,
    ]);

    // Card header: Course badge & Quiz title.
    echo html_writer::start_div('examguard-tm-card-head');
    echo html_writer::span(s($item['coursename']), 'examguard-tm-course-badge', [
        'title' => $item['coursename'],
    ]);
    echo html_writer::tag('h3', s($item['quizname']), ['class' => 'examguard-tm-quiz-title']);
    echo html_writer::end_div();

    // Card body.
    echo html_writer::start_div('examguard-tm-card-body');

    // Token showcase.
    echo html_writer::start_div('examguard-tm-token-box');
    echo html_writer::div(s(get_string('tokenmonitor_card_code', 'local_examguard')), 'examguard-tm-token-label');
    echo html_writer::start_div('examguard-tm-token-row');
    echo html_writer::span(s($item['code']), 'examguard-tm-token-code');
    echo html_writer::tag('button', s(get_string('tokenmonitor_card_copy', 'local_examguard')), [
        'type'  => 'button',
        'class' => 'btn btn-outline-primary btn-sm examguard-tm-copy-btn',
    ]);
    echo html_writer::end_div();
    echo html_writer::end_div();

    // Progress bar & live countdown.
    echo html_writer::start_div('examguard-tm-timer-block');
    echo html_writer::start_div('examguard-tm-timer-meta');
    echo html_writer::span(
        s(get_string('tokenmonitor_card_rotatesin', 'local_examguard')) . ' '
        . html_writer::span($formatclock($remaining), 'examguard-tm-countdown' . $timerstate)
    );
    echo html_writer::span(
        s(get_string('tokenmonitor_card_interval', 'local_examguard', $item['intervaltext'])),
        'examguard-tm-interval-hint'
    );
    echo html_writer::end_div();
    echo html_writer::div(
        html_writer::div('', 'examguard-tm-progress-fill' . $timerstate, ['style' => 'width:' . $pct . '%;']),
        'examguard-tm-progress-track'
    );
    echo html_writer::end_div();

    // Status badges: locked & active attempts.
    echo html_writer::start_div('examguard-tm-stats');
    echo html_writer::span(
        s(get_string('tokenmonitor_card_locked', 'local_examguard', $lockedcount)),
        'examguard-tm-stat-badge examguard-tm-stat-locked' . ($lockedcount > 0 ? ' is-alert' : '')
    );
    echo html_writer::span(
        s(get_string('tokenmonitor_card_active', 'local_examguard', $activecount)),
        'examguard-tm-stat-badge examguard-tm-stat-active' . ($activecount > 0 ? ' is-live' : '')
    );
    echo html_writer::end_div();

    // Per-card error placeholder.
    echo html_writer::div('', 'examguard-tm-card-error examguard-tm-hidden', ['role' => 'alert']);

    echo html_writer::end_div(); // card-body.

    // Card footer: Randomize Token (if canmanage) & Recap link.
    echo html_writer::start_div('examguard-tm-card-foot');
    if ($canmanagecard) {
        echo html_writer::tag('button', s(get_string('tokenmonitor_card_rotate', 'local_examguard')), [
            'type'  => 'button',
            'class' => 'btn btn-warning btn-sm font-weight-bold fw-bold examguard-tm-rotate-btn',
        ]);
    } else {
        echo html_writer::span('', 'examguard-tm-rotate-spacer');
    }
    echo html_writer::link(
        new moodle_url('/local/examguard/index.php', ['cmid' => $itemcmid]),
        get_string('tokenmonitor_card_openrecap', 'local_examguard'),
        ['class' => 'btn btn-outline-secondary btn-sm examguard-tm-recap-link']
    );
    echo html_writer::end_div(); // card-foot.

    echo html_writer::end_div(); // card.
}

echo html_writer::end_div(); // grid.

// Credits footer.
$creditslink = html_writer::link(
    'https://librian.my.id',
    'https://librian.my.id',
    ['target' => '_blank', 'rel' => 'noopener noreferrer']
);
$credits = get_string('plugincredits', 'local_examguard', (object) [
    'author'  => 'Librian Yudhista Pambudi',
    'website' => $creditslink,
]);
echo html_writer::div($credits, 'text-muted small mt-4 border-top pt-2 examguard-tm-credits');

echo html_writer::end_div(); // shell.

// Configuration JSON for vanilla ES5 client runtime.
$monitorcfg = [
    'ajaxurl'           => $ajaxurl,
    'recapbase'         => $recapbase,
    'tokensbase'        => $tokensbase,
    'sesskey'           => sesskey(),
    'servertime'        => $now,
    'storageKey'        => $storagekey,
    'urlHasCourseId'    => $urlhascourseid,
    'urlHasCourseIds'   => $urlhascourseids,
    'initialFilterMode' => $initialfiltermode,
    'selectedCourseIds' => array_values($initialselectedids),
    'courses'           => array_values($availablecourses),
    'onlyongoing'       => $onlyongoing,
    'enabled'           => $globalenabled,
    'quizzes'           => array_values($initialquizzes),
    'strings'           => [
        'codeLabel'        => get_string('tokenmonitor_card_code', 'local_examguard'),
        'rotatesIn'        => get_string('tokenmonitor_card_rotatesin', 'local_examguard'),
        'remaining'        => get_string('tokenmonitor_card_remaining', 'local_examguard'),
        'lockedTpl'        => get_string('tokenmonitor_card_locked', 'local_examguard', '{$a}'),
        'activeTpl'        => get_string('tokenmonitor_card_active', 'local_examguard', '{$a}'),
        'copy'             => get_string('tokenmonitor_card_copy', 'local_examguard'),
        'copied'           => get_string('tokenmonitor_card_copied', 'local_examguard'),
        'rotate'           => get_string('tokenmonitor_card_rotate', 'local_examguard'),
        'rotating'         => get_string('tokenmonitor_card_rotating', 'local_examguard'),
        'rotateConfirmTpl' => get_string('tokenmonitor_card_rotate_confirm', 'local_examguard', '{$a}'),
        'rotateError'      => get_string('tokenmonitor_card_rotate_error', 'local_examguard'),
        'openRecap'        => get_string('tokenmonitor_card_openrecap', 'local_examguard'),
        'intervalTpl'      => get_string('tokenmonitor_card_interval', 'local_examguard', '{$a}'),
        'refresh'          => get_string('tokenmonitor_refresh', 'local_examguard'),
        'refreshing'       => get_string('tokenmonitor_refreshing', 'local_examguard'),
        'projectorEnter'   => get_string('tokenmonitor_projector', 'local_examguard'),
        'projectorExit'    => get_string('tokenmonitor_exit_projector', 'local_examguard'),
        'lastUpdatedTpl'   => get_string('tokenmonitor_lastupdated', 'local_examguard', '{$a}'),
        'quizCountTpl'     => get_string('tokenmonitor_quizcount', 'local_examguard', '{$a}'),
        'modeOngoing'      => get_string('tokenmonitor_onlyongoing', 'local_examguard'),
        'modeAll'          => get_string('tokenmonitor_showall', 'local_examguard'),
        'syncError'        => get_string('tokenmonitor_sync_error', 'local_examguard'),
        'emptyFilter'      => get_string('tokenmonitor_empty', 'local_examguard'),
        'emptySearch'      => get_string('tokenmonitor_empty_search', 'local_examguard'),
        'coursesSelectedTpl' => get_string('tokenmonitor_filtercourses_selected', 'local_examguard', '{$a}'),
        'coursesAllTpl'      => get_string('tokenmonitor_filtercourses_all', 'local_examguard', '{$a}'),
        'coursesNone'        => get_string('tokenmonitor_filtercourses_none', 'local_examguard'),
        'coursesEmpty'       => get_string('tokenmonitor_filtercourses_empty', 'local_examguard'),
        'coursesQuizzesTpl'  => get_string('tokenmonitor_filtercourses_quizzes', 'local_examguard', '{$a}'),
    ],
];

$monitorcfgjson = json_encode(
    $monitorcfg,
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
);

// Strict 100% vanilla ES5 script (no const, let, arrow functions, template literals, or classes).
$monitorjs = <<<'JS'
(function() {
    var cfg = __EXAMGUARD_TM_CFG__;
    var gridEl = document.getElementById('examguard-tm-grid');
    var emptyEl = document.getElementById('examguard-tm-empty');
    var emptyMsgEl = document.getElementById('examguard-tm-empty-msg');
    var emptyActionsEl = document.getElementById('examguard-tm-empty-actions');
    var emptySelectAllBtn = document.getElementById('examguard-tm-empty-selectall');
    var emptyResetBtn = document.getElementById('examguard-tm-empty-reset');
    var syncErrEl = document.getElementById('examguard-tm-sync-error');
    var filterForm = document.getElementById('examguard-tm-filterform');
    var coursePickerEl = document.getElementById('examguard-tm-coursepicker');
    var coursesBtn = document.getElementById('examguard-tm-courses-btn');
    var coursesBadgeEl = document.getElementById('examguard-tm-courses-badge');
    var coursesResetInlineBtn = document.getElementById('examguard-tm-courses-reset-inline');
    var coursesPanelEl = document.getElementById('examguard-tm-courses-panel');
    var coursesCloseBtn = document.getElementById('examguard-tm-courses-close');
    var coursesSearchInput = document.getElementById('examguard-tm-courses-search');
    var coursesSelectAllBtn = document.getElementById('examguard-tm-courses-selectall');
    var coursesClearAllBtn = document.getElementById('examguard-tm-courses-clearall');
    var coursesDraftCountEl = document.getElementById('examguard-tm-courses-draftcount');
    var coursesListEl = document.getElementById('examguard-tm-courses-list');
    var coursesNoMatchEl = document.getElementById('examguard-tm-courses-nomatch');
    var coursesResetBtn = document.getElementById('examguard-tm-courses-reset');
    var coursesApplyBtn = document.getElementById('examguard-tm-courses-apply');
    var coursePillEl = document.getElementById('examguard-tm-course-pill');
    var projCoursesEl = document.getElementById('examguard-tm-proj-courses');
    var searchInput = document.getElementById('examguard-tm-search');
    var ongoingCheck = document.getElementById('examguard-tm-ongoing');
    var refreshBtn = document.getElementById('examguard-tm-refresh');
    var projRefreshBtn = document.getElementById('examguard-tm-proj-refresh');
    var projectorBtn = document.getElementById('examguard-tm-projector');
    var projExitBtn = document.getElementById('examguard-tm-proj-exit');
    var countEl = document.getElementById('examguard-tm-count');
    var projCountEl = document.getElementById('examguard-tm-proj-count');
    var modeEl = document.getElementById('examguard-tm-mode');
    var syncedEl = document.getElementById('examguard-tm-synced');
    var projSyncedEl = document.getElementById('examguard-tm-proj-synced');

    if (!gridEl || !cfg) {
        return;
    }

    var strings = cfg.strings || {};
    var serverTimeOffset = (cfg.servertime || 0) - Math.floor(new Date().getTime() / 1000);
    var lastSyncServerTime = cfg.servertime || Math.floor(new Date().getTime() / 1000);
    var lastFetchAttemptTime = lastSyncServerTime;
    var availableCourses = Array.isArray(cfg.courses) ? cfg.courses.slice() : [];
    var filterMode = cfg.initialFilterMode || 'all';
    var selectedCourseIds = normaliseIdList(cfg.selectedCourseIds || []);
    var currentOnlyOngoing = !!cfg.onlyongoing;
    var quizList = Array.isArray(cfg.quizzes) ? cfg.quizzes : [];
    var isFetching = false;
    var pendingRefetch = false;
    var rotatingMap = {};
    var copyTimers = {};
    var projectorActive = false;
    var panelOpen = false;

    function normaliseIdList(list) {
        if (!Array.isArray(list)) {
            return [];
        }
        var seen = {};
        var out = [];
        for (var i = 0; i < list.length; i++) {
            var id = parseInt(list[i], 10);
            if (id > 0 && !seen[id]) {
                seen[id] = true;
                out.push(id);
            }
        }
        return out;
    }

    function filterToAvailableCourseIds(ids) {
        var availMap = {};
        for (var i = 0; i < availableCourses.length; i++) {
            availMap[parseInt(availableCourses[i].id, 10)] = true;
        }
        var out = [];
        for (var j = 0; j < ids.length; j++) {
            if (availMap[ids[j]]) {
                out.push(ids[j]);
            }
        }
        return out;
    }

    function getServerNow() {
        return Math.floor(new Date().getTime() / 1000) + serverTimeOffset;
    }

    function pad2(n) {
        return n < 10 ? '0' + n : String(n);
    }

    function formatClock(secs) {
        var s = Math.max(0, Math.floor(secs));
        var h = Math.floor(s / 3600);
        var m = Math.floor((s % 3600) / 60);
        var r = s % 60;
        if (h > 0) {
            return pad2(h) + ':' + pad2(m) + ':' + pad2(r);
        }
        return pad2(m) + ':' + pad2(r);
    }

    function formatTimeOfDay(unixSecs) {
        var d = new Date(unixSecs * 1000);
        return pad2(d.getHours()) + ':' + pad2(d.getMinutes()) + ':' + pad2(d.getSeconds());
    }

    function formatTpl(tpl, val) {
        return String(tpl || '').split('{$a}').join(String(val));
    }

    function addClass(el, cls) {
        if (!el) {
            return;
        }
        var cur = ' ' + (el.className || '') + ' ';
        if (cur.indexOf(' ' + cls + ' ') === -1) {
            el.className = (el.className ? el.className + ' ' : '') + cls;
        }
    }

    function removeClass(el, cls) {
        if (!el) {
            return;
        }
        var parts = (el.className || '').split(/\s+/);
        var kept = [];
        for (var i = 0; i < parts.length; i++) {
            if (parts[i] && parts[i] !== cls) {
                kept.push(parts[i]);
            }
        }
        el.className = kept.join(' ');
    }

    function toggleClass(el, cls, active) {
        if (active) {
            addClass(el, cls);
        } else {
            removeClass(el, cls);
        }
    }

    function findParentWithAttr(node, attr) {
        var cur = node;
        while (cur && cur !== document) {
            if (cur.getAttribute && cur.getAttribute(attr) !== null) {
                return cur;
            }
            cur = cur.parentNode;
        }
        return null;
    }

    function isNodeInside(node, container) {
        var cur = node;
        while (cur && cur !== document) {
            if (cur === container) {
                return true;
            }
            cur = cur.parentNode;
        }
        return false;
    }

    function ajaxPost(body, onData, onErr) {
        if (window.fetch) {
            window.fetch(cfg.ajaxurl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
                },
                body: body
            }).then(function(resp) {
                return resp.json().then(function(json) {
                    return { ok: resp.ok, status: resp.status, data: json };
                });
            }).then(function(res) {
                if (!res.ok) {
                    onErr(res.data);
                } else {
                    onData(res.data);
                }
            }).catch(function() {
                onErr(null);
            });
            return;
        }

        var xhr = new XMLHttpRequest();
        xhr.open('POST', cfg.ajaxurl, true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded;charset=UTF-8');
        xhr.onreadystatechange = function() {
            if (xhr.readyState !== 4) {
                return;
            }
            var parsed = null;
            try {
                parsed = JSON.parse(xhr.responseText);
            } catch (e) {
                parsed = null;
            }
            if (xhr.status >= 200 && xhr.status < 300 && parsed) {
                onData(parsed);
            } else {
                onErr(parsed);
            }
        };
        xhr.send(body);
    }

    function copyToClipboard(text, onDone) {
        if (!text) {
            return;
        }
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(onDone).catch(function() {
                fallbackCopy(text, onDone);
            });
            return;
        }
        fallbackCopy(text, onDone);
    }

    function fallbackCopy(text, onDone) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.select();
        try {
            document.execCommand('copy');
            onDone();
        } catch (e) {
            // Clipboard unavailable.
        }
        document.body.removeChild(ta);
    }

    function saveCourseFilterToStorage() {
        if (!cfg.storageKey || !window.localStorage) {
            return;
        }
        try {
            if (filterMode === 'all') {
                window.localStorage.removeItem(cfg.storageKey);
            } else {
                window.localStorage.setItem(cfg.storageKey, JSON.stringify({
                    mode: filterMode,
                    ids: selectedCourseIds
                }));
            }
        } catch (e) {
            // Ignore localStorage restrictions.
        }
    }

    function restoreCourseFilterFromStorage() {
        if (cfg.urlHasCourseIds || cfg.urlHasCourseId) {
            return false;
        }
        if (!cfg.storageKey || !window.localStorage) {
            return false;
        }
        var raw = null;
        try {
            raw = window.localStorage.getItem(cfg.storageKey);
        } catch (e) {
            return false;
        }
        if (!raw) {
            return false;
        }
        var parsed = null;
        try {
            parsed = JSON.parse(raw);
        } catch (e) {
            return false;
        }
        if (!parsed || typeof parsed !== 'object') {
            return false;
        }
        if (parsed.mode === 'none') {
            filterMode = 'none';
            selectedCourseIds = [];
            return true;
        }
        if (parsed.mode === 'selected' && Array.isArray(parsed.ids)) {
            var cleanIds = filterToAvailableCourseIds(normaliseIdList(parsed.ids));
            if (cleanIds.length === 0) {
                filterMode = 'all';
                selectedCourseIds = [];
                saveCourseFilterToStorage();
                return false;
            }
            if (availableCourses.length > 0 && cleanIds.length >= availableCourses.length) {
                filterMode = 'all';
                selectedCourseIds = [];
                saveCourseFilterToStorage();
                return false;
            }
            filterMode = 'selected';
            selectedCourseIds = cleanIds;
            return true;
        }
        return false;
    }

    function isCourseIdActive(cid) {
        if (filterMode === 'all') {
            return true;
        }
        if (filterMode === 'none') {
            return false;
        }
        var target = parseInt(cid, 10) || 0;
        for (var i = 0; i < selectedCourseIds.length; i++) {
            if (selectedCourseIds[i] === target) {
                return true;
            }
        }
        return false;
    }

    function getCourseSelectionLabel() {
        if (filterMode === 'none') {
            return strings.coursesNone || '0 courses selected';
        }
        if (filterMode === 'selected') {
            return formatTpl(strings.coursesSelectedTpl, selectedCourseIds.length);
        }
        return formatTpl(strings.coursesAllTpl, availableCourses.length);
    }

    function updateCourseFilterIndicators() {
        var label = getCourseSelectionLabel();
        if (coursesBadgeEl) {
            coursesBadgeEl.textContent = label;
        }
        if (coursesBtn) {
            toggleClass(coursesBtn, 'is-filtered', filterMode === 'selected');
            toggleClass(coursesBtn, 'is-empty', filterMode === 'none');
        }
        if (coursesResetInlineBtn) {
            toggleClass(coursesResetInlineBtn, 'examguard-tm-hidden', filterMode === 'all');
        }
        if (coursePillEl) {
            coursePillEl.textContent = label;
            toggleClass(coursePillEl, 'is-empty', filterMode === 'none');
        }
        if (projCoursesEl) {
            projCoursesEl.textContent = label;
        }
    }

    function getCheckedCheckboxIds() {
        if (!coursesListEl) {
            return [];
        }
        var boxes = coursesListEl.querySelectorAll('.examguard-tm-course-cb');
        var checked = [];
        for (var i = 0; i < boxes.length; i++) {
            if (boxes[i].checked) {
                var val = parseInt(boxes[i].value, 10);
                if (val > 0) {
                    checked.push(val);
                }
            }
        }
        return normaliseIdList(checked);
    }

    function updateDraftCount() {
        if (!coursesDraftCountEl) {
            return;
        }
        var checked = getCheckedCheckboxIds();
        if (checked.length === 0) {
            coursesDraftCountEl.textContent = strings.coursesNone || '0 courses selected';
        } else if (availableCourses.length > 0 && checked.length >= availableCourses.length) {
            coursesDraftCountEl.textContent = formatTpl(strings.coursesAllTpl, availableCourses.length);
        } else {
            coursesDraftCountEl.textContent = formatTpl(strings.coursesSelectedTpl, checked.length);
        }
    }

    function syncCheckboxesFromApplied() {
        if (!coursesListEl) {
            return;
        }
        var boxes = coursesListEl.querySelectorAll('.examguard-tm-course-cb');
        for (var i = 0; i < boxes.length; i++) {
            var cid = parseInt(boxes[i].value, 10) || 0;
            boxes[i].checked = isCourseIdActive(cid);
        }
        updateDraftCount();
    }

    function filterCourseChecklist() {
        if (!coursesListEl) {
            return;
        }
        var term = coursesSearchInput ? String(coursesSearchInput.value || '').trim().toLowerCase() : '';
        var items = coursesListEl.querySelectorAll('.examguard-tm-course-item');
        var visible = 0;
        for (var i = 0; i < items.length; i++) {
            var text = items[i].getAttribute('data-course-text') || '';
            var match = (term === '' || text.indexOf(term) !== -1);
            toggleClass(items[i], 'examguard-tm-hidden', !match);
            if (match) {
                visible++;
            }
        }
        if (coursesNoMatchEl) {
            toggleClass(coursesNoMatchEl, 'examguard-tm-hidden', visible > 0 || items.length === 0);
        }
    }

    function openCoursePanel() {
        if (!coursesPanelEl || panelOpen) {
            return;
        }
        panelOpen = true;
        syncCheckboxesFromApplied();
        if (coursesSearchInput) {
            coursesSearchInput.value = '';
        }
        filterCourseChecklist();
        removeClass(coursesPanelEl, 'examguard-tm-hidden');
        if (coursesBtn) {
            coursesBtn.setAttribute('aria-expanded', 'true');
        }
        if (coursesSearchInput) {
            window.setTimeout(function() {
                try {
                    coursesSearchInput.focus();
                } catch (e) {}
            }, 20);
        }
    }

    function closeCoursePanel() {
        if (!coursesPanelEl || !panelOpen) {
            return;
        }
        panelOpen = false;
        addClass(coursesPanelEl, 'examguard-tm-hidden');
        if (coursesBtn) {
            coursesBtn.setAttribute('aria-expanded', 'false');
        }
    }

    function ensureCoursesFromQuizzes(quizzes) {
        if (!coursesListEl || !Array.isArray(quizzes) || quizzes.length === 0) {
            return;
        }
        var existingMap = {};
        for (var i = 0; i < availableCourses.length; i++) {
            existingMap[parseInt(availableCourses[i].id, 10)] = true;
        }
        var added = false;
        for (var j = 0; j < quizzes.length; j++) {
            var q = quizzes[j];
            var cid = parseInt(q.courseid, 10) || 0;
            if (cid > 0 && !existingMap[cid]) {
                existingMap[cid] = true;
                var courseObj = {
                    id: cid,
                    name: q.coursename || ('Course #' + cid),
                    shortname: q.course_shortname || '',
                    quizcount: 1
                };
                availableCourses.push(courseObj);
                var label = document.createElement('label');
                label.className = 'examguard-tm-course-item';
                label.setAttribute('data-course-id', String(cid));
                label.setAttribute('data-course-text', String(courseObj.name + ' ' + courseObj.shortname).toLowerCase());

                var left = document.createElement('span');
                left.className = 'examguard-tm-course-item-left';
                var cb = document.createElement('input');
                cb.type = 'checkbox';
                cb.className = 'examguard-tm-course-cb';
                cb.value = String(cid);
                cb.checked = isCourseIdActive(cid);
                left.appendChild(cb);
                var nameSpan = document.createElement('span');
                nameSpan.className = 'examguard-tm-course-item-name';
                nameSpan.textContent = courseObj.name;
                left.appendChild(nameSpan);
                label.appendChild(left);

                var metaSpan = document.createElement('span');
                metaSpan.className = 'examguard-tm-course-item-meta';
                metaSpan.textContent = formatTpl(strings.coursesQuizzesTpl, 1);
                label.appendChild(metaSpan);

                coursesListEl.appendChild(label);
                added = true;
            }
        }
        if (added) {
            updateCourseFilterIndicators();
        }
    }

    function applyCourseSelection(mode, ids, triggerFetch) {
        var cleanIds = normaliseIdList(ids || []);
        if (mode === 'none') {
            filterMode = 'none';
            selectedCourseIds = [];
        } else if (mode === 'selected' && cleanIds.length > 0) {
            if (availableCourses.length > 0 && cleanIds.length >= availableCourses.length
                    && filterToAvailableCourseIds(cleanIds).length >= availableCourses.length) {
                filterMode = 'all';
                selectedCourseIds = [];
            } else {
                filterMode = 'selected';
                selectedCourseIds = cleanIds;
            }
        } else {
            filterMode = 'all';
            selectedCourseIds = [];
        }

        saveCourseFilterToStorage();
        syncCheckboxesFromApplied();
        updateCourseFilterIndicators();
        syncBrowserUrl();
        closeCoursePanel();
        applyClientFilters();

        if (triggerFetch && filterMode !== 'none') {
            fetchTokens(true);
        }
    }

    function buildSearchText(item) {
        return String(
            (item.quizname || '') + ' ' +
            (item.coursename || '') + ' ' +
            (item.course_shortname || '')
        ).toLowerCase();
    }

    function buildRecapUrl(cmid) {
        var sep = cfg.recapbase.indexOf('?') === -1 ? '?' : '&';
        return cfg.recapbase + sep + 'cmid=' + encodeURIComponent(cmid);
    }

    function createCardElement(item) {
        var card = document.createElement('div');
        card.className = 'examguard-tm-card';

        // Header.
        var head = document.createElement('div');
        head.className = 'examguard-tm-card-head';

        var courseBadge = document.createElement('span');
        courseBadge.className = 'examguard-tm-course-badge';
        head.appendChild(courseBadge);

        var title = document.createElement('h3');
        title.className = 'examguard-tm-quiz-title';
        head.appendChild(title);
        card.appendChild(head);

        // Body.
        var body = document.createElement('div');
        body.className = 'examguard-tm-card-body';

        // Token box.
        var tokenBox = document.createElement('div');
        tokenBox.className = 'examguard-tm-token-box';

        var tokenLabel = document.createElement('div');
        tokenLabel.className = 'examguard-tm-token-label';
        tokenLabel.textContent = strings.codeLabel || 'Token Code';
        tokenBox.appendChild(tokenLabel);

        var tokenRow = document.createElement('div');
        tokenRow.className = 'examguard-tm-token-row';

        var codeEl = document.createElement('span');
        codeEl.className = 'examguard-tm-token-code';
        tokenRow.appendChild(codeEl);

        var copyBtn = document.createElement('button');
        copyBtn.type = 'button';
        copyBtn.className = 'btn btn-outline-primary btn-sm examguard-tm-copy-btn';
        copyBtn.textContent = strings.copy || 'Copy Token';
        tokenRow.appendChild(copyBtn);

        tokenBox.appendChild(tokenRow);
        body.appendChild(tokenBox);

        // Timer block.
        var timerBlock = document.createElement('div');
        timerBlock.className = 'examguard-tm-timer-block';

        var timerMeta = document.createElement('div');
        timerMeta.className = 'examguard-tm-timer-meta';

        var leftMeta = document.createElement('span');
        leftMeta.appendChild(document.createTextNode((strings.rotatesIn || 'Rotates in') + ' '));
        var countdownEl = document.createElement('span');
        countdownEl.className = 'examguard-tm-countdown';
        leftMeta.appendChild(countdownEl);
        timerMeta.appendChild(leftMeta);

        var intervalHint = document.createElement('span');
        intervalHint.className = 'examguard-tm-interval-hint';
        timerMeta.appendChild(intervalHint);

        timerBlock.appendChild(timerMeta);

        var track = document.createElement('div');
        track.className = 'examguard-tm-progress-track';
        var fill = document.createElement('div');
        fill.className = 'examguard-tm-progress-fill';
        track.appendChild(fill);
        timerBlock.appendChild(track);
        body.appendChild(timerBlock);

        // Stats row.
        var stats = document.createElement('div');
        stats.className = 'examguard-tm-stats';

        var lockedBadge = document.createElement('span');
        lockedBadge.className = 'examguard-tm-stat-badge examguard-tm-stat-locked';
        stats.appendChild(lockedBadge);

        var activeBadge = document.createElement('span');
        activeBadge.className = 'examguard-tm-stat-badge examguard-tm-stat-active';
        stats.appendChild(activeBadge);
        body.appendChild(stats);

        // Error container.
        var errBox = document.createElement('div');
        errBox.className = 'examguard-tm-card-error examguard-tm-hidden';
        errBox.setAttribute('role', 'alert');
        body.appendChild(errBox);

        card.appendChild(body);

        // Footer.
        var foot = document.createElement('div');
        foot.className = 'examguard-tm-card-foot';

        if (item.canmanage) {
            var rotateBtn = document.createElement('button');
            rotateBtn.type = 'button';
            rotateBtn.className = 'btn btn-warning btn-sm font-weight-bold fw-bold examguard-tm-rotate-btn';
            rotateBtn.textContent = strings.rotate || 'Randomize Token';
            foot.appendChild(rotateBtn);
        } else {
            var spacer = document.createElement('span');
            spacer.className = 'examguard-tm-rotate-spacer';
            foot.appendChild(spacer);
        }

        var recapLink = document.createElement('a');
        recapLink.className = 'btn btn-outline-secondary btn-sm examguard-tm-recap-link';
        recapLink.textContent = strings.openRecap || 'Open Recap & Reset';
        foot.appendChild(recapLink);

        card.appendChild(foot);

        updateCardElement(card, item, getServerNow());
        return card;
    }

    function updateCardTimer(card, expiresat, interval, now) {
        var safeInterval = Math.max(1, parseInt(interval, 10) || 300);
        var rem = Math.max(0, (parseInt(expiresat, 10) || 0) - now);
        var pct = Math.max(0, Math.min(100, Math.round((rem / safeInterval) * 100)));
        var isDanger = rem <= 10;
        var isWarning = !isDanger && rem <= 30;

        var countdownEl = card.querySelector('.examguard-tm-countdown');
        if (countdownEl) {
            countdownEl.textContent = formatClock(rem);
            toggleClass(countdownEl, 'is-danger', isDanger);
            toggleClass(countdownEl, 'is-warning', isWarning);
        }

        var fillEl = card.querySelector('.examguard-tm-progress-fill');
        if (fillEl) {
            fillEl.style.width = pct + '%';
            toggleClass(fillEl, 'is-danger', isDanger);
            toggleClass(fillEl, 'is-warning', isWarning);
        }

        return (parseInt(expiresat, 10) || 0) - now;
    }

    function updateCardElement(card, item, now) {
        var qid = parseInt(item.quizid, 10) || 0;
        var cmid = parseInt(item.cmid, 10) || 0;
        var cid = parseInt(item.courseid, 10) || 0;
        var expiresat = parseInt(item.expiresat, 10) || 0;
        var interval = Math.max(1, parseInt(item.interval, 10) || 300);
        var locked = parseInt(item.lockedcount, 10) || 0;
        var active = parseInt(item.activeattemptcount, 10) || 0;

        card.setAttribute('data-quizid', String(qid));
        card.setAttribute('data-cmid', String(cmid));
        card.setAttribute('data-courseid', String(cid));
        card.setAttribute('data-expiresat', String(expiresat));
        card.setAttribute('data-interval', String(interval));
        card.setAttribute('data-search', buildSearchText(item));
        toggleClass(card, 'examguard-tm-has-locks', locked > 0);

        var courseBadge = card.querySelector('.examguard-tm-course-badge');
        if (courseBadge) {
            courseBadge.textContent = item.coursename || '';
            courseBadge.setAttribute('title', item.coursename || '');
        }

        var titleEl = card.querySelector('.examguard-tm-quiz-title');
        if (titleEl) {
            titleEl.textContent = item.quizname || '';
        }

        var codeEl = card.querySelector('.examguard-tm-token-code');
        if (codeEl) {
            var prevCode = codeEl.textContent;
            var nextCode = item.code || '';
            if (prevCode && prevCode !== nextCode) {
                codeEl.textContent = nextCode;
                flashCard(card);
            } else {
                codeEl.textContent = nextCode;
            }
        }

        var intervalHint = card.querySelector('.examguard-tm-interval-hint');
        if (intervalHint && item.intervaltext) {
            intervalHint.textContent = formatTpl(strings.intervalTpl, item.intervaltext);
        }

        var lockedBadge = card.querySelector('.examguard-tm-stat-locked');
        if (lockedBadge) {
            lockedBadge.textContent = formatTpl(strings.lockedTpl, locked);
            toggleClass(lockedBadge, 'is-alert', locked > 0);
        }

        var activeBadge = card.querySelector('.examguard-tm-stat-active');
        if (activeBadge) {
            activeBadge.textContent = formatTpl(strings.activeTpl, active);
            toggleClass(activeBadge, 'is-live', active > 0);
        }

        var recapLink = card.querySelector('.examguard-tm-recap-link');
        if (recapLink) {
            recapLink.setAttribute('href', buildRecapUrl(cmid));
        }

        // Sync rotate button presence with canmanage permission.
        var foot = card.querySelector('.examguard-tm-card-foot');
        if (foot) {
            var existingRotate = foot.querySelector('.examguard-tm-rotate-btn');
            var existingSpacer = foot.querySelector('.examguard-tm-rotate-spacer');
            if (item.canmanage && !existingRotate) {
                var newBtn = document.createElement('button');
                newBtn.type = 'button';
                newBtn.className = 'btn btn-warning btn-sm font-weight-bold fw-bold examguard-tm-rotate-btn';
                newBtn.textContent = strings.rotate || 'Randomize Token';
                if (existingSpacer) {
                    foot.replaceChild(newBtn, existingSpacer);
                } else {
                    foot.insertBefore(newBtn, foot.firstChild);
                }
            } else if (!item.canmanage && existingRotate) {
                var newSpacer = document.createElement('span');
                newSpacer.className = 'examguard-tm-rotate-spacer';
                foot.replaceChild(newSpacer, existingRotate);
            }
        }

        updateCardTimer(card, expiresat, interval, now);
    }

    function flashCard(card) {
        addClass(card, 'examguard-tm-flash');
        window.setTimeout(function() {
            removeClass(card, 'examguard-tm-flash');
        }, 900);
    }

    function updateStatusMeta(visibleCount, courseMatchedCount) {
        var countText = formatTpl(strings.quizCountTpl, visibleCount);
        if (countEl) {
            countEl.textContent = countText;
        }
        if (projCountEl) {
            projCountEl.textContent = countText;
        }
        if (modeEl) {
            modeEl.textContent = currentOnlyOngoing ? (strings.modeOngoing || '') : (strings.modeAll || '');
        }
        var syncedText = formatTpl(strings.lastUpdatedTpl, formatTimeOfDay(lastSyncServerTime));
        if (syncedEl) {
            syncedEl.textContent = syncedText;
        }
        if (projSyncedEl) {
            projSyncedEl.textContent = syncedText;
        }

        toggleClass(gridEl, 'examguard-tm-count-1', visibleCount === 1);
        toggleClass(gridEl, 'examguard-tm-count-2', visibleCount === 2);

        if (emptyEl) {
            if (filterMode === 'none') {
                if (emptyMsgEl) {
                    emptyMsgEl.textContent = strings.coursesEmpty || strings.emptyFilter || '';
                }
                if (emptyActionsEl) {
                    removeClass(emptyActionsEl, 'examguard-tm-hidden');
                }
                removeClass(emptyEl, 'examguard-tm-hidden');
            } else if (visibleCount === 0) {
                if (emptyMsgEl) {
                    emptyMsgEl.textContent = (courseMatchedCount > 0)
                        ? (strings.emptySearch || strings.emptyFilter || '')
                        : (strings.emptyFilter || '');
                }
                if (emptyActionsEl) {
                    toggleClass(emptyActionsEl, 'examguard-tm-hidden', filterMode === 'all');
                }
                removeClass(emptyEl, 'examguard-tm-hidden');
            } else {
                addClass(emptyEl, 'examguard-tm-hidden');
            }
        }
    }

    function applyClientFilters() {
        var term = searchInput ? String(searchInput.value || '').trim().toLowerCase() : '';
        var cards = gridEl.querySelectorAll('.examguard-tm-card');
        var visible = 0;
        var courseMatched = 0;

        for (var i = 0; i < cards.length; i++) {
            var card = cards[i];
            var cid = parseInt(card.getAttribute('data-courseid'), 10) || 0;
            var courseOk = isCourseIdActive(cid);
            if (courseOk) {
                courseMatched++;
            }
            var haystack = card.getAttribute('data-search') || '';
            var searchOk = (term === '' || haystack.indexOf(term) !== -1);
            var match = courseOk && searchOk;
            toggleClass(card, 'examguard-tm-hidden', !match);
            if (match) {
                visible++;
            }
        }

        updateStatusMeta(visible, courseMatched);
    }

    function reconcileCards(nextQuizzes, servertime) {
        if (servertime) {
            serverTimeOffset = servertime - Math.floor(new Date().getTime() / 1000);
            lastSyncServerTime = servertime;
        }

        quizList = Array.isArray(nextQuizzes) ? nextQuizzes : [];
        ensureCoursesFromQuizzes(quizList);
        var now = getServerNow();

        var existingMap = {};
        var existingOrder = [];
        var currentCards = gridEl.querySelectorAll('.examguard-tm-card');
        for (var i = 0; i < currentCards.length; i++) {
            var qidKey = currentCards[i].getAttribute('data-quizid');
            if (qidKey) {
                existingMap[qidKey] = currentCards[i];
                existingOrder.push(qidKey);
            }
        }

        var nextOrder = [];
        for (var j = 0; j < quizList.length; j++) {
            nextOrder.push(String(quizList[j].quizid));
        }

        var sameStructure = (existingOrder.length === nextOrder.length);
        if (sameStructure) {
            for (var k = 0; k < existingOrder.length; k++) {
                if (existingOrder[k] !== nextOrder[k]) {
                    sameStructure = false;
                    break;
                }
            }
        }

        if (sameStructure) {
            for (var u = 0; u < quizList.length; u++) {
                var cardNode = existingMap[String(quizList[u].quizid)];
                if (cardNode) {
                    updateCardElement(cardNode, quizList[u], now);
                }
            }
        } else {
            var frag = document.createDocumentFragment();
            for (var m = 0; m < quizList.length; m++) {
                var item = quizList[m];
                var key = String(item.quizid);
                var reused = existingMap[key];
                if (reused) {
                    updateCardElement(reused, item, now);
                    frag.appendChild(reused);
                } else {
                    frag.appendChild(createCardElement(item));
                }
            }
            while (gridEl.firstChild) {
                gridEl.removeChild(gridEl.firstChild);
            }
            gridEl.appendChild(frag);
        }

        applyClientFilters();
    }

    function setRefreshingState(loading) {
        var label = loading ? (strings.refreshing || 'Refreshing...') : (strings.refresh || 'Refresh Now');
        if (refreshBtn) {
            refreshBtn.disabled = loading;
            refreshBtn.textContent = label;
        }
        if (projRefreshBtn) {
            projRefreshBtn.disabled = loading;
            projRefreshBtn.textContent = label;
        }
    }

    function syncBrowserUrl() {
        if (!window.history || !window.history.replaceState) {
            return;
        }
        var qs = [];
        if (filterMode === 'selected' && selectedCourseIds.length > 0) {
            qs.push('courseids=' + encodeURIComponent(selectedCourseIds.join(',')));
        }
        if (!currentOnlyOngoing) {
            qs.push('ongoing=0');
        }
        var targetUrl = cfg.tokensbase + (qs.length ? ('?' + qs.join('&')) : '');
        try {
            window.history.replaceState(null, '', targetUrl);
        } catch (e) {
            // Ignore history restrictions.
        }
    }

    function fetchTokens(isManual) {
        if (!cfg.enabled) {
            return;
        }
        if (filterMode === 'none') {
            applyClientFilters();
            return;
        }
        if (isFetching) {
            pendingRefetch = true;
            return;
        }
        isFetching = true;
        lastFetchAttemptTime = getServerNow();
        if (isManual) {
            setRefreshingState(true);
        }

        var body = 'action=proctortokens'
            + '&sesskey=' + encodeURIComponent(cfg.sesskey)
            + '&courseid=0'
            + '&onlyongoing=' + (currentOnlyOngoing ? '1' : '0');
        if (filterMode === 'selected' && selectedCourseIds.length > 0) {
            body += '&courseids=' + encodeURIComponent(selectedCourseIds.join(','));
        }

        ajaxPost(body, function(data) {
            isFetching = false;
            setRefreshingState(false);

            if (!data || data.status !== 'ok') {
                if (syncErrEl) {
                    removeClass(syncErrEl, 'examguard-tm-hidden');
                }
            } else {
                if (syncErrEl) {
                    addClass(syncErrEl, 'examguard-tm-hidden');
                }
                var srvTime = parseInt(data.servertime || data.servernow, 10) || getServerNow();
                reconcileCards(data.quizzes || [], srvTime);
            }

            if (pendingRefetch) {
                pendingRefetch = false;
                fetchTokens(false);
            }
        }, function() {
            isFetching = false;
            setRefreshingState(false);
            if (syncErrEl) {
                removeClass(syncErrEl, 'examguard-tm-hidden');
            }
            if (pendingRefetch) {
                pendingRefetch = false;
                window.setTimeout(function() {
                    fetchTokens(false);
                }, 1500);
            }
        });
    }

    function rotateTokenForCard(card, btn) {
        var qid = parseInt(card.getAttribute('data-quizid'), 10) || 0;
        var cmid = parseInt(card.getAttribute('data-cmid'), 10) || 0;
        if (!qid || rotatingMap[qid]) {
            return;
        }

        var titleEl = card.querySelector('.examguard-tm-quiz-title');
        var quizTitle = titleEl ? titleEl.textContent : ('#' + qid);
        var confirmMsg = formatTpl(strings.rotateConfirmTpl, quizTitle);
        if (!window.confirm(confirmMsg)) {
            return;
        }

        var errBox = card.querySelector('.examguard-tm-card-error');
        if (errBox) {
            errBox.textContent = '';
            addClass(errBox, 'examguard-tm-hidden');
        }

        rotatingMap[qid] = true;
        btn.disabled = true;
        btn.textContent = strings.rotating || 'Randomizing...';

        var body = 'action=rotatetoken'
            + '&sesskey=' + encodeURIComponent(cfg.sesskey)
            + '&quizid=' + encodeURIComponent(qid)
            + '&cmid=' + encodeURIComponent(cmid);

        ajaxPost(body, function(data) {
            rotatingMap[qid] = false;
            btn.disabled = false;
            btn.textContent = strings.rotate || 'Randomize Token';

            if (!data || data.status !== 'ok' || !data.code) {
                if (errBox) {
                    errBox.textContent = strings.rotateError || 'Failed to randomize token.';
                    removeClass(errBox, 'examguard-tm-hidden');
                }
                return;
            }

            var srvTime = parseInt(data.servertime || data.servernow, 10) || getServerNow();
            serverTimeOffset = srvTime - Math.floor(new Date().getTime() / 1000);
            lastSyncServerTime = srvTime;

            var expiresat = parseInt(data.expiresat, 10) || 0;
            var interval = Math.max(1, parseInt(data.interval, 10) || 300);

            for (var i = 0; i < quizList.length; i++) {
                if (parseInt(quizList[i].quizid, 10) === qid) {
                    quizList[i].code = data.code;
                    quizList[i].expiresat = expiresat;
                    quizList[i].interval = interval;
                    quizList[i].remaining = parseInt(data.remaining, 10) || 0;
                    quizList[i].bucket = parseInt(data.bucket, 10) || 0;
                    break;
                }
            }

            card.setAttribute('data-expiresat', String(expiresat));
            card.setAttribute('data-interval', String(interval));
            var codeEl = card.querySelector('.examguard-tm-token-code');
            if (codeEl) {
                codeEl.textContent = data.code;
            }
            updateCardTimer(card, expiresat, interval, getServerNow());
            flashCard(card);

            var syncedText = formatTpl(strings.lastUpdatedTpl, formatTimeOfDay(lastSyncServerTime));
            if (syncedEl) {
                syncedEl.textContent = syncedText;
            }
            if (projSyncedEl) {
                projSyncedEl.textContent = syncedText;
            }
        }, function(errData) {
            rotatingMap[qid] = false;
            btn.disabled = false;
            btn.textContent = strings.rotate || 'Randomize Token';
            if (errBox) {
                errBox.textContent = (errData && errData.message)
                    ? errData.message
                    : (strings.rotateError || 'Failed to randomize token.');
                removeClass(errBox, 'examguard-tm-hidden');
            }
        });
    }

    function setProjectorMode(enable, skipFullscreenApi) {
        if (enable) {
            closeCoursePanel();
        }
        projectorActive = !!enable;
        toggleClass(document.body, 'examguard-tm-projector', projectorActive);

        if (projectorBtn) {
            projectorBtn.textContent = projectorActive
                ? (strings.projectorExit || 'Exit Projector Mode')
                : (strings.projectorEnter || 'Projector / Fullscreen Mode');
        }

        if (skipFullscreenApi) {
            return;
        }

        var docEl = document.documentElement;
        if (projectorActive) {
            if (docEl.requestFullscreen) {
                try {
                    docEl.requestFullscreen().catch(function() {});
                } catch (e) {}
            } else if (docEl.webkitRequestFullscreen) {
                try {
                    docEl.webkitRequestFullscreen();
                } catch (e) {}
            } else if (docEl.msRequestFullscreen) {
                try {
                    docEl.msRequestFullscreen();
                } catch (e) {}
            }
        } else {
            var fsEl = document.fullscreenElement
                || document.webkitFullscreenElement
                || document.msFullscreenElement;
            if (fsEl) {
                if (document.exitFullscreen) {
                    try {
                        document.exitFullscreen().catch(function() {});
                    } catch (e) {}
                } else if (document.webkitExitFullscreen) {
                    try {
                        document.webkitExitFullscreen();
                    } catch (e) {}
                } else if (document.msExitFullscreen) {
                    try {
                        document.msExitFullscreen();
                    } catch (e) {}
                }
            }
        }
    }

    function tick() {
        var now = getServerNow();
        var cards = gridEl.querySelectorAll('.examguard-tm-card');
        var hasExpired = false;

        for (var i = 0; i < cards.length; i++) {
            var card = cards[i];
            if ((' ' + (card.className || '') + ' ').indexOf(' examguard-tm-hidden ') !== -1) {
                continue;
            }
            var expiresat = parseInt(card.getAttribute('data-expiresat'), 10) || 0;
            var interval = parseInt(card.getAttribute('data-interval'), 10) || 300;
            var rawRem = updateCardTimer(card, expiresat, interval, now);
            if (rawRem <= 0) {
                hasExpired = true;
            }
        }

        if (filterMode === 'none') {
            return;
        }

        if (hasExpired && (now - lastFetchAttemptTime >= 2)) {
            fetchTokens(false);
        } else if ((now - lastSyncServerTime >= 25) && (now - lastFetchAttemptTime >= 5)) {
            fetchTokens(false);
        }
    }

    // Delegated click handler for Copy & Randomize buttons on all cards.
    gridEl.addEventListener('click', function(ev) {
        var target = ev.target || ev.srcElement;
        if (!target) {
            return;
        }

        var cls = ' ' + (target.className || '') + ' ';
        var card = findParentWithAttr(target, 'data-quizid');
        if (!card) {
            return;
        }

        if (cls.indexOf(' examguard-tm-copy-btn ') !== -1) {
            var codeEl = card.querySelector('.examguard-tm-token-code');
            var codeTxt = codeEl ? String(codeEl.textContent || '').trim() : '';
            var qid = card.getAttribute('data-quizid') || '';
            copyToClipboard(codeTxt, function() {
                target.textContent = strings.copied || 'Copied!';
                if (copyTimers[qid]) {
                    window.clearTimeout(copyTimers[qid]);
                }
                copyTimers[qid] = window.setTimeout(function() {
                    target.textContent = strings.copy || 'Copy Token';
                }, 1500);
            });
            return;
        }

        if (cls.indexOf(' examguard-tm-rotate-btn ') !== -1) {
            rotateTokenForCard(card, target);
        }
    });

    // Multi-course popover event bindings.
    if (coursesBtn) {
        coursesBtn.addEventListener('click', function() {
            if (panelOpen) {
                closeCoursePanel();
            } else {
                openCoursePanel();
            }
        });
    }

    if (coursesCloseBtn) {
        coursesCloseBtn.addEventListener('click', closeCoursePanel);
    }

    if (coursesSearchInput) {
        coursesSearchInput.addEventListener('input', filterCourseChecklist);
        coursesSearchInput.addEventListener('keyup', filterCourseChecklist);
    }

    if (coursesListEl) {
        coursesListEl.addEventListener('change', updateDraftCount);
    }

    if (coursesSelectAllBtn) {
        coursesSelectAllBtn.addEventListener('click', function() {
            if (!coursesListEl) {
                return;
            }
            var items = coursesListEl.querySelectorAll('.examguard-tm-course-item');
            for (var i = 0; i < items.length; i++) {
                if ((' ' + (items[i].className || '') + ' ').indexOf(' examguard-tm-hidden ') !== -1) {
                    continue;
                }
                var cb = items[i].querySelector('.examguard-tm-course-cb');
                if (cb) {
                    cb.checked = true;
                }
            }
            updateDraftCount();
        });
    }

    if (coursesClearAllBtn) {
        coursesClearAllBtn.addEventListener('click', function() {
            if (!coursesListEl) {
                return;
            }
            var items = coursesListEl.querySelectorAll('.examguard-tm-course-item');
            for (var i = 0; i < items.length; i++) {
                if ((' ' + (items[i].className || '') + ' ').indexOf(' examguard-tm-hidden ') !== -1) {
                    continue;
                }
                var cb = items[i].querySelector('.examguard-tm-course-cb');
                if (cb) {
                    cb.checked = false;
                }
            }
            updateDraftCount();
        });
    }

    if (coursesApplyBtn) {
        coursesApplyBtn.addEventListener('click', function() {
            var checkedIds = getCheckedCheckboxIds();
            if (checkedIds.length === 0) {
                applyCourseSelection('none', [], false);
            } else {
                applyCourseSelection('selected', checkedIds, true);
            }
        });
    }

    function resetCourseFilter() {
        applyCourseSelection('all', [], true);
    }

    if (coursesResetBtn) {
        coursesResetBtn.addEventListener('click', resetCourseFilter);
    }
    if (coursesResetInlineBtn) {
        coursesResetInlineBtn.addEventListener('click', resetCourseFilter);
    }
    if (emptySelectAllBtn) {
        emptySelectAllBtn.addEventListener('click', resetCourseFilter);
    }
    if (emptyResetBtn) {
        emptyResetBtn.addEventListener('click', resetCourseFilter);
    }

    // Close popover when clicking outside the course picker.
    document.addEventListener('click', function(ev) {
        if (!panelOpen || !coursePickerEl) {
            return;
        }
        var target = ev.target || ev.srcElement;
        if (!isNodeInside(target, coursePickerEl)) {
            closeCoursePanel();
        }
    });

    if (filterForm) {
        filterForm.addEventListener('submit', function(ev) {
            if (ev && ev.preventDefault) {
                ev.preventDefault();
            }
            fetchTokens(true);
        });
    }

    if (ongoingCheck) {
        ongoingCheck.addEventListener('change', function() {
            currentOnlyOngoing = !!ongoingCheck.checked;
            syncBrowserUrl();
            fetchTokens(true);
        });
    }

    if (searchInput) {
        searchInput.addEventListener('input', applyClientFilters);
        searchInput.addEventListener('keyup', applyClientFilters);
    }

    if (refreshBtn) {
        refreshBtn.addEventListener('click', function() {
            fetchTokens(true);
        });
    }

    if (projRefreshBtn) {
        projRefreshBtn.addEventListener('click', function() {
            fetchTokens(true);
        });
    }

    if (projectorBtn) {
        projectorBtn.addEventListener('click', function() {
            setProjectorMode(!projectorActive, false);
        });
    }

    if (projExitBtn) {
        projExitBtn.addEventListener('click', function() {
            setProjectorMode(false, false);
        });
    }

    function onFullscreenChange() {
        var fsEl = document.fullscreenElement
            || document.webkitFullscreenElement
            || document.msFullscreenElement;
        if (!fsEl && projectorActive) {
            setProjectorMode(false, true);
        }
    }
    document.addEventListener('fullscreenchange', onFullscreenChange);
    document.addEventListener('webkitfullscreenchange', onFullscreenChange);

    document.addEventListener('keydown', function(ev) {
        var key = ev.key || '';
        var code = ev.keyCode || 0;
        var isEsc = (key === 'Escape' || key === 'Esc' || code === 27);
        if (!isEsc) {
            return;
        }
        if (panelOpen) {
            closeCoursePanel();
            return;
        }
        if (projectorActive) {
            setProjectorMode(false, false);
        }
    });

    // Restore persisted multi-course preference if opened without explicit URL course params.
    var restored = restoreCourseFilterFromStorage();
    syncCheckboxesFromApplied();
    updateCourseFilterIndicators();
    applyClientFilters();
    if (restored && filterMode === 'selected') {
        syncBrowserUrl();
        fetchTokens(false);
    }

    tick();
    window.setInterval(tick, 1000);
})();
JS;

$monitorjs = str_replace('__EXAMGUARD_TM_CFG__', $monitorcfgjson, $monitorjs);

echo html_writer::tag('script', $monitorjs);
echo $OUTPUT->footer();
