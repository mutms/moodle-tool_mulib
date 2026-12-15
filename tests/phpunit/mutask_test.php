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

use tool_mulib\mutask;
use tool_mulib\tests\mutask\idempotent_fixture;
use tool_mulib\tests\mutask\job_fixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Test mutask base class.
 *
 * @package     tool_mulib
 * @copyright   2026 Petr Skoda
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(mutask::class)]
#[Group('MuTMS')]
final class mutask_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        idempotent_fixture::reset();
        job_fixture::reset();
    }

    protected function tearDown(): void {
        idempotent_fixture::reset();
        job_fixture::reset();
        parent::tearDown();
    }

    public function test_is_valid_classname(): void {
        $this->assertTrue(mutask::is_valid_classname(idempotent_fixture::class));
        $this->assertTrue(mutask::is_valid_classname('\\' . job_fixture::class));
        $this->assertFalse(mutask::is_valid_classname(mutask::class));
        $this->assertFalse(mutask::is_valid_classname('tool_mulib\\mutask\\missing'));
        $this->assertFalse(mutask::is_valid_classname(\tool_mulib\task\mutask_sweep::class));
        $this->assertFalse(mutask::is_valid_classname('stdClass'));
    }

    public function test_get_component(): void {
        $this->assertSame('tool_mulib', idempotent_fixture::get_component());
    }

    public function test_defaults(): void {
        $this->assertSame(10 * MINSECS, idempotent_fixture::get_initial_time_limit());
        $this->assertNull(idempotent_fixture::get_subitem_limit());
        $this->assertTrue(idempotent_fixture::is_idempotent());
        $this->assertFalse(job_fixture::is_idempotent());
    }

    public function test_queue_job(): void {
        global $DB;

        $clock = $this->mock_clock_with_frozen(100000);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $id1 = job_fixture::queue(5, 7, ['a' => 1], 100100, 100200);
        $id2 = job_fixture::queue(5);
        $this->assertNotSame($id1, $id2);

        $mutask = $DB->get_record('tool_mulib_mutask', ['classname' => job_fixture::class, 'itemid' => 5], '*', MUST_EXIST);
        $this->assertSame('tool_mulib', $mutask->component);
        $this->assertSame('0', $mutask->idempotent);
        $this->assertNull($mutask->claim);
        $this->assertNull($mutask->timeclaimexpires);

        $entry1 = $DB->get_record('tool_mulib_mutask_queue', ['id' => $id1], '*', MUST_EXIST);
        $this->assertSame($mutask->id, $entry1->mutaskid);
        $this->assertSame('7', $entry1->subitemid);
        $this->assertSame('{"a":1}', $entry1->datajson);
        $this->assertSame('100000', $entry1->timecreated);
        $this->assertSame((string)$user->id, $entry1->usercreated);
        $this->assertSame('100100', $entry1->timeeffective);
        $this->assertSame('100200', $entry1->timetoignore);
        $this->assertNull($entry1->claim);
        $this->assertNull($entry1->timestarted);
        $this->assertNull($entry1->timedequeued);

        $entry2 = $DB->get_record('tool_mulib_mutask_queue', ['id' => $id2], '*', MUST_EXIST);
        $this->assertNull($entry2->subitemid);
        $this->assertNull($entry2->datajson);
        $this->assertSame('100000', $entry2->timeeffective);
        $this->assertNull($entry2->timetoignore);

        // Jobs may be queued in transactions.
        $transaction = $DB->start_delegated_transaction();
        $id3 = job_fixture::queue(5);
        $transaction->allow_commit();
        $this->assertTrue($DB->record_exists('tool_mulib_mutask_queue', ['id' => $id3]));

        $this->setUser(null);
        $id4 = job_fixture::queue(5);
        $this->assertNull($DB->get_field('tool_mulib_mutask_queue', 'usercreated', ['id' => $id4]));
        $this->assertSame(1, $DB->count_records('tool_mulib_mutask'));

        $clock->bump(1);
    }

    public function test_queue_job_guards(): void {
        $this->mock_clock_with_frozen(100000);

        try {
            job_fixture::queue(-1);
            $this->fail('Exception expected');
        } catch (\core\exception\invalid_parameter_exception $ex) {
            $this->assertStringContainsString('itemid must not be negative', $ex->getMessage());
        }
        try {
            job_fixture::queue(1, 0);
            $this->fail('Exception expected');
        } catch (\core\exception\invalid_parameter_exception $ex) {
            $this->assertStringContainsString('subitemid must be null or positive', $ex->getMessage());
        }
        try {
            job_fixture::queue(1, null, null, 100100, 100100);
            $this->fail('Exception expected');
        } catch (\core\exception\coding_exception $ex) {
            $this->assertStringContainsString('timetoignore must be after timeeffective', $ex->getMessage());
        }
        try {
            job_fixture::queue(1, null, ['x' => str_repeat('x', mutask::MAX_DATA_LENGTH)]);
            $this->fail('Exception expected');
        } catch (\core\exception\coding_exception $ex) {
            $this->assertStringContainsString('data is too long', $ex->getMessage());
        }
    }

    public function test_queue_idempotent(): void {
        global $DB;

        $clock = $this->mock_clock_with_frozen(100000);
        $user1 = $this->getDataGenerator()->create_user();
        $user2 = $this->getDataGenerator()->create_user();

        $this->setUser($user1);
        $id1 = idempotent_fixture::queue(3);
        $entry1 = $DB->get_record('tool_mulib_mutask_queue', ['id' => $id1], '*', MUST_EXIST);
        $this->assertSame('100000', $entry1->timecreated);
        $this->assertSame('100000', $entry1->timeeffective);
        $mutask = $DB->get_record('tool_mulib_mutask', ['id' => $entry1->mutaskid], '*', MUST_EXIST);
        $this->assertSame('1', $mutask->idempotent);
        $this->assertSame('3', $mutask->itemid);

        // Every call inserts a new entry, one run covers all of them.
        $clock->bump(5);
        $id2 = idempotent_fixture::queue(3);
        $this->assertNotSame($id1, $id2);
        $entry2 = $DB->get_record('tool_mulib_mutask_queue', ['id' => $id2], '*', MUST_EXIST);
        $this->assertSame('100005', $entry2->timeeffective);
        $this->assertSame((string)$user1->id, $entry2->usercreated);
        $this->assertSame($entry1->mutaskid, $entry2->mutaskid);
        $this->setUser($user2);
        $id3 = idempotent_fixture::queue(3, 8);
        $this->assertSame((string)$user2->id, $DB->get_field('tool_mulib_mutask_queue', 'usercreated', ['id' => $id3]));
        $this->setUser(null);
        $id4 = idempotent_fixture::queue(4);
        $this->assertNull($DB->get_field('tool_mulib_mutask_queue', 'usercreated', ['id' => $id4]));
        $this->assertNotSame($entry1->mutaskid, $DB->get_field('tool_mulib_mutask_queue', 'mutaskid', ['id' => $id4]));
    }

    public function test_queue_idempotent_guards(): void {
        global $DB;

        $this->mock_clock_with_frozen(100000);

        try {
            idempotent_fixture::queue(1, null, ['a' => 1]);
            $this->fail('Exception expected');
        } catch (\core\exception\coding_exception $ex) {
            $this->assertStringContainsString('Idempotent mutask does not support data', $ex->getMessage());
        }
        try {
            idempotent_fixture::queue(1, null, null, 100000);
            $this->fail('Exception expected');
        } catch (\core\exception\coding_exception $ex) {
            $this->assertStringContainsString('Idempotent mutask does not support data', $ex->getMessage());
        }
        try {
            idempotent_fixture::queue(1, null, null, null, 100100);
            $this->fail('Exception expected');
        } catch (\core\exception\coding_exception $ex) {
            $this->assertStringContainsString('Idempotent mutask does not support data', $ex->getMessage());
        }
    }

    public function test_queue_idempotent_transaction(): void {
        global $DB;

        $this->mock_clock_with_frozen(100000);

        // Entries are rolled back together with other changes.
        $transaction = $DB->start_delegated_transaction();
        $id = idempotent_fixture::queue(1);
        try {
            $transaction->rollback(new \moodle_exception('error'));
        } catch (\moodle_exception $ex) {
            $this->assertSame('error', $ex->errorcode);
        }
        $this->assertFalse($DB->record_exists('tool_mulib_mutask_queue', ['id' => $id]));
    }

    public function test_queue_syncs_idempotent_flag(): void {
        global $DB;

        idempotent_fixture::queue(1);
        $DB->set_field('tool_mulib_mutask', 'idempotent', 0, ['classname' => idempotent_fixture::class]);
        idempotent_fixture::queue(1);
        $this->assertSame('1', $DB->get_field('tool_mulib_mutask', 'idempotent', ['classname' => idempotent_fixture::class]));
    }

    public function test_cancel(): void {
        global $DB;

        $this->mock_clock_with_frozen(100000);

        $id1 = job_fixture::queue(1);
        $id2 = job_fixture::queue(1);
        $id3 = job_fixture::queue(1);

        $this->assertTrue(job_fixture::cancel($id1));
        $entry = $DB->get_record('tool_mulib_mutask_queue', ['id' => $id1]);
        $this->assertSame('100000', $entry->timedequeued);
        $this->assertNull($entry->claim);
        $this->assertFalse(job_fixture::cancel($id1));

        $DB->set_field('tool_mulib_mutask_queue', 'claim', \tool_mulib\local\mulib::uuid7(), ['id' => $id2]);
        $this->assertFalse(job_fixture::cancel($id2));

        try {
            idempotent_fixture::cancel($id3);
            $this->fail('Exception expected');
        } catch (\core\exception\invalid_parameter_exception $ex) {
            $this->assertStringContainsString('does not belong to this mutask class', $ex->getMessage());
        }
    }

    public function test_is_pending(): void {
        global $DB;

        $this->assertFalse(idempotent_fixture::is_pending(1));

        $queueid = idempotent_fixture::queue(1);
        $this->assertTrue(idempotent_fixture::is_pending(1));
        $this->assertFalse(idempotent_fixture::is_pending(2));
        $this->assertFalse(job_fixture::is_pending(1));

        // Running entries are pending.
        $DB->set_field('tool_mulib_mutask_queue', 'claim', \tool_mulib\local\mulib::uuid7(), ['id' => $queueid]);
        $this->assertTrue(idempotent_fixture::is_pending(1));

        $DB->set_field('tool_mulib_mutask_queue', 'timedequeued', time(), ['id' => $queueid]);
        $this->assertFalse(idempotent_fixture::is_pending(1));

        // Future jobs are pending.
        job_fixture::queue(0, null, null, time() + 1000);
        $this->assertTrue(job_fixture::is_pending());
    }

    public function test_get_last_clean_run(): void {
        global $DB;

        $this->mock_clock_with_frozen(100000);

        $this->assertNull(idempotent_fixture::get_last_clean_run(1));
        $this->assertNull(idempotent_fixture::get_last_clean_run(1, 5));

        $mutask = (object)['component' => 'tool_mulib', 'classname' => idempotent_fixture::class, 'itemid' => 1, 'idempotent' => 1];
        $mutask->id = $DB->insert_record('tool_mulib_mutask', $mutask);
        $add = function (?int $subitemid, int $timestarted, ?string $error) use ($DB, $mutask): void {
            $DB->insert_record('tool_mulib_mutask_queue', [
                'mutaskid' => $mutask->id,
                'subitemid' => $subitemid,
                'timecreated' => $timestarted,
                'timeeffective' => $timestarted,
                'claim' => \tool_mulib\local\mulib::uuid7(),
                'timestarted' => $timestarted,
                'timedequeued' => $timestarted + 1,
                'errorjson' => $error,
            ]);
        };
        $add(5, 1000, null);
        $this->assertNull(idempotent_fixture::get_last_clean_run(1));
        $this->assertSame(1000, idempotent_fixture::get_last_clean_run(1, 5));
        $this->assertNull(idempotent_fixture::get_last_clean_run(1, 6));

        $add(null, 2000, null);
        $add(null, 3000, '{"error":"exception"}');
        $add(5, 4000, '{"error":"exception"}');
        $this->assertSame(2000, idempotent_fixture::get_last_clean_run(1));
        $this->assertSame(2000, idempotent_fixture::get_last_clean_run(1, 5));
        $this->assertSame(2000, idempotent_fixture::get_last_clean_run(1, 6));
        $this->assertNull(idempotent_fixture::get_last_clean_run(2));

        // Queued and running entries do not count.
        $DB->insert_record('tool_mulib_mutask_queue', [
            'mutaskid' => $mutask->id, 'subitemid' => null, 'timecreated' => 5000, 'timeeffective' => 5000,
            'claim' => \tool_mulib\local\mulib::uuid7(), 'timestarted' => 5000,
        ]);
        $this->assertSame(2000, idempotent_fixture::get_last_clean_run(1));
    }

    public function test_process_asap(): void {
        global $DB;

        $this->mock_clock_with_frozen(100000);
        $adhoc = ['classname' => '\\' . \tool_mulib\task\mutask_process_asap::class];

        $id = job_fixture::process_asap(1, 3, ['n' => 1]);
        $entry = $DB->get_record('tool_mulib_mutask_queue', ['id' => $id]);
        $this->assertSame('3', $entry->subitemid);
        $this->assertSame('{"n":1}', $entry->datajson);
        $this->assertSame('100000', $entry->timeeffective);
        $tasks = $DB->get_records('task_adhoc', $adhoc);
        $this->assertCount(1, $tasks);
        $task = reset($tasks);
        $this->assertLessThanOrEqual(100000, (int)$task->nextruntime);
        $this->assertSame(['classname' => job_fixture::class, 'itemid' => 1], json_decode($task->customdata, true));

        // Queued unclaimed entry covers idempotent requests.
        $id1 = idempotent_fixture::process_asap(2);
        $this->assertNotNull($id1);
        $this->assertNull(idempotent_fixture::process_asap(2));
        $this->assertNull(idempotent_fixture::process_asap(2, 5));
        $this->assertSame(2, $DB->count_records('task_adhoc', $adhoc));
        $id2 = idempotent_fixture::process_asap(3, 5);
        $this->assertNotNull($id2);
        $this->assertNull(idempotent_fixture::process_asap(3, 5));
        $this->assertNotNull(idempotent_fixture::process_asap(3, 6));
        $this->assertNotNull(idempotent_fixture::process_asap(3));
        $this->assertSame(5, $DB->count_records('task_adhoc', $adhoc));

        // Claimed entries are not reused.
        $DB->set_field('tool_mulib_mutask_queue', 'claim', \tool_mulib\local\mulib::uuid7(), ['id' => $id1]);
        $this->assertNotNull(idempotent_fixture::process_asap(2));
        $this->assertSame(6, $DB->count_records('task_adhoc', $adhoc));

        // Requests inside transactions are queued after the commit.
        $count = $DB->count_records('tool_mulib_mutask_queue');
        $transaction = $DB->start_delegated_transaction();
        $this->assertNull(idempotent_fixture::process_asap(4));
        try {
            $transaction->rollback(new \moodle_exception('error'));
        } catch (\moodle_exception $ex) {
            $this->assertSame('error', $ex->errorcode);
        }
        $this->assertSame($count, $DB->count_records('tool_mulib_mutask_queue'));
        $this->assertSame(6, $DB->count_records('task_adhoc', $adhoc));
        \core\di::get(\tool_mulib\mutask_requests::class)->finalise_transaction();
        $this->assertSame(6, $DB->count_records('task_adhoc', $adhoc));

        try {
            idempotent_fixture::process_asap(1, null, ['a' => 1]);
            $this->fail('Exception expected');
        } catch (\core\exception\coding_exception $ex) {
            $this->assertStringContainsString('Idempotent mutask does not support data', $ex->getMessage());
        }
    }

    public function test_dequeue(): void {
        $this->mock_clock_with_frozen(100000);

        job_fixture::queue(1);
        job_fixture::queue(2);
        idempotent_fixture::queue(1);

        $result = job_fixture::dequeue(1);
        $this->assertSame(1, $result->executed);
        $this->assertSame([1], array_column(job_fixture::$calls, 'itemid'));

        $result = job_fixture::dequeue();
        $this->assertSame(1, $result->executed);
        $this->assertSame([1, 2], array_column(job_fixture::$calls, 'itemid'));
        $this->assertSame([], idempotent_fixture::$calls);
    }

    public function test_extend_time_limit_outside_run(): void {
        $task = new job_fixture();
        $method = new \ReflectionMethod($task, 'extend_time_limit');
        try {
            $method->invoke($task);
            $this->fail('Exception expected');
        } catch (\core\exception\coding_exception $ex) {
            $this->assertStringContainsString('can be extended only during execution', $ex->getMessage());
        }
    }

    public function test_get_claim_outside_run(): void {
        $task = new job_fixture();
        $method = new \ReflectionMethod($task, 'get_claim');
        try {
            $method->invoke($task);
            $this->fail('Exception expected');
        } catch (\core\exception\coding_exception $ex) {
            $this->assertStringContainsString('available only during execution', $ex->getMessage());
        }
    }

    public function test_execute_claimed_entry_requires_claim(): void {
        $id = job_fixture::queue(1);
        $task = new job_fixture();
        $this->expectException(\tool_mulib\local\mutask\claim_lost_exception::class);
        $task->execute_claimed_entry((object)['id' => $id], \tool_mulib\local\mulib::uuid7(), new \null_progress_trace());
    }
}
