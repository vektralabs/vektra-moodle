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
 * Study suggestions: collect, ask Vektra once per session, cache.
 *
 * @package    block_vektra
 * @copyright  2026 VektraLabs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_vektra\local;

use block_vektra\vektra_client;

/**
 * Answers the widget's study-suggestion request for the current user (FEAT-038).
 *
 * With the block setting off, or with no visibly wrong question, Vektra is not called. Otherwise
 * the collected items go to Vektra server to server (API key, student dashboard token), and the
 * answer is kept in the user's session, so Vektra is asked at most once per Moodle session and
 * course (NFR-024). Any failure gives `{"suggestion": null}`: the student never sees an error.
 */
class suggestion_service {
    /** @var string Prefix of the $SESSION key holding the answer for a course. */
    private const SESSION_PREFIX = 'block_vektra_suggestion_';

    /** @var vektra_client Client for the Vektra API. */
    private vektra_client $client;

    /** @var callable(): ?string Returns the student's dashboard token, or null. */
    private $tokenprovider;

    /**
     * Constructor.
     *
     * @param vektra_client $client Client for the Vektra API.
     * @param callable $tokenprovider Returns the student's dashboard token, or null on failure.
     */
    public function __construct(vektra_client $client, callable $tokenprovider) {
        $this->client = $client;
        $this->tokenprovider = $tokenprovider;
    }

    /**
     * The answer for the widget.
     *
     * @param int $courseid Moodle course id.
     * @param object|null $config Block instance config (`suggestions` is the teacher's switch).
     * @param string $language Widget language code (only "it" and "en" are sent).
     * @return array{suggestion: string|null, sources?: array, rating_ref?: string|null, show_sources?: bool}
     */
    public function get(int $courseid, ?object $config, string $language): array {
        global $SESSION;

        if (!self::enabled($config)) {
            return self::none();
        }

        $key = self::SESSION_PREFIX . $courseid;
        if (isset($SESSION->{$key}) && is_array($SESSION->{$key})) {
            return $SESSION->{$key};
        }

        try {
            $items = suggestion_collector::collect($courseid);
        } catch (\Throwable $e) {
            debugging('Vektra study suggestions: collection failed: ' . get_class($e), DEBUG_DEVELOPER);
            return self::none();
        }
        if (!$items) {
            // Nothing asked: a quiz finished later in this session may still give a suggestion.
            return self::none();
        }

        $token = ($this->tokenprovider)();
        if ($token === null || $token === '') {
            return self::none();
        }

        $answer = $this->client->request_suggestion($token, [
            'language' => self::language($language),
            'items'    => $items,
        ]);
        $answer ??= self::none();
        $SESSION->{$key} = $answer;
        return $answer;
    }

    /**
     * Whether the teacher turned study suggestions on for this block instance.
     *
     * @param object|null $config Block instance config.
     * @return bool
     */
    public static function enabled(?object $config): bool {
        return !empty($config?->suggestions);
    }

    /**
     * The "no suggestion" answer.
     *
     * @return array{suggestion: null}
     */
    public static function none(): array {
        return ['suggestion' => null];
    }

    /**
     * Map a Moodle language code to a language Vektra accepts.
     *
     * @param string $language Moodle language code (e.g. "it", "it_wp", "en_us").
     * @return string "it" or "en".
     */
    public static function language(string $language): string {
        return str_starts_with(strtolower($language), 'it') ? 'it' : 'en';
    }
}
