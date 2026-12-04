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

use mod_digestforum_tests_cron_trait;
use mod_digestforum_tests_generator_trait;

defined('MOODLE_INTERNAL') || die;

global $CFG;
require_once($CFG->dirroot . '/mod/digestforum/lib.php');
require_once(__DIR__ . '/cron_trait.php');
require_once(__DIR__ . '/generator_trait.php');

/**
 * Tests for recurring posts.
 *
 * @package    mod_digestforum
 * @category   test
 * @copyright  2026 Marty Gilbert
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_digestforum\recurrence::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_digestforum\task\send_recurring_posts::class)]
final class recurrence_test extends \advanced_testcase {
    use mod_digestforum_tests_cron_trait;
    use mod_digestforum_tests_generator_trait;

    /** @var \core\test\phpunit\message_sink */
    protected $messagesink;

    /** @var \core\test\phpunit\message_sink */
    protected $mailsink;

    /**
     * Set up mail sinks and cron settings.
     */
    public function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();

        $this->preventResetByRollback();
        $this->messagesink = $this->redirectMessages();
        $this->mailsink = $this->redirectEmails();

        $CFG->digestforum_mailtime = -1;
        $CFG->maxeditingtime = 1;
        $CFG->digestforum_enabletimedposts = 1;
        $CFG->digestforum_recurringmininterval = 2;

        subscriptions::reset_digestforum_cache();
        subscriptions::reset_discussion_cache();
    }

    /**
     * Close the sinks.
     */
    public function tearDown(): void {
        $this->messagesink->close();
        $this->mailsink->close();
        parent::tearDown();
    }

    /**
     * Create a course, a forum, a student author and a subscribed student reader.
     *
     * The first post is dated ten days ago and already mailed, so the normal cron ignores it.
     *
     * @param array $forumfields
     * @return \stdClass
     */
    protected function setup_forum(array $forumfields = []): \stdClass {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $forum = $this->getDataGenerator()->create_module(
            'digestforum',
            (object) ($forumfields + ['course' => $course->id, 'forcesubscribe' => DFORUM_FORCESUBSCRIBE])
        );
        [$author, $reader] = $this->helper_create_users($course, 2, $this->get_role_id('student'));
        [$discussion, $post] = $this->helper_post_to_digestforum($forum, $author);

        $created = time() - 10 * DAYSECS;
        $DB->set_field('digestforum_posts', 'created', $created, ['id' => $post->id]);
        $DB->set_field('digestforum_posts', 'mailed', DFORUM_MAILED_SUCCESS, ['id' => $post->id]);
        $post->created = $created;

        $context = \context_module::instance($forum->cmid);
        return (object) compact('course', 'forum', 'author', 'reader', 'discussion', 'post', 'context');
    }

    /**
     * Run the recurring posts task and return its output.
     *
     * @return string
     */
    protected function run_recurring_task(): string {
        ob_start();
        \core\cron::setup_user();
        $task = new task\send_recurring_posts();
        $task->execute();
        $output = ob_get_clean();

        // Queue entries are only picked up when strictly older than the digest run.
        $GLOBALS['DB']->execute("UPDATE {digestforum_queue} SET timemodified = timemodified - 1");
        return $output;
    }

    /**
     * Make a recurrence that is due now.
     *
     * @param \stdClass $discussion
     * @param int $userid
     * @param int $intervaldays
     * @param int $repeats
     * @return \stdClass
     */
    protected function create_due_recurrence(
        \stdClass $discussion,
        int $userid,
        int $intervaldays = 2,
        int $repeats = 3
    ): \stdClass {
        global $DB;
        $id = recurrence::create($discussion->id, $intervaldays, $repeats, time() - $intervaldays * DAYSECS - 60, $userid);
        return $DB->get_record(recurrence::TABLE, ['id' => $id]);
    }

    public function test_create_schedules_first_repeat_one_interval_after_start(): void {
        $data = $this->setup_forum();
        $start = time() + DAYSECS;

        $id = recurrence::create($data->discussion->id, 3, 4, $start, $data->author->id);

        $record = recurrence::get_for_discussion($data->discussion->id);
        $this->assertEquals($id, $record->id);
        $this->assertEquals($start + 3 * DAYSECS, $record->nextrun);
        $this->assertEquals(4, $record->repeatsleft);
        $this->assertEquals($start + 12 * DAYSECS, recurrence::get_last_run($record));
        $this->assertEquals($data->author->id, $record->userid);
    }

    public function test_get_start_time_uses_later_of_now_and_display_start(): void {
        $now = 1000000;
        $this->assertEquals($now, recurrence::get_start_time(0, $now));
        $this->assertEquals($now, recurrence::get_start_time($now - 50, $now));
        $this->assertEquals($now + 50, recurrence::get_start_time($now + 50, $now));
    }

    public function test_digest_time_is_next_mail_hour_in_server_timezone(): void {
        global $CFG;
        $this->setTimezone('Europe/London', 'Europe/London');
        $CFG->digestforum_mailtime = 7;

        $before = make_timestamp(2026, 12, 2, 6, 30, 0, 'Europe/London');
        $after = make_timestamp(2026, 12, 2, 8, 0, 0, 'Europe/London');

        $this->assertEquals(make_timestamp(2026, 12, 2, 7, 0, 0, 'Europe/London'), recurrence::get_digest_time($before));
        $this->assertEquals(make_timestamp(2026, 12, 3, 7, 0, 0, 'Europe/London'), recurrence::get_digest_time($after));
    }

    public function test_advance_uses_a_repeat_only_when_sent_and_skips_missed_runs(): void {
        $data = $this->setup_forum();
        $now = time();
        $id = recurrence::create($data->discussion->id, 2, 3, $now - 7 * DAYSECS, $data->author->id);
        $record = recurrence::get_for_discussion($data->discussion->id);
        // First repeat was due 5 days ago; runs at -5, -3, -1 days were missed, next is +1 day.
        $this->assertEquals($now - 5 * DAYSECS, $record->nextrun);

        $updated = recurrence::advance($record, $now, false);
        $this->assertEquals($now + DAYSECS, $updated->nextrun);
        $this->assertEquals(3, $updated->repeatsleft);
        $this->assertEquals($id, $updated->id);

        $updated = recurrence::advance($updated, $now + 2 * DAYSECS, true);
        $this->assertEquals($now + 3 * DAYSECS, $updated->nextrun);
        $this->assertEquals(2, recurrence::get_for_discussion($data->discussion->id)->repeatsleft);
    }

    public function test_advance_keeps_schedule_until_last_digest(): void {
        $data = $this->setup_forum();
        $record = $this->create_due_recurrence($data->discussion, $data->author->id, 2, 1);
        $now = time();

        $this->assertNull(recurrence::advance($record, $now, true));

        // The schedule stays, finishing, until the digest carrying the last repeat.
        $finishing = recurrence::get_for_discussion($data->discussion->id);
        $this->assertTrue(recurrence::is_finishing($finishing));
        $this->assertEquals(recurrence::get_digest_time($now), $finishing->nextrun);
        $date = userdate($finishing->nextrun, get_string('strftimedaydate', 'langconfig'));
        $this->assertEquals(get_string('recurrencefinishing', 'digestforum', $date), recurrence::get_summary($finishing));
    }

    public function test_validate_schedule(): void {
        $this->assertEquals([], recurrence::validate_schedule(2, 5, 'i', 'r'));
        $this->assertArrayHasKey('i', recurrence::validate_schedule(1, 3, 'i', 'r'));
        $this->assertArrayHasKey('i', recurrence::validate_schedule(31, 3, 'i', 'r'));
        $this->assertArrayHasKey('r', recurrence::validate_schedule(2, 0, 'i', 'r'));
        $this->assertArrayHasKey('r', recurrence::validate_schedule(2, 6, 'i', 'r'));
    }

    public function test_interval_options_start_at_site_minimum(): void {
        global $CFG;
        $CFG->digestforum_recurringmininterval = 3;
        $options = recurrence::get_interval_options();
        $this->assertEquals(3, array_key_first($options));
        $this->assertEquals(recurrence::MAX_INTERVAL, array_key_last($options));
    }

    public function test_forum_minimum_can_be_stricter_but_not_looser_than_site(): void {
        global $CFG, $DB;
        $CFG->digestforum_recurringmininterval = 3;
        $data = $this->setup_forum();
        $forumid = (int) $data->forum->id;

        // 0 (not set) uses the site minimum.
        $DB->set_field('digestforum', 'recurringmininterval', 0, ['id' => $forumid]);
        $this->assertEquals(3, recurrence::get_min_interval($forumid));

        // A stricter forum minimum applies.
        $DB->set_field('digestforum', 'recurringmininterval', 7, ['id' => $forumid]);
        $this->assertEquals(7, recurrence::get_min_interval($forumid));
        $this->assertEquals(7, array_key_first(recurrence::get_interval_options($forumid)));
        $this->assertArrayHasKey('i', recurrence::validate_schedule(5, 1, 'i', 'r', $forumid));
        $this->assertEquals([], recurrence::validate_schedule(7, 1, 'i', 'r', $forumid));

        // A looser forum minimum is overridden by the site minimum.
        $DB->set_field('digestforum', 'recurringmininterval', 1, ['id' => $forumid]);
        $this->assertEquals(3, recurrence::get_min_interval($forumid));

        // Without a forum, only the site minimum applies.
        $this->assertEquals(3, recurrence::get_min_interval());
    }

    public function test_forum_maximum_repeats_can_be_stricter_but_not_looser_than_site(): void {
        global $CFG, $DB;
        $CFG->digestforum_recurringmaxrepeats = 5;
        $data = $this->setup_forum();
        $forumid = (int) $data->forum->id;

        // 0 (not set) uses the site maximum.
        $DB->set_field('digestforum', 'recurringmaxrepeats', 0, ['id' => $forumid]);
        $this->assertEquals(5, recurrence::get_max_repeats($forumid));
        $this->assertEquals(5, array_key_last(recurrence::get_repeat_options($forumid)));

        // A stricter (lower) forum maximum applies.
        $DB->set_field('digestforum', 'recurringmaxrepeats', 2, ['id' => $forumid]);
        $this->assertEquals(2, recurrence::get_max_repeats($forumid));
        $this->assertEquals([1 => 1, 2 => 2], recurrence::get_repeat_options($forumid));
        $this->assertArrayHasKey('r', recurrence::validate_schedule(2, 3, 'i', 'r', $forumid));
        $this->assertEquals([], recurrence::validate_schedule(2, 2, 'i', 'r', $forumid));

        // A looser forum maximum is overridden by the site maximum.
        $DB->set_field('digestforum', 'recurringmaxrepeats', 9, ['id' => $forumid]);
        $this->assertEquals(5, recurrence::get_max_repeats($forumid));

        // The site maximum itself is capped.
        $CFG->digestforum_recurringmaxrepeats = 500;
        $this->assertEquals(recurrence::MAX_REPEATS, recurrence::get_site_max_repeats());
    }

    public function test_update_reschedules_from_last_send(): void {
        $data = $this->setup_forum();
        $start = time();
        recurrence::create($data->discussion->id, 2, 5, $start, $data->author->id);
        $record = recurrence::get_for_discussion($data->discussion->id);

        $teacher = $this->getDataGenerator()->create_and_enrol($data->course, 'teacher');
        recurrence::update($record, 5, 2, $teacher->id);

        $record = recurrence::get_for_discussion($data->discussion->id);
        $this->assertEquals(5, $record->intervaldays);
        $this->assertEquals($start + 5 * DAYSECS, $record->nextrun);
        $this->assertEquals(2, $record->repeatsleft);
        $this->assertEquals($teacher->id, $record->usermodified);
        $this->assertEquals($data->author->id, $record->userid);
    }

    public function test_summary_names_next_and_last_digest(): void {
        $data = $this->setup_forum();
        $start = time();
        recurrence::create($data->discussion->id, 2, 3, $start, $data->author->id);
        $record = recurrence::get_for_discussion($data->discussion->id);
        $format = get_string('strftimedaydate', 'langconfig');

        $summary = recurrence::get_summary($record);

        $this->assertStringContainsString('Repeats left: 3', $summary);
        $this->assertStringContainsString(userdate(recurrence::get_digest_time($start + 2 * DAYSECS), $format), $summary);
        $this->assertStringContainsString(userdate(recurrence::get_digest_time($start + 6 * DAYSECS), $format), $summary);
        $this->assertEquals(
            userdate(recurrence::get_digest_time($start + 6 * DAYSECS), $format),
            recurrence::get_last_digest_date($start, 2, 3)
        );
    }

    public function test_task_resends_post_in_digest_and_advances(): void {
        global $DB;
        $data = $this->setup_forum();
        $record = $this->create_due_recurrence($data->discussion, $data->author->id);

        $output = $this->run_recurring_task();

        $this->assertMatchesRegularExpression('/Queueing 1 recurring posts/', $output);
        $this->assertTrue($DB->record_exists('digestforum_queue', ['userid' => $data->reader->id, 'postid' => $data->post->id]));
        $this->send_digest_posts_and_assert($data->reader, [$data->post]);

        $updated = recurrence::get_for_discussion($data->discussion->id);
        $this->assertEquals($record->nextrun + 2 * DAYSECS, $updated->nextrun);
        $this->assertGreaterThan(time(), $updated->nextrun);
        $this->assertEquals(2, $updated->repeatsleft);
    }

    /**
     * Cancelling withdraws a repeat already queued for the next digest, but not the post's own first send.
     */
    public function test_cancel_withdraws_queued_repeat(): void {
        global $DB;
        $data = $this->setup_forum();
        $this->create_due_recurrence($data->discussion, $data->author->id);
        $this->run_recurring_task();
        $this->assertTrue($DB->record_exists('digestforum_queue', ['userid' => $data->reader->id, 'postid' => $data->post->id]));

        // The author is still waiting for the post's first send.
        $DB->insert_record('digestforum_queue', (object) [
            'userid' => $data->author->id,
            'discussionid' => $data->discussion->id,
            'postid' => $data->post->id,
            'timemodified' => $data->post->created,
        ]);

        recurrence::cancel(recurrence::get_for_discussion($data->discussion->id));

        $this->assertNull(recurrence::get_for_discussion($data->discussion->id));
        $this->assertFalse($DB->record_exists('digestforum_queue', ['userid' => $data->reader->id]));
        $remaining = $DB->get_records('digestforum_queue', ['postid' => $data->post->id]);
        $this->assertCount(1, $remaining);
        $this->assertEquals($data->post->created, reset($remaining)->timemodified);

        ob_start();
        $this->runAdhocTasks(task\send_user_digests::class, $data->reader->id);
        ob_end_clean();
        $this->assertEmpty(array_filter(
            $this->messagesink->get_messages_by_component('mod_digestforum'),
            fn($m) => $m->useridto == $data->reader->id
        ));
    }

    public function test_task_ends_recurrence_after_last_repeat(): void {
        global $DB;
        $data = $this->setup_forum();
        $this->create_due_recurrence($data->discussion, $data->author->id, 2, 1);

        $output = $this->run_recurring_task();

        $this->assertTrue($DB->record_exists('digestforum_queue', ['userid' => $data->reader->id, 'postid' => $data->post->id]));
        $this->assertMatchesRegularExpression('/1 recurrences finished/', $output);

        // Until that digest goes, the schedule can still be cancelled, but not edited.
        $finishing = recurrence::get_for_discussion($data->discussion->id);
        $this->assertTrue(recurrence::is_finishing($finishing));
        $this->setAdminUser();
        $html = recurrence::render_info($data->discussion->id, $data->forum->id, $data->author->id, $data->context);
        $this->assertStringContainsString('action=cancel', $html);
        $this->assertStringNotContainsString('action=edit', $html);

        // If the digest is late, the schedule is kept while the repeat is still queued.
        $DB->set_field(recurrence::TABLE, 'nextrun', time() - 1, ['id' => $finishing->id]);
        $this->run_recurring_task();
        $this->assertTrue(recurrence::is_finishing(recurrence::get_for_discussion($data->discussion->id)));
        $this->assertTrue($DB->record_exists('digestforum_queue', ['postid' => $data->post->id]));

        // Once the digest has gone, the task removes it without sending anything more.
        $DB->delete_records('digestforum_queue');
        $output = $this->run_recurring_task();
        $this->assertNull(recurrence::get_for_discussion($data->discussion->id));
        $this->assertEquals(0, $DB->count_records('digestforum_queue'));
        $this->assertDoesNotMatchRegularExpression('/Queueing/', $output);
    }

    /**
     * A repeat waits while the previous one is still queued, so a late digest does not carry the post twice.
     */
    public function test_repeat_waits_for_late_digest(): void {
        global $DB;
        $data = $this->setup_forum();
        $record = $this->create_due_recurrence($data->discussion, $data->author->id, 1, 3);
        $this->run_recurring_task();
        $queued = $DB->count_records('digestforum_queue', ['postid' => $data->post->id]);
        $this->assertGreaterThan(0, $queued);

        // The next repeat falls due before the digest has gone: it waits, untouched.
        $DB->set_field(recurrence::TABLE, 'nextrun', time() - 60, ['id' => $record->id]);
        $this->run_recurring_task();
        $this->assertEquals($queued, $DB->count_records('digestforum_queue', ['postid' => $data->post->id]));
        $waiting = recurrence::get_for_discussion($data->discussion->id);
        $this->assertEquals(2, $waiting->repeatsleft);
        $this->assertLessThan(time(), $waiting->nextrun);

        // Once the digest has gone, the repeat is queued on the next run.
        $DB->delete_records('digestforum_queue');
        $this->run_recurring_task();
        $this->assertEquals($queued, $DB->count_records('digestforum_queue', ['postid' => $data->post->id]));
        $this->assertEquals(1, recurrence::get_for_discussion($data->discussion->id)->repeatsleft);

        // A repeat waits at most a day, even if the previous one is still queued.
        $DB->set_field(recurrence::TABLE, 'nextrun', time() - DAYSECS - 60, ['id' => $record->id]);
        $this->run_recurring_task();
        $this->assertEquals(2 * $queued, $DB->count_records('digestforum_queue', ['postid' => $data->post->id]));
        $this->assertTrue(recurrence::is_finishing(recurrence::get_for_discussion($data->discussion->id)));
    }

    /**
     * Run the recurring task with a change made after it has read the due schedules but before it queues them.
     *
     * @param callable $change
     */
    protected function run_recurring_task_with_change(callable $change): void {
        $task = new class ($change) extends task\send_recurring_posts {
            /** @var callable */
            private $change;

            /**
             * Remember the change to make.
             *
             * @param callable $change
             */
            public function __construct(callable $change) {
                $this->change = $change;
            }

            /**
             * Make the change, then queue as usual.
             *
             * @param \stdClass[] $posts
             */
            protected function process_post_data($posts) {
                ($this->change)();
                parent::process_post_data($posts);
            }
        };
        ob_start();
        \core\cron::setup_user();
        $task->execute();
        ob_end_clean();
    }

    /**
     * A cancel made while the task is queueing leaves no repeat queued.
     */
    public function test_cancel_during_task_leaves_nothing_queued(): void {
        global $DB;
        $data = $this->setup_forum();
        $this->create_due_recurrence($data->discussion, $data->author->id);

        $this->run_recurring_task_with_change(function () use ($data) {
            recurrence::cancel(recurrence::get_for_discussion($data->discussion->id));
        });

        $this->assertNull(recurrence::get_for_discussion($data->discussion->id));
        $this->assertFalse($DB->record_exists('digestforum_queue', ['postid' => $data->post->id]));
    }

    /**
     * Turning off recurring posts while the task is queueing withdraws the repeat and does not use it up.
     */
    public function test_disabling_during_task_leaves_nothing_queued(): void {
        global $DB;
        $data = $this->setup_forum();
        $this->create_due_recurrence($data->discussion, $data->author->id);

        $this->run_recurring_task_with_change(function () use ($data, $DB) {
            $DB->set_field('digestforum', 'allowrecurring', 0, ['id' => $data->forum->id]);
        });

        $this->assertFalse($DB->record_exists('digestforum_queue', ['postid' => $data->post->id]));
        $this->assertEquals(3, recurrence::get_for_discussion($data->discussion->id)->repeatsleft);
    }

    /**
     * The last repeat can be withdrawn by cancelling while it waits for its digest.
     */
    public function test_cancel_withdraws_last_queued_repeat(): void {
        global $DB;
        $data = $this->setup_forum();
        $this->create_due_recurrence($data->discussion, $data->author->id, 2, 1);
        $this->run_recurring_task();
        $this->assertTrue($DB->record_exists('digestforum_queue', ['postid' => $data->post->id]));

        recurrence::cancel(recurrence::get_for_discussion($data->discussion->id));

        $this->assertNull(recurrence::get_for_discussion($data->discussion->id));
        $this->assertFalse($DB->record_exists('digestforum_queue', ['postid' => $data->post->id]));
    }

    /**
     * Turning off recurring posts withdraws repeats already queued, but keeps the schedule and other posts.
     */
    public function test_disabling_recurring_posts_withdraws_queued_repeats(): void {
        global $DB;
        $data = $this->setup_forum();
        $this->create_due_recurrence($data->discussion, $data->author->id);
        $this->run_recurring_task();
        [$otherdiscussion, $otherpost] = $this->helper_post_to_digestforum($data->forum, $data->author);
        $DB->insert_record('digestforum_queue', (object) [
            'userid' => $data->reader->id,
            'discussionid' => $otherdiscussion->id,
            'postid' => $otherpost->id,
            'timemodified' => $otherpost->created,
        ]);

        $forum = $DB->get_record('digestforum', ['id' => $data->forum->id]);
        $forum->coursemodule = $data->forum->cmid;
        $forum->instance = $forum->id;
        $forum->cmidnumber = '';
        $forum->allowrecurring = 0;
        digestforum_update_instance($forum, null);

        $this->assertFalse($DB->record_exists('digestforum_queue', ['postid' => $data->post->id]));
        $this->assertTrue($DB->record_exists('digestforum_queue', ['postid' => $otherpost->id]));
        $this->assertNotNull(recurrence::get_for_discussion($data->discussion->id));
    }

    public function test_task_sends_edited_post(): void {
        global $DB;
        $data = $this->setup_forum();
        $this->create_due_recurrence($data->discussion, $data->author->id);
        $DB->set_field('digestforum_posts', 'message', 'Edited message for the repeat', ['id' => $data->post->id]);

        $this->run_recurring_task();
        ob_start();
        $this->runAdhocTasks(task\send_user_digests::class, $data->reader->id);
        ob_end_clean();

        $messages = $this->messagesink->get_messages_by_component('mod_digestforum');
        $this->assertCount(1, $messages);
        $message = reset($messages);
        $this->assertStringContainsString('Edited message for the repeat', $message->fullmessage);
    }

    public function test_task_includes_users_who_subscribed_after_the_post(): void {
        global $DB;
        $data = $this->setup_forum(['forcesubscribe' => DFORUM_CHOOSESUBSCRIBE]);
        $forum = $DB->get_record('digestforum', ['id' => $data->forum->id]);
        subscriptions::subscribe_user_to_discussion($data->reader->id, $data->discussion);
        $this->assertGreaterThan(
            $data->post->created,
            $DB->get_field('digestforum_discussion_subs', 'preference', ['userid' => $data->reader->id])
        );
        $this->assertTrue(subscriptions::is_subscribed($data->reader->id, $forum, $data->discussion->id));

        $this->create_due_recurrence($data->discussion, $data->author->id);
        $this->run_recurring_task();

        $this->assertTrue($DB->record_exists('digestforum_queue', ['userid' => $data->reader->id, 'postid' => $data->post->id]));
    }

    public function test_task_skips_when_forum_disallows_but_still_advances(): void {
        global $DB;
        $data = $this->setup_forum(['allowrecurring' => 0]);
        $record = $this->create_due_recurrence($data->discussion, $data->author->id);

        $this->run_recurring_task();

        $this->assertFalse($DB->record_exists('digestforum_queue', ['postid' => $data->post->id]));
        $updated = recurrence::get_for_discussion($data->discussion->id);
        $this->assertGreaterThan($record->nextrun, $updated->nextrun);
        // Skipped runs do not use up repeats.
        $this->assertEquals(3, $updated->repeatsleft);
    }

    public function test_task_ends_recurrence_after_display_period(): void {
        global $DB;
        $data = $this->setup_forum();
        $DB->set_field('digestforum_discussions', 'timeend', time() - HOURSECS, ['id' => $data->discussion->id]);
        $this->create_due_recurrence($data->discussion, $data->author->id);

        $this->run_recurring_task();

        $this->assertFalse($DB->record_exists('digestforum_queue', ['postid' => $data->post->id]));
        $this->assertNull(recurrence::get_for_discussion($data->discussion->id));
    }

    public function test_task_waits_for_display_start_without_using_repeats(): void {
        global $DB;
        $data = $this->setup_forum();
        $DB->set_field('digestforum_discussions', 'timestart', time() + 5 * DAYSECS, ['id' => $data->discussion->id]);
        $this->create_due_recurrence($data->discussion, $data->author->id);

        $this->run_recurring_task();

        $this->assertFalse($DB->record_exists('digestforum_queue', ['postid' => $data->post->id]));
        $this->assertEquals(3, recurrence::get_for_discussion($data->discussion->id)->repeatsleft);
    }

    public function test_task_skips_deleted_post(): void {
        global $DB;
        $data = $this->setup_forum();
        $DB->set_field('digestforum_posts', 'deleted', 1, ['id' => $data->post->id]);
        $this->create_due_recurrence($data->discussion, $data->author->id);

        $this->run_recurring_task();

        $this->assertFalse($DB->record_exists('digestforum_queue', ['postid' => $data->post->id]));
    }

    public function test_task_ignores_recurrences_not_yet_due(): void {
        global $DB;
        $data = $this->setup_forum();
        recurrence::create($data->discussion->id, 2, 3, time(), $data->author->id);

        $output = $this->run_recurring_task();

        $this->assertMatchesRegularExpression('/Found 0/', $output);
        $this->assertFalse($DB->record_exists('digestforum_queue', ['postid' => $data->post->id]));
    }

    public function test_deleting_discussion_removes_recurrence(): void {
        global $DB;
        $data = $this->setup_forum();
        $this->create_due_recurrence($data->discussion, $data->author->id);
        $cm = get_coursemodule_from_instance('digestforum', $data->forum->id);
        $forum = $DB->get_record('digestforum', ['id' => $data->forum->id]);
        $discussion = $DB->get_record('digestforum_discussions', ['id' => $data->discussion->id]);

        digestforum_delete_discussion($discussion, false, $data->course, $cm, $forum);

        $this->assertNull(recurrence::get_for_discussion($data->discussion->id));
    }

    public function test_permissions(): void {
        $data = $this->setup_forum();
        $record = $this->create_due_recurrence($data->discussion, $data->author->id);
        $teacher = $this->getDataGenerator()->create_and_enrol($data->course, 'teacher');
        $context = $data->context;
        $authorid = $data->author->id;

        // The author can see and cancel, but not edit.
        $this->assertTrue(recurrence::can_view($record, $authorid, $context, $authorid));
        $this->assertTrue(recurrence::can_cancel($record, $authorid, $context, $authorid));
        $this->assertFalse(recurrence::can_edit($context, $authorid));

        // Another student can do none of these.
        $this->assertFalse(recurrence::can_view($record, $authorid, $context, $data->reader->id));
        $this->assertFalse(recurrence::can_cancel($record, $authorid, $context, $data->reader->id));
        $this->assertFalse(recurrence::can_edit($context, $data->reader->id));

        // A non-editing teacher can do all of them.
        $this->assertTrue(recurrence::can_view($record, $authorid, $context, $teacher->id));
        $this->assertTrue(recurrence::can_cancel($record, $authorid, $context, $teacher->id));
        $this->assertTrue(recurrence::can_edit($context, $teacher->id));
    }

    public function test_legacy_forum_record_has_every_table_field(): void {
        global $DB;
        $data = $this->setup_forum(['allowrecurring' => 0]);

        $vault = \mod_digestforum\local\container::get_vault_factory()->get_digestforum_vault();
        $mapper = \mod_digestforum\local\container::get_legacy_data_mapper_factory()->get_digestforum_data_mapper();
        $record = $mapper->to_legacy_object($vault->get_from_id($data->forum->id));

        // Event snapshots require the full set of table fields.
        $columns = array_keys($DB->get_columns('digestforum'));
        $this->assertEquals([], array_diff($columns, array_keys((array) $record)));
        $this->assertEquals(0, $record->allowrecurring);
    }

    public function test_can_schedule_respects_forum_setting_and_capability(): void {
        global $DB;
        $data = $this->setup_forum();

        $this->setUser($data->author);
        $this->assertTrue(recurrence::can_schedule($data->forum->id, $data->context));

        $DB->set_field('digestforum', 'allowrecurring', 0, ['id' => $data->forum->id]);
        $this->assertFalse(recurrence::can_schedule($data->forum->id, $data->context));

        $DB->set_field('digestforum', 'allowrecurring', 1, ['id' => $data->forum->id]);
        $studentrole = $this->get_role_id('student');
        assign_capability('mod/digestforum:schedulerecurring', CAP_PROHIBIT, $studentrole, $data->context->id);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertFalse(recurrence::can_schedule($data->forum->id, $data->context));
    }

    /**
     * Changing a discussion's display start moves a schedule that has not started yet.
     */
    public function test_moving_display_start_moves_schedule(): void {
        global $DB;
        $data = $this->setup_forum();
        $now = time();
        $start = $now + 5 * DAYSECS;
        $DB->set_field('digestforum_discussions', 'timestart', $start, ['id' => $data->discussion->id]);
        recurrence::create($data->discussion->id, 2, 3, recurrence::get_start_time($start), $data->author->id);
        $this->setUser($data->author);
        $edit = function (int $timestart) use ($data): int {
            $post = ['id' => $data->post->id, 'itemid' => 0, 'timestart' => $timestart, 'timeend' => 0];
            digestforum_update_post((object) $post, null);
            return (int) recurrence::get_for_discussion($data->discussion->id)->nextrun;
        };

        // Moving the start later moves the first repeat with it.
        $this->assertEquals($now + 12 * DAYSECS, $edit($now + 10 * DAYSECS));

        // Clearing the start counts from now.
        $this->assertEqualsWithDelta(time() + 2 * DAYSECS, $edit(0), 5);

        // The post is showing, so a start in the past changes nothing.
        $nextrun = (int) recurrence::get_for_discussion($data->discussion->id)->nextrun;
        $this->assertEquals($nextrun, $edit($now - DAYSECS));

        // Once the last repeat is queued, the schedule is left to finish.
        $DB->set_field(recurrence::TABLE, 'repeatsleft', 0, ['discussionid' => $data->discussion->id]);
        $this->assertEquals($nextrun, $edit($now + 3 * DAYSECS));
    }

    /**
     * The new post form's "Last repeat" line counts the original post in the total; the edit form shows only the date.
     */
    public function test_last_repeat_preview_shows_total_for_new_posts(): void {
        global $CFG;
        require_once($CFG->libdir . '/formslib.php');
        $this->setAdminUser();
        $start = time();
        $date = recurrence::get_last_digest_date($start, 2, 3);

        $mform = new \MoodleQuickForm('test', 'post', '');
        $element = recurrence::add_last_repeat_preview($mform, 'interval', 'repeats', 2, 3, $start, true);
        $this->assertStringContainsString(
            get_string('recurlasttotal', 'digestforum', (object) ['date' => $date, 'total' => 4]),
            $element->toHtml()
        );

        $mform = new \MoodleQuickForm('test', 'post', '');
        $element = recurrence::add_last_repeat_preview($mform, 'interval', 'repeats', 2, 3, $start);
        $this->assertStringNotContainsString('(', strip_tags($element->toHtml()));
        $this->assertStringContainsString($date, $element->toHtml());
    }
}
