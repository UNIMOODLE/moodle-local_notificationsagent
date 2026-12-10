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
 * @package    notificationscondition_activitynewcontent
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_notificationsagent\evaluationcontext;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\rule;
use notificationscondition_activitynewcontent\activitynewcontent;

/**
 * Activitynewcontent observer
 */
class notificationscondition_activitynewcontent_observer {
    /**
     * Module created listener
     *
     * @param \core\event\course_module_created $event
     *
     * @return void
     */
    public static function course_module_created(\core\event\course_module_created $event) {
        // Bypass the event handler if the plugin is disabled.
        if (!local_notificationsagent\plugininfo\notificationscondition::is_plugin_enabled(activitynewcontent::NAME)) {
            return;
        }
        $other = $event->other;
        $namemodule = $other["modulename"];
        if (in_array($namemodule, activitynewcontent::UNUSED_TYPES)) {
            return;
        }
        $courseid = $event->courseid;

        $pluginname = activitynewcontent::NAME;

        $conditions = notificationsagent::get_conditions_by_course($pluginname, $courseid);

        foreach ($conditions as $condition) {
            $decode = $condition->parameters;
            $param = json_decode($decode, true);
            $modname = $param[activitynewcontent::MODNAME];

            if ($namemodule == $modname) {
                $subplugin = new activitynewcontent($condition->ruleid, $condition->id);
                $context = new evaluationcontext();
                $context->set_params($subplugin->get_parameters());
                $context->set_complementary($subplugin->get_iscomplementary());
                $context->set_timeaccess($event->timecreated);
                $context->set_observer(true);
                $context->set_courseid($courseid);

                notificationsagent::generate_cache_triggers($subplugin, $context);
            }
        }
    }

    /**
     * Schedule a trigger when a student is enrolled after the generic new-content wave.
     *
     * @param \core\event\role_assigned $event Role assignment in a course
     * @return void
     */
    public static function role_assigned(\core\event\role_assigned $event): void {
        $pluginname = activitynewcontent::NAME;
        if (!local_notificationsagent\plugininfo\notificationscondition::is_plugin_enabled($pluginname)) {
            return;
        }
        if ($event->contextlevel != CONTEXT_COURSE || !notificationsagent::is_student_role((int) $event->objectid)) {
            return;
        }
        $userid = (int) $event->relateduserid;
        $courseid = (int) $event->courseid;
        if ($userid <= 0 || $courseid <= SITEID) {
            return;
        }

        $conditions = notificationsagent::get_conditions_by_course($pluginname, $courseid);
        foreach ($conditions as $condition) {
            $subplugin = new activitynewcontent($condition->ruleid, $condition->id);
            if ($subplugin->get_iscomplementary()) {
                continue;
            }
            $context = new evaluationcontext();
            $context->set_params($subplugin->get_parameters());
            $context->set_complementary($subplugin->get_iscomplementary());
            $context->set_timeaccess(notificationsagent::now());
            $context->set_observer(true);
            $context->set_courseid($courseid);
            $context->set_userid($userid);

            $coursecontext = \context_course::instance($courseid);
            $createdby = (int) $subplugin->rule->createdby;
            if (
                $userid !== $createdby
                && !has_capability('local/notificationsagent:managecourserule', $coursecontext, $createdby)
            ) {
                continue;
            }

            $isgeneric = $subplugin->is_generic() && rule::is_rule_generic($subplugin->rule->id);
            if ($isgeneric) {
                self::schedule_late_user($subplugin, $context);
                continue;
            }

            notificationsagent::generate_cache_triggers($subplugin, $context);
        }
    }

    /**
     * @param activitynewcontent $subplugin Condition instance
     * @param evaluationcontext $context Context with the enrolled user
     * @return void
     */
    private static function schedule_late_user(activitynewcontent $subplugin, evaluationcontext $context): void {
        global $DB;

        $userid = $context->get_userid();
        $courseid = $context->get_courseid();
        $rule = $subplugin->rule;
        $pluginname = activitynewcontent::NAME;

        $fired = $DB->record_exists('notificationsagent_launched', [
            'ruleid' => $rule->id,
            'courseid' => $courseid,
            'userid' => notificationsagent::GENERIC_USERID,
        ]);
        if (!$fired) {
            return;
        }

        $limit = rule::get_limit_reached_by_users($courseid, $rule->id, $rule->timesfired, [$userid]);
        if (!empty($limit[$userid]) || notificationsagent::is_ruleoff($rule->id, $userid, $courseid)) {
            return;
        }

        if (!self::copy_generic_cache($subplugin, $courseid, $userid, $pluginname)) {
            return;
        }

        $params = [$userid, $courseid, $subplugin->get_id()];
        $delete = ["(userid = ? AND courseid = ? AND conditionid = ?)"];
        $row = [
            'userid' => $userid,
            'courseid' => $courseid,
            'startdate' => notificationsagent::now(),
            'conditionid' => $subplugin->get_id(),
            'ruleid' => $rule->id,
        ];
        notificationsagent::set_time_trigger($delete, [$row], $params);
    }

    /**
     * Copy the generic cache row for this condition to the enrolled user.
   *
   * @param activitynewcontent $subplugin Condition instance
   * @param int $courseid Course id
   * @param int $userid User id
   * @param string $pluginname Subplugin name
   * @return bool
   */
    private static function copy_generic_cache(
        activitynewcontent $subplugin,
        int $courseid,
        int $userid,
        string $pluginname
    ): bool {
        global $DB;

        $conditionid = $subplugin->get_id();
        $generic = $DB->get_record('notificationsagent_cache', [
            'conditionid' => $conditionid,
            'courseid' => $courseid,
            'userid' => notificationsagent::GENERIC_USERID,
            'pluginname' => $pluginname,
        ]);
        if (!$generic) {
            return false;
        }
        if ($DB->record_exists('notificationsagent_cache', [
            'conditionid' => $conditionid,
            'courseid' => $courseid,
            'userid' => $userid,
            'pluginname' => $pluginname,
        ])) {
            return true;
        }

        $row = (array) $generic;
        unset($row['id']);
        $row['userid'] = $userid;
        $DB->insert_record('notificationsagent_cache', (object) $row);

        return true;
    }
}
