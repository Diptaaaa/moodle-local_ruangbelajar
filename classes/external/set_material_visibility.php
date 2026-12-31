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

namespace local_ruangbelajar\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_ruangbelajar\local\materials;

/**
 * Kelola Materi: show or hide a material without reloading the page.
 * Same checks as manage.php: manage activities in the course and change visibility of the activity.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class set_material_visibility extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'visible' => new external_value(PARAM_BOOL, 'Show (true) or hide (false)'),
        ]);
    }

    /**
     * Show or hide the material.
     *
     * @param int $cmid
     * @param bool $visible
     * @return array
     */
    public static function execute(int $cmid, bool $visible): array {
        ['cmid' => $cmid, 'visible' => $visible] = self::validate_parameters(self::execute_parameters(),
            ['cmid' => $cmid, 'visible' => $visible]);
        [$course, $cm] = get_course_and_cm_from_cmid($cmid);
        $coursecontext = \context_course::instance($course->id);
        self::validate_context($coursecontext);
        require_capability('moodle/course:manageactivities', $coursecontext);
        require_capability('moodle/course:activityvisibility', \context_module::instance($cm->id));
        if (materials::type_of($cm) === null) {
            throw new \moodle_exception('invalidcoursemodule');
        }
        materials::set_visible($cm, $visible);
        $name = $cm->get_formatted_name();
        return [
            'visible' => $visible,
            'label' => get_string($visible ? 'manage_visible' : 'hidden', 'local_ruangbelajar'),
            'title' => get_string($visible ? 'manage_hide' : 'manage_show', 'local_ruangbelajar'),
            'message' => get_string($visible ? 'shown' : 'hidden_done', 'local_ruangbelajar', $name),
        ];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'visible' => new external_value(PARAM_BOOL, 'New state'),
            'label' => new external_value(PARAM_TEXT, 'Switch label'),
            'title' => new external_value(PARAM_TEXT, 'Switch tooltip'),
            'message' => new external_value(PARAM_TEXT, 'Notice for the toast'),
        ]);
    }
}
