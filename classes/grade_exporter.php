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
 * Excel (.xlsx) exporter combining Moodle quiz grades with ExamGuard violation totals.
 *
 * @package    local_examguard
 * @copyright  2026 Librian Yudhista Pambudi (https://librian.my.id)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examguard;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/excellib.class.php');
require_once($CFG->libdir . '/gradelib.php');

/**
 * Bulk Excel (.xlsx) grade and ExamGuard violation exporter.
 *
 * Designed to avoid N+1 queries so large courses (500+ students x 15+ quizzes)
 * export in a small fixed number of SQL queries.
 */
class grade_exporter {

    /** @var string Place violation columns directly adjacent to each quiz grade column. */
    public const LAYOUT_ADJACENT = 'adjacent';

    /** @var string Group all quiz grade columns first, followed by violation columns on the right. */
    public const LAYOUT_GROUPED = 'grouped';

    /** @var string Worksheet name matching standard Moodle grade export. */
    public const WORKSHEET_NAME = 'Grades';

    /** @var int Chunk size for SQL IN(...) user ID lists to stay safely below cross-DB parameter limits. */
    protected const USER_CHUNK_SIZE = 950;

    /** @var \stdClass Course record. */
    protected $course;

    /** @var \context_course Course context. */
    protected $context;

    /** @var int[] Selected grade_items.id values (empty means all course quiz grade items). */
    protected $selecteditemids;

    /** @var int Selected group ID (0 = all accessible participants). */
    protected $groupid;

    /** @var int[]|null Optional whitelist of allowed group IDs for separate-groups enforcement. */
    protected $allowedgroupids;

    /** @var string Optional partial case-insensitive filter matched against user.lastname. */
    protected $classfilter;

    /** @var string Column layout: LAYOUT_ADJACENT or LAYOUT_GROUPED. */
    protected $layout;

    /** @var bool Whether to include the cross-quiz Total Violations column. */
    protected $includetotal;

    /** @var bool Whether to include per-quiz frozen timer columns (in seconds). */
    protected $includefrozen;

    /** @var bool Whether to include per-quiz leave / token-lock duration columns (in seconds). */
    protected $includetokenduration;

    /** @var bool Whether to include the cross-quiz Total Leave / Token Duration column (in seconds). */
    protected $includetotaltokenduration;

    /** @var bool Whether to include per-quiz exam Start and Finish timestamp columns. */
    protected $includeattempttimes;

    /** @var bool Whether to include only active course enrolments (matches Moodle grade export default). */
    protected $onlyactive;

    /**
     * Constructor.
     *
     * @param \stdClass $course course record.
     * @param array $options export options:
     *     - itemids (int[]): grade_items IDs to include; empty = all quiz grade items.
     *     - groupid (int): group ID filter (0 = all).
     *     - allowedgroupids (int[]|null): allowed group IDs when restricted by SEPARATEGROUPS.
     *     - classfilter (string): partial lastname filter.
     *     - layout (string): 'adjacent' or 'grouped'.
     *     - includetotal (bool): include total violations column.
     *     - includefrozen (bool): include per-quiz frozen seconds columns.
     *     - includetokenduration (bool): include per-quiz leave / token-lock duration columns (seconds).
     *     - includetotaltokenduration (bool): include cross-quiz total leave / token-lock duration column (seconds).
     *     - includeattempttimes (bool): include per-quiz exam Start and Finish timestamp columns.
     *     - onlyactive (bool): restrict to active enrolments only (default true).
     */
    public function __construct(\stdClass $course, array $options = []) {
        $this->course = $course;
        $this->context = \context_course::instance((int) $course->id);

        $rawitemids = $options['itemids'] ?? [];
        $this->selecteditemids = array_values(array_unique(array_filter(array_map('intval', $rawitemids))));

        $this->groupid = max(0, (int) ($options['groupid'] ?? 0));
        $this->allowedgroupids = isset($options['allowedgroupids']) && is_array($options['allowedgroupids'])
            ? array_values(array_unique(array_map('intval', $options['allowedgroupids'])))
            : null;
        $this->classfilter = trim((string) ($options['classfilter'] ?? ''));

        $layout = (string) ($options['layout'] ?? self::LAYOUT_ADJACENT);
        $this->layout = ($layout === self::LAYOUT_GROUPED) ? self::LAYOUT_GROUPED : self::LAYOUT_ADJACENT;

        $this->includetotal = array_key_exists('includetotal', $options) ? (bool) $options['includetotal'] : true;
        $this->includefrozen = !empty($options['includefrozen']);
        $this->includetokenduration = !empty($options['includetokenduration']);
        $this->includetotaltokenduration = !empty($options['includetotaltokenduration']);
        $this->includeattempttimes = !empty($options['includeattempttimes']);
        $this->onlyactive = array_key_exists('onlyactive', $options) ? (bool) $options['onlyactive'] : true;
    }

    /**
     * Check whether a user has the required course capabilities to access grade & violation export.
     *
     * Requires both an ExamGuard course report capability and moodle/grade:viewall so
     * students can never view or download other students' grades.
     *
     * @param \context_course $context course context.
     * @param int|\stdClass|null $user optional user (defaults to current $USER).
     * @return bool
     */
    public static function can_export(\context_course $context, $user = null): bool {
        $hasreport = has_capability('local/examguard:viewreport', $context, $user)
            || has_capability('local/examguard:manage', $context, $user);

        return $hasreport && has_capability('moodle/grade:viewall', $context, $user);
    }

    /**
     * Fetch all quiz grade items in a course ordered by gradebook sortorder ASC.
     *
     * @param int $courseid course ID.
     * @param \context_course|null $context optional course context.
     * @return \stdClass[] keyed by grade_items.id.
     */
    public static function get_course_quiz_grade_items(int $courseid, ?\context_course $context = null): array {
        global $DB;

        if ($context === null) {
            $context = \context_course::instance($courseid);
        }

        $sql = "SELECT gi.id, gi.courseid, gi.itemname, gi.iteminstance, gi.decimals, gi.sortorder,
                       q.name AS quizname
                  FROM {grade_items} gi
             LEFT JOIN {quiz} q ON q.id = gi.iteminstance
                 WHERE gi.courseid = :courseid
                   AND gi.itemtype = :itemtype
                   AND gi.itemmodule = :itemmodule
              ORDER BY gi.sortorder ASC, gi.id ASC";

        $items = $DB->get_records_sql($sql, [
            'courseid'   => $courseid,
            'itemtype'   => 'mod',
            'itemmodule' => 'quiz',
        ]);

        foreach ($items as $item) {
            $rawname = ($item->itemname !== null && trim((string) $item->itemname) !== '')
                ? (string) $item->itemname
                : (string) ($item->quizname ?? '');
            $formatted = format_string($rawname, true, ['context' => $context]);
            $item->displayname = trim(html_to_text($formatted, 0, false));
            $item->id = (int) $item->id;
            $item->iteminstance = (int) $item->iteminstance;
        }

        return $items;
    }

    /**
     * Guard a text cell value against Excel / CSV formula injection.
     *
     * Any text starting with '=', '+', '-', '@', tab ("\t") or carriage return ("\r")
     * is prefixed with a single leading apostrophe so spreadsheet applications treat it
     * strictly as literal text.
     *
     * @param string|null $value raw text value.
     * @return string sanitised text value.
     */
    public static function sanitize_excel_text(?string $value): string {
        if ($value === null || $value === '') {
            return '';
        }
        if (preg_match('/^[=+\-@\t\r]/', $value)) {
            return "'" . $value;
        }
        return $value;
    }

    /**
     * Build the sanitised download filename (.xlsx).
     *
     * @param int|null $timestamp optional UNIX timestamp (defaults to time()).
     * @return string
     */
    public function get_download_filename(?int $timestamp = null): string {
        $ts = $timestamp ?? time();
        $shortname = format_string($this->course->shortname, true, ['context' => $this->context]);
        $shortname = trim(html_to_text($shortname, 0, false));
        return clean_filename($shortname . '_grades_examguard_' . date('Ymd_His', $ts) . '.xlsx');
    }

    /**
     * Build the ordered column definitions for the worksheet.
     *
     * @param \stdClass[] $items ordered list of selected quiz grade items.
     * @return array[] list of column metadata arrays.
     */
    public function build_columns(array $items): array {
        $columns = [
            [
                'type'   => 'identity',
                'field'  => 'firstname',
                'header' => get_string('exportgrades_col_firstname', 'local_examguard'),
                'width'  => 20,
            ],
            [
                'type'   => 'identity',
                'field'  => 'lastname',
                'header' => get_string('exportgrades_col_lastname', 'local_examguard'),
                'width'  => 20,
            ],
            [
                'type'   => 'identity',
                'field'  => 'idnumber',
                'header' => get_string('exportgrades_col_idnumber', 'local_examguard'),
                'width'  => 16,
            ],
            [
                'type'   => 'identity',
                'field'  => 'institution',
                'header' => get_string('exportgrades_col_institution', 'local_examguard'),
                'width'  => 18,
            ],
            [
                'type'   => 'identity',
                'field'  => 'department',
                'header' => get_string('exportgrades_col_department', 'local_examguard'),
                'width'  => 18,
            ],
            [
                'type'   => 'identity',
                'field'  => 'email',
                'header' => get_string('exportgrades_col_email', 'local_examguard'),
                'width'  => 28,
            ],
        ];

        if ($this->layout === self::LAYOUT_ADJACENT) {
            foreach ($items as $item) {
                $columns[] = $this->make_grade_column($item);
                $columns[] = $this->make_violations_column($item);
                if ($this->includefrozen) {
                    $columns[] = $this->make_frozen_column($item);
                }
                if ($this->includetokenduration) {
                    $columns[] = $this->make_tokenduration_column($item);
                }
                if ($this->includeattempttimes) {
                    $columns[] = $this->make_timestart_column($item);
                    $columns[] = $this->make_timefinish_column($item);
                }
            }
        } else {
            foreach ($items as $item) {
                $columns[] = $this->make_grade_column($item);
            }
            foreach ($items as $item) {
                $columns[] = $this->make_violations_column($item);
            }
            if ($this->includefrozen) {
                foreach ($items as $item) {
                    $columns[] = $this->make_frozen_column($item);
                }
            }
            if ($this->includetokenduration) {
                foreach ($items as $item) {
                    $columns[] = $this->make_tokenduration_column($item);
                }
            }
            if ($this->includeattempttimes) {
                foreach ($items as $item) {
                    $columns[] = $this->make_timestart_column($item);
                    $columns[] = $this->make_timefinish_column($item);
                }
            }
        }

        if ($this->includetotal) {
            $totalheader = get_string('exportgrades_col_totalviolations', 'local_examguard');
            $columns[] = [
                'type'   => 'totalviolations',
                'header' => $totalheader,
                'width'  => max(18, min(32, \core_text::strlen($totalheader) + 4)),
            ];
        }

        if ($this->includetotaltokenduration) {
            $totaldurheader = get_string('exportgrades_col_totaltokenduration', 'local_examguard');
            $columns[] = [
                'type'   => 'totaltokenduration',
                'header' => $totaldurheader,
                'width'  => max(22, min(36, \core_text::strlen($totaldurheader) + 4)),
            ];
        }

        $lastheader = get_string('exportgrades_col_lastdownloaded', 'local_examguard');
        $columns[] = [
            'type'   => 'lastdownloaded',
            'header' => $lastheader,
            'width'  => max(24, min(34, \core_text::strlen($lastheader) + 2)),
        ];

        return $columns;
    }

    /**
     * Collect all export data using bulk SQL queries (no N+1).
     *
     * @param int|null $downloadtime optional UNIX timestamp for the export column.
     * @return array associative array with keys: columns, items, users, rows, downloadtime.
     */
    public function collect_data(?int $downloadtime = null): array {
        global $CFG;

        $downloadtime = $downloadtime ?? time();
        $allitems = self::get_course_quiz_grade_items((int) $this->course->id, $this->context);

        // Preserve gradebook sortorder ASC while filtering strictly to valid course quiz items.
        $items = [];
        $defaultdecimals = (int) grade_get_setting(
            (int) $this->course->id,
            'decimalpoints',
            isset($CFG->grade_decimalpoints) ? (int) $CFG->grade_decimalpoints : 2
        );
        foreach ($allitems as $itemid => $item) {
            if (!empty($this->selecteditemids) && !in_array((int) $itemid, $this->selecteditemids, true)) {
                continue;
            }
            $item->resolveddecimals = ($item->decimals !== null && $item->decimals !== '')
                ? (int) $item->decimals
                : $defaultdecimals;
            $items[(int) $itemid] = $item;
        }

        $columns = $this->build_columns($items);
        $users = $this->fetch_graded_users();

        if (empty($users) || empty($items)) {
            return [
                'columns'      => $columns,
                'items'        => $items,
                'users'        => $users,
                'rows'         => $this->build_empty_item_rows($users),
                'downloadtime' => $downloadtime,
            ];
        }

        $userids = array_keys($users);
        $itemids = array_keys($items);
        $quizids = [];
        foreach ($items as $item) {
            if ((int) $item->iteminstance > 0) {
                $quizids[(int) $item->iteminstance] = (int) $item->iteminstance;
            }
        }
        $quizids = array_values($quizids);

        $grades = $this->fetch_bulk_grades($itemids, $userids);
        $attempted = !empty($quizids) ? $this->fetch_bulk_attempts($quizids, $userids) : [];
        $penalties = !empty($quizids) ? $this->fetch_bulk_penalties($quizids, $userids) : [];
        $tokendurations = (!empty($quizids) && ($this->includetokenduration || $this->includetotaltokenduration))
            ? penalty_manager::get_token_lock_durations_by_user_quiz($quizids, $userids, (int) $this->course->id, $downloadtime)
            : [];

        $rows = [];
        foreach ($users as $userid => $user) {
            $userid = (int) $userid;
            $itemgrades = [];
            $itemviolations = [];
            $itemfrozen = [];
            $itemtokenduration = [];
            $itemtimestart = [];
            $itemtimefinish = [];
            $totalviolations = 0;
            $totaltokenduration = 0;

            foreach ($items as $itemid => $item) {
                $itemid = (int) $itemid;
                $quizid = (int) $item->iteminstance;

                $finalgrade = $grades[$userid][$itemid] ?? null;
                $haspenalty = ($quizid > 0) && isset($penalties[$userid][$quizid]);
                $attemptinfo = ($quizid > 0) ? ($attempted[$userid][$quizid] ?? null) : null;
                $hasattempt = ($attemptinfo !== null);
                $hasduration = ($quizid > 0) && isset($tokendurations[$userid][$quizid]);
                $participated = $haspenalty || $hasattempt || $hasduration || ($finalgrade !== null);

                $itemgrades[$itemid] = ($finalgrade !== null)
                    ? round((float) $finalgrade, $item->resolveddecimals)
                    : null;

                if ($participated) {
                    $vcount = $haspenalty ? (int) $penalties[$userid][$quizid]->violations : 0;
                    $fsecs = $haspenalty ? (int) $penalties[$userid][$quizid]->frozen : 0;
                    $dsecs = $hasduration ? max(0, (int) $tokendurations[$userid][$quizid]['seconds']) : 0;
                    $itemviolations[$itemid] = $vcount;
                    $itemfrozen[$itemid] = $fsecs;
                    $itemtokenduration[$itemid] = $dsecs;
                    $totalviolations += $vcount;
                    $totaltokenduration += $dsecs;
                } else {
                    $itemviolations[$itemid] = null;
                    $itemfrozen[$itemid] = null;
                    $itemtokenduration[$itemid] = null;
                }

                if ($attemptinfo !== null) {
                    $itemtimestart[$itemid] = ($attemptinfo->timestart > 0) ? (int) $attemptinfo->timestart : null;
                    if (!empty($attemptinfo->inprogress)) {
                        $itemtimefinish[$itemid] = 'inprogress';
                    } else if ($attemptinfo->timefinish > 0) {
                        $itemtimefinish[$itemid] = (int) $attemptinfo->timefinish;
                    } else {
                        $itemtimefinish[$itemid] = null;
                    }
                } else {
                    $itemtimestart[$itemid] = null;
                    $itemtimefinish[$itemid] = null;
                }
            }

            $rows[] = [
                'user'               => $user,
                'grades'             => $itemgrades,
                'violations'         => $itemviolations,
                'frozen'             => $itemfrozen,
                'tokenduration'      => $itemtokenduration,
                'timestart'          => $itemtimestart,
                'timefinish'         => $itemtimefinish,
                'totalviolations'    => $totalviolations,
                'totaltokenduration' => $totaltokenduration,
            ];
        }

        return [
            'columns'      => $columns,
            'items'        => $items,
            'users'        => $users,
            'rows'         => $rows,
            'downloadtime' => $downloadtime,
        ];
    }

    /**
     * Populate a MoodleExcelWorkbook with the 'Grades' worksheet and formatted cells.
     *
     * @param \MoodleExcelWorkbook $workbook target workbook.
     * @param array $data data returned by collect_data().
     * @return void
     */
    public function populate_workbook(\MoodleExcelWorkbook $workbook, array $data): void {
        $worksheet = $workbook->add_worksheet(self::WORKSHEET_NAME);
        $headerformat = $workbook->add_format(['bold' => 1]);

        $columns = $data['columns'];
        $rows = $data['rows'];
        $downloadtime = (int) $data['downloadtime'];

        // Row 0: bold column headers and readable column widths.
        foreach ($columns as $colindex => $coldef) {
            $worksheet->write_string(0, $colindex, $coldef['header'], $headerformat);
            if (!empty($coldef['width'])) {
                $worksheet->set_column($colindex, $colindex, $coldef['width']);
            }
        }

        // Freeze the header row when the worksheet wrapper supports it.
        if (method_exists($worksheet, 'freeze_panes')) {
            $worksheet->freeze_panes(1, 0);
        }

        // Data rows starting at row 1.
        $rowindex = 1;
        foreach ($rows as $rowdata) {
            $user = $rowdata['user'];
            foreach ($columns as $colindex => $coldef) {
                switch ($coldef['type']) {
                    case 'identity':
                        $field = $coldef['field'];
                        $rawvalue = isset($user->{$field}) ? (string) $user->{$field} : '';
                        $worksheet->write_string($rowindex, $colindex, self::sanitize_excel_text($rawvalue));
                        break;

                    case 'grade':
                        $itemid = $coldef['itemid'];
                        $gradeval = $rowdata['grades'][$itemid] ?? null;
                        if ($gradeval !== null) {
                            $worksheet->write_number($rowindex, $colindex, $gradeval);
                        }
                        break;

                    case 'violations':
                        $itemid = $coldef['itemid'];
                        $vcount = $rowdata['violations'][$itemid] ?? null;
                        if ($vcount !== null) {
                            $worksheet->write_number($rowindex, $colindex, (int) $vcount);
                        } else {
                            $worksheet->write_string($rowindex, $colindex, '-');
                        }
                        break;

                    case 'frozen':
                        $itemid = $coldef['itemid'];
                        $fsecs = $rowdata['frozen'][$itemid] ?? null;
                        if ($fsecs !== null) {
                            $worksheet->write_number($rowindex, $colindex, (int) $fsecs);
                        } else {
                            $worksheet->write_string($rowindex, $colindex, '-');
                        }
                        break;

                    case 'tokenduration':
                        $itemid = $coldef['itemid'];
                        $dsecs = $rowdata['tokenduration'][$itemid] ?? null;
                        if ($dsecs !== null) {
                            $worksheet->write_number($rowindex, $colindex, (int) $dsecs);
                        } else {
                            $worksheet->write_string($rowindex, $colindex, '-');
                        }
                        break;

                    case 'timestart':
                        $itemid = $coldef['itemid'];
                        $startts = $rowdata['timestart'][$itemid] ?? null;
                        if (is_int($startts) && $startts > 0) {
                            $worksheet->write_string($rowindex, $colindex, userdate($startts, '%Y-%m-%d %H:%M:%S', 99, false));
                        } else {
                            $worksheet->write_string($rowindex, $colindex, '-');
                        }
                        break;

                    case 'timefinish':
                        $itemid = $coldef['itemid'];
                        $finishval = $rowdata['timefinish'][$itemid] ?? null;
                        if ($finishval === 'inprogress') {
                            $worksheet->write_string(
                                $rowindex,
                                $colindex,
                                get_string('exportgrades_status_inprogress', 'local_examguard')
                            );
                        } else if (is_int($finishval) && $finishval > 0) {
                            $worksheet->write_string($rowindex, $colindex, userdate($finishval, '%Y-%m-%d %H:%M:%S', 99, false));
                        } else {
                            $worksheet->write_string($rowindex, $colindex, '-');
                        }
                        break;

                    case 'totalviolations':
                        $worksheet->write_number($rowindex, $colindex, (int) $rowdata['totalviolations']);
                        break;

                    case 'totaltokenduration':
                        $worksheet->write_number($rowindex, $colindex, (int) ($rowdata['totaltokenduration'] ?? 0));
                        break;

                    case 'lastdownloaded':
                        $worksheet->write_string($rowindex, $colindex, (string) $downloadtime);
                        break;
                }
            }
            $rowindex++;
        }
    }

    /**
     * Stream the generated Excel (.xlsx) workbook directly to the browser.
     *
     * @return void
     */
    public function download(): void {
        \core_php_time_limit::raise();
        \core\session\manager::write_close();

        $data = $this->collect_data();

        if (class_exists('\core_form\util')) {
            \core_form\util::form_download_complete();
        }

        $filename = $this->get_download_filename($data['downloadtime']);
        $workbook = new \MoodleExcelWorkbook('-');
        $workbook->send($filename);
        $this->populate_workbook($workbook, $data);
        $workbook->close();
    }

    /**
     * Write the generated Excel (.xlsx) workbook to a local file path (useful for CLI/testing).
     *
     * Uses the exact same MoodleExcelWorkbook + populate_workbook() pipeline as download(),
     * without emitting HTTP response headers.
     *
     * @param string $filepath destination file path.
     * @param int|null $downloadtime optional UNIX timestamp.
     * @return array data returned by collect_data().
     */
    public function save_to_file(string $filepath, ?int $downloadtime = null): array {
        $data = $this->collect_data($downloadtime);

        $workbook = new class('-') extends \MoodleExcelWorkbook {
            /**
             * Save the internal PhpSpreadsheet workbook directly to disk.
             *
             * @param string $path target file path.
             * @return void
             */
            public function save_to_path(string $path): void {
                foreach ($this->objspreadsheet->getAllSheets() as $sheet) {
                    $sheet->setSelectedCells('A1');
                }
                $this->objspreadsheet->setActiveSheetIndex(0);
                $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($this->objspreadsheet, $this->type);
                $writer->save($path);
            }
        };

        $this->populate_workbook($workbook, $data);
        $workbook->save_to_path($filepath);

        return $data;
    }

    /**
     * Build column descriptor for a quiz grade column.
     *
     * @param \stdClass $item quiz grade item.
     * @return array
     */
    protected function make_grade_column(\stdClass $item): array {
        $header = get_string('exportgrades_col_quizgrade', 'local_examguard', $item->displayname);
        return [
            'type'     => 'grade',
            'itemid'   => (int) $item->id,
            'quizid'   => (int) $item->iteminstance,
            'decimals' => (int) ($item->resolveddecimals ?? 2),
            'header'   => $header,
            'width'    => max(18, min(32, \core_text::strlen($header) + 3)),
        ];
    }

    /**
     * Build column descriptor for a per-quiz violation count column.
     *
     * @param \stdClass $item quiz grade item.
     * @return array
     */
    protected function make_violations_column(\stdClass $item): array {
        $header = get_string('exportgrades_col_violations', 'local_examguard', $item->displayname);
        return [
            'type'   => 'violations',
            'itemid' => (int) $item->id,
            'quizid' => (int) $item->iteminstance,
            'header' => $header,
            'width'  => max(18, min(32, \core_text::strlen($header) + 3)),
        ];
    }

    /**
     * Build column descriptor for a per-quiz frozen seconds column.
     *
     * @param \stdClass $item quiz grade item.
     * @return array
     */
    protected function make_frozen_column(\stdClass $item): array {
        $header = get_string('exportgrades_col_frozen', 'local_examguard', $item->displayname);
        return [
            'type'   => 'frozen',
            'itemid' => (int) $item->id,
            'quizid' => (int) $item->iteminstance,
            'header' => $header,
            'width'  => max(20, min(34, \core_text::strlen($header) + 3)),
        ];
    }

    /**
     * Build column descriptor for a per-quiz leave / token-lock duration column (seconds).
     *
     * @param \stdClass $item quiz grade item.
     * @return array
     */
    protected function make_tokenduration_column(\stdClass $item): array {
        $header = get_string('exportgrades_col_tokenduration', 'local_examguard', $item->displayname);
        return [
            'type'   => 'tokenduration',
            'itemid' => (int) $item->id,
            'quizid' => (int) $item->iteminstance,
            'header' => $header,
            'width'  => max(22, min(36, \core_text::strlen($header) + 3)),
        ];
    }

    /**
     * Build column descriptor for a per-quiz exam Start time column.
     *
     * @param \stdClass $item quiz grade item.
     * @return array
     */
    protected function make_timestart_column(\stdClass $item): array {
        $header = get_string('exportgrades_col_timestart', 'local_examguard', $item->displayname);
        return [
            'type'   => 'timestart',
            'itemid' => (int) $item->id,
            'quizid' => (int) $item->iteminstance,
            'header' => $header,
            'width'  => max(20, min(34, \core_text::strlen($header) + 3)),
        ];
    }

    /**
     * Build column descriptor for a per-quiz exam Finish time column.
     *
     * @param \stdClass $item quiz grade item.
     * @return array
     */
    protected function make_timefinish_column(\stdClass $item): array {
        $header = get_string('exportgrades_col_timefinish', 'local_examguard', $item->displayname);
        return [
            'type'   => 'timefinish',
            'itemid' => (int) $item->id,
            'quizid' => (int) $item->iteminstance,
            'header' => $header,
            'width'  => max(20, min(34, \core_text::strlen($header) + 3)),
        ];
    }

    /**
     * Build empty row structures when no quiz items are selected.
     *
     * @param \stdClass[] $users user records.
     * @return array[]
     */
    protected function build_empty_item_rows(array $users): array {
        $rows = [];
        foreach ($users as $user) {
            $rows[] = [
                'user'               => $user,
                'grades'             => [],
                'violations'         => [],
                'frozen'             => [],
                'tokenduration'      => [],
                'timestart'          => [],
                'timefinish'         => [],
                'totalviolations'    => 0,
                'totaltokenduration' => 0,
            ];
        }
        return $rows;
    }

    /**
     * Fetch graded course participants following Moodle core gradebookroles conventions.
     *
     * Excludes teachers, managers and site admins who do not hold a configured gradebook
     * role (typically Student) in the course or its parent contexts, and applies optional
     * Moodle group and partial lastname (class) filters.
     *
     * @return \stdClass[] user records keyed by user.id, ordered by lastname ASC, firstname ASC.
     */
    protected function fetch_graded_users(): array {
        global $CFG, $DB;

        // Enforce separate-groups restriction when applicable.
        $groupfilter = $this->groupid;
        if ($this->allowedgroupids !== null) {
            if (empty($this->allowedgroupids)) {
                return [];
            }
            if ($groupfilter > 0) {
                if (!in_array($groupfilter, $this->allowedgroupids, true)) {
                    return [];
                }
            } else {
                $groupfilter = $this->allowedgroupids;
            }
        }

        $gradebookroles = !empty($CFG->gradebookroles)
            ? array_values(array_filter(array_map('intval', explode(',', (string) $CFG->gradebookroles))))
            : [];

        if (!empty($gradebookroles)) {
            list($enrolledsql, $enrolledparams) = get_enrolled_sql(
                $this->context,
                '',
                $groupfilter,
                $this->onlyactive
            );
            list($relatedctxsql, $relatedctxparams) = $DB->get_in_or_equal(
                $this->context->get_parent_context_ids(true),
                SQL_PARAMS_NAMED,
                'egctx'
            );
            list($rolessql, $roleparams) = $DB->get_in_or_equal(
                $gradebookroles,
                SQL_PARAMS_NAMED,
                'eggrbr'
            );
            $rolejoin = "JOIN (
                            SELECT DISTINCT ra.userid
                              FROM {role_assignments} ra
                             WHERE ra.roleid $rolessql
                               AND ra.contextid $relatedctxsql
                         ) egra ON egra.userid = u.id";
            $params = array_merge($enrolledparams, $relatedctxparams, $roleparams);
        } else {
            // Fallback when gradebookroles is empty: enrolled users allowed to attempt quizzes.
            list($enrolledsql, $params) = get_enrolled_sql(
                $this->context,
                'mod/quiz:attempt',
                $groupfilter,
                $this->onlyactive
            );
            $rolejoin = '';
        }

        $where = 'u.deleted = 0';
        if ($this->classfilter !== '') {
            $where .= ' AND ' . $DB->sql_like('u.lastname', ':egclassfilter', false, false);
            $params['egclassfilter'] = '%' . $DB->sql_like_escape($this->classfilter) . '%';
        }

        $sql = "SELECT u.id, u.firstname, u.lastname, u.idnumber, u.institution, u.department, u.email
                  FROM {user} u
                  JOIN ($enrolledsql) egu ON egu.id = u.id
                       $rolejoin
                 WHERE $where
              ORDER BY u.lastname ASC, u.firstname ASC, u.id ASC";

        return $DB->get_records_sql($sql, $params);
    }

    /**
     * Bulk-fetch finalgrade values from {grade_grades} for all selected items and users.
     *
     * @param int[] $itemids selected grade_items.id list.
     * @param int[] $userids target user.id list.
     * @return array<int, array<int, float|null>> map of [userid][itemid] => finalgrade.
     */
    protected function fetch_bulk_grades(array $itemids, array $userids): array {
        global $DB;

        $grades = [];
        list($iteminsql, $itemparams) = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED, 'egitem');

        foreach (array_chunk($userids, self::USER_CHUNK_SIZE) as $userchunk) {
            list($userinsql, $userparams) = $DB->get_in_or_equal($userchunk, SQL_PARAMS_NAMED, 'eguser');
            $sql = "SELECT id, itemid, userid, finalgrade
                      FROM {grade_grades}
                     WHERE itemid $iteminsql
                       AND userid $userinsql";
            $rs = $DB->get_recordset_sql($sql, array_merge($itemparams, $userparams));
            try {
                foreach ($rs as $rec) {
                    $grades[(int) $rec->userid][(int) $rec->itemid] = ($rec->finalgrade !== null)
                        ? (float) $rec->finalgrade
                        : null;
                }
            } finally {
                $rs->close();
            }
        }

        return $grades;
    }

    /**
     * Bulk-fetch real (non-preview) quiz participation and start/finish timestamps from {quiz_attempts}.
     *
     * Compensates for ExamGuard timer-freeze shifts (subtracting frozenseconds from timestart)
     * so Start reflects each student's true original exam entry time, and tracks whether an
     * attempt is currently still in progress.
     *
     * @param int[] $quizids selected quiz.id list.
     * @param int[] $userids target user.id list.
     * @return array<int, array<int, \stdClass>> map of [userid][quizid] => {timestart, timefinish, inprogress}.
     */
    protected function fetch_bulk_attempts(array $quizids, array $userids): array {
        global $DB;

        $attempted = [];
        list($quizinsql, $quizparams) = $DB->get_in_or_equal($quizids, SQL_PARAMS_NAMED, 'egqaquiz');

        foreach (array_chunk($userids, self::USER_CHUNK_SIZE) as $userchunk) {
            list($userinsql, $userparams) = $DB->get_in_or_equal($userchunk, SQL_PARAMS_NAMED, 'egqauser');
            $params = array_merge(['egqainprog' => 'inprogress'], $quizparams, $userparams);
            $sql = "SELECT qa.userid, qa.quiz,
                           MIN(CASE WHEN qa.timestart > 0
                                    THEN qa.timestart - COALESCE(p.frozenseconds, 0)
                                    ELSE NULL END) AS firststart,
                           MAX(CASE WHEN qa.timefinish > 0
                                    THEN qa.timefinish
                                    ELSE 0 END) AS lastfinish,
                           MAX(CASE WHEN qa.state = :egqainprog
                                    THEN 1
                                    ELSE 0 END) AS hasinprogress
                      FROM {quiz_attempts} qa
                 LEFT JOIN {local_examguard_penalty} p
                        ON p.attemptid = qa.id AND p.userid = qa.userid
                     WHERE qa.preview = 0
                       AND qa.quiz $quizinsql
                       AND qa.userid $userinsql
                  GROUP BY qa.userid, qa.quiz";
            $rs = $DB->get_recordset_sql($sql, $params);
            try {
                foreach ($rs as $rec) {
                    $start = ($rec->firststart !== null) ? max(0, (int) $rec->firststart) : 0;
                    $finish = max(0, (int) $rec->lastfinish);
                    $attempted[(int) $rec->userid][(int) $rec->quiz] = (object) [
                        'timestart'  => $start,
                        'timefinish' => $finish,
                        'inprogress' => ((int) $rec->hasinprogress === 1),
                    ];
                }
            } finally {
                $rs->close();
            }
        }

        return $attempted;
    }

    /**
     * Bulk-aggregate violation counts and frozen seconds from {local_examguard_penalty}.
     *
     * @param int[] $quizids selected quiz.id list.
     * @param int[] $userids target user.id list.
     * @return array<int, array<int, \stdClass>> map of [userid][quizid] => {violations, frozen}.
     */
    protected function fetch_bulk_penalties(array $quizids, array $userids): array {
        global $DB;

        $penalties = [];
        list($quizinsql, $quizparams) = $DB->get_in_or_equal($quizids, SQL_PARAMS_NAMED, 'egpenquiz');

        foreach (array_chunk($userids, self::USER_CHUNK_SIZE) as $userchunk) {
            list($userinsql, $userparams) = $DB->get_in_or_equal($userchunk, SQL_PARAMS_NAMED, 'egpenuser');
            $params = array_merge(['courseid' => (int) $this->course->id], $quizparams, $userparams);
            $sql = "SELECT userid, quizid,
                           COALESCE(SUM(violationcount), 0) AS totalviolations,
                           COALESCE(SUM(frozenseconds), 0) AS totalfrozen
                      FROM {local_examguard_penalty}
                     WHERE courseid = :courseid
                       AND quizid $quizinsql
                       AND userid $userinsql
                  GROUP BY userid, quizid";
            $rs = $DB->get_recordset_sql($sql, $params);
            try {
                foreach ($rs as $rec) {
                    $penalties[(int) $rec->userid][(int) $rec->quizid] = (object) [
                        'violations' => (int) $rec->totalviolations,
                        'frozen'     => (int) $rec->totalfrozen,
                    ];
                }
            } finally {
                $rs->close();
            }
        }

        return $penalties;
    }
}
