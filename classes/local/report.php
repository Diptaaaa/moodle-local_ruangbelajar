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
use stdClass;

/**
 * Data of "Laporan Pelatihan": learners, assessments (quizzes and assignments), progress and certificates
 * of a period, per branch.
 *
 * Rules:
 * - Learners: users with the student role in the course ("Karyawan"); branch = their group in that course.
 * - Assessments in the period: finished quiz attempts and submitted assignments whose time falls in the period.
 *   A quiz counts with its best graded attempt; an attempt with an ungraded essay is "waiting for grading".
 *   Quizzes without a grade (practice quizzes, maximum grade 0) are left out.
 * - Progress: materials completed up to the end of the period.
 * - Certificates: issued in the period.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report {

    /** Status of an assessment. */
    public const PASS = 'pass';
    /** Status of an assessment. */
    public const FAIL = 'fail';
    /** Status of an assessment. */
    public const PENDING = 'pending';
    /** Status of an assessment without a pass grade. */
    public const DONE = 'done';

    /**
     * Courses the current user can report on, in course order.
     *
     * @return stdClass[] id => course
     */
    public static function courses(): array {
        global $DB;
        $courses = memo::without($DB->get_records_select('course', 'id <> ?', [SITEID], 'sortorder ASC'));
        return array_filter($courses, fn($c) => has_capability('local/ruangbelajar:viewreports', context_course::instance($c->id)));
    }

    /**
     * Whether the current user can open the trainer panel (in at least one course).
     *
     * @return bool
     */
    public static function can_view_any(): bool {
        if (!isloggedin() || isguestuser()) {
            return false;
        }
        if (has_capability('local/ruangbelajar:viewreports', \context_system::instance())) {
            return true;
        }
        return (bool) get_user_capability_course('local/ruangbelajar:viewreports', null, true, '', '', 1);
    }

    /**
     * Start and end of a period preset.
     *
     * @param string $preset thismonth, lastmonth, thisquarter, thissemester, thisyear, lastyear, all or custom
     * @param int $from custom start (midnight)
     * @param int $to custom end (midnight of the last day)
     * @return array [from, to (end of day)]
     */
    public static function period(string $preset, int $from = 0, int $to = 0): array {
        $now = time();
        $y = (int) userdate($now, '%Y');
        $m = (int) userdate($now, '%m');
        $tz = \core_date::get_user_timezone_object();
        $mk = function(int $year, int $month, int $day) use ($tz): int {
            return (new \DateTime(sprintf('%04d-%02d-%02d 00:00:00', $year, $month, $day), $tz))->getTimestamp();
        };
        switch ($preset) {
            case 'lastmonth':
                $start = $mk($m === 1 ? $y - 1 : $y, $m === 1 ? 12 : $m - 1, 1);
                $end = $mk($y, $m, 1) - 1;
                break;
            case 'thisquarter':
                $q = intdiv($m - 1, 3) * 3 + 1;
                $start = $mk($y, $q, 1);
                $end = ($q === 10 ? $mk($y + 1, 1, 1) : $mk($y, $q + 3, 1)) - 1;
                break;
            case 'thissemester':
                $s = $m <= 6 ? 1 : 7;
                $start = $mk($y, $s, 1);
                $end = ($s === 7 ? $mk($y + 1, 1, 1) : $mk($y, 7, 1)) - 1;
                break;
            case 'thisyear':
                $start = $mk($y, 1, 1);
                $end = $mk($y + 1, 1, 1) - 1;
                break;
            case 'lastyear':
                $start = $mk($y - 1, 1, 1);
                $end = $mk($y, 1, 1) - 1;
                break;
            case 'all':
                $start = 0;
                $end = $mk($y + 1, 1, 1) - 1;
                break;
            case 'custom':
                $start = $from;
                $end = ($to ?: $from) + DAYSECS - 1;
                if ($end < $start) {
                    [$start, $end] = [$to, $from + DAYSECS - 1];
                }
                break;
            case 'thismonth':
            default:
                $start = $mk($y, $m, 1);
                $end = ($m === 12 ? $mk($y + 1, 1, 1) : $mk($y, $m + 1, 1)) - 1;
        }
        return [$start, $end];
    }

    /**
     * Learners of the courses: one row per learner and course.
     *
     * @param int[] $courseids
     * @param bool $withstaff false = leave out SPV and outlet heads with Pantau Progres access, except in the
     *        classes of the programs for outlet heads and SPV (they are the learners there)
     * @return stdClass[] rows with userid, courseid, firstname, lastname, username, branch, position
     */
    public static function learners(array $courseids, bool $withstaff = true): array {
        global $DB;
        if (!$courseids) {
            return [];
        }
        $staff = [];
        $leadcourses = [];
        if (!$withstaff) {
            $staff = array_flip(array_map('intval', $DB->get_fieldset_select(board::TABLE, 'userid', '1 = 1')));
            if ($staff && ($lead = branches::lead_programs())) {
                [$lsql, $lparams] = $DB->get_in_or_equal($lead);
                $leadcourses = array_flip(array_map('intval', $DB->get_fieldset_select('course', 'id', "category $lsql", $lparams)));
            }
        }
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        $params['level'] = CONTEXT_COURSE;
        $params['archetype'] = 'student';
        $fields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $rows = $DB->get_records_sql("SELECT DISTINCT " . $DB->sql_concat('u.id', "'-'", 'ctx.instanceid') . " AS rowkey,
                                             u.id AS userid, ctx.instanceid AS courseid, u.username, $fields
                                        FROM {role_assignments} ra
                                        JOIN {role} r ON r.id = ra.roleid AND r.archetype = :archetype
                                        JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = :level
                                        JOIN {user} u ON u.id = ra.userid AND u.deleted = 0
                                       WHERE ctx.instanceid $insql
                                             AND EXISTS (SELECT 1 FROM {user_enrolments} ue
                                                           JOIN {enrol} e ON e.id = ue.enrolid
                                                          WHERE ue.userid = u.id AND e.courseid = ctx.instanceid)", $params);
        if ($staff) {
            $rows = array_filter($rows, fn($r) => !isset($staff[(int) $r->userid]) || isset($leadcourses[(int) $r->courseid]));
        }
        if (!$rows) {
            return [];
        }
        // Branch = group with a join key (else any group) in that course.
        [$insql2, $params2] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        $groups = $DB->get_recordset_sql("SELECT gm.id, gm.userid, g.courseid, g.name,
                                                 CASE WHEN g.enrolmentkey IS NULL OR g.enrolmentkey = '' THEN 1 ELSE 0 END AS nokey
                                            FROM {groups_members} gm
                                            JOIN {groups} g ON g.id = gm.groupid
                                           WHERE g.courseid $insql2
                                        ORDER BY nokey, g.name", $params2);
        $branch = [];
        foreach ($groups as $g) {
            $branch[$g->userid . '-' . $g->courseid] ??= $g->name;
        }
        $groups->close();
        // Position and outlet from the profile.
        $userids = array_unique(array_map(fn($r) => (int) $r->userid, $rows));
        [$uinsql, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $profile = [];
        $data = $DB->get_recordset_sql("SELECT d.id, d.userid, f.shortname, d.data
                                          FROM {user_info_data} d
                                          JOIN {user_info_field} f ON f.id = d.fieldid
                                         WHERE f.shortname IN ('posisi', 'outlet') AND d.userid $uinsql", $uparams);
        foreach ($data as $d) {
            $profile[$d->userid][$d->shortname] = trim((string) $d->data);
        }
        $data->close();
        foreach ($rows as $row) {
            $row->branch = $branch[$row->rowkey] ?? ($profile[$row->userid]['outlet'] ?? '');
            $row->position = $profile[$row->userid]['posisi'] ?? '';
        }
        return array_values($rows);
    }

    /**
     * Quiz and assignment results in the period: one row per learner and activity.
     *
     * @param int[] $courseids
     * @param int $from
     * @param int $to
     * @return stdClass[] rows with userid, courseid, cmid, name, kind (kuis/tugas), time, attempts, grade (percent or null),
     *         passpercent (or null), status
     */
    public static function assessments(array $courseids, int $from, int $to): array {
        global $DB;
        if (!$courseids) {
            return [];
        }
        $results = [];

        // Quizzes.
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        $params += ['from' => $from, 'to' => $to, 'finished' => 'finished'];
        $attempts = $DB->get_recordset_sql("SELECT qa.id, qa.quiz, qa.userid, qa.timefinish, qa.sumgrades,
                                                   q.sumgrades AS qsum, q.grade AS qgrade, q.course, q.name
                                              FROM {quiz_attempts} qa
                                              JOIN {quiz} q ON q.id = qa.quiz
                                             WHERE q.course $insql AND q.grade > 0 AND qa.preview = 0
                                                   AND qa.state = :finished AND qa.timefinish BETWEEN :from AND :to
                                          ORDER BY qa.timefinish", $params);
        $quizids = [];
        foreach ($attempts as $a) {
            $k = 'quiz-' . $a->quiz . '-' . $a->userid;
            $quizids[$a->quiz] = $a->course;
            $r = $results[$k] ?? (object) ['userid' => (int) $a->userid, 'courseid' => (int) $a->course,
                'module' => 'quiz', 'instance' => (int) $a->quiz, 'name' => $a->name, 'kind' => 'kuis',
                'time' => 0, 'attempts' => 0, 'grade' => null, 'pending' => false];
            $r->attempts++;
            $r->time = max($r->time, (int) $a->timefinish);
            if ($a->sumgrades === null) {
                $r->pending = true;
            } else if ((float) $a->qsum > 0) {
                $percent = (float) $a->sumgrades * 100 / (float) $a->qsum;
                $r->grade = $r->grade === null ? $percent : max($r->grade, $percent);
            }
            $results[$k] = $r;
        }
        $attempts->close();

        // Assignments (submitted in the period; graded or waiting).
        $params = ['from' => $from, 'to' => $to, 'submitted' => 'submitted'];
        [$insql, $inparams] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        $subs = $DB->get_recordset_sql("SELECT s.id, s.assignment, s.userid, s.timemodified, a.name, a.course,
                                               a.grade AS amax, g.grade
                                          FROM {assign_submission} s
                                          JOIN {assign} a ON a.id = s.assignment
                                     LEFT JOIN {assign_grades} g ON g.assignment = s.assignment AND g.userid = s.userid
                                               AND g.attemptnumber = s.attemptnumber
                                         WHERE a.course $insql AND s.latest = 1 AND s.status = :submitted AND s.groupid = 0
                                               AND s.timemodified BETWEEN :from AND :to", $params + $inparams);
        $assignids = [];
        foreach ($subs as $s) {
            $assignids[$s->assignment] = $s->course;
            $graded = $s->grade !== null && (float) $s->grade >= 0 && (float) $s->amax > 0;
            $results['assign-' . $s->assignment . '-' . $s->userid] = (object) [
                'userid' => (int) $s->userid, 'courseid' => (int) $s->course, 'module' => 'assign',
                'instance' => (int) $s->assignment, 'name' => $s->name, 'kind' => 'tugas',
                'time' => (int) $s->timemodified, 'attempts' => 1,
                'grade' => $graded ? (float) $s->grade * 100 / (float) $s->amax : null,
                'pending' => !$graded,
            ];
        }
        $subs->close();

        // Pass grades (gradebook) and course module ids.
        $pass = [];
        foreach (['quiz' => $quizids, 'assign' => $assignids] as $module => $ids) {
            if (!$ids) {
                continue;
            }
            [$insql, $params] = $DB->get_in_or_equal(array_keys($ids), SQL_PARAMS_NAMED);
            $params['module'] = $module;
            $items = $DB->get_records_sql("SELECT gi.iteminstance, gi.gradepass, gi.grademax, gi.grademin
                                             FROM {grade_items} gi
                                            WHERE gi.itemtype = 'mod' AND gi.itemmodule = :module AND gi.itemnumber = 0
                                                  AND gi.iteminstance $insql", $params);
            foreach ($items as $item) {
                $range = (float) $item->grademax - (float) $item->grademin;
                $pass[$module][$item->iteminstance] = ((float) $item->gradepass > 0 && $range > 0)
                    ? ((float) $item->gradepass - (float) $item->grademin) * 100 / $range : null;
            }
            $cms = $DB->get_records_sql("SELECT cm.instance, cm.id
                                           FROM {course_modules} cm
                                           JOIN {modules} m ON m.id = cm.module AND m.name = :module
                                          WHERE cm.instance $insql", $params);
            foreach ($cms as $cm) {
                $pass['cm'][$module][$cm->instance] = (int) $cm->id;
            }
        }
        foreach ($results as $r) {
            $r->cmid = $pass['cm'][$r->module][$r->instance] ?? 0;
            $r->passpercent = $pass[$r->module][$r->instance] ?? null;
            if ($r->grade === null) {
                $r->status = self::PENDING;
            } else if ($r->passpercent === null) {
                $r->status = self::DONE;
            } else {
                $r->status = $r->grade + 0.00001 >= $r->passpercent ? self::PASS : self::FAIL;
            }
            if ($r->grade !== null) {
                $r->grade = round($r->grade, 1);
            }
        }
        usort($results, fn($a, $b) => $b->time <=> $a->time);
        return $results;
    }

    /**
     * Materials completed up to a time, per learner and course.
     *
     * @param int[] $courseids
     * @param int $to
     * @return array [totals courseid => number of tracked materials, done "userid-courseid" => count]
     */
    public static function progress(array $courseids, int $to): array {
        global $DB;
        $totals = array_fill_keys($courseids, 0);
        $cmids = self::tracked($courseids);
        foreach ($cmids as $courseid) {
            $totals[$courseid]++;
        }
        $done = [];
        if ($cmids) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($cmids), SQL_PARAMS_NAMED);
            $params += ['to' => $to, 'complete' => COMPLETION_COMPLETE, 'pass' => COMPLETION_COMPLETE_PASS];
            $rs = $DB->get_recordset_sql("SELECT id, userid, coursemoduleid
                                            FROM {course_modules_completion}
                                           WHERE coursemoduleid $insql AND completionstate IN (:complete, :pass)
                                                 AND timemodified <= :to", $params);
            foreach ($rs as $r) {
                $k = $r->userid . '-' . $cmids[$r->coursemoduleid];
                $done[$k] = ($done[$k] ?? 0) + 1;
            }
            $rs->close();
        }
        return [$totals, $done];
    }

    /**
     * Materials that count for progress: visible, with completion tracking.
     *
     * @param int[] $courseids
     * @return int[] cmid => courseid
     */
    public static function tracked(array $courseids): array {
        $cmids = [];
        foreach ($courseids as $courseid) {
            foreach (get_fast_modinfo(get_course($courseid))->get_cms() as $cm) {
                if ($cm->visible && $cm->has_view() && !$cm->deletioninprogress && catalog::is_material($cm)
                        && $cm->completion != COMPLETION_TRACKING_NONE) {
                    $cmids[$cm->id] = (int) $courseid;
                }
            }
        }
        return $cmids;
    }

    /**
     * Certificates issued in the period.
     *
     * @param int[] $courseids
     * @param int $from
     * @param int $to
     * @return stdClass[]
     */
    public static function certificates(array $courseids, int $from, int $to): array {
        global $DB;
        if (!$courseids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        $params += ['from' => $from, 'to' => $to];
        $fields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        return array_values($DB->get_records_sql("SELECT c.*, u.username, $fields
                                                     FROM {" . certificate::TABLE . "} c
                                                     JOIN {user} u ON u.id = c.userid AND u.deleted = 0
                                                    WHERE c.courseid $insql AND c.timeissued BETWEEN :from AND :to
                                                 ORDER BY c.timeissued DESC", $params));
    }

    /**
     * Work waiting for the trainer: quiz attempts with ungraded essays and assignment submissions without a grade.
     *
     * @param stdClass[] $courses
     * @param int|null $userid whose grading rights count (null = current user)
     * @return array rows with cmid, name, coursename, kind, count, url
     */
    public static function to_grade(array $courses, ?int $userid = null): array {
        global $DB;
        if (!$courses) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($courses), SQL_PARAMS_NAMED);
        $rows = [];
        $quizzes = $DB->get_records_sql("SELECT q.id, q.name, q.course, COUNT(qa.id) AS n
                                           FROM {quiz} q
                                           JOIN {quiz_attempts} qa ON qa.quiz = q.id AND qa.state = 'finished'
                                                AND qa.preview = 0 AND qa.sumgrades IS NULL
                                          WHERE q.course $insql
                                       GROUP BY q.id, q.name, q.course", $params);
        foreach ($quizzes as $q) {
            $cm = get_coursemodule_from_instance('quiz', $q->id, $q->course);
            if ($cm && has_capability('mod/quiz:grade', \context_module::instance($cm->id), $userid)) {
                $rows[] = ['cmid' => $cm->id, 'name' => format_string($q->name, true, ['escape' => false]), 'kind' => 'kuis',
                    'coursename' => format_string($courses[$q->course]->fullname, true, ['escape' => false]), 'count' => (int) $q->n,
                    'url' => (new \moodle_url('/mod/quiz/report.php', ['id' => $cm->id, 'mode' => 'grading']))->out(false)];
            }
        }
        $assigns = $DB->get_records_sql("SELECT a.id, a.name, a.course, COUNT(s.id) AS n
                                           FROM {assign} a
                                           JOIN {assign_submission} s ON s.assignment = a.id AND s.latest = 1
                                                AND s.status = 'submitted' AND s.groupid = 0
                                      LEFT JOIN {assign_grades} g ON g.assignment = a.id AND g.userid = s.userid
                                                AND g.attemptnumber = s.attemptnumber
                                          WHERE a.course $insql AND a.grade <> 0
                                                AND (g.id IS NULL OR g.grade IS NULL OR g.grade < 0
                                                     OR g.timemodified < s.timemodified)
                                       GROUP BY a.id, a.name, a.course", $params);
        foreach ($assigns as $a) {
            $cm = get_coursemodule_from_instance('assign', $a->id, $a->course);
            if ($cm && has_capability('mod/assign:grade', \context_module::instance($cm->id), $userid)) {
                $rows[] = ['cmid' => $cm->id, 'name' => format_string($a->name, true, ['escape' => false]), 'kind' => 'tugas',
                    'coursename' => format_string($courses[$a->course]->fullname, true, ['escape' => false]), 'count' => (int) $a->n,
                    'url' => (new \moodle_url('/mod/assign/view.php', ['id' => $cm->id, 'action' => 'grading']))->out(false)];
            }
        }
        return $rows;
    }
}
