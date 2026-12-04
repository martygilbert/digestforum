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

/**
 * Tests for copying files that posts borrow from other posts.
 *
 * @package    mod_digestforum
 * @copyright  2026 Marty Gilbert
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_digestforum\borrowed_files
 */
final class borrowed_files_test extends \advanced_testcase {
    /** @var \stdClass */
    protected $course;
    /** @var \stdClass */
    protected $digestforum;
    /** @var \context_module */
    protected $context;
    /** @var \stdClass */
    protected $teacher;
    /** @var \stdClass The first post of the discussion holding the original image. */
    protected $source;

    /**
     * Create a forum with a post that owns an image, as it would after being written in the editor.
     */
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        require_once($CFG->dirroot . '/mod/digestforum/lib.php');
        $this->resetAfterTest();

        $this->course = $this->getDataGenerator()->create_course();
        $this->digestforum = $this->getDataGenerator()->create_module('digestforum', ['course' => $this->course->id]);
        $this->context = \context_module::instance($this->digestforum->cmid);
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');

        $discussion = $this->getDataGenerator()->get_plugin_generator('mod_digestforum')->create_discussion([
            'course' => $this->course->id,
            'digestforum' => $this->digestforum->id,
            'userid' => $this->teacher->id,
            'message' => '<p><img src="@@PLUGINFILE@@/thank%20you.jpg" alt=""></p>',
        ]);
        $this->source = $DB->get_record('digestforum_posts', ['id' => $discussion->firstpost]);
        $this->add_file($this->context, $this->source->id, 'thank you.jpg', 'ORIGINAL');
    }

    /**
     * Store a file in a post's file area.
     *
     * @param \context_module $context
     * @param int $postid
     * @param string $filename
     * @param string $content
     * @return \stored_file
     */
    protected function add_file(\context_module $context, int $postid, string $filename, string $content): \stored_file {
        return get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_digestforum',
            'filearea' => 'post',
            'itemid' => $postid,
            'filepath' => '/',
            'filename' => $filename,
        ], $content);
    }

    /**
     * The full link to the source image, as it appears when the source post's text is copied.
     *
     * @param string $script pluginfile.php or tokenpluginfile.php/<token>
     * @return string
     */
    protected function source_url(string $script = 'pluginfile.php'): string {
        global $CFG;
        return "{$CFG->wwwroot}/{$script}/{$this->context->id}/mod_digestforum/post/{$this->source->id}/thank%20you.jpg";
    }

    /**
     * Start a new discussion as the current user.
     *
     * @param string $message
     * @return \stdClass The first post.
     */
    protected function new_discussion(string $message): \stdClass {
        global $DB, $USER;
        $discussion = (object) [
            'course' => $this->course->id,
            'digestforum' => $this->digestforum->id,
            'name' => 'Copied',
            'message' => $message,
            'messageformat' => FORMAT_HTML,
            'messagetrust' => 0,
            'mailnow' => 0,
            'groupid' => -1,
            'timestart' => 0,
            'timeend' => 0,
        ];
        $id = digestforum_add_discussion($discussion, null, null, $USER->id);
        $firstpost = $DB->get_field('digestforum_discussions', 'firstpost', ['id' => $id]);
        return $DB->get_record('digestforum_posts', ['id' => $firstpost]);
    }

    /**
     * The files in a post's area.
     *
     * @param int $postid
     * @return \stored_file[] Keyed by filename.
     */
    protected function post_files(int $postid): array {
        $files = [];
        foreach (get_file_storage()->get_area_files($this->context->id, 'mod_digestforum', 'post', $postid, 'id', false) as $f) {
            $files[$f->get_filename()] = $f;
        }
        return $files;
    }

    /**
     * A copied post gets its own file, which survives the original being deleted and is token-linked in email.
     */
    public function test_new_discussion_copies_borrowed_image(): void {
        global $DB;
        $this->setUser($this->teacher);

        $post = $this->new_discussion('<p>Again: <img src="' . $this->source_url() . '" alt=""></p>');

        $this->assertEquals('<p>Again: <img src="@@PLUGINFILE@@/thank%20you.jpg" alt=""></p>', $post->message);
        $files = $this->post_files($post->id);
        $this->assertArrayHasKey('thank you.jpg', $files);
        $this->assertEquals('ORIGINAL', $files['thank you.jpg']->get_content());

        // Email digests rewrite the post's own files to token links.
        $html = file_rewrite_pluginfile_urls(
            $post->message,
            'pluginfile.php',
            $this->context->id,
            'mod_digestforum',
            'post',
            $post->id,
            ['includetoken' => true]
        );
        $this->assertStringContainsString("/tokenpluginfile.php/", $html);
        $this->assertStringContainsString("/mod_digestforum/post/{$post->id}/thank%20you.jpg", $html);

        // The copy no longer depends on the original post.
        $sourcediscussion = $DB->get_record('digestforum_discussions', ['id' => $this->source->discussion]);
        $cm = get_coursemodule_from_instance('digestforum', $this->digestforum->id);
        digestforum_delete_discussion($sourcediscussion, false, $this->course, $cm, $this->digestforum);
        $this->assertEmpty($this->post_files($this->source->id));
        $this->assertArrayHasKey('thank you.jpg', $this->post_files($post->id));
    }

    /**
     * Replies and edits are handled too, and a second save reuses the copy instead of adding another.
     */
    public function test_reply_and_edit_reuse_copy(): void {
        global $DB;
        $this->setUser($this->teacher);

        $reply = (object) [
            'discussion' => $this->source->discussion,
            'parent' => $this->source->id,
            'subject' => 'Re: copied',
            'message' => '<img src="' . $this->source_url() . '">',
            'messageformat' => FORMAT_HTML,
            'messagetrust' => 0,
            'itemid' => 0,
            'digestforum' => $this->digestforum->id,
            'course' => $this->course->id,
        ];
        $replyid = digestforum_add_new_post($reply, null);
        $this->assertEquals(
            '<img src="@@PLUGINFILE@@/thank%20you.jpg">',
            $DB->get_field('digestforum_posts', 'message', ['id' => $replyid])
        );
        $this->assertCount(1, $this->post_files($replyid));

        // Paste the borrowed link in again while editing.
        digestforum_update_post((object) [
            'id' => $replyid,
            'itemid' => 0,
            'message' => '<img src="@@PLUGINFILE@@/thank%20you.jpg"><img src="' . $this->source_url() . '">',
        ], null);
        $this->assertEquals(
            '<img src="@@PLUGINFILE@@/thank%20you.jpg"><img src="@@PLUGINFILE@@/thank%20you.jpg">',
            $DB->get_field('digestforum_posts', 'message', ['id' => $replyid])
        );
        $this->assertCount(1, $this->post_files($replyid));
    }

    /**
     * Token links, links without slash arguments, query strings and the other scheme are all recognised.
     */
    public function test_link_forms(): void {
        global $CFG;
        $this->setUser($this->teacher);
        $post = $this->new_discussion('');
        $other = preg_match('~^https:~', $CFG->wwwroot) ? 'http:' : 'https:';
        $path = "/{$this->context->id}/mod_digestforum/post/{$this->source->id}/thank%20you.jpg";

        // A token link exactly as a digest email contains it, as when an image is copied from a digest.
        $tokenlink = file_rewrite_pluginfile_urls(
            '@@PLUGINFILE@@/thank%20you.jpg',
            'pluginfile.php',
            $this->context->id,
            'mod_digestforum',
            'post',
            $this->source->id,
            ['includetoken' => true]
        );
        $this->assertStringContainsString('/tokenpluginfile.php/', $tokenlink);

        $links = [
            $tokenlink,
            $this->source_url() . '?forcedownload=1',
            "{$CFG->wwwroot}/pluginfile.php?file={$path}",
            "{$CFG->wwwroot}/tokenpluginfile.php?token=abcdef&amp;file={$path}&amp;forcedownload=1",
            preg_replace('~^https?:~', $other, $this->source_url()),
            str_replace('%20', ' ', $this->source_url()),
        ];
        foreach ($links as $link) {
            $text = borrowed_files::adopt("<img src=\"{$link}\">", $this->context, $post->id, $this->teacher->id);
            $this->assertEquals('<img src="@@PLUGINFILE@@/thank%20you.jpg">', $text, $link);
        }

        // Single quotes, and an unencoded space followed by a query string.
        $link = str_replace('%20', ' ', $this->source_url()) . '?forcedownload=1';
        $text = borrowed_files::adopt("<a href='{$link}'>Poster</a>", $this->context, $post->id, $this->teacher->id);
        $this->assertEquals("<a href='@@PLUGINFILE@@/thank%20you.jpg'>Poster</a>", $text);

        // Outside quotes a space ends the link, as in plain text.
        $text = 'See ' . $this->source_url() . ' for the poster.';
        $this->assertEquals(
            'See @@PLUGINFILE@@/thank%20you.jpg for the poster.',
            borrowed_files::adopt($text, $this->context, $post->id, $this->teacher->id)
        );

        // A Markdown image: the closing bracket is not part of the filename.
        $text = '![Poster](' . $this->source_url() . ') and more';
        $this->assertEquals(
            '![Poster](@@PLUGINFILE@@/thank%20you.jpg) and more',
            borrowed_files::adopt($text, $this->context, $post->id, $this->teacher->id)
        );

        $this->assertCount(1, $this->post_files($post->id));
    }

    /**
     * Group and private reply rules are applied to the given user, not whoever is logged in, as when the repair
     * script runs as an admin on behalf of each post's author.
     */
    public function test_access_checked_for_given_user(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $forumgen = $generator->get_plugin_generator('mod_digestforum');
        $forum = $generator->create_module('digestforum', ['course' => $this->course->id, 'groupmode' => SEPARATEGROUPS]);
        $context = \context_module::instance($forum->cmid);
        $groupa = $generator->create_group(['courseid' => $this->course->id]);
        $groupb = $generator->create_group(['courseid' => $this->course->id]);
        $author = $generator->create_and_enrol($this->course, 'student');
        $other = $generator->create_and_enrol($this->course, 'student');
        $generator->create_group_member(['groupid' => $groupa->id, 'userid' => $author->id]);
        $generator->create_group_member(['groupid' => $groupb->id, 'userid' => $other->id]);

        // A post in group B, and a private reply in group A addressed to someone else.
        $discussionb = $forumgen->create_discussion([
            'course' => $this->course->id, 'digestforum' => $forum->id, 'userid' => $this->teacher->id,
            'groupid' => $groupb->id,
        ]);
        $discussiona = $forumgen->create_discussion([
            'course' => $this->course->id, 'digestforum' => $forum->id, 'userid' => $this->teacher->id,
            'groupid' => $groupa->id,
        ]);
        $groupbpost = $DB->get_field('digestforum_discussions', 'firstpost', ['id' => $discussionb->id]);
        $private = $forumgen->create_post([
            'discussion' => $discussiona->id, 'parent' => $discussiona->firstpost, 'userid' => $this->teacher->id,
            'privatereplyto' => $other->id,
        ]);
        $public = $DB->get_field('digestforum_discussions', 'firstpost', ['id' => $discussiona->id]);
        foreach ([$groupbpost, $private->id, $public] as $postid) {
            $this->add_file($context, $postid, "post{$postid}.jpg", "FILE{$postid}");
        }

        // The admin can see everything, but the author cannot see group B or the private reply.
        $this->setAdminUser();
        $url = fn(int $postid): string => \moodle_url::make_pluginfile_url(
            $context->id,
            'mod_digestforum',
            'post',
            $postid,
            '/',
            "post{$postid}.jpg"
        )->out(false);
        $expected = [$groupbpost => borrowed_files::DENIED, $private->id => borrowed_files::DENIED,
            $public => borrowed_files::COPIED];
        foreach ($expected as $postid => $status) {
            $report = [];
            borrowed_files::adopt('<img src="' . $url($postid) . '">', $context, 999999, $author->id, true, $report);
            $this->assertEquals($status, $report[0]['status'], "Post {$postid}");
        }
    }

    /**
     * Links to other sites, other components and missing files are left alone.
     */
    public function test_unrelated_links_left_alone(): void {
        global $CFG;
        $this->setUser($this->teacher);
        $post = $this->new_discussion('');

        $path = "{$this->context->id}/mod_digestforum/post/{$this->source->id}/thank%20you.jpg";
        $links = [
            "https://elsewhere.example.org/pluginfile.php/{$path}",
            "https://images.example.org/thank%20you.jpg",
            "{$CFG->wwwroot}/pluginfile.php/{$this->context->id}/mod_forum/post/{$this->source->id}/thank%20you.jpg",
            "{$CFG->wwwroot}/pluginfile.php/{$this->context->id}/mod_digestforum/attachment/{$this->source->id}/thank%20you.jpg",
            "{$CFG->wwwroot}/pluginfile.php/{$this->context->id}/mod_digestforum/post/{$this->source->id}/missing.jpg",
        ];
        foreach ($links as $link) {
            $text = "<img src=\"{$link}\">";
            $this->assertEquals($text, borrowed_files::adopt($text, $this->context, $post->id, $this->teacher->id), $link);
        }

        // A site link inside another URL, such as an external link's return address, is part of that URL.
        $nested = 'https://external.example.org/?next=' . $this->source_url();
        $texts = [
            "<a href=\"{$nested}\">Go</a>",
            "Go to {$nested} now",
            'https://x.example.org/go/' . $this->source_url(),
        ];
        foreach ($texts as $text) {
            $this->assertEquals($text, borrowed_files::adopt($text, $this->context, $post->id, $this->teacher->id), $text);
        }
        $this->assertEmpty($this->post_files($post->id));
    }

    /**
     * Files are not copied from posts the user cannot see.
     */
    public function test_no_copy_from_post_user_cannot_see(): void {
        $othercourse = $this->getDataGenerator()->create_course();
        $otherforum = $this->getDataGenerator()->create_module('digestforum', ['course' => $othercourse->id]);
        $student = $this->getDataGenerator()->create_and_enrol($othercourse, 'student');
        $this->setUser($student);

        // The student is not enrolled in the course with the original image.
        $context = \context_module::instance($otherforum->cmid);
        $text = '<img src="' . $this->source_url() . '">';
        $report = [];
        $this->assertEquals($text, borrowed_files::adopt($text, $context, 999999, $student->id, false, $report));
        $this->assertEquals(borrowed_files::DENIED, $report[0]['status']);
        $this->assertEmpty(get_file_storage()->get_area_files($context->id, 'mod_digestforum', 'post', 999999));
    }

    /**
     * A different file with the same name gets a new name instead of being overwritten.
     */
    public function test_name_clash(): void {
        $this->setUser($this->teacher);
        $post = $this->new_discussion('');
        $this->add_file($this->context, $post->id, 'thank you.jpg', 'DIFFERENT');

        $text = borrowed_files::adopt('<img src="' . $this->source_url() . '">', $this->context, $post->id, $this->teacher->id);

        $this->assertEquals('<img src="@@PLUGINFILE@@/thank%20you%20%281%29.jpg">', $text);
        $files = $this->post_files($post->id);
        $this->assertEquals('DIFFERENT', $files['thank you.jpg']->get_content());
        $this->assertEquals('ORIGINAL', $files['thank you (1).jpg']->get_content());
    }

    /**
     * Fixing an existing post: a dry run changes nothing, a real run copies the file and saves the text.
     */
    public function test_adopt_post(): void {
        global $DB;
        // An old post that borrowed the image before this fix, written straight to the database.
        $this->setUser($this->teacher);
        $post = $this->new_discussion('');
        $DB->set_field('digestforum_posts', 'message', '<img src="' . $this->source_url() . '">', ['id' => $post->id]);
        $this->setUser(null);

        $report = borrowed_files::adopt_post($post->id, $this->teacher->id, true);
        $this->assertEquals(borrowed_files::COPIED, $report[0]['status']);
        $this->assertEmpty($this->post_files($post->id));
        $this->assertStringContainsString('/pluginfile.php/', $DB->get_field('digestforum_posts', 'message', ['id' => $post->id]));

        $report = borrowed_files::adopt_post($post->id, $this->teacher->id);
        $this->assertEquals(borrowed_files::COPIED, $report[0]['status']);
        $this->assertCount(1, $this->post_files($post->id));
        $this->assertEquals(
            '<img src="@@PLUGINFILE@@/thank%20you.jpg">',
            $DB->get_field('digestforum_posts', 'message', ['id' => $post->id])
        );

        // Running again finds nothing left to do.
        $this->assertEmpty(borrowed_files::adopt_post($post->id, $this->teacher->id));
    }

    /**
     * The repair keeps an edit made while it was working on the post.
     */
    public function test_adopt_post_keeps_concurrent_edit(): void {
        global $DB;
        $this->setUser($this->teacher);
        $post = $this->new_discussion('');
        $DB->set_field('digestforum_posts', 'message', '<img src="' . $this->source_url() . '">', ['id' => $post->id]);

        $repair = new class extends borrowed_files {
            /**
             * Copy files as usual, while someone else edits the post.
             *
             * @param string $text
             * @param \context_module $context
             * @param int $postid
             * @param int $userid
             * @param bool $dryrun
             * @param array|null $report
             * @return string
             */
            public static function adopt(
                string $text,
                \context_module $context,
                int $postid,
                int $userid,
                bool $dryrun = false,
                ?array &$report = null
            ): string {
                global $DB;
                $result = parent::adopt($text, $context, $postid, $userid, $dryrun, $report);
                $DB->update_record('digestforum_posts', (object) [
                    'id' => $postid,
                    'message' => 'Edited meanwhile',
                    'modified' => time() + 60,
                ]);
                return $result;
            }
        };

        $report = $repair::adopt_post($post->id, $this->teacher->id);

        $this->assertEquals('Edited meanwhile', $DB->get_field('digestforum_posts', 'message', ['id' => $post->id]));
        $this->assertEquals(borrowed_files::CONFLICT, $report[0]['status']);
        $this->assertNull($report[0]['filename']);
    }

    /**
     * A single simple discussion forum copies files its intro borrows into the first post and the intro, so that
     * saving the settings later keeps them.
     */
    public function test_single_discussion_forum(): void {
        global $DB;
        $this->setUser($this->teacher);
        $forum = $this->getDataGenerator()->create_module('digestforum', [
            'course' => $this->course->id,
            'type' => 'single',
            'intro' => '<p><img src="' . $this->source_url() . '"></p>',
            'introformat' => FORMAT_HTML,
        ]);
        $context = \context_module::instance($forum->cmid);
        $discussion = $DB->get_record('digestforum_discussions', ['digestforum' => $forum->id], '*', MUST_EXIST);
        $message = $DB->get_field('digestforum_posts', 'message', ['id' => $discussion->firstpost]);
        $this->assertEquals('<p><img src="@@PLUGINFILE@@/thank%20you.jpg"></p>', $message);
        $files = get_file_storage()->get_area_files($context->id, 'mod_digestforum', 'post', $discussion->firstpost, 'id', false);
        $this->assertCount(1, $files);
        // The intro matches the post, with its own copy.
        $this->assertEquals($message, $DB->get_field('digestforum', 'intro', ['id' => $forum->id]));
        $this->assertTrue(get_file_storage()->file_exists($context->id, 'mod_digestforum', 'intro', 0, '/', 'thank you.jpg'));

        // Editing the forum with another borrowed image copies that too.
        $this->add_file($this->context, $this->source->id, 'second.jpg', 'SECOND');
        $record = $DB->get_record('digestforum', ['id' => $forum->id]);
        $record->coursemodule = $forum->cmid;
        $record->instance = $forum->id;
        $record->cmidnumber = '';
        $record->intro = '<img src="' . \moodle_url::make_pluginfile_url(
            $this->context->id,
            'mod_digestforum',
            'post',
            $this->source->id,
            '/',
            'second.jpg'
        )->out(false) . '">';
        digestforum_update_instance($record, null);

        $message = $DB->get_field('digestforum_posts', 'message', ['id' => $discussion->firstpost]);
        $this->assertEquals('<img src="@@PLUGINFILE@@/second.jpg">', $message);
        $files = get_file_storage()->get_area_files($context->id, 'mod_digestforum', 'post', $discussion->firstpost, 'id', false);
        $this->assertCount(2, $files);
        $intro = $DB->get_field('digestforum', 'intro', ['id' => $forum->id]);
        $this->assertEquals($message, $intro);
        $this->assertTrue(get_file_storage()->file_exists($context->id, 'mod_digestforum', 'intro', 0, '/', 'second.jpg'));

        // Once the source post is gone, saving the settings unchanged through the form keeps the image.
        get_file_storage()->delete_area_files($this->context->id, 'mod_digestforum', 'post', $this->source->id);
        $draftid = 0;
        $text = file_prepare_draft_area($draftid, $context->id, 'mod_digestforum', 'intro', 0, ['subdirs' => true], $intro);
        $record = $DB->get_record('digestforum', ['id' => $forum->id]);
        $record->coursemodule = $forum->cmid;
        $record->instance = $forum->id;
        $record->cmidnumber = '';
        $record->intro = file_save_draft_area_files(
            $draftid,
            $context->id,
            'mod_digestforum',
            'intro',
            0,
            ['subdirs' => true],
            $text
        );
        $_POST['introeditor'] = $_REQUEST['introeditor'] = ['itemid' => $draftid];
        $_POST['sesskey'] = sesskey();
        try {
            digestforum_update_instance($record, new \stdClass());
        } finally {
            unset($_POST['introeditor'], $_REQUEST['introeditor'], $_POST['sesskey']);
        }

        $message = $DB->get_field('digestforum_posts', 'message', ['id' => $discussion->firstpost]);
        $this->assertEquals('<img src="@@PLUGINFILE@@/second.jpg">', $message);
        $this->assertTrue(get_file_storage()->file_exists(
            $context->id,
            'mod_digestforum',
            'post',
            $discussion->firstpost,
            '/',
            'second.jpg'
        ));
    }

    /**
     * Adding a single simple discussion forum from the form keeps the copied file in the intro.
     */
    public function test_single_discussion_forum_from_form(): void {
        global $DB;
        $this->setUser($this->teacher);
        $draftid = file_get_unused_draft_itemid();
        $_POST['introeditor'] = $_REQUEST['introeditor'] = ['itemid' => $draftid];
        $_POST['sesskey'] = sesskey();
        try {
            $forum = $this->getDataGenerator()->create_module('digestforum', [
                'course' => $this->course->id,
                'type' => 'single',
                'introeditor' => [
                    'text' => '<p><img src="' . $this->source_url() . '"></p>',
                    'format' => FORMAT_HTML,
                    'itemid' => $draftid,
                ],
            ]);
        } finally {
            unset($_POST['introeditor'], $_REQUEST['introeditor'], $_POST['sesskey']);
        }

        $context = \context_module::instance($forum->cmid);
        $this->assertEquals(
            '<p><img src="@@PLUGINFILE@@/thank%20you.jpg"></p>',
            $DB->get_field('digestforum', 'intro', ['id' => $forum->id])
        );
        $this->assertTrue(get_file_storage()->file_exists($context->id, 'mod_digestforum', 'intro', 0, '/', 'thank you.jpg'));
    }
}
