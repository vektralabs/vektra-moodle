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
 * AJAX endpoint for study suggestions (FEAT-038).
 *
 * Called once by the vektra-chat.js widget when the tutor is first opened, only when the
 * teacher turned "Study suggestions" on for the block. Collects, as the current user, the
 * questions they can see they got wrong, asks Vektra server to server and returns
 * `{"suggestion": ..., "sources": [...], "rating_ref": ...}`, or `{"suggestion": null}`.
 *
 * @package    block_vektra
 * @copyright  2026 VektraLabs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('courseid', PARAM_INT);
$instanceid = required_param('id', PARAM_INT);

require_login($courseid, false);
require_sesskey();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    die();
}

$coursecontext = context_course::instance($courseid);
$instance = $DB->get_record('block_instances', ['id' => $instanceid, 'blockname' => 'vektra'], '*', MUST_EXIST);
if ($instance->parentcontextid != $coursecontext->id) {
    throw new \moodle_exception('invalidblockinstance', 'block_vektra');
}
require_capability('block/vektra:usechatbot', context_block::instance($instanceid));

header('Content-Type: application/json; charset=utf-8');

$config = null;
if (!empty($instance->configdata)) {
    $decoded = unserialize_object(base64_decode($instance->configdata));
    $config = is_object($decoded) ? $decoded : null;
}

$apiurl = get_config('block_vektra', 'apiurl');
$apikey = get_config('block_vektra', 'apikey');
if (empty($apiurl) || empty($apikey) || !\block_vektra\local\suggestion_service::enabled($config)) {
    echo json_encode(\block_vektra\local\suggestion_service::none());
    die();
}

// Same token as the widget: same course id and namespace resolution as block_vektra::get_content().
$course = get_course($courseid);
$vektracourse = \block_vektra\namespace_resolver::resolve_course_id($config, $course);
$ns = $config?->namespace ?? null;
$namespace = (is_string($ns) && $ns !== '') ? $ns : null;
$language = !empty($config?->language) ? (string) $config->language : current_language();

$client = new \block_vektra\vektra_client($apiurl, $apikey);
$service = new \block_vektra\local\suggestion_service(
    $client,
    fn() => \block_vektra\local\token_cache::get($client, $apiurl, $apikey, $USER->username, $vektracourse, $namespace),
    null,
    // The request to Vektra can take up to 30 s: do not hold the student's other pages meanwhile.
    fn() => \core\session\manager::write_close()
);

echo json_encode($service->get($courseid, $config, $language));
