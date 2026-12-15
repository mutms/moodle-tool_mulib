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

namespace tool_mulib;

use tool_mulib\local\mudb;
use tool_mulib\local\mulib;
use tool_mulib\local\mutask\claim_lost_exception;
use tool_mulib\local\mutask\dequeuer;
use tool_mulib\local\sql;

/**
 * Base class of MuTMS tasks, see docs/mutask.md.
 *
 * Subclasses live in the "<component>\mutask\" namespace, test fixtures
 * may use "<component>\tests\mutask\" namespace.
 *
 * Idempotent tasks may run any number of times with the same result,
 * one run covers all queued entries of the same item (and subitem).
 * Non-idempotent tasks (jobs) process each queued entry exactly once
 * in timeeffective order.
 *
 * @package    tool_mulib
 * @copyright  2026 Petr Skoda
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class mutask {
    /** @var int maximum length of JSON encoded job data */
    public const MAX_DATA_LENGTH = 65536;

    /** @var int|null id of mutask record of the current run */
    private ?int $mutaskid = null;

    /** @var string|null claim of the current run */
    private ?string $claim = null;

    /** @var int|null claim expiration of the current run */
    private ?int $timeclaimexpires = null;

    /**
     * Final constructor, all run state is set by the dequeuer.
     */
    final public function __construct() {
    }

    /**
     * Is this task idempotent?
     *
     * Idempotent task results depend only on current data, itemid and subitemid,
     * running it twice gives the same result. Queued entries are merged.
     *
     * @return bool
     */
    abstract public static function is_idempotent(): bool;

    /**
     * Initial claim duration and PHP time limit of one run in seconds.
     *
     * Long running tasks should call extend_time_limit() between steps,
     * so this value needs to cover only the longest step, not the whole run.
     *
     * @return int
     */
    public static function get_initial_time_limit(): int {
        return 10 * MINSECS;
    }

    /**
     * Maximum number of due subitems of idempotent task that are processed separately,
     * one full run is executed instead if there are more of them.
     *
     * @return int|null null means no limit
     */
    public static function get_subitem_limit(): ?int {
        return null;
    }

    /**
     * Execute the task.
     *
     * This must be written in a "cron like" way, never rely on current user,
     * always switch back with \core\cron::setup_user(null) after acting as another user,
     * never leave open transactions and never throw exceptions for expected conditions.
     * Failed entries are never retried.
     *
     * @param int $itemid
     * @param int|null $subitemid null means full run
     * @param array|null $data job data, always null for idempotent tasks
     * @param \progress_trace $trace
     * @return array|null debug information stored in debugjson
     */
    abstract protected function execute(int $itemid, ?int $subitemid, ?array $data, \progress_trace $trace): ?array;

    /**
     * Queue task execution.
     *
     * Idempotent tasks do not support data and their entries are effective immediately,
     * use \tool_mulib\mutask_requests to merge duplicate requests. This method always inserts
     * a new entry, entries of idempotent tasks queued inside transactions are processed
     * even if the transaction is still open.
     *
     * Jobs may be queued inside transactions, they are rolled back together with other changes.
     *
     * @param int $itemid item id, meaning is defined by the task class, 0 if not used
     * @param int|null $subitemid optional item limiting the run, null means full run
     * @param array|null $data job data, null for idempotent tasks
     * @param int|null $timeeffective job must not be processed before this time, null means now
     * @param int|null $timetoignore job not started before this time is never processed
     * @return int queue entry id
     */
    final public static function queue(
        int $itemid = 0,
        ?int $subitemid = null,
        ?array $data = null,
        ?int $timeeffective = null,
        ?int $timetoignore = null
    ): int {
        global $DB, $USER;

        static::validate_class();
        self::validate_item($itemid, $subitemid);
        \core\di::get(mutask_requests::class)->finalise_transaction();
        $now = self::now();

        $datajson = null;
        if (static::is_idempotent()) {
            if ($data !== null || $timeeffective !== null || $timetoignore !== null) {
                throw new \core\exception\coding_exception(
                    'Idempotent mutask does not support data, timeeffective or timetoignore'
                );
            }
            $timeeffective = $now;
        } else {
            if ($data !== null) {
                $datajson = mulib::json_encode($data);
                if (strlen($datajson) > self::MAX_DATA_LENGTH) {
                    throw new \core\exception\coding_exception('Mutask job data is too long, pass ids instead of data');
                }
            }
            $timeeffective = $timeeffective ?? $now;
            if ($timetoignore !== null && $timetoignore <= $timeeffective) {
                throw new \core\exception\coding_exception('Mutask timetoignore must be after timeeffective');
            }
        }

        $mutask = self::get_mutask_record($itemid, true);

        $usercreated = (isloggedin() && !isguestuser()) ? (int)$USER->id : null;

        $record = (object)[
            'mutaskid' => $mutask->id,
            'subitemid' => $subitemid,
            'datajson' => $datajson,
            'timecreated' => $now,
            'usercreated' => $usercreated,
            'timeeffective' => $timeeffective,
            'timetoignore' => $timetoignore,
        ];
        return (int)$DB->insert_record('tool_mulib_mutask_queue', $record);
    }

    /**
     * Add entry to queue and process it as soon as possible via adhoc task.
     *
     * Use queue() instead in cron and bulk operations. Idempotent tasks should use
     * \tool_mulib\mutask_requests instead, requests are added via queue_idempotent().
     *
     * @param int $itemid
     * @param int|null $subitemid optional item limiting the run, null means full run
     * @param array|null $data job data, must be null for idempotent tasks
     * @return int|null queue entry id, null if idempotent request did not add an entry that needs processing now
     */
    final public static function process_asap(int $itemid = 0, ?int $subitemid = null, ?array $data = null): ?int {
        if (static::is_idempotent()) {
            if ($data !== null) {
                throw new \core\exception\coding_exception('Idempotent mutask does not support data');
            }
            $queueid = static::queue_idempotent($itemid, $subitemid);
        } else {
            $queueid = static::queue($itemid, $subitemid, $data);
        }

        if ($queueid !== null) {
            \tool_mulib\task\mutask_process_asap::queue_item(static::class, $itemid);
        }

        return $queueid;
    }

    /**
     * Request processing of idempotent task, use \tool_mulib\mutask_requests instead.
     *
     * Outside of transactions nothing is added if an unclaimed queued entry covers the request,
     * any run that claims it later sees the already committed changes.
     *
     * Inside transactions the entry is tagged with the transaction UUID of mutask_requests,
     * dequeuers ignore it until the UUID is cleared after commit (see mutask_requests::finalise_transaction()
     * and the sweeper). Entries of the same transaction are reused, the update locks the entry until
     * the end of the transaction, so that nobody may finalise it before our changes are committed.
     *
     * @param int $itemid
     * @param int|null $subitemid null means full run
     * @return int|null id of new entry that needs processing as soon as possible,
     *      null if the request is covered by queued entry or it was made inside transaction
     */
    final public static function queue_idempotent(int $itemid = 0, ?int $subitemid = null): ?int {
        global $DB, $USER;

        static::validate_class();
        if (!static::is_idempotent()) {
            throw new \core\exception\coding_exception('Only idempotent mutasks can be requested');
        }
        self::validate_item($itemid, $subitemid);
        $transactionuuid = \core\di::get(mutask_requests::class)->get_transaction_uuid();
        $now = self::now();

        $mutask = self::get_mutask_record($itemid, true);

        $sql = new sql(
            "SELECT q.id
               FROM {tool_mulib_mutask_queue} q
              WHERE q.mutaskid = :mutaskid AND q.claim IS NULL AND q.timedequeued IS NULL
                    /* transaction */ /* subitem */
           ORDER BY q.id ASC",
            ['mutaskid' => $mutask->id]
        );
        if ($transactionuuid === null) {
            $sql = $sql->replace_comment('transaction', 'AND q.transactionuuid IS NULL');
        } else {
            $sql = $sql->replace_comment('transaction', 'AND q.transactionuuid = :uuid', ['uuid' => $transactionuuid]);
        }
        if ($subitemid === null) {
            $sql = $sql->replace_comment('subitem', 'AND q.subitemid IS NULL');
        } else {
            $sql = $sql->replace_comment(
                'subitem',
                'AND (q.subitemid IS NULL OR q.subitemid = :subitemid)',
                ['subitemid' => $subitemid]
            );
        }
        $records = $DB->get_records_sql($sql->sql, $sql->params, 0, 1);
        $existing = $records ? reset($records) : null;

        if ($existing && $transactionuuid === null) {
            return null;
        }

        if ($existing) {
            // Lock the entry until commit, the sweeper may have finalised it in the meantime.
            $DB->execute(
                "UPDATE {tool_mulib_mutask_queue}
                    SET timeeffective = :now
                  WHERE id = :id AND transactionuuid = :uuid AND claim IS NULL AND timedequeued IS NULL",
                ['now' => $now, 'id' => $existing->id, 'uuid' => $transactionuuid]
            );
            $current = $DB->get_record(
                'tool_mulib_mutask_queue',
                ['id' => $existing->id],
                'id, claim, timedequeued, transactionuuid'
            );
            if (
                $current && $current->transactionuuid === $transactionuuid
                && $current->claim === null && $current->timedequeued === null
            ) {
                return null;
            }
        }

        $usercreated = (isloggedin() && !isguestuser()) ? (int)$USER->id : null;
        $record = (object)[
            'mutaskid' => $mutask->id,
            'subitemid' => $subitemid,
            'datajson' => null,
            'timecreated' => $now,
            'usercreated' => $usercreated,
            'timeeffective' => $now,
            'timetoignore' => null,
            'transactionuuid' => $transactionuuid,
        ];
        $queueid = (int)$DB->insert_record('tool_mulib_mutask_queue', $record);

        return ($transactionuuid === null) ? $queueid : null;
    }

    /**
     * Process due entries of this task class.
     *
     * This is supposed to be called only from Moodle cron tasks (scheduled or adhoc) of the plugin,
     * usually after queueing its periodic work. It must not be called inside transactions.
     *
     * No new entry is started after the maximum dequeue time from site settings.
     *
     * @param int|null $itemid limit processing to one item, null means all items
     * @param \progress_trace|null $trace
     * @return \stdClass counts of executed and failed entries and failures list
     */
    final public static function dequeue(?int $itemid = null, ?\progress_trace $trace = null): \stdClass {
        static::validate_class();
        return dequeuer::dequeue(
            static::class,
            $itemid,
            dequeuer::get_cron_max_time(),
            null,
            $trace ?? new \null_progress_trace()
        );
    }

    /**
     * Cancel queued entry that was not started yet.
     *
     * @param int $queueid
     * @return bool true if cancelled, false if already started or dequeued
     */
    final public static function cancel(int $queueid): bool {
        global $DB;

        static::validate_class();

        $sql = "SELECT q.*
                  FROM {tool_mulib_mutask_queue} q
                  JOIN {tool_mulib_mutask} m ON m.id = q.mutaskid
                 WHERE q.id = :id AND m.classname = :classname";
        $entry = $DB->get_record_sql($sql, ['id' => $queueid, 'classname' => static::class]);
        if (!$entry) {
            throw new \core\exception\invalid_parameter_exception('Queue entry does not belong to this mutask class');
        }
        if ($entry->claim !== null || $entry->timedequeued !== null) {
            return false;
        }

        $now = self::now();
        $DB->execute(
            "UPDATE {tool_mulib_mutask_queue}
                SET timedequeued = :now
              WHERE id = :id AND claim IS NULL AND timedequeued IS NULL",
            ['now' => $now, 'id' => $queueid]
        );
        $entry = $DB->get_record('tool_mulib_mutask_queue', ['id' => $queueid], 'id, claim, timedequeued');
        return $entry->claim === null && (int)$entry->timedequeued === $now;
    }

    /**
     * Returns start time of the last successful run that covered the item or subitem.
     *
     * Changes made before this time are guaranteed to be processed.
     *
     * @param int $itemid
     * @param int|null $subitemid null means full runs only
     * @return int|null
     */
    final public static function get_last_clean_run(int $itemid = 0, ?int $subitemid = null): ?int {
        global $DB;

        static::validate_class();

        $sql = new sql(
            "SELECT MAX(q.timestarted)
               FROM {tool_mulib_mutask_queue} q
               JOIN {tool_mulib_mutask} m ON m.id = q.mutaskid
              WHERE m.classname = :classname AND m.itemid = :itemid
                    /* subitem */
                    AND q.claim IS NOT NULL AND q.timedequeued IS NOT NULL AND q.errorjson IS NULL",
            ['classname' => static::class, 'itemid' => $itemid]
        );
        if ($subitemid === null) {
            $sql = $sql->replace_comment('subitem', 'AND q.subitemid IS NULL');
        } else {
            $sql = $sql->replace_comment(
                'subitem',
                'AND (q.subitemid IS NULL OR q.subitemid = :subitemid)',
                ['subitemid' => $subitemid]
            );
        }
        $time = $DB->get_field_sql($sql->sql, $sql->params);
        return $time ? (int)$time : null;
    }

    /**
     * Is there any queued or running entry for the item?
     *
     * Entries queued for the future are included.
     *
     * @param int $itemid
     * @return bool
     */
    final public static function is_pending(int $itemid = 0): bool {
        global $DB;

        static::validate_class();

        $sql = "SELECT 'x'
                  FROM {tool_mulib_mutask_queue} q
                  JOIN {tool_mulib_mutask} m ON m.id = q.mutaskid
                 WHERE m.classname = :classname AND m.itemid = :itemid AND q.timedequeued IS NULL";
        return $DB->record_exists_sql($sql, ['classname' => static::class, 'itemid' => $itemid]);
    }

    /**
     * Extend the claim of the current run and the PHP time limit.
     *
     * Call this as often as needed in long running tasks, for example after every processed record.
     * The claim is updated in the database only after a third of the requested time passed,
     * otherwise this is just a clock read and comparison.
     *
     * @param int|null $seconds null means initial time limit
     */
    final protected function extend_time_limit(?int $seconds = null): void {
        global $DB;

        if ($this->claim === null) {
            throw new \core\exception\coding_exception('Mutask time limit can be extended only during execution');
        }
        $seconds = $seconds ?? static::get_initial_time_limit();
        if ($seconds <= 0) {
            throw new \core\exception\coding_exception('Mutask time limit must be positive');
        }
        $now = self::now();
        if ($this->timeclaimexpires - $now > $seconds * 2 / 3) {
            // Nobody can take over the claim before it expires.
            return;
        }
        $expires = $now + $seconds;
        $DB->execute(
            "UPDATE {tool_mulib_mutask}
                SET timeclaimexpires = :expires
              WHERE id = :id AND claim = :claim",
            ['expires' => $expires, 'id' => $this->mutaskid, 'claim' => $this->claim]
        );
        $record = $DB->get_record('tool_mulib_mutask', ['id' => $this->mutaskid], 'id, claim, timeclaimexpires');
        if (!$record || $record->claim !== $this->claim || (int)$record->timeclaimexpires !== $expires) {
            throw new claim_lost_exception($this->claim);
        }
        $this->timeclaimexpires = $expires;
        set_time_limit($seconds);
    }

    /**
     * Returns the claim of the current run.
     *
     * Tasks may store it in their own records to link them with the queue entry.
     *
     * @return string
     */
    final protected function get_claim(): string {
        if ($this->claim === null) {
            throw new \core\exception\coding_exception('Mutask claim is available only during execution');
        }
        return $this->claim;
    }

    /**
     * Execute claimed queue entry, to be called from dequeuer only.
     *
     * The claim is verified in the database, so this cannot be used to bypass dequeuing.
     *
     * @param \stdClass $entry queue entry
     * @param string $claim claim of the current run
     * @param \progress_trace $trace
     * @return array|null debug information
     */
    final public function execute_claimed_entry(\stdClass $entry, string $claim, \progress_trace $trace): ?array {
        global $DB;

        static::validate_class();

        $sql = "SELECT q.id, q.mutaskid, q.subitemid, q.datajson, m.itemid, m.timeclaimexpires
                  FROM {tool_mulib_mutask_queue} q
                  JOIN {tool_mulib_mutask} m ON m.id = q.mutaskid AND m.claim = q.claim
                 WHERE q.id = :id AND q.claim = :claim AND q.timedequeued IS NULL AND m.classname = :classname";
        $current = $DB->get_record_sql($sql, ['id' => $entry->id, 'claim' => $claim, 'classname' => static::class]);
        if (!$current) {
            throw new claim_lost_exception($claim);
        }

        $this->mutaskid = (int)$current->mutaskid;
        $this->claim = $claim;
        $this->timeclaimexpires = (int)$current->timeclaimexpires;
        try {
            $data = ($current->datajson === null) ? null : json_decode($current->datajson, true, 512, JSON_THROW_ON_ERROR);
            $subitemid = ($current->subitemid === null) ? null : (int)$current->subitemid;
            return $this->execute((int)$current->itemid, $subitemid, $data, $trace);
        } finally {
            $this->mutaskid = null;
            $this->claim = null;
            $this->timeclaimexpires = null;
        }
    }

    /**
     * Returns the record of this task class and item.
     *
     * @param int $itemid
     * @param bool $create
     * @return \stdClass|null
     */
    final protected static function get_mutask_record(int $itemid, bool $create): ?\stdClass {
        global $DB;

        $record = $DB->get_record('tool_mulib_mutask', ['classname' => static::class, 'itemid' => $itemid]);
        if (!$record && $create) {
            mudb::insert_record_if_missing('tool_mulib_mutask', [
                'component' => static::get_component(),
                'classname' => static::class,
                'itemid' => $itemid,
                'idempotent' => (int)static::is_idempotent(),
            ], ['classname', 'itemid']);
            $record = $DB->get_record('tool_mulib_mutask', ['classname' => static::class, 'itemid' => $itemid], '*', MUST_EXIST);
        }
        if ($record && (int)$record->idempotent !== (int)static::is_idempotent()) {
            // Class definition changed, keep the informational flag in sync.
            $DB->set_field('tool_mulib_mutask', 'idempotent', (int)static::is_idempotent(), ['id' => $record->id]);
            $record->idempotent = (int)static::is_idempotent();
        }
        return $record ?: null;
    }

    /**
     * Returns component of this task class.
     *
     * @return string
     */
    final public static function get_component(): string {
        return explode('\\', static::class)[0];
    }

    /**
     * Validate item and subitem ids.
     *
     * @param int $itemid
     * @param int|null $subitemid
     */
    private static function validate_item(int $itemid, ?int $subitemid): void {
        if ($itemid < 0) {
            throw new \core\exception\invalid_parameter_exception('itemid must not be negative');
        }
        if ($subitemid !== null && $subitemid <= 0) {
            throw new \core\exception\invalid_parameter_exception('subitemid must be null or positive');
        }
    }

    /**
     * Make sure the class can be used as mutask.
     */
    final public static function validate_class(): void {
        if (static::class === self::class) {
            throw new \core\exception\coding_exception('Mutask base class cannot be used directly');
        }
        $reflection = new \ReflectionClass(static::class);
        if ($reflection->isAbstract()) {
            throw new \core\exception\coding_exception('Abstract mutask class cannot be used');
        }
        if (!self::is_valid_classname(static::class)) {
            throw new \core\exception\coding_exception('Mutask class must be in <component>\\mutask\\ namespace');
        }
    }

    /**
     * Is the class name a valid mutask class name?
     *
     * @param string $classname
     * @return bool
     */
    final public static function is_valid_classname(string $classname): bool {
        $classname = ltrim($classname, '\\');
        if (!class_exists($classname) || !is_subclass_of($classname, self::class)) {
            return false;
        }
        $parts = explode('\\', $classname);
        if (count($parts) < 3) {
            return false;
        }
        $component = $parts[0];
        [$type, $name] = \core_component::normalize_component($component);
        if (!\core_component::get_component_directory("{$type}_{$name}")) {
            return false;
        }
        if ($parts[1] === 'mutask') {
            return true;
        }
        if ($parts[1] === 'tests' && $parts[2] === 'mutask' && count($parts) > 3) {
            return true;
        }
        return false;
    }

    /**
     * Current time.
     *
     * @return int
     */
    final protected static function now(): int {
        return \core\di::get(\core\clock::class)->time();
    }
}
