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
use core_text;
use stdClass;

/**
 * Brands of the company (Kedai Contoh, Kopi Contoh, Bakmi Contoh).
 *
 * Programs are per brand (Kedai Contoh, Kopi Contoh, Bakmi Contoh) plus programs for every brand (Umum, Kepala
 * Outlet & SPV): the program decides the brand of its classes (setting "programbrands"); the course field "Brand kelas"
 * follows it and only counts for classes outside those programs. A branch has one or more brands (Panel Trainer, tab
 * Cabang) and is put only in the classes of its brands and in the classes for every brand, so an employee who joins
 * with the branch code gets the classes of their own brand only. A branch without brands gets the classes for every
 * brand only.
 *
 * A class can also be for one position (course field "Untuk posisi": Floor Crew or Kitchen Crew); crew of the other
 * position do not get it. Outlet heads, SPV and trainers get every class.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class brands {
    /** Brand code => name (the names are also the options of the course field, after "Semua brand"). */
    const LIST = ['kd' => 'Kedai Contoh', 'kp' => 'Kopi Contoh', 'bk' => 'Bakmi Contoh'];

    /** Short name of the course custom field. */
    const FIELD = 'rb_brand';

    /** Name of the custom field category that holds it. */
    const FIELD_CATEGORY = 'Akademi Contoh';

    /** Plugin setting: branch key => brand codes (JSON). */
    const CONFIG = 'branchbrands';

    /** Plugin setting: program (course category id) => brand code, or 'all' for a program for every brand (JSON). */
    const PROGRAMS = 'programbrands';

    /** Short name of the course custom field "Untuk posisi". */
    const POSFIELD = 'rb_position';

    /** Positions a class can be limited to (the crew positions of the sign-up form). */
    const CREW_POSITIONS = ['Floor Crew', 'Kitchen Crew'];

    /**
     * Brand of each program that has one: category id => brand code, '' for a program for every brand. Categories
     * that are not listed (Internal) are not programs with a brand.
     *
     * @return array
     */
    public static function programs(): array {
        $all = json_decode((string) get_config('local_ruangbelajar', self::PROGRAMS), true) ?: [];
        $result = [];
        foreach ($all as $catid => $code) {
            $result[(int) $catid] = isset(self::LIST[$code]) ? $code : '';
        }
        return $result;
    }

    /**
     * Saves the brand of a program ('' for every brand).
     *
     * @param int $categoryid
     * @param string $code
     */
    public static function set_program(int $categoryid, string $code): void {
        $all = json_decode((string) get_config('local_ruangbelajar', self::PROGRAMS), true) ?: [];
        $all[$categoryid] = isset(self::LIST[$code]) ? $code : 'all';
        set_config(self::PROGRAMS, json_encode($all), 'local_ruangbelajar');
    }

    /**
     * The id of the "Brand kelas" course field, created the first time it is needed.
     *
     * @return int
     */
    public static function field_id(): int {
        return self::select_field(self::FIELD, get_string('brand_field', 'local_ruangbelajar'),
            get_string('brand_field_desc', 'local_ruangbelajar'),
            array_merge([get_string('brand_all', 'local_ruangbelajar')], self::LIST));
    }

    /**
     * The id of the "Untuk posisi" course field (Semua posisi / Floor Crew / Kitchen Crew), created when first needed.
     *
     * @return int
     */
    public static function position_field_id(): int {
        return self::select_field(self::POSFIELD, get_string('position_field', 'local_ruangbelajar'),
            get_string('position_field_desc', 'local_ruangbelajar'),
            array_merge([get_string('position_all', 'local_ruangbelajar')], self::CREW_POSITIONS),
            get_string('position_all', 'local_ruangbelajar'));
    }

    /**
     * A select course field in the "Akademi Contoh" field category, created the first time it is needed.
     *
     * @param string $shortname
     * @param string $name
     * @param string $description
     * @param string[] $options
     * @param string $default
     * @return int field id
     */
    protected static function select_field(string $shortname, string $name, string $description, array $options,
            string $default = ''): int {
        global $DB;
        $id = (int) $DB->get_field('customfield_field', 'id', ['shortname' => $shortname]);
        if ($id) {
            return $id;
        }
        $handler = \core_course\customfield\course_handler::create();
        $categoryid = 0;
        foreach ($handler->get_categories_with_fields() as $category) {
            if ($category->get('name') === self::FIELD_CATEGORY) {
                $categoryid = (int) $category->get('id');
            }
        }
        if (!$categoryid) {
            $categoryid = (int) $handler->create_category(self::FIELD_CATEGORY);
        }
        $category = \core_customfield\category_controller::create($categoryid);
        $field = \core_customfield\field_controller::create(0, (object) ['type' => 'select'], $category);
        $handler->save_field_configuration($field, (object) [
            'name' => $name,
            'shortname' => $shortname,
            'type' => 'select',
            'description' => $description,
            'descriptionformat' => FORMAT_HTML,
            'categoryid' => $categoryid,
            'configdata' => json_encode([
                'required' => 0, 'uniquevalues' => 0, 'locked' => 0, 'visibility' => 0,
                'options' => implode("\n", $options),
                'defaultvalue' => $default,
            ]),
        ]);
        return (int) $DB->get_field('customfield_field', 'id', ['shortname' => $shortname]);
    }

    /**
     * Option text chosen in a select course field, per course ('' when not set).
     *
     * @param string $shortname
     * @param int[] $courseids
     * @return array courseid => option text
     */
    protected static function select_values(string $shortname, array $courseids): array {
        global $DB;
        $result = array_fill_keys($courseids, '');
        $field = $DB->get_record('customfield_field', ['shortname' => $shortname]);
        if (!$field || !$courseids) {
            return $result;
        }
        $config = json_decode((string) $field->configdata, true) ?: [];
        $options = preg_split("/\s*\n\s*/", trim((string) ($config['options'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        $params['fieldid'] = $field->id;
        foreach ($DB->get_records_select_menu('customfield_data', "fieldid = :fieldid AND instanceid $insql", $params, '',
                'instanceid, intvalue') as $courseid => $index) {
            $result[$courseid] = (string) ($options[(int) $index - 1] ?? '');
        }
        return $result;
    }

    /**
     * Position each class is for: 'Floor Crew', 'Kitchen Crew' or '' for every position.
     *
     * @param int[] $courseids
     * @return array courseid => position
     */
    public static function positions_of(array $courseids): array {
        return array_map(fn($v) => in_array($v, self::CREW_POSITIONS, true) ? $v : '',
            self::select_values(self::POSFIELD, $courseids));
    }

    /**
     * Whether a class is for someone with this position: classes for every position are for all; a Floor Crew or
     * Kitchen Crew class only for crew of that position and for everyone who is not floor or kitchen crew (outlet
     * heads, SPV, trainers).
     *
     * @param string $classposition '' for every position
     * @param string $userposition
     * @return bool
     */
    public static function position_fits(string $classposition, string $userposition): bool {
        if ($classposition === '') {
            return true;
        }
        $station = self::station_of($userposition);
        return $station === null || $station === $classposition;
    }

    /** Older crew positions and the station they work at. */
    const OLD_POSITIONS = ['service crew' => 'Floor Crew', 'kasir' => 'Floor Crew', 'cashier' => 'Floor Crew',
        'crew' => '', 'cook' => 'Kitchen Crew'];

    /**
     * Station of a position: 'Floor Crew' or 'Kitchen Crew'; '' for crew who did not choose yet ("Crew", only
     * classes for every position until they choose); null for people who are not crew (outlet heads, SPV, trainers,
     * no position at all), who get every class.
     *
     * @param string $position
     * @return string|null
     */
    public static function station_of(string $position): ?string {
        if (in_array($position, self::CREW_POSITIONS, true)) {
            return $position;
        }
        $key = \core_text::strtolower(trim($position));
        return array_key_exists($key, self::OLD_POSITIONS) ? self::OLD_POSITIONS[$key] : null;
    }

    /**
     * Brand code of each course ('' = all brands), read from the course field.
     *
     * @param int[] $courseids
     * @return array courseid => code
     */
    public static function of_courses(array $courseids): array {
        global $DB;
        if (!$courseids) {
            return [];
        }
        // The option text decides, not its position: "Kopi Contoh" is kp wherever it is in the list.
        $result = array_map(fn($name) => self::code_of($name), self::select_values(self::FIELD, $courseids));
        // A class in a program with a brand has the brand of its program.
        if ($programs = self::programs()) {
            [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
            foreach ($DB->get_records_select_menu('course', "id $insql", $params, '', 'id, category') as $id => $catid) {
                if (array_key_exists((int) $catid, $programs)) {
                    $result[$id] = $programs[(int) $catid];
                }
            }
        }
        return $result;
    }

    /**
     * Brand code of one course ('' = all brands).
     *
     * @param int $courseid
     * @return string
     */
    public static function of_course(int $courseid): string {
        return self::of_courses([$courseid])[$courseid];
    }

    /**
     * Brand code for a brand name ('' when it is not a brand, like "Semua brand").
     *
     * @param string $name
     * @return string
     */
    public static function code_of(string $name): string {
        foreach (self::LIST as $code => $brand) {
            if (core_text::strtolower(trim($name)) === core_text::strtolower($brand)) {
                return $code;
            }
        }
        return '';
    }

    /**
     * Brand codes of a branch; empty when not set yet (then the branch gets the classes for every brand only).
     *
     * @param string $branch branch name
     * @return string[]
     */
    public static function of_branch(string $branch): array {
        $all = json_decode((string) get_config('local_ruangbelajar', self::CONFIG), true) ?: [];
        return array_values(array_intersect(array_keys(self::LIST), $all[branches::key($branch)] ?? []));
    }

    /**
     * Saves the brands of a branch.
     *
     * @param string $branch branch name
     * @param string[] $codes
     */
    public static function set_branch(string $branch, array $codes): void {
        $all = json_decode((string) get_config('local_ruangbelajar', self::CONFIG), true) ?: [];
        $all[branches::key($branch)] = array_values(array_intersect(array_keys(self::LIST), $codes));
        set_config(self::CONFIG, json_encode($all), 'local_ruangbelajar');
    }

    /**
     * Whether a branch belongs in a class.
     *
     * @param string $coursebrand '' for a class for all brands
     * @param string[] $branchbrands empty for a branch without brands yet: it gets the classes for every brand only
     * @return bool
     */
    public static function fits(string $coursebrand, array $branchbrands): bool {
        return $coursebrand === '' || in_array($coursebrand, $branchbrands, true);
    }

    /**
     * The classes, out of the given ones, where a branch belongs.
     *
     * @param stdClass[] $courses
     * @param string $branch
     * @return stdClass[]
     */
    public static function courses_for_branch(array $courses, string $branch): array {
        $brands = self::of_branch($branch);
        $coursebrands = self::of_courses(array_keys($courses));
        return array_filter($courses, fn($c) => self::fits($coursebrands[$c->id], $brands));
    }

    /**
     * Takes a branch out of a class where it no longer belongs. A group without members is deleted; a group with
     * members only loses its join code (nobody new can join with it; those already in keep their class).
     *
     * @param stdClass $group id, courseid, name, enrolmentkey
     * @return string 'removed', 'closed' or '' when not allowed
     */
    protected static function detach(stdClass $group): string {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        $context = context_course::instance($group->courseid);
        if (!has_capability('local/ruangbelajar:managebranches', $context)
                || !has_capability('moodle/course:managegroups', $context)) {
            return '';
        }
        if (!$DB->record_exists('groups_members', ['groupid' => $group->id])) {
            groups_delete_group($group->id);
            return 'removed';
        }
        $DB->set_field('groups', 'enrolmentkey', '', ['id' => $group->id]);
        \cache_helper::invalidate_by_definition('core', 'groupdata', [], [$group->courseid]);
        return 'closed';
    }

    /**
     * Puts a branch in the classes of its brands and takes it out of the others (after its brands changed).
     *
     * @param string $branch
     * @param stdClass[] $courses classes the trainer may change
     * @return array [classes added, classes removed, classes closed]
     */
    public static function sync_branch(string $branch, array $courses): array {
        global $DB;
        $fitting = self::courses_for_branch($courses, $branch);
        [$added] = $fitting ? branches::add($branch, $fitting) : [0];
        foreach ($fitting as $course) {
            self::fill_course($course);
        }
        $removed = $closed = 0;
        $others = array_diff_key($courses, $fitting);
        if ($others) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($others), SQL_PARAMS_NAMED);
            $params['name'] = $branch;
            foreach ($DB->get_records_select('groups', "courseid $insql AND name = :name AND enrolmentkey <> ''", $params, '',
                    'id, courseid, name, enrolmentkey') as $group) {
                $done = self::detach($group);
                $removed += $done === 'removed' ? 1 : 0;
                $closed += $done === 'closed' ? 1 : 0;
            }
        }
        return [$added, $removed, $closed];
    }

    /**
     * Puts the branches that belong in a class into it, and takes out those that do not (a new class, or its brand
     * changed). The branches are the ones that already have a join code in another class.
     *
     * @param stdClass $course
     * @return array [branches added, branches removed, branches closed, employees added]
     */
    public static function sync_course(stdClass $course): array {
        global $DB;
        if ($course->id == SITEID || memo::is_memo_course((int) $course->id)) {
            return [0, 0, 0];
        }
        $coursebrand = self::of_course((int) $course->id);
        $known = $DB->get_records_sql_menu("SELECT g.name, MIN(g.enrolmentkey) AS code
                                              FROM {groups} g
                                             WHERE g.courseid <> :courseid AND g.enrolmentkey IS NOT NULL
                                                   AND g.enrolmentkey <> ''
                                          GROUP BY g.name", ['courseid' => $course->id]);
        $added = $removed = $closed = 0;
        foreach ($known as $name => $code) {
            if (self::fits($coursebrand, self::of_branch($name))) {
                [$n] = branches::add($name, [$course->id => $course]);
                $added += $n;
            }
        }
        foreach ($DB->get_records_select('groups', "courseid = :courseid AND enrolmentkey <> ''", ['courseid' => $course->id],
                '', 'id, courseid, name, enrolmentkey') as $group) {
            if (!self::fits($coursebrand, self::of_branch($group->name))) {
                $done = self::detach($group);
                $removed += $done === 'removed' ? 1 : 0;
                $closed += $done === 'closed' ? 1 : 0;
            }
        }
        // Employees who already joined the program from these branches get the class too.
        $filled = self::fill_course($course);
        return [$added, $removed, $closed, $filled];
    }

    /**
     * Writes the brand of its program into the "Brand kelas" field of a class, so the course settings show what
     * counts. Classes outside programs with a brand keep their value.
     *
     * @param stdClass $course
     */
    public static function follow_program(stdClass $course): void {
        $programs = self::programs();
        if (!array_key_exists((int) $course->category, $programs)) {
            return;
        }
        $code = $programs[(int) $course->category];
        $index = $code === '' ? 1 : array_search($code, array_keys(self::LIST)) + 2;
        self::field_id();
        \core_course\customfield\course_handler::create()->instance_form_save((object) ['id' => $course->id,
            'customfield_' . self::FIELD => $index]);
    }

    /**
     * Option number of a position in the "Untuk posisi" field (1 = Semua posisi).
     *
     * @param string $position '' for every position
     * @return int
     */
    public static function position_index(string $position): int {
        $i = array_search($position, self::CREW_POSITIONS, true);
        return $i === false ? 1 : $i + 2;
    }

    /**
     * Puts the employees who already joined into a class that came later (or whose brand changed): everyone in the
     * same branch in another class, when the class is for their position. Gabung Kelas joins every program of the
     * outlet at once, so any class of the branch counts, also in another program (the first class of a program).
     * Without it, a class added after the employees joined stays empty until each of them joins again.
     *
     * @param stdClass $course
     * @return int employees added
     */
    public static function fill_course(stdClass $course): int {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        $self = enrol_get_plugin('self');
        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'self',
            'status' => ENROL_INSTANCE_ENABLED], '*', IGNORE_MULTIPLE);
        if (!$self || !$instance) {
            return 0;
        }
        $context = context_course::instance($course->id);
        $classposition = self::positions_of([(int) $course->id])[$course->id];
        // Classes of the programs for outlet heads and SPV only take people with Pantau Progres access (and trainers):
        // ordinary crew of the branch never joined those programs.
        $category = isset($course->category) ? (int) $course->category
            : (int) $DB->get_field('course', 'category', ['id' => $course->id]);
        $lead = in_array($category, branches::lead_programs(), true);
        $added = 0;
        foreach ($DB->get_records_select('groups', "courseid = :courseid AND enrolmentkey <> ''", ['courseid' => $course->id],
                '', 'id, name') as $group) {
            $userids = $DB->get_fieldset_sql("SELECT DISTINCT gm.userid
                                                FROM {groups_members} gm
                                                JOIN {groups} g ON g.id = gm.groupid AND g.name = :name AND g.courseid <> :courseid
                                                     AND g.enrolmentkey <> '' AND g.courseid <> :memo
                                                JOIN {enrol} e ON e.courseid = g.courseid
                                                JOIN {user_enrolments} ue ON ue.enrolid = e.id AND ue.userid = gm.userid
                                                     AND ue.status = 0
                                                JOIN {user} u ON u.id = gm.userid AND u.deleted = 0 AND u.suspended = 0",
                // Only joined branch groups count (open join code): not the outlet groups of the Memo course, not a
                // group closed because the branch is not of that class's brand.
                ['name' => $group->name, 'courseid' => $course->id,
                    'memo' => (int) get_config('local_ruangbelajar', 'memocourseid')]);
            foreach ($userids as $userid) {
                if (!self::position_fits($classposition, accounts::position_of((int) $userid))) {
                    continue;
                }
                if ($lead && !branches::sees_lead_programs((int) $userid)) {
                    continue;
                }
                if (!is_enrolled($context, $userid)) {
                    // Moodle counts an enrolment as active from timestart < time rounded to 100 s: start 100 s earlier,
                    // so Kelola Materi and the reports count them right away.
                    $self->enrol_user($instance, $userid, $instance->roleid, time() - 100);
                    $added++;
                }
                if (!groups_is_member($group->id, $userid)) {
                    groups_add_member($group->id, $userid);
                }
            }
        }
        return $added;
    }

    /**
     * Employees still in a class from a branch that is not of its brand (they joined before the brand was set right;
     * their branch group was closed then).
     *
     * @param stdClass $course
     * @return array groupid => ['name' => branch, 'users' => [userid => fullname]]
     */
    public static function wrong_members(stdClass $course): array {
        global $DB;
        $coursebrand = self::of_course((int) $course->id);
        $result = [];
        foreach ($DB->get_records('groups', ['courseid' => $course->id, 'enrolmentkey' => ''], '', 'id, name') as $group) {
            if (self::fits($coursebrand, self::of_branch($group->name))) {
                continue;
            }
            $users = $DB->get_records_sql("SELECT u.* FROM {groups_members} gm JOIN {user} u ON u.id = gm.userid
                                            WHERE gm.groupid = ? AND u.deleted = 0", [$group->id]);
            if ($users) {
                $result[$group->id] = ['name' => $group->name, 'users' => array_map(fn($u) => fullname($u), $users)];
            }
        }
        return $result;
    }

    /**
     * Takes those employees out of the class (their self enrolment) and removes the emptied branch groups.
     *
     * @param stdClass $course
     * @return int employees removed
     */
    public static function remove_wrong_members(stdClass $course): int {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        $self = enrol_get_plugin('self');
        $instances = $DB->get_records('enrol', ['courseid' => $course->id, 'enrol' => 'self']);
        $removed = 0;
        foreach (self::wrong_members($course) as $groupid => $info) {
            foreach (array_keys($info['users']) as $userid) {
                foreach ($instances as $instance) {
                    if ($DB->record_exists('user_enrolments', ['enrolid' => $instance->id, 'userid' => $userid])) {
                        $self->unenrol_user($instance, $userid);
                        $removed++;
                    }
                }
            }
            if (!$DB->record_exists('groups_members', ['groupid' => $groupid])) {
                groups_delete_group($groupid);
            }
        }
        return $removed;
    }

    /**
     * Classes where members of a branch remain although the class is not of the branch's brands any more (the branch
     * changed brands after they joined: its group there was closed, they stayed).
     *
     * @param string $branch
     * @param stdClass[] $courses classes the trainer may change
     * @return int[] courseid => groupid of the branch there
     */
    public static function branch_wrong_classes(string $branch, array $courses): array {
        global $DB;
        $courses = memo::without($courses);
        if (!$courses) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($courses), SQL_PARAMS_NAMED);
        $params['name'] = $branch;
        $groups = $DB->get_records_sql("SELECT g.id, g.courseid
                                          FROM {groups} g
                                         WHERE g.courseid $insql AND g.name = :name
                                               AND (g.enrolmentkey IS NULL OR g.enrolmentkey = '')
                                               AND EXISTS (SELECT 1 FROM {groups_members} gm WHERE gm.groupid = g.id)", $params);
        $branchbrands = self::of_branch($branch);
        $result = [];
        foreach ($groups as $group) {
            if (!self::fits(self::of_course((int) $group->courseid), $branchbrands)) {
                $result[(int) $group->courseid] = (int) $group->id;
            }
        }
        return $result;
    }

    /**
     * Takes the members of a branch out of the classes found by branch_wrong_classes(), except people who are also in
     * that class through another branch that does fit it.
     *
     * @param string $branch
     * @param stdClass[] $courses classes the trainer may change
     * @return array [enrolments removed, classes cleaned]
     */
    public static function remove_branch_wrong(string $branch, array $courses): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        $self = enrol_get_plugin('self');
        $removed = 0;
        $wrong = self::branch_wrong_classes($branch, $courses);
        foreach ($wrong as $courseid => $groupid) {
            $instances = $DB->get_records('enrol', ['courseid' => $courseid, 'enrol' => 'self']);
            foreach ($DB->get_fieldset_select('groups_members', 'userid', 'groupid = ?', [$groupid]) as $userid) {
                $other = $DB->record_exists_sql("SELECT 1 FROM {groups_members} gm
                                                   JOIN {groups} g ON g.id = gm.groupid
                                                  WHERE gm.userid = ? AND g.courseid = ? AND g.id <> ?
                                                        AND g.enrolmentkey IS NOT NULL AND g.enrolmentkey <> ''",
                    [$userid, $courseid, $groupid]);
                if ($other) {
                    groups_remove_member($groupid, $userid);
                    continue;
                }
                foreach ($instances as $instance) {
                    if ($DB->record_exists('user_enrolments', ['enrolid' => $instance->id, 'userid' => $userid])) {
                        $self->unenrol_user($instance, (int) $userid);
                        $removed++;
                    }
                }
            }
            if (!$DB->record_exists('groups_members', ['groupid' => $groupid])) {
                groups_delete_group($groupid);
            }
        }
        return [$removed, count($wrong)];
    }

    /**
     * Brand names for display.
     *
     * @param string[] $codes
     * @return string
     */
    public static function names(array $codes): string {
        return $codes ? implode(' + ', array_map(fn($c) => self::LIST[$c], $codes))
            : get_string('brand_all', 'local_ruangbelajar');
    }
}
