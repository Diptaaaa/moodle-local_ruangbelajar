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
 * Exam guard endpoint: records an event of the learner's own exam attempt and answers with the exit count.
 *
 * POST: sesskey, attempt, event (exit, copy, paste, fullscreen, autosubmit), detail.
 * Answer (JSON): ok, exits, max, submit (the browser should submit the attempt now).
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);
require(__DIR__ . '/../../config.php');

use local_ruangbelajar\local\exam;

require_login(null, false);
require_sesskey();

$attemptid = required_param('attempt', PARAM_INT);
$event = required_param('event', PARAM_ALPHA);
$detail = optional_param('detail', '', PARAM_TEXT);

$attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid]);
$answer = ['ok' => false, 'exits' => 0, 'max' => 0, 'submit' => false];
if ($attempt && (int) $attempt->userid === (int) $USER->id) {
    $cm = get_coursemodule_from_instance('quiz', $attempt->quiz, 0, false, IGNORE_MISSING);
    $settings = $cm ? exam::get((int) $cm->id) : null;
    if ($settings && $attempt->state === \mod_quiz\quiz_attempt::IN_PROGRESS) {
        $answer['ok'] = exam::log($attempt, (int) $cm->id, $event, $detail);
        $answer['exits'] = exam::count((int) $attempt->id);
        $answer['max'] = (int) $settings->maxexits;
        $answer['submit'] = $answer['max'] > 0 && $answer['exits'] >= $answer['max'];
    }
}
echo json_encode($answer);
