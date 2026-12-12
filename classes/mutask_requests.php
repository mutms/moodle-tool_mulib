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

/**
 * Requests for processing of idempotent mutasks, use via \core\di::get(mutask_requests::class).
 *
 * This is the recommended way to request processing of idempotent tasks.
 * Requests are processed as soon as possible via adhoc tasks. Inside transactions
 * they are written immediately, so that they are committed or rolled back together
 * with the data changes.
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
        if (!$this->shutdownregistered) {
            \core_shutdown_manager::register_function([$this, 'flush_on_shutdown']);
            $this->shutdownregistered = true;
        }
    }

    /**
     * Write buffered requests and stop buffering.
     *
     * One adhoc task is created for each requested item.
     */
    public function flush(): void {
        $buffer = $this->buffer;
        $this->buffer = [];
        $this->buffering = false;

        /** @var class-string<mutask> $classname */
        foreach ($buffer as $classname => $items) {
            foreach ($items as $itemid => $subitems) {
                if ($subitems === true) {
                    $classname::queue($itemid);
                } else {
                    foreach ($subitems as $subitemid) {
                        $classname::queue($itemid, $subitemid);
                    }
                }
                \tool_mulib\task\mutask_process_asap::queue_item($classname, $itemid);
            }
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
            if ($count) {
                // phpcs:ignore moodle.PHP.ForbiddenFunctions.FoundWithAlternative
                error_log("Database transaction left open during shutdown, {$count} buffered mutask requests were dropped");
            }
            return;
        }
        $this->flush();
    }
}
