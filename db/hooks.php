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
 * Hook callbacks for local_ruangbelajar.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$callbacks = [
    [
        'hook' => \core\hook\navigation\primary_extend::class,
        'callback' => [\local_ruangbelajar\hook_callbacks::class, 'primary_extend'],
    ],
    [
        'hook' => \core\hook\output\before_http_headers::class,
        'callback' => [\local_ruangbelajar\hook_callbacks::class, 'before_http_headers'],
    ],
    [
        // A class saved in its settings form (new or changed "Brand kelas"): the branches of its brand follow.
        'hook' => \core_course\hook\after_form_submission::class,
        'callback' => [\local_ruangbelajar\hook_callbacks::class, 'course_form_submitted'],
    ],
];
