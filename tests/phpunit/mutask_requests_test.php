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

    /**
     * Returns entries as [itemid, subitemid, hasuuid] arrays.
     *
     * @return array
     */
    private function get_uuid_entries(): array {
        global $DB;
        $sql = "SELECT q.id, m.itemid, q.subitemid, q.transactionuuid
                  FROM {tool_mulib_mutask_queue} q
                  JOIN {tool_mulib_mutask} m ON m.id = q.mutaskid
              ORDER BY q.id ASC";
        $result = [];
        foreach ($DB->get_records_sql($sql) as $r) {
            $result[] = [(int)$r->itemid, ($r->subitemid === null) ? null : (int)$r->subitemid, $r->transactionuuid !== null];
        }
        return $result;
    }

    public function test_process_deduplication(): void {
        global $DB;

        $requests = \core\di::get(mutask_requests::class);
        $requests->process(idempotent_fixture::class, 1);
        $requests->process(idempotent_fixture::class, 1);
        $requests->process(idempotent_fixture::class, 1, 5);
        $requests->process(idempotent_fixture::class, 2, 5);
        $requests->process(idempotent_fixture::class, 2, 5);
        $this->assertSame([[1, null], [2, 5]], $this->get_entries());
        $this->assertCount(2, $this->get_adhocs());

        $requests->start_buffering();
        $requests->process(idempotent_fixture::class, 1);
        $requests->process(idempotent_fixture::class, 2, 5);
        $requests->process(idempotent_fixture::class, 2, 6);
        $requests->flush();
        $this->assertSame([[1, null], [2, 5], [2, 6]], $this->get_entries());
        $this->assertCount(3, $this->get_adhocs());

        // Claimed entries do not cover new requests.
        $DB->set_field('tool_mulib_mutask_queue', 'claim', \tool_mulib\local\mulib::uuid7(), ['subitemid' => null]);
        $requests->process(idempotent_fixture::class, 1);
        $this->assertSame([[1, null], [1, null], [2, 5], [2, 6]], $this->get_entries());
        $this->assertCount(4, $this->get_adhocs());
    }

    public function test_transaction(): void {
        global $DB;

        $requests = \core\di::get(mutask_requests::class);
        $this->assertNull($requests->get_transaction_uuid());

        $transaction = $DB->start_delegated_transaction();
        $uuid = $requests->get_transaction_uuid();
        $this->assertNotNull($uuid);
        $this->assertSame($uuid, $requests->get_transaction_uuid());
        $requests->process(idempotent_fixture::class, 1);
        $requests->process(idempotent_fixture::class, 1);
        $requests->process(idempotent_fixture::class, 1, 5);
        $requests->process(idempotent_fixture::class, 2, 5);
        $requests->process(idempotent_fixture::class, 2, 5);
        $requests->start_buffering();
        $requests->process(idempotent_fixture::class, 2, 5);
        $requests->process(idempotent_fixture::class, 2, 6);
        $requests->flush();
        $this->assertSame([[1, null, true], [2, 5, true], [2, 6, true]], $this->get_uuid_entries());
        $this->assertSame([], $this->get_adhocs());
        $this->assertSame(3, $DB->count_records('tool_mulib_mutask_queue', ['transactionuuid' => $uuid]));
        $transaction->allow_commit();

        // Dequeuers ignore entries until the transaction is finalised.
        $this->assertSame(0, \tool_mulib\local\mutask\dequeuer::get_status()->dueentries);
        $result = idempotent_fixture::dequeue();
        $this->assertSame(0, $result->executed);

        $requests->process(idempotent_fixture::class, 3);
        $this->assertSame([[1, null, false], [2, 5, false], [2, 6, false], [3, null, false]], $this->get_uuid_entries());
        $this->assertSame([
            [idempotent_fixture::class, 1],
            [idempotent_fixture::class, 2],
            [idempotent_fixture::class, 3],
        ], $this->get_adhocs());
        $this->assertNull($requests->get_transaction_uuid());

        // Next transaction gets new UUID.
        $transaction = $DB->start_delegated_transaction();
        $this->assertNotSame($uuid, $requests->get_transaction_uuid());
        $transaction->allow_commit();
    }

    public function test_transaction_rollback(): void {
        global $DB;

        $requests = \core\di::get(mutask_requests::class);
        $transaction = $DB->start_delegated_transaction();
        $requests->process(idempotent_fixture::class, 1);
        $this->assertCount(1, $this->get_entries());
        try {
            $transaction->rollback(new \moodle_exception('error'));
        } catch (\moodle_exception $ex) {
            $this->assertSame('error', $ex->errorcode);
        }
        $requests->finalise_transaction();
        $this->assertSame([], $this->get_entries());
        $this->assertSame([], $this->get_adhocs());
    }

    public function test_transaction_sweeper(): void {
        global $DB;

        $requests = \core\di::get(mutask_requests::class);
        $transaction = $DB->start_delegated_transaction();
        $requests->process(idempotent_fixture::class, 1);
        $requests->process(idempotent_fixture::class, 2);
        $transaction->allow_commit();

        // Committed entries are visible to the sweeper, it may finalise them.
        $finalised = \tool_mulib\local\mutask\dequeuer::finalise_transaction(null);
        $this->assertCount(2, $finalised);
        $this->assertSame([[1, null, false], [2, null, false]], $this->get_uuid_entries());

        // Transaction commit was not detected before the next transaction, the finalised entry is not reused.
        $transaction = $DB->start_delegated_transaction();
        $requests->process(idempotent_fixture::class, 1);
        $requests->process(idempotent_fixture::class, 1);
        $transaction->allow_commit();
        $this->assertSame([[1, null, false], [2, null, false], [1, null, true]], $this->get_uuid_entries());

        $requests->finalise_transaction();
        $this->assertSame([[1, null, false], [2, null, false], [1, null, false]], $this->get_uuid_entries());
        $this->assertSame([[idempotent_fixture::class, 1]], $this->get_adhocs());

        $task = new \tool_mulib\task\mutask_sweep();
        $this->expectOutputRegex('/Executed mutask entries: 2, failed: 0/');
        $task->execute();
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
