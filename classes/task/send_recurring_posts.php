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

namespace mod_digestforum\task;

use mod_digestforum\recurrence;

/**
 * Queues recurring posts for the digest when they are due.
 *
 * The normal cron only picks up posts created in the last couple of days, so recurring posts are found here and
 * handed to the same queueing code. Queue entries are stamped with the time of the repeat, and users who subscribed
 * after the post was written are included.
 *
 * @package    mod_digestforum
 * @copyright  2026 Marty Gilbert
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class send_recurring_posts extends cron_task {
    /**
     * Get a descriptive name for this task (shown to admins).
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskrecurringposts', 'mod_digestforum');
    }

    /**
     * Execute the scheduled task.
     */
    public function execute() {
        global $CFG, $DB;

        $now = time();

        $this->log_start("Fetching recurring posts due before " . userdate($now));
        $sql = "SELECT r.*,
                       d.digestforum, d.course, d.timestart, d.timeend,
                       f.allowrecurring,
                       p.id AS postid, p.created, p.parent, p.userid AS postuserid, p.deleted
                  FROM {" . recurrence::TABLE . "} r
                  JOIN {digestforum_discussions} d ON d.id = r.discussionid
                  JOIN {digestforum} f ON f.id = d.digestforum
                  JOIN {digestforum_posts} p ON p.id = d.firstpost
                 WHERE r.nextrun <= :now
              ORDER BY r.nextrun ASC";
        $due = $DB->get_records_sql($sql, ['now' => $now]);
        $this->log_finish(sprintf("Found %d", count($due)));

        if (empty($due)) {
            return;
        }

        $timedposts = !empty($CFG->digestforum_enabletimedposts);
        $posts = [];
        $ended = [];
        $waiting = [];
        foreach ($due as $row) {
            if (recurrence::is_finishing($row)) {
                // The schedule is complete once the digest carrying the last repeat has gone. If that digest is late,
                // keep the schedule so the repeat can still be cancelled, and check again next time.
                if (!recurrence::has_queued_repeats((int) $row->discussionid)) {
                    $ended[$row->id] = true;
                }
                continue;
            }
            if ($timedposts && $row->timeend && $row->timeend <= $now) {
                // The discussion's display period is over, so no more repeats can be sent.
                $ended[$row->id] = true;
                continue;
            }
            if (!$row->allowrecurring || !empty($row->deleted)) {
                continue;
            }
            if ($timedposts && $row->timestart > $now) {
                // Not displayed yet.
                continue;
            }
            if ($now < $row->nextrun + DAYSECS && recurrence::has_queued_repeats((int) $row->discussionid)) {
                // The previous repeat's digest has not gone yet, which happens when digests run late. Leave the
                // schedule as it is and try again next run, so that one digest does not carry two repeats. Wait at
                // most a day, so that one recipient's failing digest cannot hold the repeat back from everyone.
                $waiting[$row->id] = true;
                continue;
            }
            $posts[$row->postid] = (object) [
                'id' => $row->postid,
                'discussion' => $row->discussionid,
                'digestforum' => $row->digestforum,
                'course' => $row->course,
                'created' => $row->created,
                'parent' => $row->parent,
                'userid' => $row->postuserid,
            ];
        }

        if (!empty($posts)) {
            $this->log(sprintf("Queueing %d recurring posts", count($posts)));
            $this->queuetime = $now;
            $this->skiplatesubscribers = false;
            $this->process_post_data($posts);
        }

        // Advance every due schedule, including skipped ones, so missed repeats are not sent in a burst later.
        // Only repeats that were sent count towards the total.
        $this->log_start("Advancing schedules");
        $finished = 0;
        foreach ($due as $row) {
            if (isset($ended[$row->id])) {
                $DB->delete_records(recurrence::TABLE, ['id' => $row->id]);
                $finished++;
                continue;
            }
            if (recurrence::is_finishing($row) || isset($waiting[$row->id])) {
                continue;
            }
            $queued = isset($posts[$row->postid]);
            $record = $DB->get_record(recurrence::TABLE, ['id' => $row->id]);
            if (!$record) {
                // Cancelled while this task was running: withdraw what was just queued.
                if ($queued) {
                    recurrence::withdraw_queued_repeats((int) $row->discussionid);
                }
                continue;
            }
            if ($queued && !$DB->get_field('digestforum', 'allowrecurring', ['id' => $row->digestforum])) {
                // Recurring posts were turned off while this task was running.
                recurrence::withdraw_queued_repeats((int) $row->discussionid);
                $queued = false;
            }
            if (recurrence::advance($record, $now, $queued) === null) {
                $finished++;
            }
        }
        $this->log_finish(sprintf("Done. %d recurrences finished.", $finished));
    }
}
