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

namespace block_vektra;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/filelib.php');

/**
 * Tests for vektra_client::request_suggestion() response handling (FEAT-038).
 *
 * @package    block_vektra
 * @copyright  2026 VektraLabs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_vektra\vektra_client::request_suggestion
 */
final class vektra_client_suggestion_test extends \advanced_testcase {
    /**
     * Ask with a mocked response.
     *
     * @param string $response Mocked response body.
     * @return array|null
     */
    private function ask(string $response): ?array {
        \curl::mock_response($response);
        $client = new vektra_client('https://vektra.example.com', 'test-api-key');
        return $client->request_suggestion('student.jwt.token', ['language' => 'it', 'items' => []]);
    }

    public function test_answer_is_passed_through_with_show_sources(): void {
        $this->resetAfterTest();
        $answer = $this->ask(json_encode(['suggestion' => 'Ripassa il capitolo 2.', 'sources' => [['title' => 'Cap. 2']],
            'rating_ref' => 'ref-1', 'show_sources' => true]));

        $this->assertSame(['suggestion' => 'Ripassa il capitolo 2.', 'sources' => [['title' => 'Cap. 2']],
            'rating_ref' => 'ref-1', 'show_sources' => true], $answer);
    }

    public function test_null_suggestion_is_a_valid_answer(): void {
        $this->resetAfterTest();
        $answer = $this->ask(json_encode(['suggestion' => null, 'sources' => [], 'rating_ref' => null,
            'show_sources' => false]));

        $this->assertNull($answer['suggestion']);
        $this->assertFalse($answer['show_sources']);
    }

    public function test_unexpected_shapes_give_null(): void {
        $this->resetAfterTest();
        $this->assertNull($this->ask('not json'));
        $this->assertDebuggingCalled('Vektra study suggestion: unexpected response shape');
        $this->assertNull($this->ask(json_encode(['detail' => 'nope'])));
        $this->assertDebuggingCalled('Vektra study suggestion: unexpected response shape');
        $this->assertNull($this->ask(json_encode(['suggestion' => 42])));
        $this->assertDebuggingNotCalled();
    }
}
