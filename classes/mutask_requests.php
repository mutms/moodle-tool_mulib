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

use tool_mulib\local\mulib;
use tool_mulib\local\mutask\dequeuer;

/**
 * Requests for processing of idempotent mutasks, use via \core\di::get(mutask_requests::class).
 *
 * This is the recommended way to request processing of idempotent tasks.
 * Requests are processed as soon as possible via adhoc tasks. Nothing is added
 * if an unclaimed queued entry already covers the request.
 *
 * Inside transactions requests are written immediately, so that they are committed or rolled back
 * together with the data changes. The entries are tagged with a UUIDv7 of the transaction and
 * dequeuers ignore them, repeated requests reuse them. Core has no commit hooks, so the transaction
 * is finalised (UUID cleared and adhoc tasks queued) by the next request, queue() or shutdown
 * outside of transaction; the sweeper finalises any committed entries left behind.
 *
 * Web requests buffer by default, CLI and cron code may start buffering for bulk operations,
 * flush() writes the buffer and stops buffering. Buffered requests are kept in memory, duplicates
 * are merged, full requests replace subitem requests of the same item and items with more
 * subitems than the task subitem limit are requested as full runs. Remaining buffers
 * are flushed during shutdown, unless a transaction was left open.
 *
 * @package    tool_mulib
 * @copyright  2026 Petr Skoda
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mutask_requests {
    /** @var bool buffering enabled */
    private bool $buffering = false;

    /** @var array requested subitems indexed by classname and itemid, true means full run */
    private array $buffer = [];

    /** @var bool shutdown flushing registered */
    private bool $shutdownregistered = false;

    /** @var string|null UUIDv7 of the current or last transaction with requests, null if finalised */
    private ?string $transactionuuid = null;

    /**
     * Constructor, buffering is enabled by default in web requests.
     */
    public function __construct() {
        if (!CLI_SCRIPT) {
            $this->start_buffering();
        }
    }

    /**
     * Request processing of idempotent task as soon as possible.
     *
     * @param string $classname idempotent mutask class
     * @param int $itemid
     * @param int|null $subitemid null means full run
     */
    public function process(string $classname, int $itemid = 0, ?int $subitemid = null): void {
        global $DB;

        $this->finalise_transaction();

        /** @var class-string<mutask> $classname */
        $classname = ltrim($classname, '\\');
        if (!mutask::is_valid_classname($classname)) {
            throw new \core\exception\invalid_parameter_exception('Invalid mutask class name');
        }
        if (!$classname::is_idempotent()) {
            throw new \core\exception\coding_exception('Only idempotent mutasks can be requested');
        }
        if ($itemid < 0) {
            throw new \core\exception\invalid_parameter_exception('itemid must not be negative');
        }
        if ($subitemid !== null && $subitemid <= 0) {
            throw new \core\exception\invalid_parameter_exception('subitemid must be null or positive');
        }

        if (!$this->buffering || $DB->is_transaction_started()) {
            $classname::process_asap($itemid, $subitemid);
            return;
        }

        // Merge immediately to conserve memory.
        $subitems = $this->buffer[$classname][$itemid] ?? [];
        if ($subitems === true) {
            // Full run already requested, it covers all subitems.
            return;
        }
        if ($subitemid === null) {
            $this->buffer[$classname][$itemid] = true;
            return;
        }
        $subitems[$subitemid] = $subitemid;
        $limit = $classname::get_subitem_limit();
        if ($limit !== null && count($subitems) > $limit) {
            // Too many subitems, one full run is better.
            $this->buffer[$classname][$itemid] = true;
            return;
        }
        $this->buffer[$classname][$itemid] = $subitems;
    }

    /**
     * Start buffering of requests, intended for bulk operations.
     */
    public function start_buffering(): void {
        $this->buffering = true;
        $this->register_shutdown();
    }

    /**
     * Register shutdown flushing and finalisation.
     */
    private function register_shutdown(): void {
        if (!$this->shutdownregistered) {
            \core_shutdown_manager::register_function([$this, 'flush_on_shutdown']);
            $this->shutdownregistered = true;
        }
    }

    /**
     * Write buffered requests and stop buffering.
     *
     * One adhoc task is created for each requested item that got a new entry.
     */
    public function flush(): void {
        $this->finalise_transaction();

        $buffer = $this->buffer;
        $this->buffer = [];
        $this->buffering = false;

        /** @var class-string<mutask> $classname */
        foreach ($buffer as $classname => $items) {
            foreach ($items as $itemid => $subitems) {
                $added = false;
                if ($subitems === true) {
                    $added = ($classname::queue_idempotent($itemid) !== null);
                } else {
                    foreach ($subitems as $subitemid) {
                        $added = ($classname::queue_idempotent($itemid, $subitemid) !== null) || $added;
                    }
                }
                if ($added) {
                    \tool_mulib\task\mutask_process_asap::queue_item($classname, $itemid);
                }
            }
        }
    }

    /**
     * Returns UUIDv7 for entries queued in current transaction.
     *
     * The transaction is not visible to the code, a transaction committed without
     * calling any mutask method before the start of the next transaction keeps the UUID,
     * the next finalisation or the sweeper covers both of them.
     *
     * @return string|null null if not in transaction
     */
    public function get_transaction_uuid(): ?string {
        global $DB;

        $this->finalise_transaction();
        if (!$DB->is_transaction_started()) {
            return null;
        }
        if ($this->transactionuuid === null) {
            $this->transactionuuid = mulib::uuid7();
            $this->register_shutdown();
        }
        return $this->transactionuuid;
    }

    /**
     * Finalise entries queued in the last transaction if it is not active any more.
     *
     * Entries of committed transaction become visible to dequeuers and adhoc tasks
     * are queued for their items, entries of rolled back transactions do not exist.
     */
    public function finalise_transaction(): void {
        global $DB;

        if ($this->transactionuuid === null || $DB->is_transaction_started()) {
            return;
        }
        $transactionuuid = $this->transactionuuid;
        $this->transactionuuid = null;

        foreach (dequeuer::finalise_transaction($transactionuuid) as $mutask) {
            \tool_mulib\task\mutask_process_asap::queue_item($mutask->classname, (int)$mutask->itemid);
        }
    }

    /**
     * Flush remaining buffer during shutdown, this is the normal end of buffering in web requests.
     *
     * If a transaction was left open the requests are dropped, the writes would be rolled back anyway.
     * Tasks are idempotent, the items get synchronised later by other requests or cron.
     */
    public function flush_on_shutdown(): void {
        global $DB;

        if ($DB->is_transaction_started()) {
            $count = 0;
            foreach ($this->buffer as $items) {
                $count += count($items);
            }
            $this->buffer = [];
            $this->buffering = false;
            // Entries of the open transaction get rolled back, committed ones are finalised by the sweeper.
            $this->transactionuuid = null;
            if ($count) {
                // phpcs:ignore moodle.PHP.ForbiddenFunctions.FoundWithAlternative
                error_log("Database transaction left open during shutdown, {$count} buffered mutask requests were dropped");
            }
            return;
        }
        $this->flush();
    }
}
