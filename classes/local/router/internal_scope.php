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

namespace tool_mulib\local\router;

use core\router\scope\description_attribute;
use core\router\scope\identifier_attribute;
use core\router\scope\summary_attribute;

/**
 * Scope of internal routes that serve the browser UI of MuTMS plugins.
 *
 * Use #[scopeset(new internal_scope())] instead of #[unscoped_resource] on routes that need
 * the session of a logged-in user. Requests authenticated with the browser session do not check scopes,
 * requests authenticated with access tokens (personal access tokens, OAuth2) are rejected: the class is
 * not in a route\scope namespace, so core never offers the scope and no token can be granted it.
 *
 * @package    tool_mulib
 * @copyright  2026 Petr Skoda
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[identifier_attribute('internal')]
#[summary_attribute('internalscope_summary', 'tool_mulib')]
#[description_attribute('internalscope_description', 'tool_mulib')]
final class internal_scope extends \core\router\scope\abstract_scope {
}
