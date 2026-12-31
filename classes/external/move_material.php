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
 * Kelola Materi: move a material one place up or down in its section without reloading the page.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class move_material extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'direction' => new external_value(PARAM_ALPHA, 'up or down'),
        ]);
    }

    /**
     * Move the material.
     *
     * @param int $cmid
     * @param string $direction
     * @return array
     */
    public static function execute(int $cmid, string $direction): array {
        ['cmid' => $cmid, 'direction' => $direction] = self::validate_parameters(self::execute_parameters(),
            ['cmid' => $cmid, 'direction' => $direction]);
        if ($direction !== 'up' && $direction !== 'down') {
            throw new \invalid_parameter_exception('direction');
        }
        [$course, $cm] = get_course_and_cm_from_cmid($cmid);
        $coursecontext = \context_course::instance($course->id);
        self::validate_context($coursecontext);
        require_capability('moodle/course:manageactivities', $coursecontext);
        if (materials::type_of($cm) === null) {
            throw new \moodle_exception('invalidcoursemodule');
        }
        return ['moved' => materials::move($cm, $direction)];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'moved' => new external_value(PARAM_BOOL, 'Whether the material moved'),
        ]);
    }
}
