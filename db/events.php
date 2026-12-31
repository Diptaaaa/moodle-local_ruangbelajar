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
 * Event observers of local_ruangbelajar.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        // A material was completed (or a quiz/essay was graded): issue the certificate when everything is done.
        'eventname' => '\core\event\course_module_completion_updated',
        'callback' => '\local_ruangbelajar\observer::completion_updated',
    ],
    [
        // A grade changed: issue the certificate that waited for the trainer's grade, or update its final grade.
        'eventname' => '\core\event\user_graded',
        'callback' => '\local_ruangbelajar\observer::user_graded',
    ],
    // Notifications: new required material, new class, exam finished too fast.
    ['eventname' => '\core\event\course_module_created', 'callback' => '\local_ruangbelajar\observer::material_changed'],
    ['eventname' => '\core\event\course_module_updated', 'callback' => '\local_ruangbelajar\observer::material_changed'],
    ['eventname' => '\core\event\course_created', 'callback' => '\local_ruangbelajar\observer::course_changed'],
    ['eventname' => '\core\event\course_updated', 'callback' => '\local_ruangbelajar\observer::course_changed'],
    ['eventname' => '\mod_quiz\event\attempt_submitted', 'callback' => '\local_ruangbelajar\observer::attempt_submitted'],
    // A material or a class is deleted: its exam mode and secret-material settings go too (no orphan rows).
    ['eventname' => '\core\event\course_module_deleted', 'callback' => '\local_ruangbelajar\observer::module_deleted'],
    ['eventname' => '\core\event\course_deleted', 'callback' => '\local_ruangbelajar\observer::module_deleted'],
    // An account is deleted: its certificates, Pantau Progres access and exam/shield logs go too.
    ['eventname' => '\core\event\user_deleted', 'callback' => '\local_ruangbelajar\observer::user_deleted'],
];
