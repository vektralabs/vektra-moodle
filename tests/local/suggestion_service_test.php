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

use block_vektra\vektra_client;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/suggestion_collector_test.php');

/**
 * Tests for the study-suggestion service (FEAT-038, REQ-104/105, NFR-024).
 *
 * @package    block_vektra
 * @copyright  2026 VektraLabs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_vektra\local\suggestion_service
 */
final class suggestion_service_test extends \advanced_testcase {
    /** @var array{suggestion: string, sources: array, rating_ref: string, show_sources: bool} A Vektra answer. */
    private const ANSWER = ['suggestion' => 'Ripassa il capitolo 2.', 'sources' => [['title' => 'Cap. 2']],
        'rating_ref' => 'ref-1', 'show_sources' => true];

    /** @var int Calls made to the token provider. */
    private int $tokencalls = 0;

    /** @var string[] Order of events: "release" (session lock released) and "request". */
    private array $events = [];

    /**
     * A client that records the suggestion requests instead of calling Vektra.
     *
     * @param array|null $answer What request_suggestion() returns.
     * @return vektra_client
     */
    private function client(?array $answer): vektra_client {
        return new class ($answer) extends vektra_client {
            /** @var array[] Recorded calls: [token, body]. */
            public array $calls = [];

            /** @var array|null Canned answer. */
            private ?array $answer;

            /**
             * Constructor.
             *
             * @param array|null $answer Canned answer.
             */
            public function __construct(?array $answer) {
                parent::__construct('https://vektra.invalid', 'unused');
                $this->answer = $answer;
                $this->onrequest = static function (): void {
                };
            }

            /**
             * Record the call.
             *
             * @param string $token Token.
             * @param array $body Body.
             * @param int $timeout Timeout.
             * @return array|null The canned answer.
             */
            public function request_suggestion(string $token, array $body, int $timeout = 30): ?array {
                $this->calls[] = [$token, $body];
                ($this->onrequest)();
                return $this->answer;
            }

            /** @var callable Called on each request. */
            public $onrequest;
        };
    }

    /**
     * A service over the given client with a counting token provider.
     *
     * @param vektra_client $client The client.
     * @return suggestion_service
     */
    private function service(vektra_client $client): suggestion_service {
        $client->onrequest = function (): void {
            $this->events[] = 'request';
        };
        return new suggestion_service(
            $client,
            function () {
                $this->tokencalls++;
                return 'student.jwt.token';
            },
            null,
            function (): void {
                $this->events[] = 'release';
            }
        );
    }

    /**
     * A course whose student has one visibly wrong question.
     *
     * @return array{0: \stdClass, 1: \stdClass} [course, student]
     */
    private function course_with_wrong_answer(): array {
        [$course, $student] = suggestion_collector_test::make_course($this);
        $quiz = suggestion_collector_test::make_quiz($this, $course, ['shortanswer']);
        suggestion_collector_test::attempt(
            $this,
            $quiz,
            $student,
            [1 => suggestion_collector_test::RESPONSE_CANARY]
        );
        return [$course, $student];
    }

    public function test_setting_off_makes_no_call(): void {
        $this->resetAfterTest();
        [$course] = $this->course_with_wrong_answer();
        $client = $this->client(self::ANSWER);

        foreach ([null, (object) [], (object) ['suggestions' => 0]] as $config) {
            $this->assertSame(['suggestion' => null], $this->service($client)->get($course->id, $config, 'it'));
        }
        $this->assertSame([], $client->calls);
        $this->assertSame(0, $this->tokencalls);
        $this->assertSame([], $this->events);
    }

    public function test_no_wrong_question_makes_no_call(): void {
        $this->resetAfterTest();
        [$course, $student] = suggestion_collector_test::make_course($this);
        $this->setUser($student);
        $client = $this->client(self::ANSWER);

        $answer = $this->service($client)->get($course->id, (object) ['suggestions' => 1], 'it');

        $this->assertSame(['suggestion' => null], $answer);
        $this->assertSame([], $client->calls);
        $this->assertSame(0, $this->tokencalls);
    }

    public function test_request_carries_only_language_and_items_without_canaries(): void {
        global $USER;
        $this->resetAfterTest();
        [$course] = $this->course_with_wrong_answer();
        $client = $this->client(self::ANSWER);

        $answer = $this->service($client)->get($course->id, (object) ['suggestions' => 1], 'it');

        $this->assertSame(self::ANSWER, $answer);
        $this->assertCount(1, $client->calls);
        [$token, $body] = $client->calls[0];
        $this->assertSame('student.jwt.token', $token);
        $this->assertSame(['language', 'items'], array_keys($body));
        $this->assertSame('it', $body['language']);
        $this->assertSame(['quiz', 'text'], array_keys($body['items'][0]));
        $bytes = json_encode($body);
        $canaries = array_merge(
            suggestion_collector_test::answer_and_feedback_canaries(),
            [$USER->username, $USER->firstname, $USER->lastname, $USER->email]
        );
        foreach ($canaries as $canary) {
            $this->assertStringNotContainsStringIgnoringCase($canary, $bytes);
        }
    }

    public function test_answer_is_kept_for_the_session(): void {
        $this->resetAfterTest();
        [$course] = $this->course_with_wrong_answer();
        $client = $this->client(self::ANSWER);
        $config = (object) ['suggestions' => 1];

        $first = $this->service($client)->get($course->id, $config, 'it');
        $second = $this->service($client)->get($course->id, $config, 'it');

        $this->assertSame($first, $second);
        $this->assertCount(1, $client->calls);
    }

    public function test_session_lock_is_released_before_the_request_only(): void {
        $this->resetAfterTest();
        [$course] = $this->course_with_wrong_answer();
        $client = $this->client(self::ANSWER);
        $config = (object) ['suggestions' => 1];

        $this->service($client)->get($course->id, $config, 'it');
        $this->service($client)->get($course->id, $config, 'it');

        $this->assertSame(['release', 'request'], $this->events);
    }

    public function test_answer_in_another_language_is_not_asked_again(): void {
        $this->resetAfterTest();
        [$course] = $this->course_with_wrong_answer();
        $client = $this->client(self::ANSWER);
        $config = (object) ['suggestions' => 1];

        $this->assertSame(self::ANSWER, $this->service($client)->get($course->id, $config, 'it'));
        $this->assertSame(['suggestion' => null], $this->service($client)->get($course->id, $config, 'en'));
        $this->assertSame(self::ANSWER, $this->service($client)->get($course->id, $config, 'it_wp'));
        $this->assertCount(1, $client->calls);
    }

    public function test_pending_request_stops_a_second_one_until_it_expires(): void {
        global $USER;
        $this->resetAfterTest();
        [$course] = $this->course_with_wrong_answer();
        $client = $this->client(self::ANSWER);
        $config = (object) ['suggestions' => 1];
        $cache = \cache::make('block_vektra', 'suggestions');
        $key = sha1(session_id() . '|' . $USER->id . '|' . $course->id);

        $cache->set($key, ['pending' => time()]);
        $this->assertSame(['suggestion' => null], $this->service($client)->get($course->id, $config, 'it'));
        $this->assertSame([], $client->calls);

        $cache->set($key, ['pending' => time() - 61]);
        $this->assertSame(self::ANSWER, $this->service($client)->get($course->id, $config, 'it'));
        $this->assertCount(1, $client->calls);
    }

    public function test_failure_gives_null_and_is_not_retried_for_ten_minutes(): void {
        $this->resetAfterTest();
        [$course] = $this->course_with_wrong_answer();
        $client = $this->client(null);
        $config = (object) ['suggestions' => 1];

        $this->assertSame(['suggestion' => null], $this->service($client)->get($course->id, $config, 'en'));
        $this->assertSame(['suggestion' => null], $this->service($client)->get($course->id, $config, 'en'));
        $this->assertSame(['suggestion' => null], $this->service($client)->get($course->id, $config, 'it'));
        $this->assertCount(1, $client->calls);
    }

    public function test_answer_with_no_suggestion_is_asked_again_after_ten_minutes(): void {
        global $USER;
        $this->resetAfterTest();
        [$course] = $this->course_with_wrong_answer();
        $client = $this->client(['suggestion' => null]);
        $config = (object) ['suggestions' => 1];
        $cache = \cache::make('block_vektra', 'suggestions');
        $key = sha1(session_id() . '|' . $USER->id . '|' . $course->id);

        $this->assertSame(['suggestion' => null], $this->service($client)->get($course->id, $config, 'it'));
        $cache->set($key, ['language' => 'it', 'answer' => ['suggestion' => null], 'time' => time() - 599]);
        $this->assertSame(['suggestion' => null], $this->service($client)->get($course->id, $config, 'it'));
        $this->assertCount(1, $client->calls);

        $cache->set($key, ['language' => 'it', 'answer' => ['suggestion' => null], 'time' => time() - 601]);
        $this->assertSame(['suggestion' => null], $this->service($client)->get($course->id, $config, 'it'));
        $this->assertCount(2, $client->calls);
    }

    public function test_suggestion_is_kept_after_ten_minutes(): void {
        global $USER;
        $this->resetAfterTest();
        [$course] = $this->course_with_wrong_answer();
        $client = $this->client(self::ANSWER);
        $config = (object) ['suggestions' => 1];
        $cache = \cache::make('block_vektra', 'suggestions');
        $key = sha1(session_id() . '|' . $USER->id . '|' . $course->id);

        $this->service($client)->get($course->id, $config, 'it');
        $cache->set($key, ['language' => 'it', 'answer' => self::ANSWER, 'time' => time() - 3600]);
        $this->assertSame(self::ANSWER, $this->service($client)->get($course->id, $config, 'it'));
        $this->assertCount(1, $client->calls);
    }

    public function test_no_token_makes_no_call(): void {
        $this->resetAfterTest();
        [$course] = $this->course_with_wrong_answer();
        $client = $this->client(self::ANSWER);
        $service = new suggestion_service($client, fn() => null, null, function (): void {
            $this->events[] = 'release';
        });

        $this->assertSame(['suggestion' => null], $service->get($course->id, (object) ['suggestions' => 1], 'it'));
        $this->assertSame([], $client->calls);
        $this->assertSame([], $this->events);
    }

    public function test_language_is_it_or_en(): void {
        $this->assertSame('it', suggestion_service::language('it'));
        $this->assertSame('it', suggestion_service::language('it_wp'));
        $this->assertSame('en', suggestion_service::language('en'));
        $this->assertSame('en', suggestion_service::language('en_us'));
        $this->assertSame('en', suggestion_service::language('de'));
    }
}
