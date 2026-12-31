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

namespace local_ruangbelajar;

use core\hook\navigation\primary_extend;
use core\hook\output\before_http_headers;
use moodle_url;
use navigation_node;

/**
 * Hook callbacks for local_ruangbelajar.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_callbacks {
    /**
     * Puts "Ruang Belajar" first in the top navigation for logged-in users.
     *
     * @param primary_extend $hook
     */
    public static function primary_extend(primary_extend $hook): void {
        if (during_initial_install() || !isloggedin() || isguestuser()) {
            return;
        }
        $primary = $hook->get_primaryview();
        $node = navigation_node::create(
            get_string('pluginname', 'local_ruangbelajar'),
            new moodle_url('/local/ruangbelajar/index.php'),
            navigation_node::TYPE_ROOTNODE,
            null,
            'local_ruangbelajar'
        );
        $keys = $primary->get_children_key_list();
        $first = $keys ? reset($keys) : null;
        $primary->add_node($node, $first);

        // "Progres Saya" right after it.
        $progress = navigation_node::create(
            get_string('progress_title', 'local_ruangbelajar'),
            new moodle_url('/local/ruangbelajar/progress.php'),
            navigation_node::TYPE_ROOTNODE,
            null,
            'local_ruangbelajar_progress'
        );
        $primary->add_node($progress, $first);

        // "Pantau Progres" for PIC/Trainers, SPV and outlet heads with access.
        if (\local_ruangbelajar\local\board::can_view()) {
            $board = navigation_node::create(
                get_string('board_title', 'local_ruangbelajar'),
                new moodle_url('/local/ruangbelajar/progressboard.php'),
                navigation_node::TYPE_ROOTNODE,
                null,
                'local_ruangbelajar_board'
            );
            $primary->add_node($board, $first);
        }

        // "Panel Trainer" for PIC/Trainers.
        if (\local_ruangbelajar\local\report::can_view_any()) {
            $trainer = navigation_node::create(
                get_string('trainer_title', 'local_ruangbelajar'),
                new moodle_url('/local/ruangbelajar/trainer.php'),
                navigation_node::TYPE_ROOTNODE,
                null,
                'local_ruangbelajar_trainer'
            );
            $primary->add_node($trainer, $first);
        }

        // "Memo" for its members and the PIC/Trainers, with the number of unread memos; last of our items, so it sits
        // just before "Site administration".
        if (\local_ruangbelajar\local\memo::course_id()
                && (\local_ruangbelajar\local\memo::can_read() || \local_ruangbelajar\local\memo::can_write())) {
            $unread = \local_ruangbelajar\local\memo::unread_count();
            $memo = navigation_node::create(
                $unread ? get_string('memo_navunread', 'local_ruangbelajar', $unread) : get_string('memo_nav', 'local_ruangbelajar'),
                new moodle_url('/local/ruangbelajar/memo.php'),
                navigation_node::TYPE_ROOTNODE,
                null,
                'local_ruangbelajar_memo'
            );
            $primary->add_node($memo, $first);
        }
    }

    /**
     * Adds the "Learner view | Moodle page" switch next to the title of a Moodle course page,
     * for people who can manage the course.
     *
     * @param before_http_headers $hook
     */
    public static function before_http_headers(before_http_headers $hook): void {
        global $PAGE;
        if (during_initial_install() || !isloggedin() || isguestuser()) {
            return;
        }
        // Faster page changes: prefetch of read-only Ruang Belajar pages and a loading bar (every page).
        $PAGE->requires->js_call_amd('local_ruangbelajar/navspeed', 'init');
        // Watermark on Moodle's own content pages (secret files and videos go to the Ruang Belajar player instead).
        \local_ruangbelajar\local\watermark::on_page();
        if (in_array($PAGE->pagetype, ['mod-quiz-attempt', 'mod-quiz-summary'], true)) {
            self::exam_guard();
            return;
        }
        if ($PAGE->pagetype === 'mod-quiz-view') {
            self::exam_autosubmit_notice();
            return;
        }
        if (strpos($PAGE->pagetype, 'course-view-') !== 0 || empty($PAGE->course->id) || $PAGE->course->id == SITEID) {
            return;
        }
        $html = \local_ruangbelajar\local\catalog::view_switch($PAGE->course, 'moodle');
        if ($html !== '') {
            $PAGE->add_header_action($html);
        }
    }

    /**
     * Back on the quiz page after the guard submitted the attempt (exit limit reached): say so once, instead of only
     * Moodle's "Upaya diajukan".
     */
    protected static function exam_autosubmit_notice(): void {
        global $PAGE, $DB, $USER;
        if (empty($PAGE->cm->id) || $PAGE->cm->modname !== 'quiz' || !\local_ruangbelajar\local\exam::get((int) $PAGE->cm->id)) {
            return;
        }
        $logs = $DB->get_records_select(\local_ruangbelajar\local\exam::LOG,
            "cmid = ? AND userid = ? AND event = 'autosubmit' AND timecreated > ?",
            [$PAGE->cm->id, $USER->id, time() - DAYSECS], 'timecreated DESC', 'id, attemptid', 0, 1);
        if (!$logs) {
            return;
        }
        $log = reset($logs);
        $pref = 'local_ruangbelajar_autosubmitseen';
        if ((int) get_user_preferences($pref, 0) === (int) $log->id) {
            return;
        }
        set_user_preference($pref, $log->id);
        $exits = $DB->count_records(\local_ruangbelajar\local\exam::LOG, ['attemptid' => $log->attemptid, 'event' => 'exit']);
        \core\notification::warning(get_string('exam_autosubmitted_notice', 'local_ruangbelajar', max(1, $exits)));
    }

    /**
     * "Mode ujian" on the quiz attempt and summary pages: submits an attempt that already reached the exit limit,
     * otherwise adds the guard script.
     */
    protected static function exam_guard(): void {
        global $PAGE, $DB, $USER, $CFG;
        if (empty($PAGE->cm->id) || $PAGE->cm->modname !== 'quiz') {
            return;
        }
        $settings = \local_ruangbelajar\local\exam::get((int) $PAGE->cm->id);
        $attemptid = optional_param('attempt', 0, PARAM_INT);
        if (!$settings || !$attemptid) {
            return;
        }
        $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid]);
        if (!$attempt || (int) $attempt->userid !== (int) $USER->id
                || $attempt->state !== \mod_quiz\quiz_attempt::IN_PROGRESS) {
            return;
        }
        if (\local_ruangbelajar\local\exam::enforce($attempt, $settings)) {
            redirect(new moodle_url('/mod/quiz/review.php', ['attempt' => $attempt->id, 'cmid' => $PAGE->cm->id]),
                get_string('exam_autosubmitted', 'local_ruangbelajar'), null, \core\output\notification::NOTIFY_WARNING);
        }
        $str = fn(string $key) => get_string('exam_js_' . $key, 'local_ruangbelajar');
        $config = [
            'endpoint' => (new moodle_url('/local/ruangbelajar/examlog.php'))->out(false),
            'sesskey' => sesskey(),
            'attempt' => (int) $attempt->id,
            'exits' => \local_ruangbelajar\local\exam::count((int) $attempt->id),
            'max' => (int) $settings->maxexits,
            'autosubmit' => (int) $settings->maxexits > 0,
            'canfullscreen' => true,
            'firstpage' => $PAGE->pagetype === 'mod-quiz-attempt' && optional_param('page', 0, PARAM_INT) === 0,
            'sequential' => $DB->get_field('quiz', 'navmethod', ['id' => $PAGE->cm->instance]) !== 'free',
            'strings' => array_combine($keys = ['warntitle', 'warnbody', 'lasttitle', 'lastbody', 'autotitle', 'autobody',
                'ok', 'fullscreentitle', 'fullscreenbody', 'fullscreenbtn', 'blockedtitle', 'blocked', 'counter',
                'shottitle', 'shotbody', 'next', 'prev', 'progress', 'answered', 'notanswered'],
                array_map($str, $keys)),
        ];
        $code = file_get_contents($CFG->dirroot . '/local/ruangbelajar/js/examguard.js');
        $PAGE->requires->js_init_code($code . "\nexamguard(" . json_encode($config) . ");", true);
    }

    /**
     * After the course settings form is saved: put the branches of the class brand in it, and take others out.
     *
     * @param \core_course\hook\after_form_submission $hook
     */
    public static function course_form_submitted(\core_course\hook\after_form_submission $hook): void {
        $data = $hook->get_data();
        // The memo class is not a training class: no material sections, no branches with join codes.
        if (empty($data->id) || \local_ruangbelajar\local\memo::is_memo_course((int) $data->id)) {
            return;
        }
        try {
            if ($hook->isnewcourse) {
                \local_ruangbelajar\local\materials::name_sections(get_course((int) $data->id));
            }
            // The program decides the brand: the field follows it before the branches are set.
            \local_ruangbelajar\local\brands::follow_program(get_course((int) $data->id));
            \local_ruangbelajar\local\brands::sync_course(get_course((int) $data->id));
        } catch (\Throwable $e) {
            // Never block saving a course; the trainer can set the branches in the Panel Trainer.
            debugging('local_ruangbelajar brand sync: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }
}
