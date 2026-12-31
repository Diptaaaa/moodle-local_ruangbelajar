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
 * "Pantau Progres": who may see which outlets, and the progress of employees per outlet and per class.
 *
 * PIC/Trainers see every outlet of their courses. SPV and outlet heads ("kepala outlet") get read-only access
 * from a PIC/Trainer: an SPV for all outlets or some, an outlet head for their own outlet.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class board {

    /** Table of the SPV and outlet head access. */
    const TABLE = 'local_ruangbelajar_access';

    /** Role: supervisor, all outlets or some. */
    const ROLE_SPV = 'spv';

    /** Role: outlet head, own outlet only. */
    const ROLE_HEAD = 'kepala';

    /** Status of an employee. */
    const COMPLETE = 'complete';
    /** Status of an employee. */
    const INPROGRESS = 'inprogress';
    /** Status of an employee. */
    const NOTSTARTED = 'notstarted';

    /**
     * Days without progress or activity after which an employee counts as lagging behind.
     *
     * @return int
     */
    public static function lag_days(): int {
        $days = (int) get_config('local_ruangbelajar', 'lagdays');
        return $days > 0 ? $days : 7;
    }

    /**
     * Outlet names stored one per line.
     *
     * @param string|null $raw
     * @return string[]
     */
    public static function outlet_list(?string $raw): array {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $raw))));
    }

    /**
     * Whether an outlet name is one of the given outlets. Case and extra spaces do not matter
     * ("kedai contoh  melati" = "Kedai Contoh Melati").
     *
     * @param string $outlet
     * @param string[]|null $outlets null = all
     * @return bool
     */
    public static function outlet_in(string $outlet, ?array $outlets): bool {
        if ($outlets === null) {
            return true;
        }
        $key = branches::key($outlet);
        foreach ($outlets as $o) {
            if (branches::key($o) === $key) {
                return true;
            }
        }
        return false;
    }

    /**
     * Outlet names written as the branches spell them now (an access saved as "kedai contoh melati" reads as
     * "Kedai Contoh Melati"). Names no branch has any more are kept as they are.
     *
     * @param string[] $outlets
     * @return string[]
     */
    public static function canonical(array $outlets): array {
        $known = [];
        foreach (accounts::outlets() as $name) {
            $known[branches::key($name)] = $name;
        }
        return array_values(array_unique(array_map(fn($o) => $known[branches::key($o)] ?? $o, $outlets)));
    }

    /**
     * Outlets in an access that no branch has (renamed or deleted branch): those staff see nobody there.
     *
     * @param string[] $outlets
     * @return string[]
     */
    public static function unknown_outlets(array $outlets): array {
        $known = array_map([branches::class, 'key'], accounts::outlets());
        return array_values(array_filter($outlets, fn($o) => !in_array(branches::key($o), $known, true)));
    }

    /**
     * Whether the current user may open Pantau Progres (cheap check for the navigation).
     *
     * @return bool
     */
    public static function can_view(): bool {
        global $DB, $USER;
        if (!isloggedin() || isguestuser()) {
            return false;
        }
        return report::can_view_any() || $DB->record_exists(self::TABLE, ['userid' => $USER->id]);
    }

    /**
     * What the current user may see.
     *
     * @return array|null null = no access; else role (trainer, spv, kepala), outlets (null = all) and courses
     */
    public static function access(): ?array {
        global $DB, $USER;
        if (!isloggedin() || isguestuser()) {
            return null;
        }
        $courses = report::courses();
        if ($courses) {
            return ['role' => 'trainer', 'outlets' => null, 'courses' => $courses];
        }
        $record = $DB->get_record(self::TABLE, ['userid' => $USER->id]);
        if (!$record) {
            return null;
        }
        $outlets = self::canonical(self::outlet_list($record->outlets));
        if ($record->role === self::ROLE_HEAD && !$outlets) {
            return null;
        }
        $courses = memo::without($DB->get_records_select('course', 'id <> ? AND visible = 1', [SITEID], 'sortorder ASC'));
        return ['role' => $record->role, 'outlets' => $outlets ?: null, 'courses' => $courses];
    }

    /**
     * Whether an outlet is inside an access scope.
     *
     * @param array $access from access()
     * @param string $outlet
     * @return bool
     */
    public static function in_scope(array $access, string $outlet): bool {
        return self::outlet_in($outlet, $access['outlets']);
    }

    /**
     * Employees in scope with their progress per class.
     *
     * @param stdClass[] $courses id => course
     * @param string[]|null $outlets null = all
     * @param string $position '' = all
     * @return stdClass[] userid => person (name, nik, outlet, position, lastaccess, courses, done, total, percent, status,
     *         lagging, grades, avggrade, passed, assesstotal, certs)
     */
    public static function people(array $courses, ?array $outlets, string $position = ''): array {
        global $DB, $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $courseids = array_keys($courses);
        if (!$courseids) {
            return [];
        }
        $now = time();
        $lag = self::lag_days() * DAYSECS;

        // Staff with Pantau Progres access are not counted as employees of the crew classes.
        $rows = array_filter(report::learners($courseids, false), function($r) use ($outlets, $position) {
            return self::outlet_in($r->branch, $outlets) && ($position === '' || $r->position === $position);
        });
        if (!$rows) {
            return [];
        }
        [$totals, $done] = report::progress($courseids, $now);
        $userids = array_values(array_unique(array_map(fn($r) => (int) $r->userid, $rows)));

        // Last access, NIK and when each class was joined.
        [$uinsql, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $users = $DB->get_records_select('user', "id $uinsql", $uparams, '', 'id, username, idnumber, lastaccess');
        [$cinsql, $cparams] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        $joined = [];
        $rs = $DB->get_recordset_sql("SELECT ue.id, ue.userid, e.courseid, ue.timecreated, ue.timestart
                                        FROM {user_enrolments} ue
                                        JOIN {enrol} e ON e.id = ue.enrolid
                                       WHERE ue.userid $uinsql AND e.courseid $cinsql", $uparams + $cparams);
        foreach ($rs as $r) {
            $k = $r->userid . '-' . $r->courseid;
            $t = (int) ($r->timestart ?: $r->timecreated);
            $joined[$k] = isset($joined[$k]) ? min($joined[$k], $t) : $t;
        }
        $rs->close();

        // When each person last completed a material in these classes ("tertinggal" counts from there).
        $lastdone = $DB->get_records_sql_menu("SELECT cmc.userid, MAX(cmc.timemodified)
                                                 FROM {course_modules_completion} cmc
                                                 JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
                                                WHERE cmc.userid $uinsql AND cm.course $cinsql
                                                      AND cmc.completionstate IN (:complete, :pass)
                                             GROUP BY cmc.userid",
            $uparams + $cparams + ['complete' => COMPLETION_COMPLETE, 'pass' => COMPLETION_COMPLETE_PASS]);

        // Graded quizzes and assignments per class, results and certificates.
        $assesstotals = self::assessment_totals($courseids);
        $results = [];
        foreach (report::assessments($courseids, 0, $now) as $a) {
            $results[$a->userid . '-' . $a->courseid][] = $a;
        }
        $certs = [];
        foreach ($DB->get_records_select(certificate::TABLE, "userid $uinsql AND courseid $cinsql", $uparams + $cparams, '',
                'id, userid, courseid') as $c) {
            $certs[$c->userid . '-' . $c->courseid] = true;
        }

        $people = [];
        foreach ($rows as $r) {
            $k = $r->userid . '-' . $r->courseid;
            $u = $users[$r->userid];
            $p = $people[$r->userid] ?? (object) [
                'userid' => (int) $r->userid, 'name' => fullname($r),
                'nik' => $u->idnumber !== '' ? $u->idnumber : $u->username,
                'outlet' => $r->branch, 'position' => $r->position, 'lastaccess' => (int) $u->lastaccess,
                'lastdone' => (int) ($lastdone[$r->userid] ?? 0),
                'courses' => [], 'done' => 0, 'total' => 0, 'grades' => [], 'passed' => 0, 'assesstotal' => 0,
                'certs' => 0, 'firstjoined' => PHP_INT_MAX,
            ];
            if ($p->outlet === '' && $r->branch !== '') {
                $p->outlet = $r->branch;
            }
            $c = (object) [
                'courseid' => (int) $r->courseid,
                'name' => format_string($courses[$r->courseid]->fullname, true,
                    ['context' => context_course::instance($r->courseid), 'escape' => false]),
                'done' => min($done[$k] ?? 0, $totals[$r->courseid] ?? 0),
                'total' => $totals[$r->courseid] ?? 0,
                'assesstotal' => $assesstotals[$r->courseid] ?? 0,
                'passed' => 0, 'failed' => 0, 'pending' => 0, 'grades' => [],
                'cert' => isset($certs[$k]),
                'joined' => $joined[$k] ?? 0,
            ];
            foreach ($results[$k] ?? [] as $a) {
                if ($a->status === report::PASS || $a->status === report::DONE) {
                    $c->passed++;
                } else if ($a->status === report::FAIL) {
                    $c->failed++;
                } else {
                    $c->pending++;
                }
                if ($a->grade !== null) {
                    $c->grades[] = $a->grade;
                }
            }
            $c->percent = $c->total ? (int) round($c->done * 100 / $c->total) : 0;
            $p->courses[$c->courseid] = $c;
            $p->done += $c->done;
            $p->total += $c->total;
            $p->grades = array_merge($p->grades, $c->grades);
            $p->passed += $c->passed;
            $p->assesstotal += max($c->assesstotal, $c->passed + $c->failed + $c->pending);
            $p->certs += $c->cert ? 1 : 0;
            if ($c->joined) {
                $p->firstjoined = min($p->firstjoined, $c->joined);
            }
            $people[$r->userid] = $p;
        }

        foreach ($people as $p) {
            $p->percent = $p->total ? (int) round($p->done * 100 / $p->total) : 0;
            $p->status = ($p->total && $p->done >= $p->total) ? self::COMPLETE : ($p->done ? self::INPROGRESS : self::NOTSTARTED);
            $p->avggrade = $p->grades ? array_sum($p->grades) / count($p->grades) : null;
            $joinedat = $p->firstjoined === PHP_INT_MAX ? 0 : $p->firstjoined;
            // Progress, not logging in, keeps someone on track: the last completed material (or joining).
            $active = max($p->lastdone, $joinedat);
            $p->lagging = $p->status !== self::COMPLETE && $p->total > 0 && $joinedat && $active < $now - $lag;
            uasort($p->courses, fn($a, $b) => strnatcasecmp($a->name, $b->name));
        }
        return $people;
    }

    /**
     * Number of graded quizzes and assignments per course (visible ones).
     *
     * @param int[] $courseids
     * @return int[] courseid => count
     */
    protected static function assessment_totals(array $courseids): array {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        $totals = [];
        $sql = "SELECT cm.course, COUNT(1) AS n
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module
             LEFT JOIN {quiz} q ON m.name = 'quiz' AND q.id = cm.instance
             LEFT JOIN {assign} a ON m.name = 'assign' AND a.id = cm.instance
                 WHERE cm.course $insql AND cm.visible = 1 AND cm.deletioninprogress = 0
                       AND ((m.name = 'quiz' AND q.grade > 0) OR (m.name = 'assign' AND a.grade <> 0))
              GROUP BY cm.course";
        foreach ($DB->get_records_sql($sql, $params) as $r) {
            $totals[(int) $r->course] = (int) $r->n;
        }
        return $totals;
    }

    /**
     * Summary of a group of people (an outlet or all).
     *
     * @param stdClass[] $people
     * @return stdClass count, percent, complete, notstarted, lagging, avggrade, certs
     */
    public static function summary(array $people): stdClass {
        $grades = [];
        $s = (object) ['count' => count($people), 'percent' => 0, 'complete' => 0, 'notstarted' => 0, 'lagging' => 0,
            'avggrade' => null, 'certs' => 0];
        $percents = [];
        foreach ($people as $p) {
            $percents[] = $p->percent;
            $s->complete += $p->status === self::COMPLETE ? 1 : 0;
            $s->notstarted += $p->status === self::NOTSTARTED ? 1 : 0;
            $s->lagging += $p->lagging ? 1 : 0;
            $s->certs += $p->certs;
            $grades = array_merge($grades, $p->grades);
        }
        $s->percent = $percents ? (int) round(array_sum($percents) / count($percents)) : 0;
        $s->avggrade = $grades ? array_sum($grades) / count($grades) : null;
        return $s;
    }

    /**
     * Materials completed per calendar week (Monday to Sunday, user time zone) by a group of people.
     *
     * @param stdClass[] $people userid => person, from people()
     * @param stdClass[] $courses id => course in scope
     * @param int $weeks number of weeks, the current week last
     * @return array rows with start (timestamp of the Monday) and count
     */
    public static function weekly(array $people, array $courses, int $weeks = 8): array {
        global $DB;
        $tz = \core_date::get_user_timezone_object();
        $monday = new \DateTimeImmutable('today', $tz);
        $monday = $monday->modify('-' . ((int) $monday->format('N') - 1) . ' days');
        $rows = [];
        for ($i = $weeks - 1; $i >= 0; $i--) {
            $rows[] = ['start' => $monday->modify("-$i weeks")->getTimestamp(), 'count' => 0];
        }
        $cmids = $courses ? report::tracked(array_keys($courses)) : [];
        if (!$people || !$cmids) {
            return $rows;
        }
        [$uinsql, $params] = $DB->get_in_or_equal(array_keys($people), SQL_PARAMS_NAMED, 'u');
        [$cinsql, $cparams] = $DB->get_in_or_equal(array_keys($cmids), SQL_PARAMS_NAMED, 'c');
        $params += $cparams + ['from' => $rows[0]['start'], 'complete' => COMPLETION_COMPLETE,
            'pass' => COMPLETION_COMPLETE_PASS];
        $rs = $DB->get_recordset_sql("SELECT id, timemodified
                                        FROM {course_modules_completion}
                                       WHERE userid $uinsql AND coursemoduleid $cinsql
                                             AND completionstate IN (:complete, :pass) AND timemodified >= :from", $params);
        foreach ($rs as $r) {
            for ($i = $weeks - 1; $i >= 0; $i--) {
                if ($r->timemodified >= $rows[$i]['start']) {
                    $rows[$i]['count']++;
                    break;
                }
            }
        }
        $rs->close();
        return $rows;
    }

    /**
     * Average progress per program (course category), or per class when $bycourse.
     * Each person counts once per program, with the materials of all their classes in it.
     *
     * @param stdClass[] $people from people()
     * @param stdClass[] $courses id => course in scope, in display order
     * @param bool $bycourse one row per class instead of per program
     * @return stdClass[] rows with name, people (count), percent (null = no materials or nobody)
     */
    public static function breakdown(array $people, array $courses, bool $bycourse): array {
        $groups = [];
        foreach ($courses as $c) {
            $key = $bycourse ? (int) $c->id : (int) $c->category;
            if (isset($groups[$key])) {
                continue;
            }
            if ($bycourse) {
                $name = format_string($c->fullname, true, ['context' => context_course::instance($c->id), 'escape' => false]);
            } else {
                $cat = \core_course_category::get($c->category, IGNORE_MISSING, true);
                $name = $cat ? $cat->get_formatted_name(['escape' => false]) : '';
            }
            $groups[$key] = (object) ['name' => $name, 'people' => 0, 'percents' => [], 'percent' => null];
        }
        foreach ($people as $p) {
            $sums = [];
            foreach ($p->courses as $c) {
                if (!isset($courses[$c->courseid])) {
                    continue;
                }
                $key = $bycourse ? (int) $c->courseid : (int) $courses[$c->courseid]->category;
                $sums[$key] ??= [0, 0];
                $sums[$key][0] += $c->done;
                $sums[$key][1] += $c->total;
            }
            foreach ($sums as $key => [$done, $total]) {
                $groups[$key]->people++;
                if ($total) {
                    $groups[$key]->percents[] = $done * 100 / $total;
                }
            }
        }
        foreach ($groups as $g) {
            if ($g->percents) {
                $g->percent = (int) round(array_sum($g->percents) / count($g->percents));
            }
            unset($g->percents);
        }
        return array_values($groups);
    }

    /**
     * Number of people per status, each person once: lagging comes before their own status.
     *
     * @param stdClass[] $people from people()
     * @return int[] complete, inprogress, notstarted, lagging => count
     */
    public static function status_counts(array $people): array {
        $counts = [self::COMPLETE => 0, self::INPROGRESS => 0, self::NOTSTARTED => 0, 'lagging' => 0];
        foreach ($people as $p) {
            $counts[$p->lagging ? 'lagging' : $p->status]++;
        }
        return $counts;
    }

    /**
     * People grouped by outlet.
     *
     * @param stdClass[] $people
     * @return array outlet name => people
     */
    public static function by_outlet(array $people): array {
        $outlets = [];
        foreach ($people as $p) {
            $outlets[$p->outlet][$p->userid] = $p;
        }
        return $outlets;
    }

    /**
     * Materials of a course with the completion of one employee, in course order.
     *
     * @param stdClass $course
     * @param int $userid
     * @return array rows with name, done, timecompleted
     */
    public static function materials(stdClass $course, int $userid): array {
        global $DB;
        $modinfo = get_fast_modinfo($course);
        $cms = [];
        foreach ($modinfo->get_cms() as $cm) {
            if ($cm->visible && $cm->has_view() && !$cm->deletioninprogress && catalog::is_material($cm)
                    && $cm->completion != COMPLETION_TRACKING_NONE) {
                $cms[$cm->id] = $cm;
            }
        }
        if (!$cms) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($cms), SQL_PARAMS_NAMED);
        $params += ['userid' => $userid, 'complete' => COMPLETION_COMPLETE, 'pass' => COMPLETION_COMPLETE_PASS];
        $done = $DB->get_records_select_menu('course_modules_completion',
            "coursemoduleid $insql AND userid = :userid AND completionstate IN (:complete, :pass)", $params, '',
            'coursemoduleid, timemodified');
        $rows = [];
        foreach ($cms as $cm) {
            $rows[] = ['name' => $cm->get_formatted_name(['escape' => false]), 'done' => isset($done[$cm->id]),
                'time' => (int) ($done[$cm->id] ?? 0)];
        }
        return $rows;
    }

    /**
     * Current SPV and outlet head access, for the Panel Trainer.
     *
     * @return array rows with userid, name, nik, role, outlets (label)
     */
    public static function grants(): array {
        global $DB;
        $fields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $records = $DB->get_records_sql("SELECT a.id, a.userid, a.role, a.outlets, u.username, u.idnumber, $fields
                                           FROM {" . self::TABLE . "} a
                                           JOIN {user} u ON u.id = a.userid AND u.deleted = 0
                                       ORDER BY a.role DESC, u.firstname, u.lastname");
        $rows = [];
        foreach ($records as $r) {
            $outlets = self::outlet_list($r->outlets);
            $missing = self::unknown_outlets($outlets);
            $rows[] = [
                'userid' => (int) $r->userid,
                'name' => fullname($r),
                'nik' => $r->idnumber !== '' ? $r->idnumber : $r->username,
                'role' => get_string('board_role_' . $r->role, 'local_ruangbelajar'),
                'outlets' => $outlets ? implode(', ', $outlets) : get_string('board_alloutlets', 'local_ruangbelajar'),
                // An SPV with several outlets can lose one at a time.
                'outletlist' => $r->role === self::ROLE_SPV && count($outlets) > 1
                    ? array_map(fn($o) => ['name' => $o, 'userid' => (int) $r->userid,
                        'label' => get_string('access_removeoutlet', 'local_ruangbelajar', $o),
                        'confirm' => get_string('access_removeoutlet_confirm', 'local_ruangbelajar',
                            ['outlet' => $o, 'name' => fullname($r)])], $outlets) : [],
                'hasoutletlist' => $r->role === self::ROLE_SPV && count($outlets) > 1,
                'missing' => implode(', ', $missing),
                'hasmissing' => !empty($missing),
            ];
        }
        return $rows;
    }

    /**
     * Gives an employee access. An outlet head gets one outlet (replacing an earlier one); an SPV gets all outlets
     * ('*') or collects outlets one by one.
     *
     * @param stdClass $user
     * @param string $role ROLE_SPV or ROLE_HEAD
     * @param string $outlet outlet name, or '*' for all (SPV only)
     * @return string[] the outlets now granted (empty = all)
     */
    public static function grant(stdClass $user, string $role, string $outlet): array {
        global $DB, $USER;
        $record = $DB->get_record(self::TABLE, ['userid' => $user->id]);
        $outlets = self::outlets_after($record ?: null, $role, $outlet);
        $data = (object) ['userid' => $user->id, 'role' => $role, 'outlets' => implode("\n", $outlets),
            'grantedby' => $USER->id, 'timemodified' => time()];
        if ($record) {
            $data->id = $record->id;
            $DB->update_record(self::TABLE, $data);
        } else {
            $DB->insert_record(self::TABLE, $data);
        }
        // SPV and outlet heads with access are the members of the memo class.
        memo::sync_user((int) $user->id);
        return $outlets;
    }

    /**
     * The outlets someone holds after a grant, without saving (also shown before saving).
     *
     * @param stdClass|null $record current access row
     * @param string $role ROLE_SPV or ROLE_HEAD
     * @param string $outlet outlet name, or '*' for all (SPV only)
     * @return string[] outlets (empty = all)
     */
    public static function outlets_after(?stdClass $record, string $role, string $outlet): array {
        if ($role === self::ROLE_SPV && $outlet === '*') {
            return [];
        }
        if ($role === self::ROLE_SPV && $record && $record->role === self::ROLE_SPV && self::outlet_list($record->outlets)) {
            return array_values(array_unique(array_merge(self::outlet_list($record->outlets), [$outlet])));
        }
        return [$outlet];
    }

    /**
     * Takes one outlet away from an SPV with several outlets. The last outlet is never removed this way
     * (an empty list would mean all outlets): use revoke().
     *
     * @param int $userid
     * @param string $outlet
     * @return string[]|null the outlets left, null when nothing was removed
     */
    public static function remove_outlet(int $userid, string $outlet): ?array {
        global $DB;
        $record = $DB->get_record(self::TABLE, ['userid' => $userid]);
        if (!$record || $record->role !== self::ROLE_SPV) {
            return null;
        }
        $outlets = self::outlet_list($record->outlets);
        $left = array_values(array_filter($outlets, fn($o) => branches::key($o) !== branches::key($outlet)));
        if (!$left || count($left) === count($outlets)) {
            return null;
        }
        $DB->update_record(self::TABLE, (object) ['id' => $record->id, 'outlets' => implode("\n", $left),
            'timemodified' => time()]);
        memo::sync_user($userid);
        return $left;
    }

    /**
     * Takes the access away.
     *
     * @param int $userid
     * @return bool whether there was an access
     */
    public static function revoke(int $userid): bool {
        global $DB;
        if (!$DB->record_exists(self::TABLE, ['userid' => $userid])) {
            return false;
        }
        $DB->delete_records(self::TABLE, ['userid' => $userid]);
        memo::sync_user($userid);
        return true;
    }

    /**
     * Lower-case comparison key for searching names and NIK.
     *
     * @param string $text
     * @return string
     */
    public static function search_key(string $text): string {
        return core_text::strtolower(trim($text));
    }
}
