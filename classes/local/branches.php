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

namespace local_ruangbelajar\local;

use context_course;
use core_course_category;
use core_text;
use stdClass;

/**
 * Branches ("cabang"): a group with the same name in every course, whose group enrolment key is the branch name.
 *
 * A program is a course category. A learner joins a program by typing the name of their branch: they are enrolled
 * (self enrolment) in every course of the program and put in the group of their branch.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class branches {

    /**
     * Join key of a branch: its name in lower case, single spaces.
     *
     * @param string $name
     * @return string
     */
    public static function key(string $name): string {
        return core_text::strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    }

    /**
     * A join code as an employee typed it, ready to compare: lower case, and spaces read as the hyphen
     * ("Melati pzk4" = "melati-pzk4").
     *
     * @param string $code
     * @return string
     */
    public static function code_key(string $code): string {
        return self::key(preg_replace('/\s+/u', '-', trim($code)));
    }

    /**
     * A new join code: a short prefix and 4 random characters, e.g. "melati-k7p2".
     * Letters and digits that look alike (0/o, 1/l/i) are left out. The code is not used by any branch yet.
     *
     * @param string $base short name or branch name the prefix is made from
     * @return string
     */
    public static function make_code(string $base): string {
        global $DB;
        $prefix = core_text::strtolower(core_text::specialtoascii(trim($base)));
        $prefix = substr(preg_replace('/[^a-z0-9]/', '', $prefix), 0, 12);
        if ($prefix === '') {
            $prefix = 'kelas';
        }
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        do {
            $suffix = '';
            for ($i = 0; $i < 4; $i++) {
                $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $code = $prefix . '-' . $suffix;
        } while ($DB->record_exists_select('groups', 'LOWER(enrolmentkey) = :code', ['code' => $code]));
        return $code;
    }

    /**
     * The prefix of a join code: the code without its random "-xxxx" ending.
     *
     * @param string $code
     * @return string
     */
    public static function code_prefix(string $code): string {
        return preg_replace('/-[a-z0-9]{4}$/', '', self::key($code));
    }

    /**
     * Programs only for outlet heads and SPV ("Kepala Outlet & Supervisor"), from the plugin settings.
     *
     * @return int[] category ids
     */
    public static function lead_programs(): array {
        $raw = (string) get_config('local_ruangbelajar', 'leadprograms');
        return array_values(array_filter(array_map('intval', explode(',', $raw))));
    }

    /**
     * Whether someone may see and join the programs for outlet heads and SPV: those with Pantau Progres access
     * given by a PIC/Trainer, and the PIC/Trainers and admins themselves.
     *
     * @param int $userid
     * @return bool
     */
    public static function sees_lead_programs(int $userid): bool {
        global $DB;
        return is_siteadmin($userid) || $DB->record_exists(board::TABLE, ['userid' => $userid])
            || has_capability('moodle/course:update', \context_system::instance(), $userid);
    }

    /**
     * Takes out of the classes of the programs for outlet heads and SPV everyone who may not see them (crew without
     * Pantau Progres access). With a user: only that person, after their access was revoked.
     *
     * @param int|null $userid
     * @return int enrolments removed
     */
    public static function clean_lead_programs(?int $userid = null): int {
        global $DB;
        $lead = self::lead_programs();
        if (!$lead) {
            return 0;
        }
        [$insql, $params] = $DB->get_in_or_equal($lead);
        $usersql = '';
        if ($userid) {
            $usersql = ' AND ue.userid = ?';
            $params[] = $userid;
        }
        $removed = 0;
        $plugins = [];
        $rows = $DB->get_records_sql("SELECT ue.id, ue.userid, e.id AS enrolid, e.enrol
                                        FROM {user_enrolments} ue
                                        JOIN {enrol} e ON e.id = ue.enrolid
                                        JOIN {course} c ON c.id = e.courseid
                                       WHERE c.category $insql $usersql", $params);
        foreach ($rows as $row) {
            if (self::sees_lead_programs((int) $row->userid)) {
                continue;
            }
            $plugins[$row->enrol] = $plugins[$row->enrol] ?? enrol_get_plugin($row->enrol);
            $instance = $DB->get_record('enrol', ['id' => $row->enrolid]);
            if ($plugins[$row->enrol] && $instance) {
                // Also leaves the groups of that class.
                $plugins[$row->enrol]->unenrol_user($instance, (int) $row->userid);
                $removed++;
            }
        }
        return $removed;
    }

    /**
     * Programs a learner can join: categories with at least one course that has self enrolment with group keys.
     * The programs for outlet heads and SPV are left out for everyone else.
     *
     * @param int $userid
     * @return array of [category, courses (id => course), enrolled count]
     */
    public static function programs(int $userid): array {
        global $DB;
        $lead = self::lead_programs();
        $hidelead = $lead && !self::sees_lead_programs($userid);
        $records = $DB->get_records_sql("SELECT c.*
                                           FROM {course} c
                                           JOIN {enrol} e ON e.courseid = c.id AND e.enrol = 'self' AND e.status = :enabled
                                                AND e.customint1 = 1
                                          WHERE c.id <> :site AND c.visible = 1
                                       ORDER BY c.sortorder", ['enabled' => ENROL_INSTANCE_ENABLED, 'site' => SITEID]);
        $programs = [];
        foreach ($records as $course) {
            $catid = (int) $course->category;
            if ($hidelead && in_array($catid, $lead, true)) {
                continue;
            }
            if (!isset($programs[$catid])) {
                $category = core_course_category::get($catid, IGNORE_MISSING, true);
                if (!$category || !$category->is_uservisible()) {
                    continue;
                }
                $programs[$catid] = ['category' => $category, 'courses' => [], 'enrolled' => 0];
            }
            $programs[$catid]['courses'][$course->id] = $course;
            if (is_enrolled(context_course::instance($course->id), $userid, '', true)) {
                $programs[$catid]['enrolled']++;
            }
        }
        return $programs;
    }

    /**
     * What a join code gives, before anything is changed (Gabung Kelas shows it): the branch, and per program the
     * classes that hold this branch, each with the position it is for and whether it is new, already joined, or closed.
     * Same matching as join(). Programs are in the order of the course categories.
     *
     * @param string $code as typed
     * @param int $userid
     * @return array ['branch' => name or null, 'programs' => [categoryid => ['category' => core_course_category,
     *         'classes' => [['id', 'name', 'shortname', 'position', 'state' => new|already|closed]]]]]
     */
    public static function plan(string $code, int $userid): array {
        global $DB;
        $key = self::code_key($code);
        $result = ['branch' => null, 'programs' => []];
        if ($key === '') {
            return $result;
        }
        $self = enrol_get_plugin('self');
        // Classes without visible materials yet (the news forum does not count) are labelled.
        $materials = $DB->get_records_sql_menu("SELECT cm.course, COUNT(1)
                                                  FROM {course_modules} cm
                                                  JOIN {modules} m ON m.id = cm.module AND m.name <> 'forum'
                                                 WHERE cm.visible = 1 AND cm.deletioninprogress = 0
                                              GROUP BY cm.course");
        foreach (self::programs($userid) as $categoryid => $program) {
            $classes = [];
            $positions = brands::positions_of(array_keys($program['courses']));
            foreach ($program['courses'] as $course) {
                $match = null;
                foreach ($DB->get_records('groups', ['courseid' => $course->id], 'id', 'id, name, enrolmentkey') as $g) {
                    if ((string) $g->enrolmentkey !== '' && self::key($g->enrolmentkey) === $key) {
                        $match = $g;
                        break;
                    }
                }
                if (!$match) {
                    continue;
                }
                $result['branch'] = $result['branch'] ?? $match->name;
                $context = context_course::instance($course->id);
                $state = 'new';
                if (is_enrolled($context, $userid)) {
                    $state = 'already';
                } else {
                    $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'self',
                        'status' => ENROL_INSTANCE_ENABLED, 'customint1' => 1], '*', IGNORE_MULTIPLE);
                    if (!$instance || $self->can_self_enrol($instance, false) !== true) {
                        $state = 'closed';
                    }
                }
                $classes[] = ['id' => (int) $course->id,
                    'name' => format_string($course->fullname, true, ['context' => $context, 'escape' => false]),
                    'shortname' => format_string($course->shortname, true, ['context' => $context, 'escape' => false]),
                    'position' => $positions[$course->id], 'state' => $state,
                    'empty' => empty($materials[$course->id])];
            }
            if ($classes) {
                $result['programs'][$categoryid] = ['category' => $program['category'], 'classes' => $classes];
            }
        }
        return $result;
    }
    /**
     * Join every course of a program with the name of a branch.
     *
     * @param int $categoryid program
     * @param string $branch branch name as typed
     * @param int $userid
     * @param string $position the employee's position: classes for another crew position are left out
     * @return array [joined course names, group name or '' when the branch is unknown,
     *         number of classes whose code matched but whose self enrolment is closed]
     */
    public static function join(int $categoryid, string $branch, int $userid, string $position = ''): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        $key = self::code_key($branch);
        $programs = self::programs($userid);
        if ($key === '' || empty($programs[$categoryid])) {
            return [[], '', 0];
        }
        $self = enrol_get_plugin('self');
        $joined = [];
        $groupname = '';
        $closed = 0;
        $positions = brands::positions_of(array_keys($programs[$categoryid]['courses']));
        foreach ($programs[$categoryid]['courses'] as $course) {
            if (!brands::position_fits($positions[$course->id], $position)) {
                continue;
            }
            $groups = $DB->get_records('groups', ['courseid' => $course->id], 'id', 'id, name, enrolmentkey');
            $match = null;
            foreach ($groups as $group) {
                if ((string) $group->enrolmentkey !== '' && self::key($group->enrolmentkey) === $key) {
                    $match = $group;
                    break;
                }
            }
            if (!$match) {
                continue;
            }
            $context = context_course::instance($course->id);
            if (!is_enrolled($context, $userid)) {
                $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'self',
                    'status' => ENROL_INSTANCE_ENABLED, 'customint1' => 1], '*', IGNORE_MULTIPLE);
                if (!$instance || $self->can_self_enrol($instance) !== true) {
                    $closed++;
                    continue;
                }
                $timeend = $instance->enrolperiod ? time() + $instance->enrolperiod : 0;
                $self->enrol_user($instance, $userid, $instance->roleid, time(), $timeend);
            }
            // One branch per course: leave the other branch groups.
            foreach ($groups as $group) {
                if ($group->id != $match->id && (string) $group->enrolmentkey !== ''
                        && groups_is_member($group->id, $userid)) {
                    groups_remove_member($group->id, $userid);
                }
            }
            groups_add_member($match->id, $userid);
            $joined[] = format_string($course->fullname, true, ['context' => $context]);
            $groupname = $match->name;
        }

        // The "Outlet" profile field follows the branch joined: filled when empty, and moved along when an employee
        // joins another branch (mutation, wrong code fixed). SPV and outlet heads with Pantau Progres access keep
        // theirs: they join the classes of the outlet whose code they type, which need not be their own.
        if ($groupname !== '') {
            $fieldid = $DB->get_field('user_info_field', 'id', ['shortname' => 'outlet']);
            $current = $fieldid ? trim((string) $DB->get_field('user_info_data', 'data', ['userid' => $userid,
                'fieldid' => $fieldid])) : '';
            $staff = $DB->record_exists(board::TABLE, ['userid' => $userid]);
            if ($fieldid && ($current === '' || (!$staff && self::key($current) !== self::key($groupname)))) {
                require_once($CFG->dirroot . '/user/profile/lib.php');
                profile_save_data((object) ['id' => $userid, 'profile_field_outlet' => $groupname]);
            }
        }
        return [$joined, $groupname, $closed];
    }

    /**
     * Branch names used in the given courses (groups with a join key), with the number of members per program.
     *
     * @param stdClass[] $courses
     * @return array name => ['key' => join name, 'counts' => [categoryid => members]]
     */
    public static function overview(array $courses): array {
        global $DB;
        if (!$courses) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($courses), SQL_PARAMS_NAMED);
        $rows = $DB->get_records_sql("SELECT g.id, g.name, g.courseid, g.enrolmentkey,
                                             (SELECT COUNT(1) FROM {groups_members} gm WHERE gm.groupid = g.id) AS members
                                        FROM {groups} g
                                       WHERE g.courseid $insql AND g.enrolmentkey IS NOT NULL AND g.enrolmentkey <> ''
                                    ORDER BY g.name", $params);
        $result = [];
        foreach ($rows as $row) {
            $catid = (int) $courses[$row->courseid]->category;
            // Members of a program = the most members the branch has in one course of it.
            $result[$row->name]['key'] ??= self::key($row->enrolmentkey);
            $result[$row->name]['counts'][$catid] = max($result[$row->name]['counts'][$catid] ?? 0, (int) $row->members);
        }
        ksort($result, SORT_NATURAL | SORT_FLAG_CASE);
        return $result;
    }

    /**
     * Add a branch to courses: a group with the branch name and a new join code (prefix from the given short name,
     * or else from the branch name, plus 4 random characters). An existing code of the branch is reused, so the branch
     * keeps one code in every course.
     * Also switches on self enrolment with group keys in those courses.
     *
     * @param string $name
     * @param stdClass[] $courses courses the current user may change
     * @param string $joinname short name for the code prefix (optional)
     * @return array [number of courses where the branch was added, join code]
     */
    public static function add(string $name, array $courses, string $joinname = ''): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        if ($name === '') {
            return [0, ''];
        }
        $existing = $DB->get_field_select('groups', 'enrolmentkey', "name = :name AND enrolmentkey IS NOT NULL
                AND enrolmentkey <> ''", ['name' => $name], IGNORE_MULTIPLE);
        $key = $existing ? self::key($existing) : self::make_code(trim($joinname) !== '' ? $joinname : $name);
        $added = 0;
        $self = enrol_get_plugin('self');
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student']);
        foreach ($courses as $course) {
            $context = context_course::instance($course->id);
            if (!has_capability('local/ruangbelajar:managebranches', $context)
                    || !has_capability('moodle/course:managegroups', $context)) {
                continue;
            }
            $exists = false;
            foreach ($DB->get_records('groups', ['courseid' => $course->id], '', 'id, name, enrolmentkey') as $group) {
                if (self::key($group->name) === self::key($name) && (string) $group->enrolmentkey === '') {
                    // Closed earlier because the branch left the brand of this class: open it again with the code.
                    $DB->set_field('groups', 'enrolmentkey', $key, ['id' => $group->id]);
                    \cache_helper::invalidate_by_definition('core', 'groupdata', [], [$course->id]);
                    $added++;
                    $exists = true;
                    break;
                }
                if (self::key($group->name) === $key || ((string) $group->enrolmentkey !== ''
                        && self::key($group->enrolmentkey) === $key)) {
                    $exists = true;
                    break;
                }
            }
            if ($exists) {
                continue;
            }
            groups_create_group((object) ['courseid' => $course->id, 'name' => $name, 'enrolmentkey' => $key,
                'description' => get_string('branch_groupdesc', 'local_ruangbelajar', $name),
                'descriptionformat' => FORMAT_HTML]);

            $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'self'], '*', IGNORE_MULTIPLE);
            if (!$instance) {
                // No welcome message: joining several programs would send one per class.
                $self->add_instance($course, ['status' => ENROL_INSTANCE_ENABLED, 'roleid' => $studentrole,
                    'password' => random_string(16), 'customint1' => 1, 'customint6' => 1, 'customint4' => 0,
                    'name' => get_string('branch_enrolname', 'local_ruangbelajar')]);
            } else if ((int) $instance->status !== ENROL_INSTANCE_ENABLED || (int) $instance->customint1 !== 1
                    || (string) $instance->password === '' || (int) $instance->customint4 !== 0) {
                $self->update_instance($instance, (object) [
                    'status' => ENROL_INSTANCE_ENABLED, 'customint1' => 1, 'customint6' => 1, 'customint4' => 0,
                    'password' => (string) $instance->password !== '' ? $instance->password : random_string(16),
                    'expirynotify' => $instance->notifyall ? 2 : (int) $instance->expirynotify,
                ]);
            }
            $added++;
        }
        if ($added) {
            accounts::sync_profile_fields();
        }
        return [$added, $key];
    }

    /**
     * Gives a branch a new join code in the courses the current user may change. The old code stops working at once;
     * employees already in the class stay in it.
     *
     * @param string $name branch (group) name
     * @param stdClass[] $courses
     * @return array [number of courses changed, new code]
     */
    public static function rotate_code(string $name, array $courses): array {
        global $DB;
        if (!$courses) {
            return [0, ''];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($courses), SQL_PARAMS_NAMED);
        $params['name'] = $name;
        $groups = $DB->get_records_select('groups', "courseid $insql AND name = :name AND enrolmentkey IS NOT NULL
                AND enrolmentkey <> ''", $params, 'id', 'id, courseid, enrolmentkey');
        if (!$groups) {
            return [0, ''];
        }
        $code = self::make_code(self::code_prefix(reset($groups)->enrolmentkey));
        $changed = 0;
        foreach ($groups as $group) {
            $context = context_course::instance($group->courseid);
            if (!has_capability('local/ruangbelajar:managebranches', $context)
                    || !has_capability('moodle/course:managegroups', $context)) {
                continue;
            }
            $DB->set_field('groups', 'enrolmentkey', $code, ['id' => $group->id]);
            $changed++;
        }
        if ($changed) {
            \cache_helper::invalidate_by_definition('core', 'groupdata', [], array_unique(array_column($groups, 'courseid')));
        }
        return [$changed, $code];
    }

    /**
     * Groups of a branch in every course (classes and the Memo course), matched on the branch key.
     *
     * @param string $name
     * @return stdClass[]
     */
    protected static function groups_named(string $name): array {
        global $DB;
        $key = self::key($name);
        if ($key === '') {
            return [];
        }
        // Narrow down in SQL (case-insensitive collation), then compare the exact key in PHP.
        $rows = $DB->get_records_select('groups', $DB->sql_like('name', ':name', false), ['name' => $DB->sql_like_escape(trim($name))],
            'id', 'id, courseid, name, enrolmentkey, description');
        return array_filter($rows, fn($g) => self::key($g->name) === $key);
    }

    /**
     * What still uses a branch: employees in its groups, profiles with it as outlet, Pantau Progres access for it.
     *
     * @param string $name
     * @return array ['members' => int, 'profiles' => int, 'access' => int]
     */
    public static function usage(string $name): array {
        global $DB;
        $key = self::key($name);
        $groups = self::groups_named($name);
        $members = 0;
        if ($groups) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($groups));
            $members = (int) $DB->count_records_sql("SELECT COUNT(DISTINCT gm.userid) FROM {groups_members} gm
                    JOIN {user} u ON u.id = gm.userid AND u.deleted = 0 WHERE gm.groupid $insql", $params);
        }
        $profiles = 0;
        if ($fieldid = $DB->get_field('user_info_field', 'id', ['shortname' => 'outlet'])) {
            $rows = $DB->get_records_sql("SELECT d.id, d.data FROM {user_info_data} d JOIN {user} u ON u.id = d.userid
                    AND u.deleted = 0 WHERE d.fieldid = ? AND " . $DB->sql_like('d.data', '?', false), [$fieldid, $DB->sql_like_escape(trim($name))]);
            $profiles = count(array_filter($rows, fn($r) => self::key($r->data) === $key));
        }
        $access = 0;
        foreach ($DB->get_records('local_ruangbelajar_access', null, '', 'id, outlets') as $row) {
            foreach (preg_split('/\R/u', (string) $row->outlets) as $line) {
                if (self::key($line) === $key) {
                    $access++;
                    break;
                }
            }
        }
        return ['members' => $members, 'profiles' => $profiles, 'access' => $access];
    }

    /**
     * Renames a branch everywhere: its groups in every class and in Memo, the employees' Outlet profile, the brands of
     * the branch, Pantau Progres access and certificates. The join code stays the same.
     *
     * @param string $old current name
     * @param string $new new name
     * @return array [true, number of groups renamed] or [false, error code: empty, same, exists, notfound]
     */
    public static function rename(string $old, string $new): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        $new = trim(preg_replace('/\s+/u', ' ', $new));
        $oldkey = self::key($old);
        if ($new === '') {
            return [false, 'empty'];
        }
        if ($new === trim($old)) {
            return [false, 'same'];
        }
        $groups = self::groups_named($old);
        if (!$groups) {
            return [false, 'notfound'];
        }
        // Another branch with that name already (a change of capitals only is fine).
        if (self::key($new) !== $oldkey && self::groups_named($new)) {
            return [false, 'exists'];
        }
        $transaction = $DB->start_delegated_transaction();
        foreach ($groups as $group) {
            $description = (string) $group->description;
            if ($description === get_string('branch_groupdesc', 'local_ruangbelajar', $group->name)) {
                $description = get_string('branch_groupdesc', 'local_ruangbelajar', $new);
            }
            groups_update_group((object) ['id' => $group->id, 'courseid' => $group->courseid, 'name' => $new,
                'description' => $description]);
        }
        // Brands of the branch move to the new key.
        $brands = json_decode((string) get_config('local_ruangbelajar', 'branchbrands'), true) ?: [];
        if (array_key_exists($oldkey, $brands)) {
            $codes = $brands[$oldkey];
            unset($brands[$oldkey]);
            $brands[self::key($new)] = $codes;
            set_config('branchbrands', json_encode($brands), 'local_ruangbelajar');
        }
        // Outlet profile of the employees.
        if ($fieldid = $DB->get_field('user_info_field', 'id', ['shortname' => 'outlet'])) {
            $rows = $DB->get_records_select('user_info_data', 'fieldid = ? AND ' . $DB->sql_like('data', '?', false),
                [$fieldid, $DB->sql_like_escape(trim($old))], '', 'id, data');
            foreach ($rows as $row) {
                if (self::key($row->data) === $oldkey) {
                    $DB->set_field('user_info_data', 'data', $new, ['id' => $row->id]);
                }
            }
        }
        // Pantau Progres access of heads and SPVs.
        foreach ($DB->get_records('local_ruangbelajar_access', null, '', 'id, outlets') as $row) {
            $lines = preg_split('/\R/u', (string) $row->outlets);
            $changed = false;
            foreach ($lines as $i => $line) {
                if (self::key($line) === $oldkey) {
                    $lines[$i] = $new;
                    $changed = true;
                }
            }
            if ($changed) {
                $DB->update_record('local_ruangbelajar_access', (object) ['id' => $row->id,
                    'outlets' => implode("\n", $lines), 'timemodified' => time()]);
            }
        }
        // Certificates name the branch: same outlet, so they follow the new name.
        $certs = $DB->get_records_select('local_ruangbelajar_cert', $DB->sql_like('branch', '?', false), [$DB->sql_like_escape(trim($old))], '',
            'id, branch');
        foreach ($certs as $cert) {
            if (self::key((string) $cert->branch) === $oldkey) {
                $DB->set_field('local_ruangbelajar_cert', 'branch', core_text::substr($new, 0, 100), ['id' => $cert->id]);
            }
        }
        $transaction->allow_commit();
        accounts::sync_profile_fields();
        \cache_helper::invalidate_by_definition('core', 'groupdata', [], array_unique(array_column($groups, 'courseid')));
        return [true, count($groups)];
    }

    /**
     * Deletes a branch nobody uses any more: its groups (and join code) in every class and in Memo, and its brands.
     *
     * @param string $name
     * @return array [true, number of groups deleted] or [false, usage array from usage()] / [false, 'notfound']
     */
    public static function delete(string $name): array {
        global $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        $groups = self::groups_named($name);
        if (!$groups) {
            return [false, 'notfound'];
        }
        $usage = self::usage($name);
        if (array_sum($usage) > 0) {
            return [false, $usage];
        }
        foreach ($groups as $group) {
            groups_delete_group($group->id);
        }
        $brands = json_decode((string) get_config('local_ruangbelajar', 'branchbrands'), true) ?: [];
        unset($brands[self::key($name)]);
        set_config('branchbrands', json_encode($brands), 'local_ruangbelajar');
        accounts::sync_profile_fields();
        return [true, count($groups)];
    }
}