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
 * Backup support for local_examguard per-quiz configuration.
 *
 * Ensures quiz duplication, course backup, and course import carry over
 * local_examguard_quiz settings without copying student violation logs or
 * penalty state.
 *
 * @package    local_examguard
 * @copyright  2026 Librian Yudhista Pambudi (https://librian.my.id)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Defines backup structure for local_examguard attached to quiz modules.
 */
class backup_local_examguard_plugin extends backup_local_plugin {

    /**
     * Define the plugin structure attached to each backed-up course module.
     *
     * Only attaches ExamGuard configuration when the module is a quiz.
     *
     * @return backup_plugin_element|null
     */
    protected function define_module_plugin_structure() {
        if (!$this->task || !method_exists($this->task, 'get_modulename')
                || $this->task->get_modulename() !== 'quiz') {
            return null;
        }

        $plugin = $this->get_plugin_element();
        $pluginwrapper = new backup_nested_element($this->get_recommended_name());
        $plugin->add_child($pluginwrapper);

        $examguardquiz = new backup_nested_element('examguard_quiz', ['id'], [
            'enabled',
            'penaltyseconds',
            'maxpenaltyseconds',
            'freezetimermax',
            'watermark',
            'lang',
            'tokenenabled',
            'tokeninterval',
            'lateentryenabled',
            'lateentryminutes',
        ]);
        $pluginwrapper->add_child($examguardquiz);

        $examguardquiz->set_source_table('local_examguard_quiz', ['quizid' => backup::VAR_ACTIVITYID]);

        return $plugin;
    }
}
