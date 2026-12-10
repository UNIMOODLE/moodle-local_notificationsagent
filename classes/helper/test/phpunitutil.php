<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

// Project implemented by the "Recovery, Transformation and Resilience Plan.
// Funded by the European Union - Next GenerationEU".
//
// Produced by the UNIMOODLE University Group: Universities of
// Valladolid, Complutense de Madrid, UPV/EHU, León, Salamanca,
// Illes Balears, Valencia, Rey Juan Carlos, La Laguna, Zaragoza, Málaga,
// Córdoba, Extremadura, Vigo, Las Palmas de Gran Canaria y Burgos.

/**
 * Version details
 *
 * @package    local_notificationsagent
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\helper\test;

use core\event\base;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 *  Helper class for phpunit
 */
class phpunitutil {
    /**
     * Get a private or protected method for testing/documentation purposes.
     * How to use for MyClass->foo():
     *      $cls = new MyClass();
     *      $foo = PHPUnitUtil::getPrivateMethod($cls, 'foo');
     *      $foo->invoke($cls, $...);
     *
     * @param object $obj The instantiated instance of your class
     * @param string $name The name of your private/protected method
     *
     * @return ReflectionMethod The method you asked for
     */
    public static function get_method($obj, $name) {
        $class = new ReflectionClass($obj);
        $method = $class->getMethod($name);
        $method->setAccessible(true);
        return $method;
    }

    /**
     * Get a private or protected property for testing/documentation purposes.
     * How to use for MyClass->foo():
     *      $cls = new MyClass();
     *      $foo = PHPUnitUtil::getPrivateProperty($cls, 'foo');
     *      $foo->invoke($cls, $...);
     *
     * @param object $obj The instantiated instance of your class
     * @param string $name The name of your private/protected method
     *
     * @return ReflectionProperty The property you asked for
     */
    public static function get_property($obj, $name) {
        $property = new ReflectionProperty($obj, $name);
        $property->setAccessible(true);
        $value = $property->getValue($obj);
        return $value;
    }

    /**
     * Override event timecreated for tests (events use time(), not core\clock).
     *
     * @param base $event The event instance.
     * @param int $time Unix timestamp to set.
     */
    public static function set_event_timecreated(base $event, int $time): void {
        $property = new ReflectionProperty($event, 'data');
        $property->setAccessible(true);
        $data = $property->getValue($event);
        $data['timecreated'] = $time;
        $property->setValue($event, $data);
    }

    /**
     * Values from the current test's data provider, when PHPUnit exposes them in setUp().
     *
     * PHPUnit 10+ may offer TestCase::getProvidedData(); other versions (e.g. Moodle 4.5 / some 5.x
     * stacks) do not — then pass provider arguments into the test method instead.
     *
     * @param object $testcase Test case instance (typically $this from setUp()).
     * @return array<string, mixed>
     */
    public static function get_provided_data(object $testcase): array {
        if (!method_exists($testcase, 'getProvidedData')) {
            return [];
        }

        return $testcase->getProvidedData();
    }
}
