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
// Funded by the European Union - Next GenerationEU\".
//
// Produced by the UNIMOODLE University Group: Universities of
// Valladolid, Complutense de Madrid, UPV/EHU, León, Salamanca,
// Illes Balears, Valencia, Rey Juan Carlos, La Laguna, Zaragoza, Málaga,
// Córdoba, Extremadura, Vigo, Las Palmas de Gran Canaria y Burgos.

/**
 * Version details
 *
 * @package    notificationscondition_coursestart
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace notificationscondition_coursestart;

use local_notificationsagent\helper\test\phpunitutil;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\rule;
use local_notificationsagent\task\notificationsagent_trigger_cron;
use notificationscondition_coursestart\task\coursestart_crontask;

/**
 * Course start observer test.
 *
 * @group notificationsagent
 */
final class coursestart_observer_test extends \advanced_testcase {
    /**
     * @var rule
     */
    private static $rule;
    /**
     * @var \stdClass
     */
    private static $user;
    /**
     * @var \stdClass
     */
    private static $course;

    /**
     * Date start for the course
     */
    public const COURSE_DATESTART = 1704099600; // 01/01/2024 10:00:00.
    /**
     * Date end for the course
     */
    public const COURSE_DATEEND = 1706605200; // 30/01/2024 10:00:00,
    /**
     * Activity date start
     */
    public const CM_DATESTART = 1704099600; // 01/01/2024 10:00:00,
    /**
     * Activity date end
     */
    public const CM_DATEEND = 1705741200; // 20/01/2024 10:00:00,
    /**
     * User first access to a course
     */
    public const USER_FIRSTACCESS = 1704099600;
    /**
     * User last access to a course
     */
    public const USER_LASTACCESS = 1704099600;

    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        notificationsagent::reset_student_role_ids_cache();
        $rule = new rule();
        self::$rule = $rule;
        self::$user = self::getDataGenerator()->create_user();
        self::$course = self::getDataGenerator()->create_course(
            ([
                        'startdate' => self::COURSE_DATESTART,
                        'enddate' => self::COURSE_DATEEND,
                ])
        );
    }

    /**
     * @param $time
     *
     * @return void
     * @throws \coding_exception
     * @throws \dml_exception
     * @covers       \notificationscondition_coursestart_observer::course_updated
     *
     * @dataProvider dataprovider
     */

    public function test_course_updated($time, $user): void {
        global $DB, $USER;

        $newstartdate = self::COURSE_DATESTART + 84600;
        $frozen = $newstartdate + $time;
        $this->mock_clock_with_frozen($frozen);
        $dataform = new \StdClass();
        $dataform->title = "Rule Test";
        $dataform->type = 1;
        $dataform->courseid = self::$course->id;
        $dataform->timesfired = 2;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0];
        $USER->id = empty($user) ? self::$user->id : $user;
        $ruleid = self::$rule->create($dataform);
        self::$rule->set_id($ruleid);

        $pluginname = coursestart::NAME;
        $objdb = new \stdClass();
        $objdb->ruleid = self::$rule->get_id();
        $objdb->courseid = self::$course->id;
        $objdb->type = 'condition';
        $objdb->pluginname = $pluginname;
        $objdb->parameters = '{"time":"' . $time . '"}';
        $objdb->cmid = 3;
        // Insert.
        $conditionid = $DB->insert_record('notificationsagent_condition', $objdb);
        $this->assertIsInt($conditionid);
        self::$rule::create_instance($ruleid);
        self::setUser(self::$user->id);
        self::$course->startdate = $newstartdate;
        $DB->update_record('course', self::$course);

        $event = \core\event\course_updated::create([
                'objectid' => self::$course->id,
                'context' => \context_course::instance(self::$course->id),
                'courseid' => self::$course->id,
                'userid' => self::$user->id,
                'other' => ['updatedfields' => ['startdate' => self::$course->startdate]],
        ]);
        phpunitutil::set_event_timecreated($event, $frozen);
        $event->trigger();

        $cache = $DB->get_record('notificationsagent_cache', ['conditionid' => $conditionid]);
        $trigger = $DB->get_record('notificationsagent_triggers', ['conditionid' => $conditionid]);

        $this->assertEquals($pluginname, $cache->pluginname);
        $this->assertEquals(self::$course->id, $cache->courseid);
        $this->assertEquals((empty($user) ? self::$user->id : notificationsagent::GENERIC_USERID), $cache->userid);

        $this->assertEquals(self::$course->id, $trigger->courseid);
        $this->assertEquals(self::$rule->get_id(), $trigger->ruleid);
        $this->assertEquals((empty($user) ? self::$user->id : notificationsagent::GENERIC_USERID), $trigger->userid);
    }

    /**
     * A student enrolled after course start plus the offset still receives the rule.
     *
     * The student already enrolled at the offset receives it once. The later student
     * receives it on the next trigger cron, which is the cron the site runs every hour.
     *
     * @covers \notificationscondition_coursestart_observer::role_assigned
     * @covers \notificationscondition_coursestart\task\coursestart_crontask::execute
     * @covers \local_notificationsagent\task\notificationsagent_trigger_cron::execute
     */
    public function test_enrolment_after_offset_fires_rule(): void {
        global $DB, $USER;

        $offset = DAYSECS;
        $coursestart = self::COURSE_DATESTART;
        $offsettime = $coursestart + $offset;
        $afteroffset = $offsettime + DAYSECS;

        $this->mock_clock_with_frozen($coursestart);
        $this->getDataGenerator()->enrol_user(self::$user->id, self::$course->id);

        $this->setAdminUser();
        $dataform = new \stdClass();
        $dataform->title = 'Course start late enrolment';
        $dataform->type = rule::RULE_TYPE;
        $dataform->courseid = self::$course->id;
        $dataform->timesfired = 2;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0];
        $USER->id = get_admin()->id;
        $ruleid = self::$rule->create($dataform);
        self::$rule->set_id($ruleid);

        $DB->insert_record('notificationsagent_condition', (object) [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'type' => 'condition',
            'pluginname' => coursestart::NAME,
            'parameters' => '{"time":"' . $offset . '"}',
            'cmid' => 0,
        ]);
        $DB->insert_record('notificationsagent_action', (object) [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'type' => 'action',
            'pluginname' => 'messageagent',
            'parameters' => '{"title":"Title","message":{"text":"Message to {User_FirstName}"}}',
        ]);
        self::$rule::create_instance($ruleid);
        // The enrolment above ran before this rule existed and cached an empty condition list.
        notificationsagent::invalidate_conditions_cache();

        $conditiontask = \core\task\manager::get_scheduled_task(coursestart_crontask::class);
        $conditiontask->set_timestarted($coursestart);
        $conditiontask->execute();

        $this->mock_clock_with_frozen($offsettime);
        set_config('cronlastrun', $coursestart, 'local_notificationsagent');
        $triggertask = \core\task\manager::get_scheduled_task(notificationsagent_trigger_cron::class);
        $triggertask->set_timestarted($offsettime);
        $triggertask->execute();

        $earlyreports = $DB->get_records('notificationsagent_report', [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'userid' => self::$user->id,
        ]);
        $this->assertCount(1, $earlyreports, 'student enrolled before the offset receives the rule once');

        $this->mock_clock_with_frozen($afteroffset);
        $lateuser = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($lateuser->id, self::$course->id);

        $triggertask = \core\task\manager::get_scheduled_task(notificationsagent_trigger_cron::class);
        $triggertask->set_timestarted($afteroffset);
        $triggertask->execute();

        $latereports = $DB->get_records('notificationsagent_report', [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'userid' => $lateuser->id,
        ]);
        $this->assertCount(1, $latereports, 'student enrolled after the offset receives the rule');

        $earlyreports = $DB->get_records('notificationsagent_report', [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'userid' => self::$user->id,
        ]);
        $this->assertCount(1, $earlyreports, 'student enrolled before the offset is not notified again');
    }

    /**
     * A student enrolled after the offset, before the trigger cron, is notified once.
     *
     * The generic trigger has not fired yet, so the enrolment must not add a second row.
     *
     * @covers \notificationscondition_coursestart_observer::role_assigned
     * @covers \local_notificationsagent\task\notificationsagent_trigger_cron::execute
     */
    public function test_enrolment_before_trigger_cron_fires_once(): void {
        global $DB, $USER;

        $offset = DAYSECS;
        $coursestart = self::COURSE_DATESTART;
        $offsettime = $coursestart + $offset;
        $afteroffset = $offsettime + MINSECS;

        $this->mock_clock_with_frozen($coursestart);
        $this->getDataGenerator()->enrol_user(self::$user->id, self::$course->id);

        $this->setAdminUser();
        $dataform = new \stdClass();
        $dataform->title = 'Course start gap enrolment';
        $dataform->type = rule::RULE_TYPE;
        $dataform->courseid = self::$course->id;
        $dataform->timesfired = 2;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0];
        $USER->id = get_admin()->id;
        $ruleid = self::$rule->create($dataform);
        self::$rule->set_id($ruleid);

        $DB->insert_record('notificationsagent_condition', (object) [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'type' => 'condition',
            'pluginname' => coursestart::NAME,
            'parameters' => '{"time":"' . $offset . '"}',
            'cmid' => 0,
        ]);
        $DB->insert_record('notificationsagent_action', (object) [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'type' => 'action',
            'pluginname' => 'messageagent',
            'parameters' => '{"title":"Title","message":{"text":"Message to {User_FirstName}"}}',
        ]);
        self::$rule::create_instance($ruleid);
        notificationsagent::invalidate_conditions_cache();

        $conditiontask = \core\task\manager::get_scheduled_task(coursestart_crontask::class);
        $conditiontask->set_timestarted($coursestart);
        $conditiontask->execute();

        $this->mock_clock_with_frozen($afteroffset);
        $lateuser = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($lateuser->id, self::$course->id);

        set_config('cronlastrun', $coursestart, 'local_notificationsagent');
        $triggertask = \core\task\manager::get_scheduled_task(notificationsagent_trigger_cron::class);
        $triggertask->set_timestarted($afteroffset);
        $triggertask->execute();

        $latereports = $DB->get_records('notificationsagent_report', [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'userid' => $lateuser->id,
        ]);
        $this->assertCount(1, $latereports, 'student enrolled before the trigger cron receives the rule once');

        $earlyreports = $DB->get_records('notificationsagent_report', [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'userid' => self::$user->id,
        ]);
        $this->assertCount(1, $earlyreports, 'student already enrolled receives the rule once');
    }

    /**
     * A student archetype other than role id 5 still gets a late coursestart trigger.
     *
     * @covers \notificationscondition_coursestart_observer::role_assigned
     */
    public function test_role_assigned_accepts_student_archetype_other_than_default(): void {
        global $DB, $USER;

        $roleid = $this->getDataGenerator()->create_role([
            'shortname' => 'studentcopy',
            'archetype' => 'student',
        ]);
        $this->assertNotEquals(5, $roleid);
        notificationsagent::reset_student_role_ids_cache();

        $this->setAdminUser();
        $dataform = new \stdClass();
        $dataform->title = 'Course start custom student role';
        $dataform->type = rule::RULE_TYPE;
        $dataform->courseid = self::$course->id;
        $dataform->timesfired = 1;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0];
        $USER->id = get_admin()->id;
        $ruleid = self::$rule->create($dataform);
        self::$rule->set_id($ruleid);

        $conditionid = $DB->insert_record('notificationsagent_condition', (object) [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'type' => 'condition',
            'pluginname' => coursestart::NAME,
            'parameters' => '{"time":"86400"}',
            'cmid' => 0,
        ]);
        self::$rule::create_instance($ruleid);
        notificationsagent::invalidate_conditions_cache();

        $now = notificationsagent::now();
        $DB->insert_record('notificationsagent_launched', (object) [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'userid' => notificationsagent::GENERIC_USERID,
            'timesfired' => 1,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);

        $lateuser = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($lateuser->id, self::$course->id, $roleid);

        $trigger = $DB->get_record('notificationsagent_triggers', [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'conditionid' => $conditionid,
            'userid' => $lateuser->id,
        ]);
        $this->assertNotFalse($trigger);
    }

    /**
     * Generate a data provider for testing the `dataprovider` method.
     *
     * @return array The data provider array.
     */
    public static function dataprovider(): array {
        return [
                [86400, 0],
                [86400 * 3, 0],
                [86400, 2],
                [86400 * 3, 2],
        ];
    }
}
