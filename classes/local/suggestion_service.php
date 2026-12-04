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
 * answer is kept for the user's Moodle session, so Vektra is asked at most once per session and
 * course (NFR-024). An answer with no suggestion (Vektra had none, or the request failed) is kept
 * for 10 minutes only, then Vektra may be asked again. The student never sees an error.
 *
 * The request can take up to 30 seconds, so the session lock is released before it (the
 * `$release` callable) and the answer is kept in an application cache keyed by session, user and
 * course instead of `$SESSION`, which can no longer be written once the session is closed.
 */
class suggestion_service {
    /** @var int Seconds during which an unanswered request stops a second one (other tab, reload). */
    private const PENDING_TTL = 60;

    /** @var int Seconds an answer with no suggestion is kept before Vektra may be asked again. */
    private const NONE_TTL = 600;

    /** @var vektra_client Client for the Vektra API. */
    private vektra_client $client;

    /** @var callable(): ?string Returns the student's dashboard token, or null. */
    private $tokenprovider;

    /** @var \cache Where answers are kept for the session. */
    private \cache $cache;

    /** @var callable(): void Releases the session lock before the request to Vektra. */
    private $release;

    /**
     * Constructor.
     *
     * @param vektra_client $client Client for the Vektra API.
     * @param callable $tokenprovider Returns the student's dashboard token, or null on failure.
     * @param \cache|null $cache Answer cache (default: the plugin's `suggestions` cache).
     * @param callable|null $release Called once, right before the request to Vektra (default: nothing).
     */
    public function __construct(
        vektra_client $client,
        callable $tokenprovider,
        ?\cache $cache = null,
        ?callable $release = null
    ) {
        $this->client = $client;
        $this->tokenprovider = $tokenprovider;
        $this->cache = $cache ?? \cache::make('block_vektra', 'suggestions');
        $this->release = $release ?? static function (): void {
        };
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
        if (!self::enabled($config)) {
            return self::none();
        }

        $language = self::language($language);
        $key = self::key($courseid);
        $entry = $this->cache->get($key);
        if (is_array($entry) && isset($entry['answer']) && is_array($entry['answer'])) {
            if (($entry['answer']['suggestion'] ?? null) !== null) {
                // One request per session: a suggestion in another language is not asked again.
                return ($entry['language'] ?? null) === $language ? $entry['answer'] : self::none();
            }
            if (time() - (int) ($entry['time'] ?? 0) < self::NONE_TTL) {
                return self::none();
            }
        }
        if (is_array($entry) && isset($entry['pending']) && time() - (int) $entry['pending'] < self::PENDING_TTL) {
            return self::none();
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

        $this->cache->set($key, ['pending' => time()]);
        ($this->release)();
        $answer = $this->client->request_suggestion($token, [
            'language' => $language,
            'items'    => $items,
        ]);
        $answer ??= self::none();
        $this->cache->set($key, ['language' => $language, 'answer' => $answer, 'time' => time()]);
        return $answer;
    }

    /**
     * Cache key for the current session, user and course.
     *
     * @param int $courseid Moodle course id.
     * @return string
     */
    private static function key(int $courseid): string {
        global $USER;
        return sha1(session_id() . '|' . $USER->id . '|' . $courseid);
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
