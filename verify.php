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
 * Public certificate check (the QR code on every certificate opens this page). No login needed.
 * Shows only the name, course, branch and date of a valid certificate.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:ignore moodle.Files.RequireLogin.Missing -- public verification page.
require(__DIR__ . '/../../config.php');

use local_ruangbelajar\local\certificate;

$code = optional_param('code', '', PARAM_ALPHANUMEXT);

$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/local/ruangbelajar/verify.php', $code !== '' ? ['code' => $code] : []));
$PAGE->set_pagelayout('base');
$PAGE->set_title(get_string('verify_title', 'local_ruangbelajar'));
$PAGE->add_body_class('local-ruangbelajar rb-verify-page');

$result = null;
$ip = getremoteaddr();
if ($code !== '' && !certificate::verify_allowed($ip)) {
    // Too many wrong numbers from this address in the last hour: guessing numbers in bulk is not possible.
    $result = ['valid' => false, 'blocked' => true];
} else if ($code !== '') {
    $record = certificate::find_by_code($code);
    // Names saved at issue; older certificates without them fall back to the account and class.
    $user = $record && empty($record->recipient) ? $DB->get_record('user', ['id' => $record->userid, 'deleted' => 0]) : null;
    $course = $record && empty($record->coursename) ? $DB->get_record('course', ['id' => $record->courseid]) : null;
    $name = $record ? ((string) $record->recipient !== '' ? $record->recipient : ($user ? fullname($user) : '')) : '';
    $coursename = $record ? ((string) $record->coursename !== '' ? format_string($record->coursename, true,
        ['context' => context_system::instance(), 'escape' => false])
        : ($course ? format_string($course->fullname, true, ['context' => context_course::instance($course->id),
            'escape' => false]) : '')) : '';
    if ($record && $name !== '' && $coursename !== '') {
        $result = [
            'valid' => true,
            'name' => $name,
            'course' => $coursename,
            'branch' => (string) $record->branch,
            'date' => userdate($record->timeissued, get_string('strftimedate', 'langconfig')),
            'code' => $record->code,
        ];
    } else {
        certificate::verify_failed($ip);
        $result = ['valid' => false, 'code' => core_text::strtoupper($code)];
    }
}

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_ruangbelajar/verify', [
    'action' => (new moodle_url('/local/ruangbelajar/verify.php'))->out(false),
    'code' => s($code),
    'hasresult' => $result !== null,
    'result' => $result,
    'logourl' => $OUTPUT->image_url('logo', 'local_ruangbelajar')->out(false),
]);
echo $OUTPUT->footer();
