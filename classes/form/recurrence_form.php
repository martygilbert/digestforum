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

namespace mod_digestforum\form;

use mod_digestforum\recurrence;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Form to change the interval and remaining repeats of a recurring post.
 *
 * @package    mod_digestforum
 * @copyright  2026 Marty Gilbert
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recurrence_form extends \moodleform {
    /**
     * Form definition.
     */
    public function definition() {
        $mform = $this->_form;
        $current = $this->_customdata['recurrence'];
        $digestforumid = $this->_customdata['digestforumid'];

        $mform->addElement(
            'select',
            'intervaldays',
            get_string('recurinterval', 'digestforum'),
            recurrence::get_interval_options($digestforumid)
        );

        $mform->addElement(
            'select',
            'repeatsleft',
            get_string('recurrepeatsleft', 'digestforum'),
            recurrence::get_repeat_options($digestforumid)
        );
        $mform->addHelpButton('repeatsleft', 'recurrepeatsleft', 'digestforum');

        // Repeats are counted from the last send, using whatever interval is chosen.
        $lastsend = $current->nextrun - $current->intervaldays * DAYSECS;
        recurrence::add_last_repeat_preview(
            $mform,
            'intervaldays',
            'repeatsleft',
            (int) $current->intervaldays,
            min((int) $current->repeatsleft, recurrence::get_max_repeats($digestforumid)),
            $lastsend
        );

        $mform->addElement('hidden', 'd');
        $mform->setType('d', PARAM_INT);
        $mform->addElement('hidden', 'action', 'edit');
        $mform->setType('action', PARAM_ALPHA);

        $this->add_action_buttons(true, get_string('savechanges'));
    }

    /**
     * Validate the schedule against the forum's limits.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $errors += recurrence::validate_schedule(
            (int) $data['intervaldays'],
            (int) $data['repeatsleft'],
            'intervaldays',
            'repeatsleft',
            $this->_customdata['digestforumid']
        );
        return $errors;
    }
}
