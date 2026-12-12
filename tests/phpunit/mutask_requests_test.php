<?php
// This file is part of MuTMS suite of plugins for Moodle™ LMS.
//
// This program is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with this program.  If not, see <https://www.gnu.org/licenses/>.

// phpcs:disable moodle.Files.BoilerplateComment.CommentEndedTooSoon
// phpcs:disable moodle.Files.LineLength.TooLong

namespace tool_mulib\phpunit;

use tool_mulib\mutask_requests;
use tool_mulib\tests\mutask\idempotent_fixture;
use tool_mulib\tests\mutask\job_fixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Test collecting of mutask requests.
 *
 * @package     tool_mulib
 * @copyright   2026 Petr Skoda
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(mutask_requests::class)]
#[Group('MuTMS')]
final class mutask_requests_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        idempotent_fixture::reset();
    }

    protected function tearDown(): void {
        idempotent_fixture::reset();
        parent::tearDown();
    }

    /**
     * Returns queued entries as [itemid, subitemid] pairs.
     *
     * @return array
     */
    private function get_entries(): array {
        global $DB;
        $sql = "SELECT q.id, m.itemid, q.subitemid
                  FROM {tool_mulib_mutask_queue} q
                  JOIN {tool_mulib_mutask} m ON m.id = q.mutaskid
              ORDER BY m.itemid ASC, q.subitemid ASC";
        $result = [];
        foreach ($DB->get_records_sql($sql) as $r) {
            $result[] = [(int)$r->itemid, ($r->subitemid === null) ? null : (int)$r->subitemid];
        }
        return $result;
    }

    /**
     * Returns process_asap adhoc tasks as [classname, itemid] pairs.
     *
     * @return array
     */
    private function get_adhocs(): array {
        global $DB;
        $tasks = $DB->get_records('task_adhoc', ['classname' => '\\' . \tool_mulib\task\mutask_process_asap::class], 'id ASC');
        return array_values(array_map(function ($t) {
            $data = json_decode($t->customdata, true);
            return [$data['classname'], $data['itemid']];
        }, $tasks));
    }

    public function test_di(): void {
        $this->assertSame(\core\di::get(mutask_requests::class), \core\di::get(mutask_requests::class));
    }

    public function test_process(): void {
        $requests = \core\di::get(mutask_requests::class);
        $requests->process(idempotent_fixture::class, 1, 5);
        $requests->process('\\' . idempotent_fixture::class, 2);
        $this->assertSame([[1, 5], [2, null]], $this->get_entries());
        $this->assertSame([[idempotent_fixture::class, 1], [idempotent_fixture::class, 2]], $this->get_adhocs());
    }

    public function test_buffering(): void {
        $requests = \core\di::get(mutask_requests::class);
        $requests->start_buffering();
        $requests->process(idempotent_fixture::class, 1, 5);
        $requests->process(idempotent_fixture::class, 1, 5);
        $requests->process(idempotent_fixture::class, 1, 6);
        $requests->process(idempotent_fixture::class, 2, 5);
        $requests->process(idempotent_fixture::class, 2);
        $requests->process(idempotent_fixture::class, 2, 7);
        $requests->process(idempotent_fixture::class, 3);
        $this->assertSame([], $this->get_entries());
        $this->assertSame([], $this->get_adhocs());

        $requests->flush();
        $this->assertSame([[1, 5], [1, 6], [2, null], [3, null]], $this->get_entries());
        $this->assertSame([
            [idempotent_fixture::class, 1],
            [idempotent_fixture::class, 2],
            [idempotent_fixture::class, 3],
        ], $this->get_adhocs());

        // Flushing stops buffering.
        $requests->process(idempotent_fixture::class, 4);
        $this->assertCount(5, $this->get_entries());
    }

    public function test_buffering_subitem_limit(): void {
        idempotent_fixture::$subitemlimit = 2;

        $requests = \core\di::get(mutask_requests::class);
        $requests->start_buffering();
        $requests->process(idempotent_fixture::class, 1, 5);
        $requests->process(idempotent_fixture::class, 1, 6);
        $requests->process(idempotent_fixture::class, 2, 5);
        $requests->process(idempotent_fixture::class, 2, 6);
        $requests->process(idempotent_fixture::class, 2, 7);
        $requests->flush();
        $this->assertSame([[1, 5], [1, 6], [2, null]], $this->get_entries());
    }

    public function test_buffering_transaction(): void {
        global $DB;

        $requests = \core\di::get(mutask_requests::class);
        $requests->start_buffering();
        $transaction = $DB->start_delegated_transaction();
        $requests->process(idempotent_fixture::class, 1);
        $this->assertSame([[1, null]], $this->get_entries());
        $transaction->allow_commit();
        $requests->flush();
        $this->assertSame([[1, null]], $this->get_entries());
        $this->assertCount(1, $this->get_adhocs());
    }

    public function test_flush_on_shutdown(): void {
        global $DB;

        $requests = \core\di::get(mutask_requests::class);
        $requests->start_buffering();
        $requests->process(idempotent_fixture::class, 1);
        $requests->flush_on_shutdown();
        $this->assertSame([[1, null]], $this->get_entries());

        // Nothing buffered.
        $requests->start_buffering();
        $requests->flush_on_shutdown();
        $this->assertCount(1, $this->get_entries());

        // Requests are dropped if transaction was left open.
        $requests->start_buffering();
        $requests->process(idempotent_fixture::class, 2);
        $requests->process(idempotent_fixture::class, 3);
        $transaction = $DB->start_delegated_transaction();
        $logfile = make_request_directory() . '/error.log';
        $oldlog = ini_set('error_log', $logfile);
        $requests->flush_on_shutdown();
        ini_set('error_log', $oldlog);
        $this->assertStringContainsString('2 buffered mutask requests were dropped', file_get_contents($logfile));
        $transaction->allow_commit();
        $this->assertSame([[1, null]], $this->get_entries());

        // Buffer is cleared.
        $requests->flush();
        $this->assertSame([[1, null]], $this->get_entries());
    }

    public function test_process_guards(): void {
        $requests = \core\di::get(mutask_requests::class);
        try {
            $requests->process(job_fixture::class, 1);
            $this->fail('Exception expected');
        } catch (\core\exception\coding_exception $ex) {
            $this->assertStringContainsString('Only idempotent mutasks can be requested', $ex->getMessage());
        }
        try {
            $requests->process('stdClass', 1);
            $this->fail('Exception expected');
        } catch (\core\exception\invalid_parameter_exception $ex) {
            $this->assertStringContainsString('Invalid mutask class name', $ex->getMessage());
        }
        try {
            $requests->process(idempotent_fixture::class, -1);
            $this->fail('Exception expected');
        } catch (\core\exception\invalid_parameter_exception $ex) {
            $this->assertStringContainsString('itemid must not be negative', $ex->getMessage());
        }
        try {
            $requests->process(idempotent_fixture::class, 1, 0);
            $this->fail('Exception expected');
        } catch (\core\exception\invalid_parameter_exception $ex) {
            $this->assertStringContainsString('subitemid must be null or positive', $ex->getMessage());
        }
    }
}
