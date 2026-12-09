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
 * Privacy provider for local_examguard.
 *
 * @package    local_examguard
 * @copyright  2026 Librian Yudhista Pambudi (https://librian.my.id)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_examguard\privacy;

defined('MOODLE_INTERNAL') || die();

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\core_userlist_provider;
use core_privacy\local\request\plugin\provider as plugin_provider;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Stores violation logs and penalty state which include the student IP address
 * and browser user agent, so full export and deletion support is provided.
 */
class provider implements \core_privacy\local\metadata\provider, core_userlist_provider, plugin_provider {

    /**
     * Describe the personal data stored by this plugin.
     *
     * @param collection $collection collection to add metadata to.
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_examguard_logs', [
            'userid' => 'privacy:metadata:local_examguard_logs:userid',
            'eventtype' => 'privacy:metadata:local_examguard_logs:eventtype',
            'violationcount' => 'privacy:metadata:local_examguard_logs:violationcount',
            'penaltyuntil' => 'privacy:metadata:local_examguard_logs:penaltyuntil',
            'ipaddress' => 'privacy:metadata:local_examguard_logs:ipaddress',
            'useragent' => 'privacy:metadata:local_examguard_logs:useragent',
            'extra' => 'privacy:metadata:local_examguard_logs:extra',
            'timecreated' => 'privacy:metadata:local_examguard_logs:timecreated',
        ], 'privacy:metadata:local_examguard_logs');

        $collection->add_database_table('local_examguard_penalty', [
            'userid' => 'privacy:metadata:local_examguard_penalty:userid',
            'violationcount' => 'privacy:metadata:local_examguard_penalty:violationcount',
            'penaltyuntil' => 'privacy:metadata:local_examguard_penalty:penaltyuntil',
            'frozenseconds' => 'privacy:metadata:local_examguard_penalty:frozenseconds',
            'firstpenalty' => 'privacy:metadata:local_examguard_penalty:firstpenalty',
            'lastpenalty' => 'privacy:metadata:local_examguard_penalty:lastpenalty',
            'tokenlocked' => 'privacy:metadata:local_examguard_penalty:tokenlocked',
            'tokenlocktime' => 'privacy:metadata:local_examguard_penalty:tokenlocktime',
        ], 'privacy:metadata:local_examguard_penalty');

        $collection->add_database_table('local_examguard_lateentry', [
            'userid' => 'privacy:metadata:local_examguard_lateentry:userid',
            'status' => 'privacy:metadata:local_examguard_lateentry:status',
            'lateseconds' => 'privacy:metadata:local_examguard_lateentry:lateseconds',
            'approvedby' => 'privacy:metadata:local_examguard_lateentry:approvedby',
            'timeapproved' => 'privacy:metadata:local_examguard_lateentry:timeapproved',
            'timecreated' => 'privacy:metadata:local_examguard_lateentry:timecreated',
        ], 'privacy:metadata:local_examguard_lateentry');

        return $collection;
    }

    /**
     * Return the course contexts where the user has ExamGuard data.
     *
     * @param int $userid user id.
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();

        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {local_examguard_logs} l ON l.courseid = ctx.instanceid
                 WHERE ctx.contextlevel = :contextlevel AND l.userid = :userid";
        $contextlist->add_from_sql($sql, ['contextlevel' => CONTEXT_COURSE, 'userid' => $userid]);

        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {local_examguard_penalty} p ON p.courseid = ctx.instanceid
                 WHERE ctx.contextlevel = :contextlevel AND p.userid = :userid";
        $contextlist->add_from_sql($sql, ['contextlevel' => CONTEXT_COURSE, 'userid' => $userid]);

        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {local_examguard_lateentry} le ON le.courseid = ctx.instanceid
                 WHERE ctx.contextlevel = :contextlevel AND le.userid = :userid";
        $contextlist->add_from_sql($sql, ['contextlevel' => CONTEXT_COURSE, 'userid' => $userid]);

        return $contextlist;
    }

    /**
     * Return the users with ExamGuard data in a course context.
     *
     * @param userlist $userlist user list to add users to.
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if (!$context instanceof \context_course) {
            return;
        }

        $params = ['courseid' => $context->instanceid];
        $userlist->add_from_sql('userid',
            "SELECT userid FROM {local_examguard_logs} WHERE courseid = :courseid", $params);
        $userlist->add_from_sql('userid',
            "SELECT userid FROM {local_examguard_penalty} WHERE courseid = :courseid", $params);
        $userlist->add_from_sql('userid',
            "SELECT userid FROM {local_examguard_lateentry} WHERE courseid = :courseid", $params);
    }

    /**
     * Export the ExamGuard data for the approved course contexts.
     *
     * @param approved_contextlist $contextlist approved contexts.
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;

        $userid = (int) $contextlist->get_user()->id;

        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_course) {
                continue;
            }

            $params = ['courseid' => $context->instanceid, 'userid' => $userid];

            $logs = $DB->get_records_sql("SELECT l.*, q.name AS quizname
                                           FROM {local_examguard_logs} l
                                      LEFT JOIN {quiz} q ON q.id = l.quizid
                                          WHERE l.courseid = :courseid AND l.userid = :userid
                                       ORDER BY l.timecreated ASC", $params);
            if ($logs) {
                $data = [];
                foreach ($logs as $log) {
                    $data[] = (object) [
                        'eventtype' => $log->eventtype,
                        'quiz' => $log->quizname,
                        'violationcount' => (int) $log->violationcount,
                        'ipaddress' => $log->ipaddress,
                        'useragent' => $log->useragent,
                        'extra' => $log->extra,
                        'penaltyuntil' => $log->penaltyuntil ? transform::datetime($log->penaltyuntil) : '',
                        'timecreated' => transform::datetime($log->timecreated),
                    ];
                }
                writer::with_context($context)->export_data(
                    [get_string('privacy:path:logs', 'local_examguard')],
                    (object) ['logs' => $data]
                );
            }

            $states = $DB->get_records_sql("SELECT p.*, q.name AS quizname
                                              FROM {local_examguard_penalty} p
                                         LEFT JOIN {quiz} q ON q.id = p.quizid
                                             WHERE p.courseid = :courseid AND p.userid = :userid", $params);
            if ($states) {
                $data = [];
                foreach ($states as $state) {
                    $data[] = (object) [
                        'quiz' => $state->quizname,
                        'violationcount' => (int) $state->violationcount,
                        'penaltyuntil' => $state->penaltyuntil ? transform::datetime($state->penaltyuntil) : '',
                        'frozenseconds' => (int) $state->frozenseconds,
                        'firstpenalty' => $state->firstpenalty ? transform::datetime($state->firstpenalty) : '',
                        'lastpenalty' => $state->lastpenalty ? transform::datetime($state->lastpenalty) : '',
                        'tokenlocked' => transform::yesno(!empty($state->tokenlocked)),
                        'tokenlocktime' => !empty($state->tokenlocktime) ? transform::datetime($state->tokenlocktime) : '',
                    ];
                }
                writer::with_context($context)->export_data(
                    [get_string('privacy:path:penalty', 'local_examguard')],
                    (object) ['states' => $data]
                );
            }

            $lateentries = $DB->get_records_sql("SELECT le.*, q.name AS quizname
                                                   FROM {local_examguard_lateentry} le
                                              LEFT JOIN {quiz} q ON q.id = le.quizid
                                                  WHERE le.courseid = :courseid AND le.userid = :userid
                                               ORDER BY le.timecreated ASC", $params);
            if ($lateentries) {
                $data = [];
                foreach ($lateentries as $entry) {
                    $data[] = (object) [
                        'quiz' => $entry->quizname,
                        'status' => ((int) $entry->status === 1) ? 'approved' : 'blocked',
                        'lateseconds' => (int) $entry->lateseconds,
                        'approvedby' => (int) $entry->approvedby,
                        'timeapproved' => !empty($entry->timeapproved) ? transform::datetime($entry->timeapproved) : '',
                        'timecreated' => transform::datetime($entry->timecreated),
                    ];
                }
                writer::with_context($context)->export_data(
                    [get_string('privacy:path:lateentry', 'local_examguard')],
                    (object) ['lateentries' => $data]
                );
            }
        }
    }

    /**
     * Delete all ExamGuard data for a whole course context.
     *
     * @param \context $context context to delete data for.
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;

        if (!$context instanceof \context_course) {
            return;
        }

        $attemptids = array_unique(array_merge(
            $DB->get_fieldset_select('local_examguard_penalty', 'attemptid', 'courseid = ?', [$context->instanceid]),
            $DB->get_fieldset_select('local_examguard_logs', 'attemptid', 'courseid = ?', [$context->instanceid])
        ));

        $DB->delete_records('local_examguard_logs', ['courseid' => $context->instanceid]);
        $DB->delete_records('local_examguard_penalty', ['courseid' => $context->instanceid]);
        $DB->delete_records('local_examguard_lateentry', ['courseid' => $context->instanceid]);

        // Batch-remove any legacy penalty preferences for attempts in this course context.
        $prefnames = [];
        foreach ($attemptids as $attemptid) {
            if ((int) $attemptid > 0) {
                $prefnames[] = 'local_examguard_penalty_' . (int) $attemptid;
            }
        }
        foreach (array_chunk($prefnames, 500) as $chunk) {
            list($insql, $inparams) = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
            $DB->delete_records_select('user_preferences', "name $insql", $inparams);
        }
    }

    /**
     * Delete ExamGuard data for one user in the approved contexts.
     *
     * @param approved_contextlist $contextlist approved contexts.
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;

        $userid = (int) $contextlist->get_user()->id;
        $prefnames = [];

        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_course) {
                continue;
            }

            $attemptids = array_unique(array_merge(
                $DB->get_fieldset_select('local_examguard_penalty', 'attemptid',
                    'courseid = ? AND userid = ?', [$context->instanceid, $userid]),
                $DB->get_fieldset_select('local_examguard_logs', 'attemptid',
                    'courseid = ? AND userid = ?', [$context->instanceid, $userid])
            ));

            $DB->delete_records('local_examguard_logs', [
                'courseid' => $context->instanceid,
                'userid' => $userid,
            ]);
            $DB->delete_records('local_examguard_penalty', [
                'courseid' => $context->instanceid,
                'userid' => $userid,
            ]);
            $DB->delete_records('local_examguard_lateentry', [
                'courseid' => $context->instanceid,
                'userid' => $userid,
            ]);

            foreach ($attemptids as $attemptid) {
                if ((int) $attemptid > 0) {
                    $prefnames['local_examguard_penalty_' . (int) $attemptid] = true;
                }
            }
        }

        // Remove legacy penalty preferences strictly for the attempts belonging to the approved contexts.
        foreach (array_chunk(array_keys($prefnames), 500) as $chunk) {
            list($insql, $inparams) = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
            $inparams['userid'] = $userid;
            $DB->delete_records_select('user_preferences', "userid = :userid AND name $insql", $inparams);
        }
    }

    /**
     * Delete ExamGuard data for a list of users in one course context.
     *
     * @param approved_userlist $userlist approved users.
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;

        $context = $userlist->get_context();
        if (!$context instanceof \context_course) {
            return;
        }

        $userids = $userlist->get_userids();
        if (empty($userids)) {
            return;
        }

        list($insql, $inparams) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params = $inparams + ['courseid' => $context->instanceid];

        $attemptids = array_unique(array_merge(
            $DB->get_fieldset_select('local_examguard_penalty', 'attemptid',
                "courseid = :courseid AND userid $insql", $params),
            $DB->get_fieldset_select('local_examguard_logs', 'attemptid',
                "courseid = :courseid AND userid $insql", $params)
        ));

        $DB->delete_records_select('local_examguard_logs',
            "courseid = :courseid AND userid $insql", $params);
        $DB->delete_records_select('local_examguard_penalty',
            "courseid = :courseid AND userid $insql", $params);
        $DB->delete_records_select('local_examguard_lateentry',
            "courseid = :courseid AND userid $insql", $params);

        $prefnames = [];
        foreach ($attemptids as $attemptid) {
            if ((int) $attemptid > 0) {
                $prefnames[] = 'local_examguard_penalty_' . (int) $attemptid;
            }
        }
        foreach (array_chunk($prefnames, 500) as $namechunk) {
            list($nameinsql, $nameparams) = $DB->get_in_or_equal($namechunk, SQL_PARAMS_NAMED, 'pref');
            list($userinsql, $userparams) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'uid');
            $DB->delete_records_select(
                'user_preferences',
                "name $nameinsql AND userid $userinsql",
                $nameparams + $userparams
            );
        }
    }
}
