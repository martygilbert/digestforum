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

namespace mod_digestforum;

use context_module;
use stdClass;

/**
 * Recurring posts: the first post of a discussion re-sent in the digest a set number of times.
 *
 * @package    mod_digestforum
 * @copyright  2026 Marty Gilbert
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recurrence {
    /** @var string The table holding recurrence schedules. */
    const TABLE = 'digestforum_recurrences';

    /** @var int Largest interval, in days, offered on the forms. */
    const MAX_INTERVAL = 30;

    /** @var int Largest number of repeats any setting can allow. */
    const MAX_REPEATS = 20;

    /**
     * @var string Selects queue entries holding repeats of a post: they are stamped with the time they were queued,
     * which is always later than the post's creation, while the post's own first send is stamped with its creation time.
     */
    const REPEAT_QUEUE_SELECT = 'postid = :postid AND timemodified > :created';

    /**
     * The site's smallest number of days allowed between repeats (site setting, between 1 and MAX_INTERVAL).
     *
     * @return int
     */
    public static function get_site_min_interval(): int {
        global $CFG;
        $min = isset($CFG->digestforum_recurringmininterval) ? (int) $CFG->digestforum_recurringmininterval : 2;
        return max(1, min($min, self::MAX_INTERVAL));
    }

    /**
     * The smallest number of days allowed between repeats: the site minimum, or the forum's own if stricter.
     *
     * @param int|null $digestforumid Null for the site minimum alone.
     * @return int
     */
    public static function get_min_interval(?int $digestforumid = null): int {
        global $DB;
        $min = self::get_site_min_interval();
        if ($digestforumid) {
            $forummin = (int) $DB->get_field('digestforum', 'recurringmininterval', ['id' => $digestforumid]);
            $min = max($min, min($forummin, self::MAX_INTERVAL));
        }
        return $min;
    }

    /**
     * Interval choices for a select element: days => label.
     *
     * @param int|null $digestforumid Limit to the forum's minimum; null for the site minimum.
     * @return array
     */
    public static function get_interval_options(?int $digestforumid = null): array {
        $options = [];
        for ($days = self::get_min_interval($digestforumid); $days <= self::MAX_INTERVAL; $days++) {
            $options[$days] = $days == 1 ? '1 ' . get_string('day') : get_string('numdays', 'core', $days);
        }
        return $options;
    }

    /**
     * The site's largest number of repeats (site setting, between 1 and MAX_REPEATS).
     *
     * @return int
     */
    public static function get_site_max_repeats(): int {
        global $CFG;
        $max = isset($CFG->digestforum_recurringmaxrepeats) ? (int) $CFG->digestforum_recurringmaxrepeats : 5;
        return max(1, min($max, self::MAX_REPEATS));
    }

    /**
     * The largest number of repeats allowed: the site maximum, or the forum's own if stricter (lower).
     *
     * @param int|null $digestforumid Null for the site maximum alone.
     * @return int
     */
    public static function get_max_repeats(?int $digestforumid = null): int {
        global $DB;
        $max = self::get_site_max_repeats();
        if ($digestforumid) {
            $forummax = (int) $DB->get_field('digestforum', 'recurringmaxrepeats', ['id' => $digestforumid]);
            if ($forummax > 0) {
                $max = min($max, $forummax);
            }
        }
        return $max;
    }

    /**
     * Repeat count choices for a select element: count => count.
     *
     * @param int|null $digestforumid Limit to the forum's maximum; null for the site maximum.
     * @return array
     */
    public static function get_repeat_options(?int $digestforumid = null): array {
        $options = [];
        for ($count = 1; $count <= self::get_max_repeats($digestforumid); $count++) {
            $options[$count] = $count;
        }
        return $options;
    }

    /**
     * Whether the forum allows recurring posts.
     *
     * @param int $digestforumid
     * @return bool
     */
    public static function is_enabled_for_forum(int $digestforumid): bool {
        global $DB;
        return (bool) $DB->get_field('digestforum', 'allowrecurring', ['id' => $digestforumid]);
    }

    /**
     * Whether the current user may schedule a recurrence for a new discussion in this forum.
     *
     * @param int $digestforumid
     * @param context_module $context
     * @return bool
     */
    public static function can_schedule(int $digestforumid, context_module $context): bool {
        return self::is_enabled_for_forum($digestforumid)
            && has_capability('mod/digestforum:schedulerecurring', $context);
    }

    /**
     * Whether the user may see the recurrence of a discussion.
     *
     * @param stdClass $recurrence
     * @param int $authorid The discussion's first post author.
     * @param context_module $context
     * @param int|null $userid Defaults to the current user.
     * @return bool
     */
    public static function can_view(stdClass $recurrence, int $authorid, context_module $context, ?int $userid = null): bool {
        global $USER;
        $userid = $userid ?? $USER->id;
        return $userid == $authorid || $userid == $recurrence->userid
            || has_capability('mod/digestforum:viewrecurrence', $context, $userid)
            || has_capability('mod/digestforum:managerecurrence', $context, $userid);
    }

    /**
     * Whether the user may cancel the recurrence (the author, or anyone who can manage recurrences).
     *
     * @param stdClass $recurrence
     * @param int $authorid The discussion's first post author.
     * @param context_module $context
     * @param int|null $userid Defaults to the current user.
     * @return bool
     */
    public static function can_cancel(stdClass $recurrence, int $authorid, context_module $context, ?int $userid = null): bool {
        global $USER;
        $userid = $userid ?? $USER->id;
        return $userid == $authorid || $userid == $recurrence->userid
            || has_capability('mod/digestforum:managerecurrence', $context, $userid);
    }

    /**
     * Whether the user may change the interval or number of repeats.
     *
     * @param context_module $context
     * @param int|null $userid Defaults to the current user.
     * @return bool
     */
    public static function can_edit(context_module $context, ?int $userid = null): bool {
        global $USER;
        return has_capability('mod/digestforum:managerecurrence', $context, $userid ?? $USER->id);
    }

    /**
     * Get the recurrence for a discussion, if any.
     *
     * @param int $discussionid
     * @return stdClass|null
     */
    public static function get_for_discussion(int $discussionid): ?stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['discussionid' => $discussionid]) ?: null;
    }

    /**
     * The time from which a new discussion's repeats are counted: now, or its display start if later.
     *
     * @param int $timestart The discussion's display start (0 if none).
     * @param int|null $now
     * @return int
     */
    public static function get_start_time(int $timestart, ?int $now = null): int {
        $now = $now ?? time();
        return max($now, $timestart);
    }

    /**
     * Move a schedule when its discussion's display start changes.
     *
     * Until the post is displayed, its repeats are counted from the display start, so a new start moves them. A
     * start that was and still is in the past leaves the schedule alone, as the post has been showing all along.
     * Once the last repeat is queued, the schedule is left to finish.
     *
     * @param int $discussionid
     * @param int $oldstart The display start before the change (0 if none).
     * @param int $newstart The display start after the change (0 if none).
     * @param int|null $now
     */
    public static function move_for_display_start(int $discussionid, int $oldstart, int $newstart, ?int $now = null): void {
        global $DB;

        $now = $now ?? time();
        if ($oldstart == $newstart || ($oldstart <= $now && $newstart <= $now)) {
            return;
        }
        $recurrence = self::get_for_discussion($discussionid);
        if (!$recurrence || self::is_finishing($recurrence)) {
            return;
        }
        $recurrence->nextrun = self::get_start_time($newstart, $now) + $recurrence->intervaldays * DAYSECS;
        $recurrence->timemodified = $now;
        $DB->update_record(self::TABLE, $recurrence);
    }

    /**
     * When a post queued at the given time goes out: the next digest run, as scheduled by the cron task.
     *
     * @param int $queuetime
     * @return int
     */
    public static function get_digest_time(int $queuetime): int {
        global $CFG;

        $mailhour = $CFG->digestforum_mailtime ?? 7;
        $sitetimezone = \core_date::get_server_timezone();
        $digesttime = usergetmidnight($queuetime, $sitetimezone) + $mailhour * HOURSECS;
        if ($digesttime < $queuetime) {
            $digesttime = usergetmidnight($queuetime + DAYSECS, $sitetimezone) + $mailhour * HOURSECS;
        }
        return $digesttime;
    }

    /**
     * When the last repeat is queued.
     *
     * @param stdClass $recurrence
     * @return int
     */
    public static function get_last_run(stdClass $recurrence): int {
        return $recurrence->nextrun + max(0, $recurrence->repeatsleft - 1) * $recurrence->intervaldays * DAYSECS;
    }

    /**
     * Check an interval and repeat count against the forum's limits.
     *
     * @param int $intervaldays
     * @param int $repeats
     * @param string $intervalfield Form element name for interval errors.
     * @param string $repeatsfield Form element name for repeat count errors.
     * @param int|null $digestforumid Apply the forum's limits; null for the site limits.
     * @return array Form errors, keyed by element name.
     */
    public static function validate_schedule(
        int $intervaldays,
        int $repeats,
        string $intervalfield,
        string $repeatsfield,
        ?int $digestforumid = null
    ): array {
        $errors = [];
        $min = self::get_min_interval($digestforumid);
        if ($intervaldays < $min || $intervaldays > self::MAX_INTERVAL) {
            $errors[$intervalfield] = get_string('recurintervalinvalid', 'digestforum', $min);
        }
        $max = self::get_max_repeats($digestforumid);
        if ($repeats < 1 || $repeats > $max) {
            $errors[$repeatsfield] = get_string('recurrepeatsinvalid', 'digestforum', $max);
        }
        return $errors;
    }

    /**
     * Schedule a discussion's first post to recur.
     *
     * @param int $discussionid
     * @param int $intervaldays
     * @param int $repeats How many times the post is re-sent after the original.
     * @param int $start When the post first appears; the first repeat is one interval later.
     * @param int $userid The user scheduling it.
     * @return int The new record id.
     */
    public static function create(int $discussionid, int $intervaldays, int $repeats, int $start, int $userid): int {
        global $DB;

        $now = time();
        return $DB->insert_record(self::TABLE, (object) [
            'discussionid' => $discussionid,
            'intervaldays' => $intervaldays,
            'nextrun' => $start + $intervaldays * DAYSECS,
            'repeatsleft' => $repeats,
            'userid' => $userid,
            'usermodified' => $userid,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * The next run time after changing the interval: one new interval after the last (or original) send.
     *
     * @param stdClass $recurrence
     * @param int $intervaldays
     * @return int
     */
    public static function get_rescheduled_nextrun(stdClass $recurrence, int $intervaldays): int {
        $lastsend = $recurrence->nextrun - $recurrence->intervaldays * DAYSECS;
        return $lastsend + $intervaldays * DAYSECS;
    }

    /**
     * Change the interval and the number of repeats still to be sent.
     *
     * @param stdClass $recurrence
     * @param int $intervaldays
     * @param int $repeatsleft
     * @param int $userid The user making the change.
     * @return stdClass The updated record.
     */
    public static function update(stdClass $recurrence, int $intervaldays, int $repeatsleft, int $userid): stdClass {
        global $DB;

        $recurrence->nextrun = self::get_rescheduled_nextrun($recurrence, $intervaldays);
        $recurrence->intervaldays = $intervaldays;
        $recurrence->repeatsleft = $repeatsleft;
        $recurrence->usermodified = $userid;
        $recurrence->timemodified = time();
        $DB->update_record(self::TABLE, $recurrence);
        return $recurrence;
    }

    /**
     * Move a recurrence past $now, skipping any missed runs. A run that was sent uses up one repeat, and the
     * recurrence is deleted when none are left.
     *
     * @param stdClass $recurrence
     * @param int $now
     * @param bool $sent Whether the post was queued for this run.
     * @return stdClass|null The updated record, or null if it was deleted.
     */
    public static function advance(stdClass $recurrence, int $now, bool $sent = true): ?stdClass {
        global $DB;

        $repeatsleft = (int) $recurrence->repeatsleft - ($sent ? 1 : 0);
        if ($repeatsleft <= 0) {
            // Keep the schedule until the digest carrying the last repeat has gone, so it can still be cancelled.
            // The task deletes it once that digest time has passed.
            $DB->update_record(self::TABLE, (object) [
                'id' => $recurrence->id,
                'nextrun' => self::get_digest_time($now),
                'repeatsleft' => 0,
            ]);
            return null;
        }

        $step = max(1, (int) $recurrence->intervaldays) * DAYSECS;
        $nextrun = (int) $recurrence->nextrun;
        if ($nextrun <= $now) {
            $nextrun += (intdiv($now - $nextrun, $step) + 1) * $step;
        }

        $DB->update_record(self::TABLE, (object) [
            'id' => $recurrence->id,
            'nextrun' => $nextrun,
            'repeatsleft' => $repeatsleft,
        ]);
        $recurrence->nextrun = $nextrun;
        $recurrence->repeatsleft = $repeatsleft;
        return $recurrence;
    }

    /**
     * Cancel (delete) a recurrence, and withdraw any repeat already queued for the next digest.
     *
     * @param stdClass $recurrence
     */
    public static function cancel(stdClass $recurrence): void {
        global $DB;
        // Delete first: the recurring task re-checks the schedule after queueing and withdraws what it queued if the
        // schedule has gone, so whichever finishes last, no repeat is left queued.
        $DB->delete_records(self::TABLE, ['id' => $recurrence->id]);
        self::withdraw_queued_repeats((int) $recurrence->discussionid);
    }

    /**
     * Whether a schedule has queued its last repeat and only waits for that digest to be sent.
     *
     * @param stdClass $recurrence
     * @return bool
     */
    public static function is_finishing(stdClass $recurrence): bool {
        return (int) $recurrence->repeatsleft <= 0;
    }

    /**
     * Remove repeats of a discussion's first post that are queued for the next digest.
     *
     * Queued repeats are stamped with the time they were queued, which is always later than the post's creation
     * time; the post's own first send is stamped with its creation time, so it is left alone.
     *
     * @param int $discussionid
     */
    public static function withdraw_queued_repeats(int $discussionid): void {
        global $DB;
        if ($post = self::get_first_post($discussionid)) {
            $DB->delete_records_select(
                'digestforum_queue',
                self::REPEAT_QUEUE_SELECT,
                ['postid' => $post->id, 'created' => $post->created]
            );
        }
    }

    /**
     * Whether repeats of a discussion's first post are queued for a digest that has not been sent yet.
     *
     * @param int $discussionid
     * @return bool
     */
    public static function has_queued_repeats(int $discussionid): bool {
        global $DB;
        $post = self::get_first_post($discussionid);
        return $post && $DB->record_exists_select(
            'digestforum_queue',
            self::REPEAT_QUEUE_SELECT,
            ['postid' => $post->id, 'created' => $post->created]
        );
    }

    /**
     * The id and creation time of a discussion's first post.
     *
     * @param int $discussionid
     * @return stdClass|null
     */
    protected static function get_first_post(int $discussionid): ?stdClass {
        global $DB;
        $post = $DB->get_record_sql(
            "SELECT p.id, p.created
               FROM {digestforum_posts} p
               JOIN {digestforum_discussions} d ON d.firstpost = p.id
              WHERE d.id = :discussionid",
            ['discussionid' => $discussionid]
        );
        return $post ?: null;
    }

    /**
     * Remove every queued repeat in a forum, as when recurring posts are turned off.
     *
     * @param int $digestforumid
     */
    public static function withdraw_queued_repeats_for_forum(int $digestforumid): void {
        global $DB;
        $discussionids = $DB->get_fieldset_sql(
            "SELECT r.discussionid
               FROM {" . self::TABLE . "} r
               JOIN {digestforum_discussions} d ON d.id = r.discussionid
              WHERE d.digestforum = :digestforumid",
            ['digestforumid' => $digestforumid]
        );
        foreach ($discussionids as $discussionid) {
            self::withdraw_queued_repeats((int) $discussionid);
        }
    }

    /**
     * Describe a schedule: interval, repeats left, and the digests carrying the next and last repeats.
     *
     * @param stdClass $recurrence
     * @return string
     */
    public static function get_summary(stdClass $recurrence): string {
        $dateformat = get_string('strftimedaydate', 'langconfig');
        if (self::is_finishing($recurrence)) {
            return get_string('recurrencefinishing', 'digestforum', userdate($recurrence->nextrun, $dateformat));
        }
        return get_string('recurrencesummary', 'digestforum', (object) [
            'interval' => $recurrence->intervaldays,
            'repeatsleft' => $recurrence->repeatsleft,
            'nextrun' => userdate(self::get_digest_time($recurrence->nextrun), $dateformat),
            'lastrun' => userdate(self::get_digest_time(self::get_last_run($recurrence)), $dateformat),
        ]);
    }

    /**
     * The date of the digest carrying the last repeat, for a schedule starting at $start.
     *
     * @param int $start When the post first appears.
     * @param int $intervaldays
     * @param int $repeats
     * @return string
     */
    public static function get_last_digest_date(int $start, int $intervaldays, int $repeats): string {
        $lastrun = $start + $repeats * $intervaldays * DAYSECS;
        return userdate(self::get_digest_time($lastrun), get_string('strftimedaydate', 'langconfig'));
    }

    /**
     * Add the "Last repeat" line to a form, with a script that keeps it up to date as the fields change.
     *
     * @param \MoodleQuickForm $mform
     * @param string $intervalfield
     * @param string $repeatsfield
     * @param int $intervaldays Initial interval.
     * @param int $repeats Initial repeat count.
     * @param int|null $fixedstart Count from this time; null counts from now, or the form's display start if later.
     * @param bool $showtotal Also show how many times the post appears in all, counting the original. Only right for
     *      a new post, as nothing has been sent yet.
     * @return \HTML_QuickForm_element The added element.
     */
    public static function add_last_repeat_preview(
        \MoodleQuickForm $mform,
        string $intervalfield,
        string $repeatsfield,
        int $intervaldays,
        int $repeats,
        ?int $fixedstart = null,
        bool $showtotal = false
    ) {
        global $PAGE;

        $start = $fixedstart ?? time();
        $text = self::get_last_digest_date($start, $intervaldays, $repeats);
        $totaltext = '';
        if ($showtotal) {
            // The script fills in the placeholders as the fields change.
            $totaltext = get_string('recurlasttotal', 'digestforum', (object) ['date' => '{date}', 'total' => '{total}']);
            $text = get_string('recurlasttotal', 'digestforum', (object) ['date' => $text, 'total' => $repeats + 1]);
        }
        $element = $mform->addElement(
            'static',
            'recurlast',
            get_string('recurlast', 'digestforum'),
            \html_writer::span($text, '', ['data-region' => 'digestforum-recurrence-last'])
        );

        $PAGE->requires->js_call_amd('mod_digestforum/recurrence_preview', 'init', [array_merge(self::get_preview_config(), [
            'intervalfield' => $intervalfield,
            'repeatsfield' => $repeatsfield,
            'timestartfield' => $fixedstart === null ? 'timestart' : '',
            'fixedstart' => $fixedstart ?? 0,
            'totaltext' => $totaltext,
            'now' => time(),
        ])]);
        return $element;
    }

    /**
     * Settings the preview script needs to work out which digest the last repeat lands in.
     *
     * @return array
     */
    public static function get_preview_config(): array {
        global $CFG;
        return [
            'mailhour' => (int) ($CFG->digestforum_mailtime ?? 7),
            'servertimezone' => \core_date::get_server_timezone(),
            'usertimezone' => \core_date::get_user_timezone(),
        ];
    }

    /**
     * Render the schedule box shown above a discussion, or an empty string if the user may not see it.
     *
     * @param int $discussionid
     * @param int $digestforumid
     * @param int $authorid The discussion's first post author.
     * @param context_module $context
     * @return string
     */
    public static function render_info(int $discussionid, int $digestforumid, int $authorid, context_module $context): string {
        global $OUTPUT;

        $recurrence = self::get_for_discussion($discussionid);
        if (!$recurrence || !self::can_view($recurrence, $authorid, $context)) {
            return '';
        }

        $url = new \moodle_url('/mod/digestforum/recurrence.php', ['d' => $discussionid]);
        $data = [
            'summary' => self::get_summary($recurrence),
            'paused' => !self::is_enabled_for_forum($digestforumid),
            'editurl' => self::can_edit($context) && !self::is_finishing($recurrence)
                ? (new \moodle_url($url, ['action' => 'edit']))->out(false) : null,
            'cancelurl' => self::can_cancel($recurrence, $authorid, $context)
                ? (new \moodle_url($url, ['action' => 'cancel']))->out(false) : null,
        ];
        return $OUTPUT->render_from_template('mod_digestforum/recurrence_info', $data);
    }

    /**
     * Remove the recurrence of a discussion, if any.
     *
     * @param int $discussionid
     */
    public static function delete_for_discussion(int $discussionid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['discussionid' => $discussionid]);
    }
}
