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
 * AJAX services of local_ruangbelajar: small actions that no longer reload the page.
 * Only for the site's own pages (ajax = true), never exposed as web service tokens.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_ruangbelajar_set_material_visibility' => [
        'classname' => \local_ruangbelajar\external\set_material_visibility::class,
        'description' => 'Kelola Materi: show or hide a material.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
    ],
    'local_ruangbelajar_move_material' => [
        'classname' => \local_ruangbelajar\external\move_material::class,
        'description' => 'Kelola Materi: move a material up or down in its section.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
    ],
    'local_ruangbelajar_mark_memo_read' => [
        'classname' => \local_ruangbelajar\external\mark_memo_read::class,
        'description' => 'Memo: mark a memo read for the current user.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
    ],
];
