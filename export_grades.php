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
 * Course-level Excel (.xlsx) export page combining quiz grades and ExamGuard violation totals.
 *
 * @package    local_examguard
 * @copyright  2026 Librian Yudhista Pambudi (https://librian.my.id)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/grouplib.php');

$courseid = required_param('courseid', PARAM_INT);
$course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);

require_login($course);
$context = context_course::instance($course->id);

// Strict capability guard: require both ExamGuard report capability and gradebook viewall
// so students can never view or export other students' grades.
if (!has_capability('local/examguard:viewreport', $context)
        && !has_capability('local/examguard:manage', $context)) {
    require_capability('local/examguard:viewreport', $context);
}
require_capability('moodle/grade:viewall', $context);

$pageurl = new moodle_url('/local/examguard/export_grades.php', ['courseid' => $course->id]);
$reporturl = new moodle_url('/local/examguard/index.php', ['courseid' => $course->id]);

$PAGE->set_url($pageurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('exportgrades_title', 'local_examguard'));
$PAGE->set_heading(format_string($course->fullname));

// Fetch all quiz grade items in this course ordered by gradebook sortorder ASC.
$quizitems = \local_examguard\grade_exporter::get_course_quiz_grade_items((int) $course->id, $context);

// Fetch accessible course groups while honouring SEPARATEGROUPS restrictions.
$groupmode = groups_get_course_groupmode($course);
$accessallgroups = has_capability('moodle/site:accessallgroups', $context);
$restrictgroups = ($groupmode == SEPARATEGROUPS && !$accessallgroups);
if ($restrictgroups) {
    $groups = groups_get_all_groups($course->id, $USER->id);
    $allowedgroupids = array_values(array_map('intval', array_keys($groups)));
} else {
    $groups = groups_get_all_groups($course->id);
    $allowedgroupids = null;
}

// Form defaults (all quizzes checked, adjacent layout, total, duration & start/finish columns enabled, frozen disabled).
$selecteditemids = array_values(array_map('intval', array_keys($quizitems)));
$groupid = 0;
$classfilter = '';
$layout = \local_examguard\grade_exporter::LAYOUT_ADJACENT;
$includetotal = 1;
$includefrozen = 0;
$includetokenduration = 1;
$includetotaltokenduration = 1;
$includeattempttimes = 1;

// Handle Excel download strictly over POST + valid sesskey.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_sesskey();

    $posteditemids = optional_param_array('itemids', [], PARAM_INT);
    $groupid = optional_param('groupid', 0, PARAM_INT);
    $classfilter = trim(optional_param('classfilter', '', PARAM_TEXT));
    $rawlayout = optional_param('layout', \local_examguard\grade_exporter::LAYOUT_ADJACENT, PARAM_ALPHA);
    $layout = ($rawlayout === \local_examguard\grade_exporter::LAYOUT_GROUPED)
        ? \local_examguard\grade_exporter::LAYOUT_GROUPED
        : \local_examguard\grade_exporter::LAYOUT_ADJACENT;
    $includetotal = optional_param('includetotal', 0, PARAM_BOOL);
    $includefrozen = optional_param('includefrozen', 0, PARAM_BOOL);
    $includetokenduration = optional_param('includetokenduration', 0, PARAM_BOOL);
    $includetotaltokenduration = optional_param('includetotaltokenduration', 0, PARAM_BOOL);
    $includeattempttimes = optional_param('includeattempttimes', 0, PARAM_BOOL);

    $validitemids = array_values(array_intersect(
        array_map('intval', array_keys($quizitems)),
        array_map('intval', $posteditemids)
    ));
    $selecteditemids = $validitemids;

    $groupvalid = ($groupid === 0) || isset($groups[$groupid]);

    if (!$groupvalid) {
        \core\notification::error(get_string('exportgrades_error_invalidgroup', 'local_examguard'));
        $groupid = 0;
    } else if (empty($validitemids)) {
        \core\notification::error(get_string('exportgrades_error_noitems', 'local_examguard'));
    } else {
        $exporter = new \local_examguard\grade_exporter($course, [
            'itemids'                   => $validitemids,
            'groupid'                   => $groupid,
            'allowedgroupids'           => $allowedgroupids,
            'classfilter'               => $classfilter,
            'layout'                    => $layout,
            'includetotal'              => (bool) $includetotal,
            'includefrozen'             => (bool) $includefrozen,
            'includetokenduration'      => (bool) $includetokenduration,
            'includetotaltokenduration' => (bool) $includetotaltokenduration,
            'includeattempttimes'       => (bool) $includeattempttimes,
        ]);
        $exporter->download();
        exit;
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('exportgrades_title', 'local_examguard'));
echo html_writer::div(get_string('exportgrades_intro', 'local_examguard'), 'alert alert-info');

if (empty($quizitems)) {
    echo html_writer::div(get_string('exportgrades_noquizzes', 'local_examguard'), 'alert alert-warning');
    echo html_writer::div(
        html_writer::link($reporturl, get_string('exportgrades_back', 'local_examguard'), ['class' => 'btn btn-secondary']),
        'mt-3'
    );
} else {
    echo html_writer::start_tag('form', [
        'method' => 'post',
        'action' => $pageurl,
        'id'     => 'examguard-export-grades-form',
        'class'  => 'card',
    ]);
    echo html_writer::start_div('card-body');
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => (int) $course->id]);

    // Section 1: Grade items to be included.
    echo html_writer::start_div('mb-4');
    echo html_writer::start_div('d-flex flex-wrap justify-content-between align-items-center mb-2 gap-2');
    echo html_writer::tag('h5', get_string('exportgrades_items_heading', 'local_examguard'), ['class' => 'mb-0']);
    echo html_writer::tag('button', get_string('exportgrades_toggleall', 'local_examguard'), [
        'type'  => 'button',
        'id'    => 'examguard-toggle-all-items',
        'class' => 'btn btn-outline-secondary btn-sm',
    ]);
    echo html_writer::end_div();

    echo html_writer::start_div('border rounded p-3 bg-light');
    foreach ($quizitems as $itemid => $item) {
        $checkboxid = 'examguard-item-' . (int) $itemid;
        $checked = in_array((int) $itemid, $selecteditemids, true);
        echo html_writer::start_div('form-check mb-1');
        $attrs = [
            'type'  => 'checkbox',
            'name'  => 'itemids[]',
            'value' => (int) $itemid,
            'id'    => $checkboxid,
            'class' => 'form-check-input examguard-export-item-cb',
        ];
        if ($checked) {
            $attrs['checked'] = 'checked';
        }
        echo html_writer::empty_tag('input', $attrs);
        echo html_writer::label(s($item->displayname), $checkboxid, true, ['class' => 'form-check-label']);
        echo html_writer::end_div();
    }
    echo html_writer::end_div();
    echo html_writer::end_div();

    // Section 2: Optional Moodle course group filter (shown only if course has groups).
    if (!empty($groups)) {
        $alllabel = $restrictgroups
            ? get_string('exportgrades_allmygroups', 'local_examguard')
            : get_string('exportgrades_allparticipants', 'local_examguard');
        $groupoptions = [0 => $alllabel];
        foreach ($groups as $g) {
            $groupoptions[(int) $g->id] = format_string($g->name, true, ['context' => $context]);
        }
        echo html_writer::start_div('mb-3');
        echo html_writer::label(
            get_string('exportgrades_group', 'local_examguard'),
            'examguard-export-group',
            true,
            ['class' => 'form-label fw-bold font-weight-bold d-block']
        );
        echo html_writer::select(
            $groupoptions,
            'groupid',
            $groupid,
            false,
            ['id' => 'examguard-export-group', 'class' => 'custom-select form-select', 'style' => 'max-width:420px;']
        );
        echo html_writer::end_div();
    }

    // Section 3: Optional class / lastname partial text filter.
    echo html_writer::start_div('mb-3');
    echo html_writer::label(
        get_string('exportgrades_classfilter', 'local_examguard'),
        'examguard-export-classfilter',
        true,
        ['class' => 'form-label fw-bold font-weight-bold d-block']
    );
    echo html_writer::empty_tag('input', [
        'type'        => 'text',
        'name'        => 'classfilter',
        'id'          => 'examguard-export-classfilter',
        'value'       => $classfilter,
        'placeholder' => get_string('exportgrades_classfilter_placeholder', 'local_examguard'),
        'class'       => 'form-control',
        'style'       => 'max-width:420px;',
    ]);
    echo html_writer::div(get_string('exportgrades_classfilter_help', 'local_examguard'), 'form-text text-muted small mt-1');
    echo html_writer::end_div();

    // Section 4: Violation column layout (adjacent vs grouped).
    echo html_writer::start_div('mb-3');
    echo html_writer::tag(
        'div',
        get_string('exportgrades_layout', 'local_examguard'),
        ['class' => 'form-label fw-bold font-weight-bold mb-2']
    );

    $adjacentattrs = [
        'type'  => 'radio',
        'name'  => 'layout',
        'value' => \local_examguard\grade_exporter::LAYOUT_ADJACENT,
        'id'    => 'examguard-layout-adjacent',
        'class' => 'form-check-input',
    ];
    if ($layout === \local_examguard\grade_exporter::LAYOUT_ADJACENT) {
        $adjacentattrs['checked'] = 'checked';
    }
    echo html_writer::start_div('form-check mb-1');
    echo html_writer::empty_tag('input', $adjacentattrs);
    echo html_writer::label(
        get_string('exportgrades_layout_adjacent', 'local_examguard'),
        'examguard-layout-adjacent',
        true,
        ['class' => 'form-check-label']
    );
    echo html_writer::end_div();

    $groupedattrs = [
        'type'  => 'radio',
        'name'  => 'layout',
        'value' => \local_examguard\grade_exporter::LAYOUT_GROUPED,
        'id'    => 'examguard-layout-grouped',
        'class' => 'form-check-input',
    ];
    if ($layout === \local_examguard\grade_exporter::LAYOUT_GROUPED) {
        $groupedattrs['checked'] = 'checked';
    }
    echo html_writer::start_div('form-check');
    echo html_writer::empty_tag('input', $groupedattrs);
    echo html_writer::label(
        get_string('exportgrades_layout_grouped', 'local_examguard'),
        'examguard-layout-grouped',
        true,
        ['class' => 'form-check-label']
    );
    echo html_writer::end_div();
    echo html_writer::end_div();

    // Section 5: Additional optional columns.
    echo html_writer::start_div('mb-4');
    echo html_writer::tag(
        'div',
        get_string('exportgrades_options', 'local_examguard'),
        ['class' => 'form-label fw-bold font-weight-bold mb-2']
    );

    $totalattrs = [
        'type'  => 'checkbox',
        'name'  => 'includetotal',
        'value' => '1',
        'id'    => 'examguard-include-total',
        'class' => 'form-check-input',
    ];
    if ($includetotal) {
        $totalattrs['checked'] = 'checked';
    }
    echo html_writer::start_div('form-check mb-1');
    echo html_writer::empty_tag('input', $totalattrs);
    echo html_writer::label(
        get_string('exportgrades_includetotal', 'local_examguard'),
        'examguard-include-total',
        true,
        ['class' => 'form-check-label']
    );
    echo html_writer::end_div();

    $frozenattrs = [
        'type'  => 'checkbox',
        'name'  => 'includefrozen',
        'value' => '1',
        'id'    => 'examguard-include-frozen',
        'class' => 'form-check-input',
    ];
    if ($includefrozen) {
        $frozenattrs['checked'] = 'checked';
    }
    echo html_writer::start_div('form-check mb-1');
    echo html_writer::empty_tag('input', $frozenattrs);
    echo html_writer::label(
        get_string('exportgrades_includefrozen', 'local_examguard'),
        'examguard-include-frozen',
        true,
        ['class' => 'form-check-label']
    );
    echo html_writer::end_div();

    $tokendurattrs = [
        'type'  => 'checkbox',
        'name'  => 'includetokenduration',
        'value' => '1',
        'id'    => 'examguard-include-tokenduration',
        'class' => 'form-check-input',
    ];
    if ($includetokenduration) {
        $tokendurattrs['checked'] = 'checked';
    }
    echo html_writer::start_div('form-check mb-1');
    echo html_writer::empty_tag('input', $tokendurattrs);
    echo html_writer::label(
        get_string('exportgrades_includetokenduration', 'local_examguard'),
        'examguard-include-tokenduration',
        true,
        ['class' => 'form-check-label']
    );
    echo html_writer::end_div();

    $totaltokendurattrs = [
        'type'  => 'checkbox',
        'name'  => 'includetotaltokenduration',
        'value' => '1',
        'id'    => 'examguard-include-totaltokenduration',
        'class' => 'form-check-input',
    ];
    if ($includetotaltokenduration) {
        $totaltokendurattrs['checked'] = 'checked';
    }
    echo html_writer::start_div('form-check mb-1');
    echo html_writer::empty_tag('input', $totaltokendurattrs);
    echo html_writer::label(
        get_string('exportgrades_includetotaltokenduration', 'local_examguard'),
        'examguard-include-totaltokenduration',
        true,
        ['class' => 'form-check-label']
    );
    echo html_writer::end_div();

    $attempttimesattrs = [
        'type'  => 'checkbox',
        'name'  => 'includeattempttimes',
        'value' => '1',
        'id'    => 'examguard-include-attempttimes',
        'class' => 'form-check-input',
    ];
    if ($includeattempttimes) {
        $attempttimesattrs['checked'] = 'checked';
    }
    echo html_writer::start_div('form-check');
    echo html_writer::empty_tag('input', $attempttimesattrs);
    echo html_writer::label(
        get_string('exportgrades_includeattempttimes', 'local_examguard'),
        'examguard-include-attempttimes',
        true,
        ['class' => 'form-check-label']
    );
    echo html_writer::end_div();
    echo html_writer::div(
        s(get_string('exportgrades_tokenduration_help', 'local_examguard')),
        'form-text text-muted small mt-1'
    );
    echo html_writer::end_div();

    // Primary Download button + Back to ExamGuard report link.
    echo html_writer::start_div('d-flex flex-wrap align-items-center gap-2');
    echo html_writer::tag('button', get_string('exportgrades_submit', 'local_examguard'), [
        'type'  => 'submit',
        'class' => 'btn btn-primary me-2',
    ]);
    echo html_writer::link($reporturl, get_string('exportgrades_back', 'local_examguard'), [
        'class' => 'btn btn-secondary',
    ]);
    echo html_writer::end_div();

    echo html_writer::end_div(); // card-body.
    echo html_writer::end_tag('form');

    // Lightweight vanilla ES5 toggle for Select all / Deselect all quiz checkboxes.
    $togglejs = "(function(){"
        . "var btn=document.getElementById('examguard-toggle-all-items');"
        . "if(!btn){return;}"
        . "btn.addEventListener('click',function(){"
        . "var boxes=document.querySelectorAll('.examguard-export-item-cb');"
        . "var allChecked=true;"
        . "for(var i=0;i<boxes.length;i++){if(!boxes[i].checked){allChecked=false;break;}}"
        . "for(var j=0;j<boxes.length;j++){boxes[j].checked=!allChecked;}"
        . "});"
        . "})();";
    echo html_writer::tag('script', $togglejs);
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
