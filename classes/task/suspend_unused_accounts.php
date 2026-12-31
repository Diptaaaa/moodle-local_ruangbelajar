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

use local_ruangbelajar\local\accounts;

/**
 * Nightly: suspend sign-ups that never joined a class and were not seen for 30 days (OWASP A06: unused accounts are
 * a door for nobody's good, and they keep the lists and the database small). Nothing is deleted; a trainer can
 * reactivate an account from the Panel Trainer, after which the task leaves it alone for 30 days.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class suspend_unused_accounts extends \core\task\scheduled_task {
    /**
     * Name shown on the scheduled tasks page.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_suspendunused', 'local_ruangbelajar');
    }

    /**
     * Suspends the unused sign-ups.
     */
    public function execute() {
        $users = accounts::suspend_unused(time());
        mtrace(count($users) . ' unused sign-up account(s) suspended' . ($users ? ': '
            . implode(', ', array_map(fn($u) => $u->username, $users)) : '.'));
    }
}
