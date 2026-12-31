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

namespace local_ruangbelajar\task;

/**
 * Morning summary (new accounts, class joins, accounts without a class, waiting for grading) and unread memo reminders.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class daily_notifications extends \core\task\scheduled_task {
    /**
     * Name shown in the task list.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_daily', 'local_ruangbelajar');
    }

    /**
     * Send the notifications.
     */
    public function execute() {
        $sent = \local_ruangbelajar\local\notify::daily();
        mtrace('Ruang Belajar notifications sent: ' . $sent);
    }
}