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
 * Upgrade steps for local_examguard.
 *
 * @package    local_examguard
 * @copyright  2026 Librian Yudhista Pambudi (https://librian.my.id)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Run upgrade steps for local_examguard.
 *
 * @param int $oldversion the version we are upgrading from.
 * @return bool true on success.
 */
function xmldb_local_examguard_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026111501) {
        // Create table local_examguard_quiz for per-quiz ExamGuard settings.
        $table = new xmldb_table('local_examguard_quiz');

        $table->add_field('id',             XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('quizid',         XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('enabled',        XMLDB_TYPE_INTEGER, '1',  null, XMLDB_NOTNULL, null, '0');
        $table->add_field('penaltyseconds', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '120');
        $table->add_field('freezetimermax', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '600');
        $table->add_field('timecreated',    XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified',   XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('quizid',  XMLDB_KEY_UNIQUE,  ['quizid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026111501, 'local', 'examguard');
    }

    if ($oldversion < 2026111504) {
        $table = new xmldb_table('local_examguard_quiz');
        $field = new xmldb_field('watermark', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1', 'freezetimermax');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026111504, 'local', 'examguard');
    }

    if ($oldversion < 2026111505) {
        $table = new xmldb_table('local_examguard_quiz');
        $field = new xmldb_field('lang', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'id', 'watermark');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026111505, 'local', 'examguard');
    }

    if ($oldversion < 2026112600) {
        $table = new xmldb_table('local_examguard_quiz');
        $field = new xmldb_field('maxpenaltyseconds', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '600', 'penaltyseconds');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026112600, 'local', 'examguard');
    }

    if ($oldversion < 2026120200) {
        // Add composite and lookup indexes on local_examguard_logs for hot queries.
        $logstable = new xmldb_table('local_examguard_logs');

        $idxquiztime = new xmldb_index('quizid_timecreated', XMLDB_INDEX_NOTUNIQUE, ['quizid', 'timecreated']);
        if (!$dbman->index_exists($logstable, $idxquiztime)) {
            $dbman->add_index($logstable, $idxquiztime);
        }

        $idxcoursetime = new xmldb_index('courseid_timecreated', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'timecreated']);
        if (!$dbman->index_exists($logstable, $idxcoursetime)) {
            $dbman->add_index($logstable, $idxcoursetime);
        }

        // Add composite and maintenance indexes on local_examguard_penalty for active locks and cleanup.
        $penaltytable = new xmldb_table('local_examguard_penalty');

        $idxquizpenalty = new xmldb_index('quizid_penaltyuntil', XMLDB_INDEX_NOTUNIQUE, ['quizid', 'penaltyuntil']);
        if (!$dbman->index_exists($penaltytable, $idxquizpenalty)) {
            $dbman->add_index($penaltytable, $idxquizpenalty);
        }

        $idxcoursepenalty = new xmldb_index('courseid_penaltyuntil', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'penaltyuntil']);
        if (!$dbman->index_exists($penaltytable, $idxcoursepenalty)) {
            $dbman->add_index($penaltytable, $idxcoursepenalty);
        }

        $idxtimemodified = new xmldb_index('timemodified', XMLDB_INDEX_NOTUNIQUE, ['timemodified']);
        if (!$dbman->index_exists($penaltytable, $idxtimemodified)) {
            $dbman->add_index($penaltytable, $idxtimemodified);
        }

        upgrade_plugin_savepoint(true, 2026120200, 'local', 'examguard');
    }

    if ($oldversion < 2026120400) {
        // Add rotating Re-entry Token settings to local_examguard_quiz.
        $quiztable = new xmldb_table('local_examguard_quiz');

        $fieldtokenenabled = new xmldb_field('tokenenabled', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1', 'lang');
        if (!$dbman->field_exists($quiztable, $fieldtokenenabled)) {
            $dbman->add_field($quiztable, $fieldtokenenabled);
        }

        $fieldtokeninterval = new xmldb_field('tokeninterval', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '300', 'tokenenabled');
        if (!$dbman->field_exists($quiztable, $fieldtokeninterval)) {
            $dbman->add_field($quiztable, $fieldtokeninterval);
        }

        $fieldtokensecret = new xmldb_field('tokensecret', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'tokeninterval');
        if (!$dbman->field_exists($quiztable, $fieldtokensecret)) {
            $dbman->add_field($quiztable, $fieldtokensecret);
        }

        // Add token lock state columns and indexes to local_examguard_penalty.
        $penaltytable = new xmldb_table('local_examguard_penalty');

        $fieldtokenlocked = new xmldb_field('tokenlocked', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'lastpenalty');
        if (!$dbman->field_exists($penaltytable, $fieldtokenlocked)) {
            $dbman->add_field($penaltytable, $fieldtokenlocked);
        }

        $fieldtokenlocktime = new xmldb_field('tokenlocktime', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'tokenlocked');
        if (!$dbman->field_exists($penaltytable, $fieldtokenlocktime)) {
            $dbman->add_field($penaltytable, $fieldtokenlocktime);
        }

        $idxquiztokenlocked = new xmldb_index('quizid_tokenlocked', XMLDB_INDEX_NOTUNIQUE, ['quizid', 'tokenlocked']);
        if (!$dbman->index_exists($penaltytable, $idxquiztokenlocked)) {
            $dbman->add_index($penaltytable, $idxquiztokenlocked);
        }

        $idxcoursetokenlocked = new xmldb_index('courseid_tokenlocked', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'tokenlocked']);
        if (!$dbman->index_exists($penaltytable, $idxcoursetokenlocked)) {
            $dbman->add_index($penaltytable, $idxcoursetokenlocked);
        }

        upgrade_plugin_savepoint(true, 2026120400, 'local', 'examguard');
    }

    if ($oldversion < 2026121000) {
        // Add per-quiz Late Entry Guard settings to local_examguard_quiz.
        $quiztable = new xmldb_table('local_examguard_quiz');

        $fieldlateenabled = new xmldb_field('lateentryenabled', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'tokensecret');
        if (!$dbman->field_exists($quiztable, $fieldlateenabled)) {
            $dbman->add_field($quiztable, $fieldlateenabled);
        }

        $fieldlateminutes = new xmldb_field('lateentryminutes', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '10', 'lateentryenabled');
        if (!$dbman->field_exists($quiztable, $fieldlateminutes)) {
            $dbman->add_field($quiztable, $fieldlateminutes);
        }

        // Create local_examguard_lateentry table for blocked late entrants & proctor approvals.
        $latetable = new xmldb_table('local_examguard_lateentry');
        $latetable->add_field('id',           XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $latetable->add_field('userid',       XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $latetable->add_field('courseid',     XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $latetable->add_field('cmid',         XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $latetable->add_field('quizid',       XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $latetable->add_field('attemptid',    XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $latetable->add_field('status',       XMLDB_TYPE_INTEGER, '1',  null, XMLDB_NOTNULL, null, '0');
        $latetable->add_field('lateseconds',  XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $latetable->add_field('approvedby',   XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $latetable->add_field('timeapproved', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $latetable->add_field('timecreated',  XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $latetable->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

        $latetable->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $latetable->add_index('quizid_userid', XMLDB_INDEX_UNIQUE, ['quizid', 'userid']);
        $latetable->add_index('quizid_status', XMLDB_INDEX_NOTUNIQUE, ['quizid', 'status']);
        $latetable->add_index('courseid_status', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'status']);
        $latetable->add_index('userid', XMLDB_INDEX_NOTUNIQUE, ['userid']);

        if (!$dbman->table_exists($latetable)) {
            $dbman->create_table($latetable);
        }

        upgrade_plugin_savepoint(true, 2026121000, 'local', 'examguard');
    }

    return true;
}
