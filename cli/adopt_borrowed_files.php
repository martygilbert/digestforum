<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Give existing posts their own copies of files they link to in other digestforum posts.
 *
 * Without --run, only reports what would change.
 *
 * @package    mod_digestforum
 * @copyright  2026 Marty Gilbert
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require_once(__DIR__ . '/../../../config.php');
require_once("$CFG->libdir/clilib.php");

[$options, $unrecognized] = cli_get_params(
    ['run' => false, 'post' => 0, 'help' => false],
    ['h' => 'help']
);

if ($unrecognized) {
    $unrecognized = implode("\n  ", $unrecognized);
    cli_error(get_string('cliunknowoption', 'admin', $unrecognized));
}

if ($options['help']) {
    echo "Copy files that posts borrow from other digestforum posts into the posts themselves.

A post borrows a file when its text links to an image in another post, usually because it was copied from that
post. Borrowed images are blocked in digest emails and break if the other post is deleted. Files are only copied
when the post's author can see the post they come from.

Options:
--post=ID   Only check this post.
--run       Make the changes. Without it, only report what would change.
-h, --help  Print out this help.

Example:
\$ sudo -u apache /usr/bin/php mod/digestforum/cli/adopt_borrowed_files.php
\$ sudo -u apache /usr/bin/php mod/digestforum/cli/adopt_borrowed_files.php --post=33083 --run
"; // Not localised yet.
    exit(0);
}

$dryrun = empty($options['run']);
$where = $DB->sql_like('message', ':pattern') . ' AND deleted = 0';
$params = ['pattern' => '%/mod_digestforum/post/%'];
if (!empty($options['post'])) {
    $where .= ' AND id = :id';
    $params['id'] = (int) $options['post'];
}

$posts = $DB->get_recordset_select('digestforum_posts', $where, $params, 'id', 'id, userid');
$counts = [];
foreach ($posts as $post) {
    try {
        $report = \mod_digestforum\borrowed_files::adopt_post($post->id, $post->userid, $dryrun);
    } catch (\Throwable $e) {
        mtrace("Post {$post->id}: error: " . $e->getMessage());
        continue;
    }
    foreach ($report as $entry) {
        $counts[$entry['status']] = ($counts[$entry['status']] ?? 0) + 1;
        if ($entry['status'] === \mod_digestforum\borrowed_files::OWN) {
            continue;
        }
        $to = $entry['filename'] === null ? '' : " -> {$entry['filename']}";
        mtrace("Post {$post->id}: {$entry['status']}{$to}: {$entry['url']}");
    }
}
$posts->close();

ksort($counts);
$summary = [];
foreach ($counts as $status => $count) {
    $summary[] = "$count $status";
}
mtrace(($dryrun ? 'Dry run, nothing changed. ' : '') . 'Links found: ' . ($summary ? implode(', ', $summary) : 'none'));
if (!empty($counts['conflict'])) {
    mtrace('Some posts were edited while being fixed and were left unchanged. Run again to fix them.');
}
if ($dryrun && (!empty($counts['copied']) || !empty($counts['reused']))) {
    mtrace('Run again with --run to make these changes.');
}
