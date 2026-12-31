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
 * First install of local_ruangbelajar.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Creates what the pages expect: the profile fields "Outlet" and "Posisi" and the course fields "Brand kelas" and
 * "Untuk posisi". The memo class is created the first time a trainer opens Memo.
 *
 * @return bool
 */
function xmldb_local_ruangbelajar_install() {
    \local_ruangbelajar\local\accounts::ensure_profile_fields();
    \local_ruangbelajar\local\brands::field_id();
    \local_ruangbelajar\local\brands::position_field_id();
    return true;
}
