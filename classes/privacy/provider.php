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

namespace local_ruangbelajar\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider: issued certificates (one record per learner and course).
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
        \core_privacy\local\metadata\provider,
        \core_privacy\local\request\core_userlist_provider,
        \core_privacy\local\request\plugin\provider,
        \core_privacy\local\request\user_preference_provider {

    /**
     * Stored data.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_ruangbelajar_cert', [
            'userid' => 'privacy:metadata:cert:userid',
            'courseid' => 'privacy:metadata:cert:courseid',
            'code' => 'privacy:metadata:cert:code',
            'branch' => 'privacy:metadata:cert:branch',
            'grade' => 'privacy:metadata:cert:grade',
            'timeissued' => 'privacy:metadata:cert:timeissued',
            'recipient' => 'privacy:metadata:cert:recipient',
        ], 'privacy:metadata:cert');
        $collection->add_database_table(\local_ruangbelajar\local\board::TABLE, [
            'userid' => 'privacy:metadata:access:userid',
            'role' => 'privacy:metadata:access:role',
            'outlets' => 'privacy:metadata:access:outlets',
            'grantedby' => 'privacy:metadata:access:grantedby',
            'timemodified' => 'privacy:metadata:access:timemodified',
        ], 'privacy:metadata:access');
        $collection->add_database_table(\local_ruangbelajar\local\exam::LOG, [
            'userid' => 'privacy:metadata:examlog:userid',
            'event' => 'privacy:metadata:examlog:event',
            'detail' => 'privacy:metadata:examlog:detail',
            'timecreated' => 'privacy:metadata:examlog:timecreated',
        ], 'privacy:metadata:examlog');
        $collection->add_database_table(\local_ruangbelajar\local\shield::LOG, [
            'userid' => 'privacy:metadata:shieldlog:userid',
            'cmid' => 'privacy:metadata:shieldlog:cmid',
            'event' => 'privacy:metadata:shieldlog:event',
            'timecreated' => 'privacy:metadata:shieldlog:timecreated',
        ], 'privacy:metadata:shieldlog');
        $collection->add_user_preference(\local_ruangbelajar\local\accounts::PREF_SIGNUP,
            'privacy:metadata:preference:signup');
        $collection->add_user_preference(\local_ruangbelajar\local\accounts::PREF_PLEDGE,
            'privacy:metadata:preference:pakta');
        return $collection;
    }

    /**
     * Export the sign-up and pledge times.
     *
     * @param int $userid
     */
    public static function export_user_preferences(int $userid) {
        foreach ([\local_ruangbelajar\local\accounts::PREF_SIGNUP => 'signup',
                \local_ruangbelajar\local\accounts::PREF_PLEDGE => 'pakta'] as $name => $key) {
            $value = get_user_preferences($name, null, $userid);
            if ($value !== null) {
                writer::export_user_preference('local_ruangbelajar', $name, transform::datetime((int) $value),
                    get_string('privacy:pref:' . $key, 'local_ruangbelajar', transform::datetime((int) $value)));
            }
        }
    }

    /**
     * Course contexts with a certificate of the user.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $list = new contextlist();
        $list->add_from_sql("SELECT ctx.id
                               FROM {context} ctx
                               JOIN {local_ruangbelajar_cert} c ON c.courseid = ctx.instanceid AND ctx.contextlevel = :level
                              WHERE c.userid = :userid", ['level' => CONTEXT_COURSE, 'userid' => $userid]);
        $list->add_from_sql("SELECT ctx.id
                               FROM {context} ctx
                               JOIN {" . \local_ruangbelajar\local\board::TABLE . "} a ON a.userid = :userid
                              WHERE ctx.contextlevel = :level", ['level' => CONTEXT_SYSTEM, 'userid' => $userid]);
        $list->add_from_sql("SELECT ctx.id
                               FROM {context} ctx
                               JOIN {" . \local_ruangbelajar\local\exam::LOG . "} l ON l.cmid = ctx.instanceid
                              WHERE ctx.contextlevel = :level AND l.userid = :userid",
            ['level' => CONTEXT_MODULE, 'userid' => $userid]);
        $list->add_from_sql("SELECT ctx.id
                               FROM {context} ctx
                               JOIN {" . \local_ruangbelajar\local\shield::LOG . "} s ON s.cmid = ctx.instanceid
                              WHERE ctx.contextlevel = :level AND s.userid = :userid",
            ['level' => CONTEXT_MODULE, 'userid' => $userid]);
        return $list;
    }

    /**
     * Users with a certificate in a course context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if ($context->contextlevel == CONTEXT_COURSE) {
            $userlist->add_from_sql('userid', "SELECT userid FROM {local_ruangbelajar_cert} WHERE courseid = :courseid",
                ['courseid' => $context->instanceid]);
        } else if ($context->contextlevel == CONTEXT_SYSTEM) {
            $userlist->add_from_sql('userid', "SELECT userid FROM {" . \local_ruangbelajar\local\board::TABLE . "}", []);
        } else if ($context->contextlevel == CONTEXT_MODULE) {
            $userlist->add_from_sql('userid', "SELECT userid FROM {" . \local_ruangbelajar\local\exam::LOG
                . "} WHERE cmid = :cmid", ['cmid' => $context->instanceid]);
            $userlist->add_from_sql('userid', "SELECT userid FROM {" . \local_ruangbelajar\local\shield::LOG
                . "} WHERE cmid = :cmid", ['cmid' => $context->instanceid]);
        }
    }

    /**
     * Export the certificates.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel == CONTEXT_SYSTEM) {
                $access = $DB->get_record(\local_ruangbelajar\local\board::TABLE, ['userid' => $userid]);
                if ($access) {
                    writer::with_context($context)->export_data([get_string('access_title', 'local_ruangbelajar')], (object) [
                        'role' => $access->role,
                        'outlets' => $access->outlets,
                        'timemodified' => transform::datetime($access->timemodified),
                    ]);
                }
                continue;
            }
            if ($context->contextlevel == CONTEXT_MODULE) {
                $logs = $DB->get_records(\local_ruangbelajar\local\exam::LOG, ['cmid' => $context->instanceid,
                    'userid' => $userid], 'timecreated', 'id, attemptid, event, detail, timecreated');
                if ($logs) {
                    writer::with_context($context)->export_data([get_string('exam_report_title', 'local_ruangbelajar')],
                        (object) ['events' => array_values(array_map(fn($l) => ['attempt' => $l->attemptid,
                            'event' => $l->event, 'detail' => $l->detail,
                            'time' => transform::datetime($l->timecreated)], $logs))]);
                }
                $shield = $DB->get_records(\local_ruangbelajar\local\shield::LOG, ['cmid' => $context->instanceid, 'userid' => $userid],
                    'timecreated', 'id, event, timecreated');
                if ($shield) {
                    writer::with_context($context)->export_data([get_string('shield_report_title', 'local_ruangbelajar')],
                        (object) ['events' => array_values(array_map(fn($l) => ['event' => $l->event,
                            'time' => transform::datetime($l->timecreated)], $shield))]);
                }
                continue;
            }
            if ($context->contextlevel != CONTEXT_COURSE) {
                continue;
            }
            $cert = $DB->get_record('local_ruangbelajar_cert', ['userid' => $userid, 'courseid' => $context->instanceid]);
            if ($cert) {
                writer::with_context($context)->export_data([get_string('cert_title', 'local_ruangbelajar')], (object) [
                    'code' => $cert->code,
                    'recipient' => $cert->recipient,
                    'branch' => $cert->branch,
                    'grade' => $cert->grade,
                    'timeissued' => transform::datetime($cert->timeissued),
                ]);
            }
        }
    }

    /**
     * Delete all certificates of a course.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if ($context->contextlevel == CONTEXT_COURSE) {
            $DB->delete_records('local_ruangbelajar_cert', ['courseid' => $context->instanceid]);
        } else if ($context->contextlevel == CONTEXT_SYSTEM) {
            $DB->delete_records(\local_ruangbelajar\local\board::TABLE);
        } else if ($context->contextlevel == CONTEXT_MODULE) {
            $DB->delete_records(\local_ruangbelajar\local\exam::LOG, ['cmid' => $context->instanceid]);
            $DB->delete_records(\local_ruangbelajar\local\shield::LOG, ['cmid' => $context->instanceid]);
        }
    }

    /**
     * Delete the certificates of a user.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel == CONTEXT_COURSE) {
                $DB->delete_records('local_ruangbelajar_cert', ['userid' => $userid, 'courseid' => $context->instanceid]);
            } else if ($context->contextlevel == CONTEXT_SYSTEM) {
                $DB->delete_records(\local_ruangbelajar\local\board::TABLE, ['userid' => $userid]);
            } else if ($context->contextlevel == CONTEXT_MODULE) {
                $DB->delete_records(\local_ruangbelajar\local\exam::LOG, ['userid' => $userid, 'cmid' => $context->instanceid]);
                $DB->delete_records(\local_ruangbelajar\local\shield::LOG, ['userid' => $userid, 'cmid' => $context->instanceid]);
            }
        }
    }

    /**
     * Delete the certificates of some users in a course.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;
        $context = $userlist->get_context();
        if (!$userlist->get_userids()) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($userlist->get_userids(), SQL_PARAMS_NAMED);
        if ($context->contextlevel == CONTEXT_SYSTEM) {
            $DB->delete_records_select(\local_ruangbelajar\local\board::TABLE, "userid $insql", $params);
            return;
        }
        if ($context->contextlevel == CONTEXT_MODULE) {
            $params['cmid'] = $context->instanceid;
            $DB->delete_records_select(\local_ruangbelajar\local\exam::LOG, "cmid = :cmid AND userid $insql", $params);
            $DB->delete_records_select(\local_ruangbelajar\local\shield::LOG, "cmid = :cmid AND userid $insql", $params);
            return;
        }
        if ($context->contextlevel != CONTEXT_COURSE) {
            return;
        }
        $params['courseid'] = $context->instanceid;
        $DB->delete_records_select('local_ruangbelajar_cert', "courseid = :courseid AND userid $insql", $params);
    }
}
