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
 * Ruang Belajar: watch a video, read a PDF ebook or open a link, with "Tandai selesai".
 *
 * Only URL and File activities are shown here; every other activity (quiz, assignment, ...) is sent on to its own page.
 * Opening this page logs the normal "course module viewed" event, so reports, "Lanjutkan belajar" and completion on
 * view work exactly as on the activity page.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/completionlib.php');

use local_ruangbelajar\local\catalog;
use local_ruangbelajar\local\watermark;

$id = required_param('id', PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid($id);
// Category access first (enrolment and guest rules are handled there). A material that is hidden or not
// yet available goes back to the category page in Ruang Belajar instead of Moodle's own course page.
require_login($course, false);
if (!$cm->uservisible) {
    redirect(new moodle_url('/local/ruangbelajar/course.php', ['id' => $course->id]),
        get_string('material_unavailable', 'local_ruangbelajar'), null, \core\output\notification::NOTIFY_INFO);
}
require_login($course, false, $cm);
$context = context_module::instance($cm->id);

// Find this activity among the materials of the category.
$grouped = catalog::get_materials($course);
$all = catalog::flatten($grouped);
$index = null;
foreach ($all as $i => $item) {
    if ($item['cmid'] === (int) $cm->id) {
        $index = $i;
        break;
    }
}
if ($index === null || $all[$index]['player'] === '') {
    redirect($cm->url ?? new moodle_url('/course/view.php', ['id' => $course->id]));
}
$item = $all[$index];
$kind = $item['player'];
// Watermark and secret materials: secret = no download buttons, closer watermark.
$secret = watermark::is_secret((int) $cm->id);
$wmon = $kind !== 'link' && watermark::enabled();

// Activity record, view event and what to show.
$record = $DB->get_record($cm->modname, ['id' => $cm->instance], '*', MUST_EXIST);
$tpl = [];
if ($cm->modname === 'url') {
    require_once($CFG->dirroot . '/mod/url/lib.php');
    require_once($CFG->dirroot . '/mod/url/locallib.php');
    require_capability('mod/url:view', $context);
    url_view($record, $course, $cm, $context);
    $fullurl = url_get_full_url($record, $cm, $course);
    if ($kind === 'youtube') {
        $tpl['youtubeid'] = catalog::youtube_id($record->externalurl);
        // With the watermark on, YouTube's own full screen is off: it would hide the watermark. Ours is used instead.
        $tpl['embedurl'] = 'https://www.youtube-nocookie.com/embed/' . $tpl['youtubeid'] . '?rel=0&modestbranding=1'
            . ($wmon ? '&fs=0' : '');
        $tpl['meta'] = get_string('meta_youtube', 'local_ruangbelajar');
    } else if ($kind === 'drive') {
        $tpl['embedurl'] = 'https://drive.google.com/file/d/' . catalog::drive_id($record->externalurl) . '/preview';
        $tpl['meta'] = get_string('meta_drive', 'local_ruangbelajar');
    } else {
        $tpl['linkurl'] = $fullurl;
        $tpl['linkhost'] = preg_replace('~^www\.~', '', (string) parse_url($fullurl, PHP_URL_HOST));
        $tpl['meta'] = get_string('meta_link', 'local_ruangbelajar', $tpl['linkhost']);
    }
} else {
    require_once($CFG->dirroot . '/mod/resource/lib.php');
    require_capability('mod/resource:view', $context);
    resource_view($record, $course, $cm, $context);
    $file = catalog::resource_file($cm);
    $fileurl = moodle_url::make_pluginfile_url($file->get_contextid(), 'mod_resource', 'content', $record->revision,
        $file->get_filepath(), $file->get_filename());
    $downloadurl = moodle_url::make_pluginfile_url($file->get_contextid(), 'mod_resource', 'content', $record->revision,
        $file->get_filepath(), $file->get_filename(), true);
    $tpl['fileurl'] = $fileurl->out(false);
    $tpl['downloadurl'] = $downloadurl->out(false);
    $tpl['filename'] = $file->get_filename();
    $tpl['filesize'] = display_size($file->get_filesize());
    $tpl['mimetype'] = $file->get_mimetype();
    $tpl['meta'] = $kind === 'pdf'
        ? get_string('meta_pdf', 'local_ruangbelajar', $tpl['filesize'])
        : get_string('meta_videofile', 'local_ruangbelajar', $tpl['filesize']);
}

// Description and "Poin penting": the first bullet list of the activity description becomes the key points.
[$description, $keypoints] = local_ruangbelajar_split_intro(format_module_intro($cm->modname, $record, $cm->id, false));

// Completion.
$completion = new completion_info($course);
$tracking = $completion->is_enabled($cm);

// Materials list and next / previous.
$materials = [];
foreach ($all as $i => $other) {
    $materials[] = [
        'name' => $other['name'],
        'url' => $other['playurl'],
        'icon' => $other['icon'],
        'type' => $other['type'],
        'done' => $other['done'],
        'current' => $i === $index,
        'cmid' => $other['cmid'],
    ];
}
$neighbour = function(?array $other): ?array {
    return $other ? ['name' => $other['name'], 'url' => $other['playurl']] : null;
};

$coursename = format_string($course->fullname, true, ['context' => context_course::instance($course->id), 'escape' => false]);
$typelabel = get_string('type_' . $item['type'], 'local_ruangbelajar');

$PAGE->set_url(new moodle_url('/local/ruangbelajar/view.php', ['id' => $cm->id]));
$PAGE->set_pagelayout('base');
$PAGE->set_title(s($item['name'] . ' | ' . $coursename));
$PAGE->set_heading(s($coursename));
$PAGE->set_secondary_navigation(false);
$PAGE->set_show_course_index(false);
$PAGE->set_primary_active_tab('local_ruangbelajar');
$PAGE->activityheader->disable();
// This page has its own "Tandai selesai" / next buttons; hide Moodle's linear navigation bar.
$PAGE->set_show_navigation_footer(false);
$PAGE->add_body_class('local-ruangbelajar rb-player-page rb-kind-' . $kind);
if ($kind === 'pdf' || $tracking == COMPLETION_TRACKING_MANUAL) {
    // Phones get a bar at the bottom of the window (PDF tools or "Tandai selesai"); marker class for styling.
    $PAGE->add_body_class('rb-has-bottombar');
}

if ($wmon) {
    // PDF pages get the watermark drawn into them; a second layer on top would only make the page harder to read.
    watermark::add_to_page($secret, $kind !== 'pdf');
}
if ($secret && $kind !== 'link') {
    // Secret material: cover the content when the page is left, block print / save / copy, log it.
    \local_ruangbelajar\local\shield::add_to_page((int) $cm->id);
}
$PAGE->requires->js_call_amd('local_ruangbelajar/player', 'init');
if ($kind === 'pdf') {
    $PAGE->requires->js_call_amd('local_ruangbelajar/reader', 'init', [[
        'url' => $tpl['fileurl'],
        'lib' => (new moodle_url('/local/ruangbelajar/lib/pdfjs/'))->out(false),
    ]]);
}

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_ruangbelajar/view', $tpl + [
    'cmid' => (int) $cm->id,
    'name' => $item['name'],
    'type' => $item['type'],
    'typelabel' => $typelabel,
    'typeicon' => $item['icon'],
    'kind' => $kind,
    'isyoutube' => $kind === 'youtube',
    'isdrive' => $kind === 'drive',
    'wmon' => $wmon,
    'secret' => $secret,
    'candownload' => !$secret,
    'isvideofile' => $kind === 'videofile',
    'ispdf' => $kind === 'pdf',
    'islink' => $kind === 'link',
    'isvideo' => in_array($kind, ['youtube', 'drive', 'videofile']),
    'description' => $description,
    'hasdescription' => trim(strip_tags($description, '<img><iframe><video>')) !== '',
    'keypoints' => array_map(fn($text) => ['text' => $text], $keypoints),
    'haskeypoints' => !empty($keypoints),
    'canmark' => $tracking == COMPLETION_TRACKING_MANUAL,
    'autocompletion' => $tracking == COMPLETION_TRACKING_AUTOMATIC,
    'done' => $item['done'],
    'materials' => $materials,
    'next' => $neighbour($all[$index + 1] ?? null),
    'prev' => $neighbour($index > 0 ? $all[$index - 1] : null),
    'indexurl' => (new moodle_url('/local/ruangbelajar/index.php'))->out(false),
    'courseurl' => (new moodle_url('/local/ruangbelajar/course.php', ['id' => $course->id]))->out(false),
    'coursename' => $coursename,
    'position' => get_string('position', 'local_ruangbelajar', ['current' => $index + 1, 'total' => count($all)]),
]);
echo $OUTPUT->footer();

/**
 * Split a formatted activity description into the text and the items of its first bullet list.
 *
 * @param string $html formatted description
 * @return array [html without that list, list of plain-text items]
 */
function local_ruangbelajar_split_intro(string $html): array {
    if (trim($html) === '' || !preg_match('~<(ul|ol)\b~i', $html)) {
        return [$html, []];
    }
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="rb-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('rb-root');
    $list = null;
    foreach ((new DOMXPath($doc))->query('.//ul|.//ol', $root) as $node) {
        $list = $node;
        break;
    }
    if (!$list) {
        return [$html, []];
    }
    $points = [];
    foreach ($list->childNodes as $li) {
        if ($li instanceof DOMElement && strtolower($li->tagName) === 'li') {
            $text = trim(preg_replace('/\s+/u', ' ', $li->textContent));
            if ($text !== '') {
                $points[] = $text;
            }
        }
    }
    $list->parentNode->removeChild($list);
    $rest = '';
    foreach ($root->childNodes as $child) {
        $rest .= $doc->saveHTML($child);
    }
    return [$rest, $points];
}
