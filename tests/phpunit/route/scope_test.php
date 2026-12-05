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
// phpcs:disable moodle.PHPUnit.TestCaseProvider.dataProviderSyntaxMethodNotFound

namespace tool_mulib\phpunit\route;

use core\router\route;
use core\router\scope\unscoped_resource;
use core\router\util;
use tool_mulib\local\mulib;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Scope declarations of REST routes in all MuTMS plugins.
 *
 * A route with #[unscoped_resource] accepts access tokens with any scope, so routes that use
 * the session of the user must declare #[scopeset(new internal_scope())] instead, see docs/rest.md.
 *
 * @package     tool_mulib
 * @copyright   2026 Petr Skoda
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[Group('MuTMS')]
#[CoversNothing]
final class scope_test extends \advanced_testcase {
    /**
     * Unscoped routes must not use the session.
     *
     * @param string $classname
     * @param string $methodname
     */
    #[DataProvider('route_provider')]
    public function test_unscoped_routes_are_without_session(string $classname, string $methodname): void {
        $method = new \ReflectionMethod($classname, $methodname);
        if (!$method->getAttributes(unscoped_resource::class)) {
            $this->assertNotEmpty(util::get_all_required_scopes_for_method([$classname, $methodname]));
            return;
        }
        $route = util::get_route_instance_for_method([$classname, $methodname]);
        $this->assertFalse($route->cookies, "Use #[scopeset(new internal_scope())] in {$classname}::{$methodname}()");
    }

    public function test_routes_are_discovered(): void {
        $this->assertNotEmpty(iterator_to_array(static::route_provider()));
    }

    /**
     * All routes in route\api namespaces of MuTMS plugins.
     *
     * @return \Generator
     */
    public static function route_provider(): \Generator {
        $classes = \core_component::get_component_classes_in_namespace(namespace: 'route\api');
        foreach (array_keys($classes) as $classname) {
            $component = explode('\\', $classname)[0];
            if (!mulib::is_mutms_plugin($component)) {
                continue;
            }
            foreach ((new \ReflectionClass($classname))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getAttributes(route::class, \ReflectionAttribute::IS_INSTANCEOF)) {
                    yield "{$classname}::{$method->getName()}" => [$classname, $method->getName()];
                }
            }
        }
    }
}
