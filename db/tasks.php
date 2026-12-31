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
 * Scheduled tasks of local_ruangbelajar: morning summary, unread memo and falling-behind reminders.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$tasks = [
    [
        // Morning summary and unread memo reminders, 07:00 (site time zone).
        'classname' => '\local_ruangbelajar\task\daily_notifications',
        'blocking' => 0, 'minute' => '0', 'hour' => '7', 'day' => '*', 'month' => '*', 'dayofweek' => '*',
    ],
    [
        // Falling behind reminder, Monday 07:00.
        'classname' => '\local_ruangbelajar\task\weekly_notifications',
        'blocking' => 0, 'minute' => '5', 'hour' => '7', 'day' => '*', 'month' => '*', 'dayofweek' => '1',
    ],
    [
        // Unused sign-ups (no class, not seen for 30 days) are suspended, 02:30.
        'classname' => '\local_ruangbelajar\task\suspend_unused_accounts',
        'blocking' => 0, 'minute' => '30', 'hour' => '2', 'day' => '*', 'month' => '*', 'dayofweek' => '*',
    ],
];