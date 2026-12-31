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
use mod_quiz\question\display_options;
use mod_quiz\quiz_attempt;
use stdClass;

/**
 * "Mode ujian": exam settings and an anti-cheat guard for quizzes taken on personal phones.
 *
 * A quiz in exam mode gets strict settings (sequential, one question per page, shuffled answers, password read out
 * by the supervisor, answers shown only after the quiz closes). On its attempt pages a script blocks copy/paste and
 * records leaving the exam (app or tab switch, screen off); after the set number of exits the attempt is submitted,
 * in the browser and again on the server when the attempt page is opened. Everything is logged for the cheating
 * report.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class exam {

    /** Exam mode per quiz. */
    const TABLE = 'local_ruangbelajar_exam';

    /** Guard log. */
    const LOG = 'local_ruangbelajar_examlog';

    /** Events the guard may record. */
    const EVENTS = ['exit', 'copy', 'paste', 'fullscreen', 'autosubmit', 'screenshot'];

    /** Default number of exits before the attempt is submitted. */
    const DEFAULT_MAXEXITS = 3;

    /** Most log rows per attempt (protection against a looping or tampered script). */
    const MAXLOG = 300;

    /** An attempt finished in less than this share of the time limit is flagged as too fast. */
    const FASTSHARE = 0.2;

    /**
     * Removes exam-mode settings, exam guard log rows and secret-material settings of modules that no longer exist
     * (a deleted material or class). Settings travel with backup/restore, so nothing is lost.
     *
     * @return int rows removed
     */
    public static function clean_orphans(): int {
        global $DB;
        $removed = 0;
        foreach ([self::TABLE, self::LOG, watermark::TABLE] as $table) {
            $where = "NOT EXISTS (SELECT 1 FROM {course_modules} cm WHERE cm.id = {" . $table . "}.cmid)";
            $removed += $DB->count_records_select($table, $where);
            $DB->delete_records_select($table, $where);
        }
        return $removed;
    }
    /**
     * Exam settings of a quiz, or null when it is not in exam mode.
     *
     * @param int $cmid
     * @return stdClass|null
     */
    public static function get(int $cmid): ?stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['cmid' => $cmid]) ?: null;
    }

    /**
     * Puts a quiz in exam mode and applies the strict settings. A quiz without a password gets one.
     *
     * @param cm_info|stdClass $cm quiz course module (id, instance, course)
     * @param int $maxexits
     */
    public static function enable($cm, int $maxexits = self::DEFAULT_MAXEXITS): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $record = self::get((int) $cm->id);
        $data = (object) ['cmid' => $cm->id, 'maxexits' => max(0, $maxexits), 'timemodified' => time()];
        if ($record) {
            $data->id = $record->id;
            $DB->update_record(self::TABLE, $data);
        } else {
            $DB->insert_record(self::TABLE, $data);
        }

        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        $afterclose = display_options::AFTER_CLOSE;
        $marks = display_options::IMMEDIATELY_AFTER | display_options::LATER_WHILE_OPEN | display_options::AFTER_CLOSE;
        $update = [
            'id' => $quiz->id,
            'navmethod' => 'sequential',
            // All questions on one page: the guard shows them one per screen without loading a new page, so
            // full screen is kept (a browser always leaves full screen on a new page).
            'questionsperpage' => 0,
            'shuffleanswers' => 1,
            'browsersecurity' => '-',
            'overduehandling' => 'autosubmit',
            'reviewattempt' => $afterclose,
            'reviewcorrectness' => $afterclose,
            'reviewspecificfeedback' => $afterclose,
            'reviewgeneralfeedback' => $afterclose,
            'reviewrightanswer' => $afterclose,
            'reviewmarks' => $marks,
            'reviewmaxmarks' => $marks,
            'reviewoverallfeedback' => $marks,
            'timemodified' => time(),
        ];
        if (trim((string) $quiz->password) === '') {
            $update['password'] = self::random_password();
        }
        $DB->update_record('quiz', (object) $update);
        self::single_page($quiz->id);
        rebuild_course_cache((int) $cm->course, true);
    }

    /**
     * Puts all questions of a quiz on one page (new attempts; an attempt in progress keeps its layout).
     *
     * @param int $quizid
     */
    public static function single_page(int $quizid): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $DB->set_field('quiz', 'questionsperpage', 0, ['id' => $quizid]);
        if ($DB->count_records_select('quiz_slots', 'quizid = ? AND page > 1', [$quizid])) {
            quiz_repaginate_questions($quizid, 0);
        }
    }

    /**
     * Takes a quiz out of exam mode (its settings stay as they are).
     *
     * @param int $cmid
     */
    public static function disable(int $cmid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['cmid' => $cmid]);
    }

    /**
     * A new 6-digit exam password.
     *
     * @return string
     */
    public static function random_password(): string {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Gives a quiz a new password and returns it.
     *
     * @param cm_info|stdClass $cm
     * @return string
     */
    public static function new_password($cm): string {
        global $DB;
        $password = self::random_password();
        $DB->update_record('quiz', (object) ['id' => $cm->instance, 'password' => $password, 'timemodified' => time()]);
        return $password;
    }

    /**
     * Number of logged events of a kind for an attempt.
     *
     * @param int $attemptid
     * @param string $event
     * @return int
     */
    public static function count(int $attemptid, string $event = 'exit'): int {
        global $DB;
        return $DB->count_records(self::LOG, ['attemptid' => $attemptid, 'event' => $event]);
    }

    /**
     * Records an event of the guard.
     *
     * @param stdClass $attempt quiz_attempts record
     * @param int $cmid
     * @param string $event one of EVENTS
     * @param string $detail
     * @return bool false when not recorded (unknown event or too many rows)
     */
    public static function log(stdClass $attempt, int $cmid, string $event, string $detail = ''): bool {
        global $DB;
        if (!in_array($event, self::EVENTS, true)
                || $DB->count_records(self::LOG, ['attemptid' => $attempt->id]) >= self::MAXLOG) {
            return false;
        }
        $DB->insert_record(self::LOG, (object) [
            'attemptid' => $attempt->id, 'cmid' => $cmid, 'userid' => $attempt->userid, 'event' => $event,
            'detail' => \core_text::substr(clean_param($detail, PARAM_TEXT), 0, 255), 'timecreated' => time(),
        ]);
        if ($event === 'autosubmit') {
            // Submitted because of too many exits: tell the trainers and the SPV / head of the outlet (once per attempt).
            try {
                notify::exam($attempt, $cmid, 'auto', self::count((int) $attempt->id));
            } catch (\Throwable $e) {
                debugging('Exam notification not sent: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        return true;
    }

    /**
     * Submits an attempt that reached the exit limit (server side, also when the browser script was blocked).
     *
     * @param stdClass $attempt quiz_attempts record
     * @param stdClass $settings exam settings
     * @return bool whether the attempt was submitted now
     */
    public static function enforce(stdClass $attempt, stdClass $settings): bool {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        if ((int) $settings->maxexits < 1 || $attempt->state !== quiz_attempt::IN_PROGRESS
                || self::count((int) $attempt->id) < (int) $settings->maxexits) {
            return false;
        }
        $attemptobj = quiz_attempt::create($attempt->id);
        $now = time();
        $attemptobj->process_submit($now, false, null, true);
        $attemptobj->process_grade_submission($now);
        self::log($attempt, (int) $settings->cmid, 'autosubmit', 'server');
        return true;
    }

    /**
     * Graded quizzes of some courses with their exam settings, for the Panel Trainer.
     *
     * @param stdClass[] $courses
     * @return array rows: cmid, name, coursename, enabled, maxexits, password, flagged (attempts with exits)
     */
    public static function quizzes(array $courses): array {
        global $DB;
        $rows = [];
        foreach ($courses as $course) {
            $modinfo = get_fast_modinfo($course);
            foreach ($modinfo->get_instances_of('quiz') as $cm) {
                if ($cm->deletioninprogress) {
                    continue;
                }
                $quiz = $DB->get_record('quiz', ['id' => $cm->instance], 'id, grade, password, timeclose, timelimit');
                if (!$quiz || (float) $quiz->grade <= 0) {
                    continue;
                }
                $settings = self::get((int) $cm->id);
                $rows[] = [
                    'cmid' => (int) $cm->id,
                    'name' => $cm->get_formatted_name(['escape' => false]),
                    'coursename' => format_string($course->fullname, true, ['escape' => false,
                        'context' => \context_course::instance($course->id)]),
                    'enabled' => (bool) $settings,
                    'maxexits' => $settings ? (int) $settings->maxexits : self::DEFAULT_MAXEXITS,
                    'password' => (string) $quiz->password,
                    // Attempts still open now: changing the password would lock them out on a new login.
                    'running' => (int) $DB->count_records('quiz_attempts', ['quiz' => $quiz->id, 'state' => 'inprogress',
                        'preview' => 0]),
                    // Without a closing date the review never opens and abandoned attempts stay open.
                    'noclose' => (int) $quiz->timeclose === 0,
                    'timeclose' => (int) $quiz->timeclose,
                    // Without a time limit the 'too fast' flag cannot work and an exam has no end.
                    'nolimit' => (int) $quiz->timelimit === 0,
                    'timelimit' => (int) $quiz->timelimit,
                    // Moodle's quiz settings ("Tutup kuis" under timing); editing a quiz always uses that page.
                    'settingsurl' => (new \moodle_url('/course/modedit.php', ['update' => $cm->id, 'return' => 0]))->out(false),
                    'flagged' => $settings ? (int) $DB->count_records_sql("SELECT COUNT(DISTINCT attemptid) FROM {" . self::LOG
                        . "} WHERE cmid = ? AND event IN ('exit', 'autosubmit', 'copy', 'paste', 'screenshot')", [$cm->id]) : 0,
                ];
            }
        }
        return $rows;
    }

    /**
     * Cheating report of one exam: one row per (non-preview) attempt.
     *
     * @param cm_info $cm
     * @param string[]|null $outlets limit to these outlets (null = all)
     * @return array rows
     */
    public static function report(cm_info $cm, ?array $outlets): array {
        global $DB;
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], 'id, timelimit, grade, sumgrades', MUST_EXIST);
        $attempts = $DB->get_records_select('quiz_attempts', 'quiz = ? AND preview = 0', [$quiz->id],
            'timestart DESC', 'id, userid, attempt, state, timestart, timefinish, sumgrades');
        if (!$attempts) {
            return [];
        }
        $learners = [];
        foreach (report::learners([(int) $cm->course]) as $l) {
            $learners[$l->userid] = $l;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($attempts), SQL_PARAMS_NAMED);
        $counts = [];
        $rs = $DB->get_recordset_sql("SELECT " . $DB->sql_concat('attemptid', "'-'", 'event') . " AS k, attemptid, event,
                                             COUNT(1) AS n
                                        FROM {" . self::LOG . "}
                                       WHERE attemptid $insql
                                    GROUP BY attemptid, event", $params);
        foreach ($rs as $r) {
            $counts[$r->attemptid][$r->event] = (int) $r->n;
        }
        $rs->close();
        $users = $DB->get_records_list('user', 'id', array_unique(array_column($attempts, 'userid')), '',
            'id, username, idnumber, deleted, ' . implode(', ', \core_user\fields::get_name_fields()));

        $rows = [];
        foreach ($attempts as $a) {
            $l = $learners[$a->userid] ?? null;
            $outlet = $l->branch ?? '';
            if (!board::outlet_in($outlet, $outlets)) {
                continue;
            }
            $u = $users[$a->userid] ?? null;
            if (!$u || !empty($u->deleted)) {
                continue;
            }
            $c = $counts[$a->id] ?? [];
            $duration = $a->timefinish ? (int) $a->timefinish - (int) $a->timestart : 0;
            $fast = $a->timefinish && $quiz->timelimit && $duration < $quiz->timelimit * self::FASTSHARE;
            $grade = ($a->sumgrades !== null && (float) $quiz->sumgrades > 0)
                ? round((float) $a->sumgrades * (float) $quiz->grade / (float) $quiz->sumgrades, 1) : null;
            $exits = $c['exit'] ?? 0;
            $copies = ($c['copy'] ?? 0) + ($c['paste'] ?? 0);
            $auto = !empty($c['autosubmit']);
            // Screenshot keys on a laptop (PrtScn, Win+Shift+S, Cmd+Shift+3/4/5) and print: recorded, not counted as exits.
            $shots = $c['screenshot'] ?? 0;
            $rows[] = [
                'attemptid' => (int) $a->id,
                'name' => fullname($u),
                'nik' => $u->idnumber !== '' ? $u->idnumber : $u->username,
                'outlet' => $outlet,
                'attempt' => (int) $a->attempt,
                'state' => $a->state,
                'start' => (int) $a->timestart,
                'duration' => $duration,
                'grade' => $grade,
                'exits' => $exits,
                'copies' => $copies,
                'fullscreen' => $c['fullscreen'] ?? 0,
                'shots' => $shots,
                'auto' => $auto,
                'fast' => (bool) $fast,
                'flagged' => $exits > 0 || $copies > 0 || $shots > 0 || $auto || $fast,
            ];
        }
        usort($rows, fn($x, $y) => [$y['flagged'], $y['exits'] + $y['copies'] + $y['shots'], $y['start']]
            <=> [$x['flagged'], $x['exits'] + $x['copies'] + $x['shots'], $x['start']]);
        return $rows;
    }

    /**
     * Exits per user in exam-mode quizzes of a course (for Pantau Progres).
     *
     * @param int $courseid
     * @param int $userid
     * @return int[] quiz instance id => exits
     */
    public static function exits_by_quiz(int $courseid, int $userid): array {
        global $DB;
        $rows = $DB->get_records_sql("SELECT cm.instance, COUNT(l.id) AS n
                                        FROM {" . self::LOG . "} l
                                        JOIN {course_modules} cm ON cm.id = l.cmid
                                       WHERE cm.course = ? AND l.userid = ? AND l.event = 'exit'
                                    GROUP BY cm.instance", [$courseid, $userid]);
        return array_map(fn($r) => (int) $r->n, $rows);
    }
}
