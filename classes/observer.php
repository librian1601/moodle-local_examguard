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
    }
}
