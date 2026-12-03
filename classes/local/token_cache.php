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
 * Session cache of the widget dashboard token.
 *
 * @package    block_vektra
 * @copyright  2026 VektraLabs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_vektra\local;

use block_vektra\vektra_client;

/**
 * Keeps the student's dashboard token in the PHP session, per student, course and namespace.
 *
 * Shared by the block (widget token) and the study-suggestion endpoint, which calls Vektra with
 * the same token so that the request is scoped to the course exactly as the tutor query is.
 */
class token_cache {
    /** @var int Safety margin in seconds to avoid serving about-to-expire tokens. */
    public const EXPIRY_MARGIN_SECONDS = 300;

    /**
     * Return a cached token from the user session, or generate a new one.
     *
     * Tokens are cached using the server-provided expiry, with a safety margin.
     *
     * @param vektra_client $client Client used when a new token is needed.
     * @param string $apiurl Vektra API base URL (part of the cache key).
     * @param string $apikey Vektra API key (hashed into the cache key).
     * @param string $username Moodle username.
     * @param string $courseid Vektra course identifier.
     * @param string|null $namespace Optional namespace override for the JWT.
     * @return string|null JWT token, or null on failure (see $client->get_last_token_error()).
     */
    public static function get(
        vektra_client $client,
        string $apiurl,
        string $apikey,
        string $username,
        string $courseid,
        ?string $namespace = null,
    ): ?string {
        global $SESSION;

        $cachekey = 'block_vektra_' . sha1(
            $apiurl . '|' . hash('sha256', $apikey) . '|' . $username . '|' . $courseid
            . '|' . ($namespace ?? '')
        );

        if (
            isset($SESSION->{$cachekey}) &&
            is_array($SESSION->{$cachekey}) &&
            isset($SESSION->{$cachekey}['expires_at'], $SESSION->{$cachekey}['token']) &&
            $SESSION->{$cachekey}['expires_at'] > time() + self::EXPIRY_MARGIN_SECONDS
        ) {
            return $SESSION->{$cachekey}['token'];
        }

        $result = $client->generate_token($username, $courseid, $namespace);
        if ($result === null) {
            return null;
        }
        $SESSION->{$cachekey} = [
            'token'      => $result['token'],
            'expires_at' => $result['expires_at'],
        ];
        return $result['token'];
    }
}
