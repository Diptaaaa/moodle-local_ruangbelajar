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
 * Notifications of local_ruangbelajar: memo (bell only), morning summary, new content, exam and secret-material alerts,
 * reminders and certificates (bell by default; each person may add email).
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// Bell first; email may be switched on by each person (email to employees never goes out: placeholder addresses).
$bell = [
    'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
    'email' => MESSAGE_PERMITTED,
    'airnotifier' => MESSAGE_PERMITTED,
];

$messageproviders = [
    'memo' => [
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_DISALLOWED,
            'airnotifier' => MESSAGE_PERMITTED,
        ],
    ],
    // Morning summary for PIC/Trainers, SPV and outlet heads.
    'digest' => ['defaults' => $bell],
    // New class (SPV / heads) or new required material (learners).
    'newcontent' => ['defaults' => $bell],
    // Exam attempt submitted automatically or finished too fast.
    'examalert' => ['defaults' => $bell],
    // PrtScn / print / save on a secret material.
    'shieldalert' => ['defaults' => $bell],
    // Weekly reminder: falling behind.
    'lagging' => ['defaults' => $bell],
    // Memo not read after 2 days.
    'memoreminder' => ['defaults' => $bell],
    // Certificate issued.
    'certificate' => ['defaults' => $bell],
];