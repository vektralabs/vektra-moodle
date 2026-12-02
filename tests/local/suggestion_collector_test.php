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

namespace block_vektra\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

/**
 * Tests for the study-suggestion collector (FEAT-038, REQ-105).
 *
 * @package    block_vektra
 * @copyright  2026 VektraLabs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_vektra\local\suggestion_collector
 */
final class suggestion_collector_test extends \advanced_testcase {
    /** @var string Response no collected item may ever contain. */
    public const RESPONSE_CANARY = 'zzcanaryresponse';

    /** @var string Essay response no collected item may ever contain. */
    public const ESSAY_CANARY = 'zzessaycanary';

    /**
     * Strings of the shortanswer "frogtoad" question that must never be sent: right and partial
     * answers, per-answer feedback, general feedback, hint.
     *
     * @return string[]
     */
    public static function answer_and_feedback_canaries(): array {
        return ['frog', 'toad', 'Frog is a very good answer', 'Toad is an OK good answer', 'That is a bad answer',
            'Generalfeedback', 'Rhymes with dog', self::RESPONSE_CANARY, self::ESSAY_CANARY];
    }

    /**
     * Create a course with an enrolled student.
     *
     * @return array{0: \stdClass, 1: \stdClass} [course, student]
     */
    public static function make_course(\advanced_testcase $tc): array {
        $gen = $tc->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student', ['firstname' => 'Zzfirst', 'lastname' => 'Zzlast']);
        return [$course, $student];
    }

    /**
     * Create a quiz with the given questions.
     *
     * @param \advanced_testcase $tc The running test.
     * @param \stdClass $course Course.
     * @param string[] $questions One entry per slot: 'shortanswer', 'essay' or a question text for a shortanswer.
     * @param array $settings Quiz settings overriding the generator defaults.
     * @param string $name Quiz name.
     * @return \stdClass The quiz.
     */
    public static function make_quiz(
        \advanced_testcase $tc,
        \stdClass $course,
        array $questions,
        array $settings = [],
        string $name = 'Quiz 2'
    ): \stdClass {
        $quizgen = $tc->getDataGenerator()->get_plugin_generator('mod_quiz');
        $quiz = $quizgen->create_instance(['course' => $course->id, 'name' => $name, 'questionsperpage' => 0,
            'grade' => 100, 'sumgrades' => count($questions)] + $settings);
        $qgen = $tc->getDataGenerator()->get_plugin_generator('core_question');
        $cat = $qgen->create_question_category();
        foreach ($questions as $q) {
            if ($q === 'essay') {
                $question = $qgen->create_question('essay', null, ['category' => $cat->id]);
            } else {
                $text = $q === 'shortanswer' ? '<p>Name an <b>amphibian</b>: __________</p>' : $q;
                $question = $qgen->create_question('shortanswer', null, ['category' => $cat->id,
                    'questiontext' => ['text' => $text, 'format' => FORMAT_HTML]]);
            }
            quiz_add_quiz_question($question->id, $quiz);
        }
        return $quiz;
    }

    /**
     * Attempt a quiz as a user.
     *
     * @param \advanced_testcase $tc The running test.
     * @param \stdClass $quiz Quiz.
     * @param \stdClass $user Student.
     * @param array $responses slot => response summary (as shown in the responses report).
     * @param bool $finish Whether to submit the attempt.
     * @return \stdClass The attempt record.
     */
    public static function attempt(
        \advanced_testcase $tc,
        \stdClass $quiz,
        \stdClass $user,
        array $responses,
        bool $finish = true
    ): \stdClass {
        global $DB;
        $tc->setUser($user);
        $quizgen = $tc->getDataGenerator()->get_plugin_generator('mod_quiz');
        $attempt = $quizgen->create_attempt($quiz->id, $user->id);
        $quizgen->submit_responses($attempt->id, $responses, false, $finish);
        return $DB->get_record('quiz_attempts', ['id' => $attempt->id], '*', MUST_EXIST);
    }

    /**
     * Move a finished attempt into the past (out of the "immediately after" review period).
     *
     * @param int $attemptid Attempt id.
     * @param int $secondsago How long ago it finished.
     */
    public static function age_attempt(int $attemptid, int $secondsago): void {
        global $DB;
        $t = time() - $secondsago;
        $DB->update_record('quiz_attempts', (object) ['id' => $attemptid, 'timestart' => $t - 60,
            'timefinish' => $t, 'timemodified' => $t]);
    }

    /**
     * Review settings hiding "whether correct" in every period.
     *
     * @return array
     */
    private static function correctness_hidden(): array {
        return ['correctnessduring' => 0, 'correctnessimmediately' => 0, 'correctnessopen' => 0,
            'correctnessclosed' => 0];
    }

    public function test_wrong_answer_visible_is_collected_as_plain_text(): void {
        $this->resetAfterTest();
        [$course, $student] = self::make_course($this);
        $quiz = self::make_quiz($this, $course, ['shortanswer']);
        self::attempt($this, $quiz, $student, [1 => self::RESPONSE_CANARY]);

        $items = suggestion_collector::collect($course->id);

        $this->assertCount(1, $items);
        $this->assertSame(['quiz', 'text'], array_keys($items[0]));
        $this->assertSame('Quiz 2', $items[0]['quiz']);
        $this->assertStringContainsStringIgnoringCase('amphibian', $items[0]['text']);
        $this->assertStringNotContainsString('<', $items[0]['text']);
        $json = json_encode($items);
        foreach (self::answer_and_feedback_canaries() as $canary) {
            $this->assertStringNotContainsStringIgnoringCase($canary, $json);
        }
    }

    public function test_partly_wrong_answer_is_collected(): void {
        $this->resetAfterTest();
        [$course, $student] = self::make_course($this);
        $quiz = self::make_quiz($this, $course, ['shortanswer']);
        self::attempt($this, $quiz, $student, [1 => 'toad']);

        $this->assertCount(1, suggestion_collector::collect($course->id));
    }

    public function test_right_answer_is_not_collected(): void {
        $this->resetAfterTest();
        [$course, $student] = self::make_course($this);
        $quiz = self::make_quiz($this, $course, ['shortanswer']);
        self::attempt($this, $quiz, $student, [1 => 'frog']);

        $this->assertSame([], suggestion_collector::collect($course->id));
    }

    public function test_outcome_hidden_by_review_options_yields_nothing(): void {
        $this->resetAfterTest();
        [$course, $student] = self::make_course($this);
        $quiz = self::make_quiz($this, $course, ['shortanswer'], self::correctness_hidden());
        $attempt = self::attempt($this, $quiz, $student, [1 => self::RESPONSE_CANARY]);
        $this->assertSame([], suggestion_collector::collect($course->id));

        // Same in the later review period.
        self::age_attempt($attempt->id, DAYSECS);
        $this->assertSame([], suggestion_collector::collect($course->id));
    }

    public function test_review_options_apply_as_of_now(): void {
        $this->resetAfterTest();
        [$course, $student] = self::make_course($this);
        $quiz = self::make_quiz($this, $course, ['shortanswer'], ['correctnessimmediately' => 0, 'correctnessopen' => 1]);
        $attempt = self::attempt($this, $quiz, $student, [1 => self::RESPONSE_CANARY]);

        // Right after the attempt "whether correct" is hidden...
        $this->assertSame([], suggestion_collector::collect($course->id));
        // ...later, while the quiz is open, it is shown.
        self::age_attempt($attempt->id, HOURSECS);
        $this->assertCount(1, suggestion_collector::collect($course->id));
    }

    public function test_attempt_review_not_allowed_yields_nothing(): void {
        $this->resetAfterTest();
        [$course, $student] = self::make_course($this);
        $quiz = self::make_quiz($this, $course, ['shortanswer'], ['attemptimmediately' => 0]);
        self::attempt($this, $quiz, $student, [1 => self::RESPONSE_CANARY]);

        $this->assertSame([], suggestion_collector::collect($course->id));
    }

    public function test_unfinished_attempt_is_skipped(): void {
        $this->resetAfterTest();
        [$course, $student] = self::make_course($this);
        $quiz = self::make_quiz($this, $course, ['shortanswer']);
        self::attempt($this, $quiz, $student, [1 => self::RESPONSE_CANARY], false);

        $this->assertSame([], suggestion_collector::collect($course->id));
    }

    public function test_ungraded_essay_is_never_collected(): void {
        $this->resetAfterTest();
        [$course, $student] = self::make_course($this);
        $quiz = self::make_quiz($this, $course, ['essay', 'shortanswer']);
        self::attempt($this, $quiz, $student, [1 => self::ESSAY_CANARY,
            2 => self::RESPONSE_CANARY]);

        // The attempt waits for manual grading: it is not graded, so nothing is collected.
        $items = suggestion_collector::collect($course->id);
        $this->assertSame([], $items);
    }

    public function test_only_own_attempts_are_read(): void {
        $this->resetAfterTest();
        [$course, $student] = self::make_course($this);
        $other = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $quiz = self::make_quiz($this, $course, ['shortanswer']);
        self::attempt($this, $quiz, $student, [1 => self::RESPONSE_CANARY]);

        $this->setUser($other);
        $this->assertSame([], suggestion_collector::collect($course->id));
    }

    public function test_hidden_quiz_is_skipped(): void {
        $this->resetAfterTest();
        [$course, $student] = self::make_course($this);
        $quiz = self::make_quiz($this, $course, ['shortanswer']);
        self::attempt($this, $quiz, $student, [1 => self::RESPONSE_CANARY]);
        set_coursemodule_visible($quiz->cmid, 0);

        $this->setUser($student);
        $this->assertSame([], suggestion_collector::collect($course->id));
    }

    public function test_other_course_is_not_read(): void {
        $this->resetAfterTest();
        [$course, $student] = self::make_course($this);
        $othercourse = $this->getDataGenerator()->create_course();
        $quiz = self::make_quiz($this, $course, ['shortanswer']);
        self::attempt($this, $quiz, $student, [1 => self::RESPONSE_CANARY]);

        $this->assertSame([], suggestion_collector::collect($othercourse->id));
    }

    public function test_at_most_ten_most_recent_first(): void {
        $this->resetAfterTest();
        [$course, $student] = self::make_course($this);
        $older = self::make_quiz($this, $course, array_map(fn($i) => "Older question {$i}", range(1, 6)), [], 'Older quiz');
        $newer = self::make_quiz($this, $course, array_map(fn($i) => "Newer question {$i}", range(1, 6)), [], 'Newer quiz');
        $wrong = array_fill(1, 6, self::RESPONSE_CANARY);
        $attempt = self::attempt($this, $older, $student, $wrong);
        self::age_attempt($attempt->id, HOURSECS);
        $attempt = self::attempt($this, $newer, $student, $wrong);
        self::age_attempt($attempt->id, 600);

        $items = suggestion_collector::collect($course->id);

        $this->assertCount(suggestion_collector::MAX_ITEMS, $items);
        $this->assertSame(array_fill(0, 6, 'Newer quiz'), array_column(array_slice($items, 0, 6), 'quiz'));
        $this->assertSame('Newer question 1', $items[0]['text']);
        $this->assertSame('Older quiz', $items[6]['quiz']);
    }

    public function test_repeated_question_is_sent_once(): void {
        $this->resetAfterTest();
        [$course, $student] = self::make_course($this);
        $quiz = self::make_quiz($this, $course, ['shortanswer']);
        $attempt = self::attempt($this, $quiz, $student, [1 => self::RESPONSE_CANARY]);
        self::age_attempt($attempt->id, HOURSECS);
        self::attempt($this, $quiz, $student, [1 => 'cat']);

        $this->assertCount(1, suggestion_collector::collect($course->id));
    }
}
