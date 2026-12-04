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
 * Gives a post its own copy of files it links to in other digestforum posts.
 *
 * When a post's text is copied from another post, embedded images come along as full links to the other post's
 * files. Those links are not rewritten for email, so digests show them as blocked images, and they break if the
 * other post is deleted. This class finds such links, copies the files into the post's own file area and points
 * the text at the copies.
 *
 * @package    mod_digestforum
 * @copyright  2026 Marty Gilbert
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class borrowed_files {
    /** @var string The link already pointed at this post's own file. */
    const OWN = 'own';
    /** @var string The file was copied into this post. */
    const COPIED = 'copied';
    /** @var string An identical file was already in this post, so it was reused. */
    const REUSED = 'reused';
    /** @var string The user may not see the post the file belongs to. */
    const DENIED = 'denied';
    /** @var string The linked file does not exist. */
    const MISSING = 'missing';
    /** @var string The post was edited while it was being fixed, so nothing was saved. */
    const CONFLICT = 'conflict';

    /**
     * Copy borrowed files into a post and point its text at them.
     *
     * @param string $text The post's message.
     * @param \context_module $context The post's digestforum context.
     * @param int $postid The post that should own the files.
     * @param int $userid The user saving the post. Files are only copied from posts this user can see.
     * @param bool $dryrun Work out what would change without copying anything.
     * @param array|null $report Filled with one entry per distinct link: url, status, filename.
     * @return string The message, with adopted links replaced by @@PLUGINFILE@@ links.
     */
    public static function adopt(
        string $text,
        \context_module $context,
        int $postid,
        int $userid,
        bool $dryrun = false,
        ?array &$report = null
    ): string {
        $report = [];
        if ($text === '' || strpos($text, '/mod_digestforum/post/') === false) {
            return $text;
        }

        $done = [];
        return preg_replace_callback(
            self::get_pattern(),
            function (array $m) use ($context, $postid, $userid, $dryrun, &$report, &$done): string {
                $quote = $m['quote'] ?? '';
                $url = substr($m[0], strlen($quote));
                if (!isset($done[$url])) {
                    $done[$url] = self::adopt_one(
                        (int) $m['context'],
                        (int) $m['item'],
                        $m['path'],
                        $context,
                        $postid,
                        $userid,
                        $dryrun
                    );
                    $report[] = ['url' => $url] + $done[$url];
                }
                $result = $done[$url];
                return $quote . ($result['filename'] === null ? $url : '@@PLUGINFILE@@/' . rawurlencode($result['filename']));
            },
            $text
        );
    }

    /**
     * Adopt the borrowed files of a saved post and store the new message.
     *
     * @param int $postid
     * @param int $userid The user whose access decides which files may be copied.
     * @param bool $dryrun Work out what would change without changing anything.
     * @return array The report from {@see adopt()}. If the post was edited meanwhile, nothing is saved and the
     *      links that would have changed are reported as conflicts.
     */
    public static function adopt_post(int $postid, int $userid, bool $dryrun = false): array {
        global $DB;

        $post = $DB->get_record('digestforum_posts', ['id' => $postid], 'id, discussion, message, modified', MUST_EXIST);
        $digestforumid = $DB->get_field('digestforum_discussions', 'digestforum', ['id' => $post->discussion], MUST_EXIST);
        $cm = get_coursemodule_from_instance('digestforum', $digestforumid, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);

        $message = static::adopt($post->message, $context, $postid, $userid, $dryrun, $report);
        if (!$dryrun && $message !== $post->message) {
            // Only save over the text that was read: if someone edited the post meanwhile, keep their edit.
            $DB->set_field_select(
                'digestforum_posts',
                'message',
                $message,
                'id = :id AND modified = :modified',
                ['id' => $postid, 'modified' => $post->modified]
            );
            if ($DB->get_field('digestforum_posts', 'message', ['id' => $postid]) !== $message) {
                foreach ($report as $i => $entry) {
                    if ($entry['filename'] !== null && $entry['status'] !== self::OWN) {
                        $report[$i] = ['status' => self::CONFLICT, 'filename' => null] + $entry;
                    }
                }
            }
        }
        return $report;
    }

    /**
     * Copy the files a post's message uses into another file area, such as the forum's intro.
     *
     * In a single simple discussion forum the intro and the first post share their text, and saving the forum's
     * settings rebuilds the post from the intro and its files. Once borrowed files are adopted into the post, the
     * intro needs them too, or the post loses them when the post they came from is deleted.
     *
     * @param string $message The post's message, with adopted links as @@PLUGINFILE@@ links.
     * @param \context_module $context The post's digestforum context.
     * @param int $postid
     * @param int $contextid The context of the area to copy into.
     * @param string $component
     * @param string $filearea
     * @param int $itemid
     */
    public static function copy_post_files(
        string $message,
        \context_module $context,
        int $postid,
        int $contextid,
        string $component,
        string $filearea,
        int $itemid
    ): void {
        $fs = get_file_storage();
        foreach ($fs->get_area_files($context->id, 'mod_digestforum', 'post', $postid, 'id', false) as $file) {
            $name = $file->get_filename();
            if ($file->get_filepath() !== '/' || strpos($message, '@@PLUGINFILE@@/' . rawurlencode($name)) === false) {
                continue;
            }
            if ($fs->file_exists($contextid, $component, $filearea, $itemid, '/', $name)) {
                continue;
            }
            $fs->create_file_from_storedfile([
                'contextid' => $contextid,
                'component' => $component,
                'filearea' => $filearea,
                'itemid' => $itemid,
            ], $file);
        }
    }

    /**
     * The pattern matching links to files in any digestforum post on this site.
     *
     * Matches pluginfile.php and tokenpluginfile.php links, with or without slash arguments, over http or https.
     * Any query string is matched too, so that it is dropped along with the link. A link in quotes, as in an HTML
     * attribute, runs to the closing quote, so a filename may contain unencoded spaces; the opening quote is captured
     * as 'quote' and must be put back.
     *
     * A link must start on its own: at the start of the text, or after whitespace, a quote, '(' or '>'. This leaves
     * alone a site link embedded in another URL, such as an external link's ?next= parameter. Outside quotes a link
     * also ends at '(' or ')', so a Markdown image's closing bracket is not taken as part of the filename; Moodle
     * always encodes brackets in file URLs.
     *
     * @return string
     */
    protected static function get_pattern(): string {
        global $CFG;

        $root = preg_quote(preg_replace('~^https?://~i', '', rtrim($CFG->wwwroot, '/')), '~');
        $script = '(?:pluginfile\.php(?:\?file=)?|tokenpluginfile\.php(?:/[0-9a-f]+|\?token=[0-9a-f]+(?:&amp;|&)file=))';
        return '~(?<quote>["\'])?(?<![^\s"\'(>])https?://' . $root . '/' . $script .
            '/(?<context>\d+)/mod_digestforum/post/(?<item>\d+)' .
            '(?<path>/(?(quote)[^"\'<>?#&]+|[^"\'\s<>?#&()]+))(?:[?&](?(quote)[^"\'<>#]*|[^"\'\s<>#()]*))?~i';
    }

    /**
     * Adopt one linked file.
     *
     * @param int $srccontextid
     * @param int $srcpostid
     * @param string $path The URL-encoded path of the file within the post's area, starting with a slash.
     * @param \context_module $context
     * @param int $postid
     * @param int $userid
     * @param bool $dryrun
     * @return array status, and filename: the file's name in this post, or null to leave the link alone.
     */
    protected static function adopt_one(
        int $srccontextid,
        int $srcpostid,
        string $path,
        \context_module $context,
        int $postid,
        int $userid,
        bool $dryrun
    ): array {
        $fs = get_file_storage();

        $parts = array_map('rawurldecode', explode('/', ltrim($path, '/')));
        $filename = array_pop($parts);
        $filepath = empty($parts) ? '/' : '/' . implode('/', $parts) . '/';
        if ($filename === '' || in_array('..', $parts, true)) {
            return ['status' => self::MISSING, 'filename' => null];
        }

        if ($srccontextid == $context->id && $srcpostid == $postid) {
            if ($filepath === '/' && $fs->file_exists($context->id, 'mod_digestforum', 'post', $postid, '/', $filename)) {
                return ['status' => self::OWN, 'filename' => $filename];
            }
            return ['status' => self::MISSING, 'filename' => null];
        }

        $source = $fs->get_file($srccontextid, 'mod_digestforum', 'post', $srcpostid, $filepath, $filename);
        if (!$source || $source->is_directory()) {
            return ['status' => self::MISSING, 'filename' => null];
        }
        if (!self::can_see_post($srccontextid, $srcpostid, $userid)) {
            return ['status' => self::DENIED, 'filename' => null];
        }

        // Reuse an identical file already in this post, such as one copied by an earlier save.
        foreach ($fs->get_area_files($context->id, 'mod_digestforum', 'post', $postid, 'id', false) as $file) {
            if ($file->get_filepath() === '/' && $file->get_contenthash() === $source->get_contenthash()) {
                return ['status' => self::REUSED, 'filename' => $file->get_filename()];
            }
        }

        $newname = $filename;
        if ($fs->file_exists($context->id, 'mod_digestforum', 'post', $postid, '/', $newname)) {
            $newname = $fs->get_unused_filename($context->id, 'mod_digestforum', 'post', $postid, '/', $newname);
        }
        if (!$dryrun) {
            $fs->create_file_from_storedfile([
                'contextid' => $context->id,
                'component' => 'mod_digestforum',
                'filearea' => 'post',
                'itemid' => $postid,
                'filepath' => '/',
                'filename' => $newname,
                'userid' => $userid,
            ], $source);
        }
        return ['status' => self::COPIED, 'filename' => $newname];
    }

    /**
     * Whether a user may see a digestforum post, and so the files in it.
     *
     * @param int $contextid The context the file link names, which must be the post's own.
     * @param int $postid
     * @param int $userid
     * @return bool
     */
    protected static function can_see_post(int $contextid, int $postid, int $userid): bool {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/digestforum/lib.php');

        if (!$userid || !$post = $DB->get_record('digestforum_posts', ['id' => $postid])) {
            return false;
        }
        if (!$discussion = $DB->get_record('digestforum_discussions', ['id' => $post->discussion])) {
            return false;
        }
        if (!$digestforum = $DB->get_record('digestforum', ['id' => $discussion->digestforum])) {
            return false;
        }
        if (!$cm = get_coursemodule_from_instance('digestforum', $digestforum->id, $digestforum->course)) {
            return false;
        }
        if (\context_module::instance($cm->id)->id != $contextid) {
            return false;
        }

        $user = \core_user::get_user($userid);
        $course = get_course($cm->course);
        if (!$user || !can_access_course($course, $user)) {
            return false;
        }
        if (!get_fast_modinfo($course, $userid)->get_cm($cm->id)->uservisible) {
            return false;
        }
        return digestforum_user_can_see_post($digestforum, $discussion, $post, $user, $cm);
    }
}
