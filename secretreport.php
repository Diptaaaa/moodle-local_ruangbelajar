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
 * "Laporan materi rahasia": secret materials, and per material one row per person with what the shield recorded
 * (left the page, PrtScn, print, save, copy). PIC/Trainers see all outlets; SPV and outlet heads see their outlets.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');

use local_ruangbelajar\local\board;
use local_ruangbelajar\local\shield;
use local_ruangbelajar\local\watermark;

require_login(null, false);
$access = board::access();
if (!$access) {
    throw new moodle_exception('board_noaccess', 'local_ruangbelajar');
}
$cmid = optional_param('cmid', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA) === 'excel';
$istrainer = $access['role'] === 'trainer';
$str = fn(string $k, $a = null) => get_string($k, 'local_ruangbelajar', $a);

$url = new moodle_url('/local/ruangbelajar/secretreport.php', $cmid ? ['cmid' => $cmid] : []);
$PAGE->set_context(context_system::instance());
$PAGE->set_url($url);
$PAGE->set_pagelayout('base');
$PAGE->set_title($str('shield_report_title'));
$PAGE->set_primary_active_tab($istrainer ? 'local_ruangbelajar_trainer' : 'local_ruangbelajar_board');
$PAGE->add_body_class('local-ruangbelajar rb-board-page');

$date = fn(int $t) => $t ? userdate($t, get_string('strftimedatetimeshort', 'core_langconfig')) : '–';

if ($cmid) {
    $cm = null;
    foreach ($access['courses'] as $course) {
        $modinfo = get_fast_modinfo($course);
        if (isset($modinfo->cms[$cmid])) {
            $cm = $modinfo->cms[$cmid];
        }
    }
    if (!$cm || !watermark::is_secret($cmid)) {
        throw new moodle_exception('shield_notfound', 'local_ruangbelajar');
    }
    $rows = shield::report($cm, $access['outlets']);
    if ($download) {
        \core\dataformat::download_data(clean_filename($str('shield_filename') . '-' . $cm->get_formatted_name(['escape' => false])
            . '-' . userdate(time(), '%Y%m%d')), 'excel',
            [$str('col_name'), $str('col_nik'), $str('col_branch'), $str('shield_col_leave'), $str('shield_col_printscreen'),
                $str('shield_col_print'), $str('shield_col_save'), $str('shield_col_copy'), $str('shield_col_last')],
            array_map(fn($r) => [$r['name'], $r['nik'], $r['outlet'], $r['leave'], $r['printscreen'], $r['print'], $r['save'],
                $r['copy'], $date($r['last'])], $rows));
        die;
    }
    $context = [
        'single' => true,
        'title' => $cm->get_formatted_name(['escape' => false]),
        'coursename' => format_string($cm->get_course()->fullname, true, ['escape' => false,
            'context' => context_course::instance($cm->course)]),
        'backurl' => (new moodle_url('/local/ruangbelajar/secretreport.php'))->out(false),
        'downloadurl' => (new moodle_url($url, ['download' => 'excel']))->out(false),
        'rows' => array_map(fn($r) => $r + ['lastlabel' => $date($r['last']),
            'serious' => $r['printscreen'] + $r['print'] + $r['save'] > 0], $rows),
        'hasrows' => !empty($rows),
    ];
} else {
    $list = array_map(fn($m) => $m + [
        'url' => (new moodle_url('/local/ruangbelajar/secretreport.php', ['cmid' => $m['cmid']]))->out(false),
        'hasprintscreen' => $m['printscreen'] > 0,
    ], shield::materials($access['courses'], $access['outlets']));
    $context = ['single' => false, 'materials' => $list, 'hasmaterials' => !empty($list),
        'emptyaction' => $istrainer ? ['url' => (new moodle_url('/local/ruangbelajar/index.php'))->out(false),
            'label' => $str('empty_shield_action')] : null,
        // Only the trainer can mark secret materials, so only the trainer reads how.
        'emptytext' => $str($istrainer ? 'shield_nomaterials' : 'shield_nomaterials_viewer'),
        'backurl' => (new moodle_url($istrainer ? '/local/ruangbelajar/trainer.php' : '/local/ruangbelajar/progressboard.php'))
            ->out(false),
        'backlabel' => $str($istrainer ? 'trainer_title' : 'board_title')];
}
$context['rolelabel'] = $str('board_role_' . $access['role']);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_ruangbelajar/secretreport', $context);
echo $OUTPUT->footer();
