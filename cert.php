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
 * The signed-in learner's certificate for one category, as a PDF (view or download).
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/completionlib.php');

use local_ruangbelajar\local\catalog;
use local_ruangbelajar\local\certificate;

$courseid = required_param('id', PARAM_INT);
$download = optional_param('download', 0, PARAM_BOOL);

$course = get_course($courseid);
require_login($course, false);
if (isguestuser() || !is_enrolled(context_course::instance($course->id), $USER, '', true)) {
    throw new moodle_exception('cert_notenrolled', 'local_ruangbelajar');
}

[$earned, $done, $total] = certificate::status($course, catalog::get_materials($course), (int) $USER->id);
$record = $earned ? certificate::get_record((int) $course->id, (int) $USER->id) : null;
if (!$record) {
    redirect(new moodle_url('/local/ruangbelajar/progress.php'), $total > 0 && $done >= $total
        ? get_string('cert_waitgrade', 'local_ruangbelajar')
        : get_string('cert_locked', 'local_ruangbelajar', max(1, $total - $done)), null, \core\output\notification::NOTIFY_WARNING);
}

certificate::send_pdf($USER, $course, $record, (bool) $download);
die;
