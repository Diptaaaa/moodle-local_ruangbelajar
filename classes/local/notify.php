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

use cm_info;
use moodle_url;
use stdClass;

/**
 * Notifications (bell): who gets what, scoped by outlet.
 *
 * PIC/Trainers get everything; SPV and outlet heads only their outlets (Pantau Progres access).
 * Instant: new material / class, exam flagged, secret material PrtScn / print / save, certificate.
 * Scheduled: morning summary (07:00), unread memo reminder, weekly "falling behind" reminder (Monday 07:00).
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notify {
    /** Things already announced (no personal data: kind + item id). */
    const LOG = 'local_ruangbelajar_notelog';

    /** Names listed in one message before "and N more". */
    const MAXNAMES = 10;

    /** Days after sign-up before "not in a class yet" is reported. */
    const NOTJOINED_DAYS = 3;

    /** Days after a memo before unread members are reminded. */
    const MEMO_DAYS = 2;

    /**
     * PIC/Trainers: users with the report capability (in a course, or site-wide when no course is given).
     *
     * @param int|null $courseid
     * @return int[] user ids
     */
    public static function trainers(?int $courseid = null): array {
        $context = $courseid ? \context_course::instance($courseid) : \context_system::instance();
        $users = get_users_by_capability($context, 'local/ruangbelajar:viewreports', 'u.id, u.suspended');
        return array_values(array_map(fn($u) => (int) $u->id,
            array_filter($users, fn($u) => empty($u->suspended))));
    }

    /**
     * SPV and outlet heads, with their outlets (null = all outlets).
     *
     * @return array userid => string[]|null
     */
    public static function heads(): array {
        global $DB;
        $heads = [];
        foreach ($DB->get_records(board::TABLE) as $r) {
            $outlets = board::outlet_list($r->outlets);
            if ($r->role === board::ROLE_HEAD && !$outlets) {
                continue;
            }
            $heads[(int) $r->userid] = $outlets ?: null;
        }
        return $heads;
    }

    /**
     * Who should hear about something in one outlet: the trainers and the SPV / heads of that outlet.
     *
     * @param string $outlet
     * @param int|null $courseid limits the trainers to those of this course
     * @return int[]
     */
    public static function for_outlet(string $outlet, ?int $courseid = null): array {
        $ids = self::trainers($courseid);
        foreach (self::heads() as $userid => $outlets) {
            if (board::outlet_in($outlet, $outlets)) {
                $ids[] = $userid;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * The "Outlet" profile field of a user.
     *
     * @param int $userid
     * @return string
     */
    public static function outlet_of(int $userid): string {
        global $DB;
        return trim((string) $DB->get_field_sql("SELECT d.data FROM {user_info_data} d
                                                   JOIN {user_info_field} f ON f.id = d.fieldid
                                                  WHERE f.shortname = 'outlet' AND d.userid = ?", [$userid]));
    }

    /**
     * Whether something was announced before; records it when not.
     *
     * @param string $kind
     * @param int $itemid
     * @return bool true the first time
     */
    public static function first(string $kind, int $itemid): bool {
        global $DB;
        if ($DB->record_exists(self::LOG, ['kind' => $kind, 'itemid' => $itemid])) {
            return false;
        }
        $DB->insert_record(self::LOG, (object) ['kind' => $kind, 'itemid' => $itemid, 'timecreated' => time()]);
        return true;
    }

    /**
     * Send one bell notification, written in the reader's language.
     *
     * @param int $userid
     * @param string $provider message provider of this plugin
     * @param callable $build fn(): array [subject, body, moodle_url, link label] (called in the reader's language)
     * @param int $courseid
     * @return bool
     */
    public static function send(int $userid, string $provider, callable $build, int $courseid = SITEID): bool {
        $user = \core_user::get_user($userid, 'id, lang, deleted, suspended');
        if (!$user || $user->deleted || $user->suspended) {
            return false;
        }
        $current = current_language();
        force_current_language($user->lang ?: $current);
        try {
            [$subject, $body, $url, $urlname] = $build();
        } finally {
            force_current_language($current);
        }
        $message = new \core\message\message();
        $message->component = 'local_ruangbelajar';
        $message->name = $provider;
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $userid;
        $message->subject = $subject;
        $message->fullmessage = $body;
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = nl2br(s($body));
        $message->smallmessage = $subject;
        $message->notification = 1;
        $message->contexturl = $url->out(false);
        $message->contexturlname = $urlname;
        $message->courseid = $courseid;
        return (bool) message_send($message);
    }

    /**
     * Names as one line: "A (Melati), B (Kenanga) and 3 more".
     *
     * @param array $rows each with name and outlet
     * @return string
     */
    protected static function names(array $rows): string {
        $shown = array_map(fn($r) => $r['name'] . ($r['outlet'] !== '' ? ' (' . $r['outlet'] . ')' : ''),
            array_slice($rows, 0, self::MAXNAMES));
        $more = count($rows) - count($shown);
        return implode(', ', $shown) . ($more > 0 ? ' ' . get_string('notify_more', 'local_ruangbelajar', $more) : '');
    }

    /**
     * Whether the user is a learner here (not a trainer of the course).
     *
     * @param int $userid
     * @param int $courseid
     * @return bool
     */
    protected static function is_learner(int $userid, int $courseid): bool {
        return !has_capability('local/ruangbelajar:viewreports', \context_course::instance($courseid), $userid);
    }

    // ---------- Instant ----------

    /**
     * A material became visible in a class: tell its learners (once per material).
     *
     * @param cm_info $cm
     */
    public static function new_material(cm_info $cm): void {
        global $CFG;
        if (!$cm->visible || $cm->deletioninprogress || memo::is_memo_course((int) $cm->course)
                || !catalog::is_material($cm) || $cm->completion == COMPLETION_TRACKING_NONE
                || !self::first('material', (int) $cm->id)) {
            return;
        }
        require_once($CFG->libdir . '/enrollib.php');
        $course = $cm->get_course();
        $coursename = format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]);
        $name = $cm->get_formatted_name(['escape' => false]);
        $url = new moodle_url('/local/ruangbelajar/course.php', ['id' => $course->id]);
        $users = get_enrolled_users(\context_course::instance($course->id), '', 0, 'u.id', null, 0, 0, true);
        foreach ($users as $u) {
            if (!self::is_learner((int) $u->id, (int) $course->id)) {
                continue;
            }
            self::send((int) $u->id, 'newcontent', fn() => [
                get_string('notify_material_subject', 'local_ruangbelajar', ['course' => $coursename, 'name' => $name]),
                get_string('notify_material_body', 'local_ruangbelajar', ['course' => $coursename, 'name' => $name]),
                $url, get_string('notify_openclass', 'local_ruangbelajar'),
            ], (int) $course->id);
        }
    }

    /**
     * A new visible class: tell the SPV and outlet heads (once per class).
     *
     * @param stdClass $course
     */
    public static function new_course(stdClass $course): void {
        if (empty($course->visible) || $course->id == SITEID || memo::is_memo_course((int) $course->id)
                || !self::first('course', (int) $course->id)) {
            return;
        }
        $coursename = format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]);
        $url = new moodle_url('/local/ruangbelajar/progressboard.php');
        // Only heads/SPV with an outlet of the class's brand hear about it (an SPV for all outlets always).
        $brand = brands::of_course((int) $course->id);
        foreach (self::heads() as $userid => $outlets) {
            if ($outlets !== null && !array_filter($outlets, fn($o) => brands::fits($brand, brands::of_branch($o)))) {
                continue;
            }
            self::send($userid, 'newcontent', fn() => [
                get_string('notify_course_subject', 'local_ruangbelajar', $coursename),
                get_string('notify_course_body', 'local_ruangbelajar', $coursename),
                $url, get_string('board_title', 'local_ruangbelajar'),
            ]);
        }
    }

    /**
     * Pantau Progres access was given: tell the person what they can now see.
     *
     * @param int $userid
     * @param string $role board::ROLE_SPV or board::ROLE_HEAD
     * @param string[] $outlets empty = all
     */
    public static function access_granted(int $userid, string $role, array $outlets): void {
        $url = new moodle_url('/local/ruangbelajar/progressboard.php');
        self::send($userid, 'newcontent', fn() => [
            get_string('notify_access_subject', 'local_ruangbelajar'),
            get_string('notify_access_body', 'local_ruangbelajar', [
                'role' => get_string('board_role_' . $role, 'local_ruangbelajar'),
                'outlets' => $outlets ? implode(', ', $outlets) : get_string('board_alloutlets', 'local_ruangbelajar'),
            ]),
            $url, get_string('board_title', 'local_ruangbelajar'),
        ]);
    }

    /**
     * An exam attempt was flagged: submitted automatically after too many exits, or finished too fast.
     *
     * @param stdClass $attempt quiz_attempts record
     * @param int $cmid
     * @param string $reason auto or fast
     * @param int $value exits (auto) or minutes (fast)
     */
    public static function exam(stdClass $attempt, int $cmid, string $reason, int $value): void {
        global $DB;
        if (!self::first('exam' . $reason, (int) $attempt->id)) {
            return;
        }
        $cm = get_coursemodule_from_id('quiz', $cmid, 0, false, IGNORE_MISSING);
        $user = $DB->get_record('user', ['id' => $attempt->userid]);
        if (!$cm || !$user) {
            return;
        }
        $outlet = self::outlet_of((int) $user->id);
        $a = ['name' => fullname($user), 'outlet' => $outlet !== '' ? $outlet : '–', 'quiz' => format_string($cm->name),
            'value' => $value];
        $url = new moodle_url('/local/ruangbelajar/examreport.php', ['cmid' => $cmid]);
        foreach (self::for_outlet($outlet, (int) $cm->course) as $userid) {
            if ($userid == $user->id) {
                continue;
            }
            self::send($userid, 'examalert', fn() => [
                get_string('notify_exam_subject', 'local_ruangbelajar', $a),
                get_string('notify_exam_' . $reason, 'local_ruangbelajar', $a),
                $url, get_string('exam_report_title', 'local_ruangbelajar'),
            ], (int) $cm->course);
        }
    }

    /**
     * PrtScn, print or save on a secret material (the caller keeps it to once per person and material per hour).
     *
     * @param int $cmid
     * @param int $userid who did it
     * @param string $event printscreen, print or save
     */
    public static function shield(int $cmid, int $userid, string $event): void {
        global $DB;
        $cm = get_coursemodule_from_id('', $cmid, 0, false, IGNORE_MISSING);
        $user = $DB->get_record('user', ['id' => $userid]);
        if (!$cm || !$user) {
            return;
        }
        $outlet = self::outlet_of($userid);
        $name = $DB->get_field($cm->modname, 'name', ['id' => $cm->instance]);
        $url = new moodle_url('/local/ruangbelajar/secretreport.php', ['cmid' => $cmid]);
        foreach (self::for_outlet($outlet, (int) $cm->course) as $to) {
            if ($to == $userid) {
                continue;
            }
            self::send($to, 'shieldalert', fn() => [
                get_string('notify_shield_subject', 'local_ruangbelajar', fullname($user)),
                get_string('notify_shield_body', 'local_ruangbelajar', ['name' => fullname($user),
                    'outlet' => $outlet !== '' ? $outlet : '–', 'material' => format_string($name),
                    'event' => get_string('shield_col_' . $event, 'local_ruangbelajar')]),
                $url, get_string('shield_report_title', 'local_ruangbelajar'),
            ], (int) $cm->course);
        }
    }

    /**
     * A certificate was issued: congratulate the learner, tell the SPV / head of their outlet.
     *
     * @param stdClass $record certificate record
     * @param stdClass $course
     */
    public static function certificate(stdClass $record, stdClass $course): void {
        global $DB;
        $user = $DB->get_record('user', ['id' => $record->userid]);
        if (!$user) {
            return;
        }
        $coursename = format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]);
        $outlet = self::outlet_of((int) $user->id);
        self::send((int) $user->id, 'certificate', fn() => [
            get_string('notify_cert_subject', 'local_ruangbelajar', $coursename),
            get_string('notify_cert_body', 'local_ruangbelajar', $coursename),
            new moodle_url('/local/ruangbelajar/progress.php'), get_string('progress_title', 'local_ruangbelajar'),
        ], (int) $course->id);
        $a = ['name' => fullname($user), 'outlet' => $outlet !== '' ? $outlet : '–', 'course' => $coursename];
        foreach (self::heads() as $userid => $outlets) {
            if ($userid == $user->id || !board::outlet_in($outlet, $outlets)) {
                continue;
            }
            self::send($userid, 'certificate', fn() => [
                get_string('notify_certhead_subject', 'local_ruangbelajar', $a),
                get_string('notify_certhead_body', 'local_ruangbelajar', $a),
                new moodle_url('/local/ruangbelajar/progressboard.php', ['outlet' => $outlet]),
                get_string('board_title', 'local_ruangbelajar'),
            ], (int) $course->id);
        }
    }

    // ---------- Scheduled ----------

    /**
     * Learner rows (name, outlet) of users.
     *
     * @param array $users records with id, firstname, lastname, ... (name fields)
     * @return array userid => [name, outlet]
     */
    protected static function rows(array $users): array {
        $rows = [];
        foreach ($users as $u) {
            $rows[(int) $u->id] = ['name' => fullname($u), 'outlet' => self::outlet_of((int) $u->id)];
        }
        return $rows;
    }

    /**
     * Morning summary of the last 24 hours, plus the unread memo reminders.
     *
     * @param int|null $now
     * @return int notifications sent
     */
    public static function daily(?int $now = null): int {
        global $DB;
        $now = $now ?? time();
        $since = $now - DAYSECS;
        $fields = 'u.id, ' . implode(', ', array_map(fn($f) => 'u.' . $f, \core_user\fields::get_name_fields()));
        $memocourse = memo::course_id();

        // 1. New accounts from the sign-up page.
        $signups = self::rows($DB->get_records_sql("SELECT $fields FROM {user} u
                                                      JOIN {user_preferences} p ON p.userid = u.id AND p.name = ?
                                                     WHERE u.deleted = 0 AND u.timecreated >= ?
                                                  ORDER BY u.timecreated", [accounts::PREF_SIGNUP, $since]));
        // 2. Joined a class (enrolments of the last day, not the memo class).
        $joined = [];
        $rs = $DB->get_recordset_sql("SELECT ue.id AS ueid, e.courseid, $fields
                                        FROM {user_enrolments} ue
                                        JOIN {enrol} e ON e.id = ue.enrolid
                                        JOIN {user} u ON u.id = ue.userid AND u.deleted = 0
                                       WHERE ue.timecreated >= ? AND e.courseid <> ? AND e.courseid <> ?
                                    ORDER BY ue.timecreated", [$since, SITEID, $memocourse]);
        $coursenames = [];
        foreach ($rs as $r) {
            if (!self::is_learner((int) $r->id, (int) $r->courseid)) {
                continue;
            }
            $coursenames[$r->courseid] ??= format_string((string) $DB->get_field('course', 'fullname', ['id' => $r->courseid]));
            // The outlet is the branch group they joined in that class (the profile may still be empty or old).
            $branch = (string) $DB->get_field_sql("SELECT g.name FROM {groups} g
                                                     JOIN {groups_members} gm ON gm.groupid = g.id
                                                    WHERE g.courseid = ? AND gm.userid = ?
                                                          AND g.enrolmentkey IS NOT NULL AND g.enrolmentkey <> ''",
                [$r->courseid, $r->id], IGNORE_MULTIPLE);
            $joined[] = ['userid' => (int) $r->id, 'name' => fullname($r),
                'outlet' => $branch !== '' ? $branch : self::outlet_of((int) $r->id),
                'course' => $coursenames[$r->courseid], 'courseid' => (int) $r->courseid];
        }
        $rs->close();
        // 3. Signed up more than 3 days ago (last 30 days) and still in no class.
        $notjoined = self::rows($DB->get_records_sql("SELECT $fields FROM {user} u
                                                        JOIN {user_preferences} p ON p.userid = u.id AND p.name = ?
                                                       WHERE u.deleted = 0 AND u.suspended = 0
                                                             AND u.timecreated < ? AND u.timecreated >= ?
                                                             AND NOT EXISTS (SELECT 1 FROM {user_enrolments} ue
                                                                               JOIN {enrol} e ON e.id = ue.enrolid
                                                                              WHERE ue.userid = u.id AND e.courseid <> ?)
                                                    ORDER BY u.timecreated",
            [accounts::PREF_SIGNUP, $now - self::NOTJOINED_DAYS * DAYSECS, $now - 30 * DAYSECS, $memocourse]));

        $sent = 0;
        $trainers = self::trainers();
        $recipients = array_fill_keys($trainers, null) + self::heads();
        foreach ($recipients as $userid => $outlets) {
            $istrainer = in_array($userid, $trainers, true);
            $inscope = fn(array $r) => board::outlet_in($r['outlet'], $outlets);
            $s = array_values(array_filter($signups, $inscope));
            $j = array_values(array_filter($joined, $inscope));
            $n = array_values(array_filter($notjoined, $inscope));
            $grading = 0;
            if ($istrainer) {
                $courses = array_filter(memo::without($DB->get_records_select('course', 'id <> ?', [SITEID])),
                    fn($c) => has_capability('local/ruangbelajar:viewreports', \context_course::instance($c->id), $userid));
                $grading = array_sum(array_column(report::to_grade($courses, $userid), 'count'));
            }
            if (!$s && !$j && !$n && !$grading) {
                continue;
            }
            $url = new moodle_url($istrainer ? '/local/ruangbelajar/trainer.php' : '/local/ruangbelajar/progressboard.php');
            $ok = self::send($userid, 'digest', function() use ($s, $j, $n, $grading, $url, $istrainer) {
                $str = fn(string $k, $a = null) => get_string($k, 'local_ruangbelajar', $a);
                $lines = [];
                if ($s) {
                    $lines[] = $str('notify_digest_signups', count($s)) . ': ' . self::names($s);
                }
                if ($j) {
                    $bycourse = [];
                    foreach ($j as $r) {
                        $bycourse[$r['course']][] = $r;
                    }
                    foreach ($bycourse as $course => $rows) {
                        $lines[] = $str('notify_digest_joined', ['count' => count($rows), 'course' => $course]) . ': '
                            . self::names($rows);
                    }
                }
                if ($n) {
                    $lines[] = $str('notify_digest_notjoined', ['count' => count($n), 'days' => self::NOTJOINED_DAYS]) . ': '
                        . self::names($n);
                }
                if ($grading) {
                    $lines[] = $str('notify_digest_grading', $grading);
                }
                $parts = array_filter([
                    $s ? $str('notify_digest_part_signups', count($s)) : '',
                    $j ? $str('notify_digest_part_joined', count(array_unique(array_column($j, 'userid')))) : '',
                    $n ? $str('notify_digest_part_notjoined', count($n)) : '',
                    $grading ? $str('notify_digest_part_grading', $grading) : '',
                ]);
                return [$str('notify_digest_subject', implode(', ', $parts)), implode("\n", $lines), $url,
                    $str($istrainer ? 'trainer_title' : 'board_title')];
            });
            $sent += $ok ? 1 : 0;
        }
        return $sent + self::memo_reminders($now);
    }

    /**
     * Memos older than 2 days (and less than 2 weeks): remind who has not read them, tell the trainers how many.
     * Each memo is reminded once.
     *
     * @param int $now
     * @return int notifications sent
     */
    public static function memo_reminders(int $now): int {
        global $DB;
        $courseid = memo::course_id();
        if (!$courseid) {
            return 0;
        }
        $sent = 0;
        $modinfo = get_fast_modinfo($courseid);
        foreach ($modinfo->get_cms() as $cm) {
            if (!$cm->visible || $cm->deletioninprogress || $cm->added > $now - self::MEMO_DAYS * DAYSECS
                    || $cm->added < $now - 14 * DAYSECS) {
                continue;
            }
            $audience = memo::audience($cm);
            if (!$audience || !self::first('memo', (int) $cm->id)) {
                continue;
            }
            [$insql, $params] = $DB->get_in_or_equal(array_keys($audience), SQL_PARAMS_NAMED);
            $params += ['cmid' => $cm->id, 'complete' => COMPLETION_COMPLETE, 'pass' => COMPLETION_COMPLETE_PASS];
            $read = array_flip($DB->get_fieldset_select('course_modules_completion', 'userid',
                "coursemoduleid = :cmid AND userid $insql AND completionstate IN (:complete, :pass)", $params));
            $unread = array_diff_key($audience, $read);
            if (!$unread) {
                continue;
            }
            $title = $cm->get_formatted_name(['escape' => false]);
            $url = new moodle_url('/local/ruangbelajar/memo.php', ['id' => $cm->id]);
            foreach ($unread as $u) {
                $sent += self::send((int) $u->id, 'memoreminder', fn() => [
                    get_string('notify_memo_subject', 'local_ruangbelajar', $title),
                    get_string('notify_memo_body', 'local_ruangbelajar', $title),
                    $url, get_string('memo_title', 'local_ruangbelajar'),
                ], $courseid) ? 1 : 0;
            }
            $a = ['title' => $title, 'unread' => count($unread), 'total' => count($audience)];
            foreach (self::trainers() as $userid) {
                $sent += self::send($userid, 'memoreminder', fn() => [
                    get_string('notify_memorecap_subject', 'local_ruangbelajar', $a),
                    get_string('notify_memorecap_body', 'local_ruangbelajar', $a),
                    $url, get_string('memo_title', 'local_ruangbelajar'),
                ], $courseid) ? 1 : 0;
            }
        }
        return $sent;
    }

    /**
     * Monday: remind learners who fall behind, and give the SPV / heads the list for their outlets.
     *
     * @return int notifications sent
     */
    public static function weekly(): int {
        global $DB;
        $courses = memo::without($DB->get_records_select('course', 'id <> ? AND visible = 1', [SITEID], 'sortorder ASC'));
        $lagging = array_filter(board::people($courses, null), fn($p) => $p->lagging);
        if (!$lagging) {
            return 0;
        }
        $sent = 0;
        $url = new moodle_url('/local/ruangbelajar/index.php');
        foreach ($lagging as $p) {
            $sent += self::send((int) $p->userid, 'lagging', fn() => [
                get_string('notify_lag_subject', 'local_ruangbelajar'),
                get_string('notify_lag_body', 'local_ruangbelajar', ['percent' => $p->percent, 'days' => board::lag_days()]),
                $url, get_string('pluginname', 'local_ruangbelajar'),
            ]) ? 1 : 0;
        }
        $rows = array_map(fn($p) => ['name' => $p->name, 'outlet' => $p->outlet], $lagging);
        foreach (self::heads() as $userid => $outlets) {
            $mine = array_values(array_filter($rows, fn($r) => board::outlet_in($r['outlet'], $outlets)));
            if (!$mine) {
                continue;
            }
            $sent += self::send($userid, 'lagging', fn() => [
                get_string('notify_laghead_subject', 'local_ruangbelajar', count($mine)),
                get_string('notify_laghead_body', 'local_ruangbelajar', ['count' => count($mine),
                    'days' => board::lag_days()]) . ' ' . self::names($mine),
                new moodle_url('/local/ruangbelajar/progressboard.php'), get_string('board_title', 'local_ruangbelajar'),
            ]) ? 1 : 0;
        }
        return $sent;
    }
}
