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
 * Collects the questions a student can see they got wrong, for study suggestions.
 *
 * @package    block_vektra
 * @copyright  2026 VektraLabs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_vektra\local;

use core_text;
use mod_quiz\question\display_options;
use mod_quiz\quiz_attempt;
use question_display_options;

/**
 * Reads the current user's quiz results in a course AS THAT USER (FEAT-038, REQ-105).
 *
 * A question is collected only when the user can see, right now, that it was wrong or partly
 * wrong: the attempt is the user's own, finished and graded, the user may review it, and the
 * review options in force for the attempt's current review period show "whether correct".
 * From each question only the quiz name and the question text, as plain text, are kept: never
 * the right answer, the feedback, the marks or the user's response.
 */
class suggestion_collector {
    /** @var int Maximum number of questions sent per request (Vektra rejects more). */
    public const MAX_ITEMS = 10;

    /** @var int Maximum length of a quiz name accepted by Vektra. */
    public const MAX_QUIZ_CHARS = 255;

    /** @var int Maximum length of a question text accepted by Vektra. */
    public const MAX_TEXT_CHARS = 4000;

    /**
     * Collect the current user's visibly wrong or partly wrong questions in a course.
     *
     * Most recent attempts first; duplicates (same quiz, same text) are kept once.
     *
     * @param int $courseid Moodle course id.
     * @param int $max Maximum number of items.
     * @return array<int, array{quiz: string, text: string}> Items for the suggestion request.
     */
    public static function collect(int $courseid, int $max = self::MAX_ITEMS): array {
        global $CFG, $USER;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $max = min($max, self::MAX_ITEMS);
        if ($max <= 0 || empty($USER->id) || isguestuser()) {
            return [];
        }

        $modinfo = get_fast_modinfo($courseid, $USER->id);
        $quizcms = [];
        foreach ($modinfo->get_instances_of('quiz') as $cm) {
            if ($cm->uservisible) {
                $quizcms[(int) $cm->instance] = $cm;
            }
        }
        if (!$quizcms) {
            return [];
        }

        // Finished attempts only, and only graded ones: an attempt still waiting for manual
        // grading (for example an essay) is skipped as a whole.
        $attempts = quiz_get_user_attempts(array_keys($quizcms), $USER->id, 'finished');
        $attempts = array_filter($attempts, fn($a) => $a->sumgrades !== null);
        usort($attempts, fn($a, $b) => [$b->timefinish, $b->id] <=> [$a->timefinish, $a->id]);

        $items = [];
        $seen = [];
        foreach ($attempts as $attempt) {
            $attemptobj = quiz_attempt::create($attempt->id);
            if (!self::outcome_visible($attemptobj)) {
                continue;
            }
            $cm = $quizcms[(int) $attempt->quiz];
            $quizname = self::clip(
                html_to_text($cm->get_formatted_name(['escape' => false]), 0, false),
                self::MAX_QUIZ_CHARS
            );
            if ($quizname === '') {
                continue;
            }
            foreach ($attemptobj->get_slots() as $slot) {
                $state = $attemptobj->get_question_state($slot);
                if (!$state->is_graded() || !($state->is_incorrect() || $state->is_partially_correct())) {
                    continue;
                }
                $qa = $attemptobj->get_question_attempt($slot);
                $text = self::clip(
                    html_to_text($qa->get_question()->format_questiontext($qa), 0, false),
                    self::MAX_TEXT_CHARS
                );
                if ($text === '') {
                    continue;
                }
                $key = sha1($quizname . "\n" . $text);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $items[] = ['quiz' => $quizname, 'text' => $text];
                if (count($items) >= $max) {
                    return $items;
                }
            }
        }
        return $items;
    }

    /**
     * Whether the current user may see, now, which questions of this attempt were right or wrong.
     *
     * Mirrors the checks of mod/quiz/review.php for an own attempt, without throwing.
     *
     * @param quiz_attempt $attemptobj The attempt.
     * @return bool True when the review page would show "whether correct".
     */
    private static function outcome_visible(quiz_attempt $attemptobj): bool {
        if (!$attemptobj->is_own_attempt() || !$attemptobj->is_finished() || $attemptobj->is_preview()) {
            return false;
        }
        $capability = $attemptobj->get_attempt_state() == display_options::IMMEDIATELY_AFTER
            ? 'mod/quiz:attempt'
            : 'mod/quiz:reviewmyattempts';
        if (!$attemptobj->has_capability($capability)) {
            return false;
        }
        $options = $attemptobj->get_display_options(true);
        return !empty($options->attempt) && $options->correctness == question_display_options::VISIBLE;
    }

    /**
     * Collapse whitespace and cut a plain text to a maximum length.
     *
     * @param string $text Plain text.
     * @param int $maxchars Maximum number of characters.
     * @return string The cleaned text ('' when nothing is left).
     */
    private static function clip(string $text, int $maxchars): string {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        return core_text::substr($text, 0, $maxchars);
    }
}
