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
use local_ruangbelajar\local\memo;

/**
 * Memo: "Sudah saya baca" without reloading the page.
 * Same checks as memo.php: a member of the memo class who can see this memo.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mark_memo_read extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id of the memo'),
        ]);
    }

    /**
     * Mark the memo read for the current user.
     *
     * @param int $cmid
     * @return array
     */
    public static function execute(int $cmid): array {
        ['cmid' => $cmid] = self::validate_parameters(self::execute_parameters(), ['cmid' => $cmid]);
        [$course, $cm] = get_course_and_cm_from_cmid($cmid);
        if (!memo::is_memo_course((int) $course->id)) {
            throw new \moodle_exception('memo_notfound', 'local_ruangbelajar');
        }
        self::validate_context(\context_module::instance($cm->id));
        if (!memo::can_read() || !$cm->uservisible || !in_array($cm->modname, ['page', 'resource'])) {
            throw new \moodle_exception('memo_notfound', 'local_ruangbelajar');
        }
        memo::mark_read($cm);
        $unread = memo::unread_count();
        return [
            'readat' => get_string('memo_readat', 'local_ruangbelajar', userdate(time(),
                get_string('strftimedatetimeshort', 'langconfig'))),
            'message' => get_string('memo_marked', 'local_ruangbelajar'),
            'navlabel' => $unread ? get_string('memo_navunread', 'local_ruangbelajar', $unread)
                : get_string('memo_nav', 'local_ruangbelajar'),
        ];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'readat' => new external_value(PARAM_TEXT, '"Sudah dibaca ..." label'),
            'message' => new external_value(PARAM_TEXT, 'Notice for the toast'),
            'navlabel' => new external_value(PARAM_TEXT, 'New label of the Memo menu item'),
        ]);
    }
}
