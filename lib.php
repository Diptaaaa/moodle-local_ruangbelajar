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
 * Library functions for local_ruangbelajar.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Setting callback: keep the "Outlet" and "Posisi" profile menus in step with the lists.
 */
function local_ruangbelajar_sync_profile_fields() {
    \local_ruangbelajar\local\accounts::sync_profile_fields();
}

/**
 * Password policy callback (Moodle runs it for sign-up, password change and reset): refuse common passwords and
 * passwords that are only the username, the name or the company name (OWASP ASVS 5.0, 6.2.4).
 *
 * @param string $password
 * @param stdClass|null $user
 * @return string the error, or '' when the password is fine
 */
function local_ruangbelajar_check_password_policy($password, $user = null) {
    return \local_ruangbelajar\local\passwords::problem((string) $password, $user);
}

/**
 * Serve the material cover pictures (file area "cover" in the activity context).
 *
 * @param stdClass $course
 * @param stdClass $cm
 * @param context $context
 * @param string $filearea
 * @param array $args
 * @param bool $forcedownload
 * @param array $options
 * @return bool false if the file is not found
 */
function local_ruangbelajar_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    if ($context->contextlevel != CONTEXT_MODULE || $filearea !== 'cover') {
        return false;
    }
    require_login($course, false, $cm);

    $itemid = (int) array_shift($args);
    $filename = array_pop($args);
    $filepath = $args ? '/' . implode('/', $args) . '/' : '/';
    $file = get_file_storage()->get_file($context->id, 'local_ruangbelajar', 'cover', $itemid, $filepath, $filename);
    if (!$file || $file->is_directory()) {
        return false;
    }
    send_stored_file($file, DAYSECS, 0, $forcedownload, $options);
}
