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
 * Shield endpoint: records an event of the current user on a secret material they can open.
 *
 * POST: sesskey, cmid, event (leave, printscreen, print, save, copy). Answer (JSON): ok.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);
require(__DIR__ . '/../../config.php');

use local_ruangbelajar\local\shield;
use local_ruangbelajar\local\watermark;

require_login(null, false);
require_sesskey();

$cmid = required_param('cmid', PARAM_INT);
$event = required_param('event', PARAM_ALPHA);

$ok = false;
$cm = get_coursemodule_from_id('', $cmid, 0, false, IGNORE_MISSING);
if ($cm && watermark::is_secret($cmid)) {
    $cminfo = get_fast_modinfo($cm->course)->get_cm($cmid);
    if ($cminfo->uservisible) {
        $ok = shield::log($cmid, (int) $USER->id, $event);
    }
}
echo json_encode(['ok' => $ok]);
