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
 * Edit or cancel the recurrence of a discussion's first post.
 *
 * @package    mod_digestforum
 * @copyright  2026 Marty Gilbert
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_digestforum\recurrence;

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/mod/digestforum/lib.php');

$d = required_param('d', PARAM_INT);
$action = required_param('action', PARAM_ALPHA);
$confirm = optional_param('confirm', 0, PARAM_BOOL);

$discussion = $DB->get_record('digestforum_discussions', ['id' => $d], '*', MUST_EXIST);
$digestforum = $DB->get_record('digestforum', ['id' => $discussion->digestforum], '*', MUST_EXIST);
[$course, $cm] = get_course_and_cm_from_instance($digestforum, 'digestforum');
$context = context_module::instance($cm->id);

require_login($course, false, $cm);
require_capability('mod/digestforum:viewdiscussion', $context);
// The discussion itself must be visible too, which covers separate groups and display periods.
if (!digestforum_user_can_see_discussion($digestforum, $discussion, $context)) {
    throw new moodle_exception('noviewdiscussionspermission', 'mod_digestforum');
}

$url = new moodle_url('/mod/digestforum/recurrence.php', ['d' => $d, 'action' => $action]);
$returnurl = new moodle_url('/mod/digestforum/discuss.php', ['d' => $d]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->add_body_class('path-mod-forum');

$recurrence = recurrence::get_for_discussion($d);
if (!$recurrence) {
    redirect($returnurl, get_string('recurrencenotfound', 'digestforum'), null, \core\output\notification::NOTIFY_WARNING);
}
$authorid = (int) $DB->get_field('digestforum_posts', 'userid', ['id' => $discussion->firstpost]);

$title = format_string($discussion->name, true, ['context' => $context]);
$PAGE->set_title($course->shortname . ': ' . $title);
$PAGE->set_heading($course->fullname);
$PAGE->activityheader->disable();
$PAGE->navbar->add($title, $returnurl);

if ($action === 'cancel') {
    if (!recurrence::can_cancel($recurrence, $authorid, $context)) {
        throw new required_capability_exception($context, 'mod/digestforum:managerecurrence', 'nopermissions', '');
    }

    if ($confirm && confirm_sesskey()) {
        recurrence::cancel($recurrence);
        redirect($returnurl, get_string('recurrencecancelled', 'digestforum'), null, \core\output\notification::NOTIFY_SUCCESS);
    }

    $PAGE->navbar->add(get_string('recurrencecancel', 'digestforum'));
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('recurrencecancel', 'digestforum'));
    echo $OUTPUT->confirm(
        get_string('recurrencecancelconfirm', 'digestforum', (object) [
            'name' => $title,
            'summary' => recurrence::get_summary($recurrence),
        ]),
        new moodle_url($url, ['confirm' => 1, 'sesskey' => sesskey()]),
        $returnurl
    );
    echo $OUTPUT->footer();
    die;
}

if ($action !== 'edit') {
    throw new moodle_exception('unknowaction');
}

require_capability('mod/digestforum:managerecurrence', $context);
if (recurrence::is_finishing($recurrence)) {
    // The last repeat is already queued; it can only be cancelled.
    redirect($returnurl);
}

$form = new \mod_digestforum\form\recurrence_form($url, [
    'recurrence' => $recurrence,
    'digestforumid' => (int) $digestforum->id,
]);
$form->set_data([
    'd' => $d,
    'action' => 'edit',
    'intervaldays' => $recurrence->intervaldays,
    'repeatsleft' => min($recurrence->repeatsleft, recurrence::get_max_repeats((int) $digestforum->id)),
]);

if ($form->is_cancelled()) {
    redirect($returnurl);
}

if ($data = $form->get_data()) {
    recurrence::update($recurrence, (int) $data->intervaldays, (int) $data->repeatsleft, $USER->id);
    redirect($returnurl, get_string('recurrenceupdated', 'digestforum'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$PAGE->navbar->add(get_string('recurrenceedit', 'digestforum'));
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('recurrenceedit', 'digestforum'));
echo html_writer::tag('p', recurrence::get_summary($recurrence));
$form->display();
echo $OUTPUT->footer();
