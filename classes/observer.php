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

use local_ruangbelajar\local\certificate;
use local_ruangbelajar\local\exam;
use local_ruangbelajar\local\notify;

/**
 * Event observers.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {
    /**
     * Issue the certificate as soon as the learner has completed every material of the course.
     *
     * @param \core\event\course_module_completion_updated $event
     */
    public static function completion_updated(\core\event\course_module_completion_updated $event): void {
        $data = $event->get_record_snapshot('course_modules_completion', $event->objectid);
        if (!in_array((int) $data->completionstate, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS])) {
            return;
        }
        try {
            certificate::issue(get_course($event->courseid), (int) $event->relateduserid);
        } catch (\Throwable $e) {
            // Never break the completion update; the certificate is issued again on the next completion or page view.
            debugging('Certificate not issued: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * A grade changed: issue the certificate that was waiting for this grade, or update its final grade.
     *
     * @param \core\event\user_graded $event
     */
    public static function user_graded(\core\event\user_graded $event): void {
        if (empty($event->relateduserid) || empty($event->courseid)) {
            return;
        }
        try {
            certificate::grade_changed((int) $event->courseid, (int) $event->relateduserid);
        } catch (\Throwable $e) {
            // Never break the grading; the next page view or grade change tries again.
            debugging('Certificate not updated: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * A material was added or changed: tell the learners once it is visible and required.
     *
     * @param \core\event\base $event course_module_created or course_module_updated
     */
    public static function material_changed(\core\event\base $event): void {
        self::quietly(function() use ($event) {
            $modinfo = get_fast_modinfo($event->courseid);
            if (isset($modinfo->cms[$event->objectid])) {
                notify::new_material($modinfo->cms[$event->objectid]);
            }
        });
    }

    /**
     * A class was created or changed: tell the SPV and outlet heads once it is visible.
     *
     * @param \core\event\base $event course_created or course_updated
     */
    public static function course_changed(\core\event\base $event): void {
        self::quietly(fn() => notify::new_course(get_course($event->courseid)));
    }

    /**
     * An exam-mode attempt was submitted much faster than the time limit: flag it.
     *
     * @param \mod_quiz\event\attempt_submitted $event
     */
    public static function attempt_submitted(\mod_quiz\event\attempt_submitted $event): void {
        self::quietly(function() use ($event) {
            global $DB;
            $cmid = (int) $event->contextinstanceid;
            if (!exam::get($cmid)) {
                return;
            }
            $attempt = $DB->get_record('quiz_attempts', ['id' => $event->objectid]);
            $quiz = $attempt ? $DB->get_record('quiz', ['id' => $attempt->quiz], 'id, timelimit') : null;
            if (!$attempt || !$quiz || !$quiz->timelimit || !$attempt->timefinish) {
                return;
            }
            $duration = (int) $attempt->timefinish - (int) $attempt->timestart;
            if ($duration < $quiz->timelimit * exam::FASTSHARE) {
                notify::exam($attempt, $cmid, 'fast', max(1, (int) round($duration / 60)));
            }
        });
    }

    /**
     * Run a notification without ever breaking the action that triggered it.
     *
     * @param callable $work
     */
    protected static function quietly(callable $work): void {
        try {
            $work();
        } catch (\Throwable $e) {
            debugging('Ruang Belajar notification not sent: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * A material or a class was deleted: remove the exam-mode and secret-material settings (and the exam guard log)
     * of modules that no longer exist, so no orphan rows stay behind.
     *
     * @param \core\event\base $event course_module_deleted or course_deleted
     */
    public static function module_deleted(\core\event\base $event): void {
        \local_ruangbelajar\local\exam::clean_orphans();
    }

    /**
     * An account was deleted: remove what this plugin keeps about it (certificates, Pantau Progres access,
     * exam and secret-material logs). Staff who leave should be suspended instead, so their certificate stays valid.
     *
     * @param \core\event\user_deleted $event
     */
    public static function user_deleted(\core\event\user_deleted $event): void {
        \local_ruangbelajar\local\accounts::clean_deleted_user((int) $event->objectid);
    }
}