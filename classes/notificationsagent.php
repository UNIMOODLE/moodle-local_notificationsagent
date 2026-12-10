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
 * @package    local_notificationsagent
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent;

use local_notificationsagent\helper\helper;
use stdClass;

/**
 * Notifications agent main class
 */
class notificationsagent {
    /** @var int All users are affected by the action/condition */
    public const GENERIC_USERID = -1;
    /** @var string Condition Availability type */
    private const CONDITION_AVAILABILITY = 'ac';
    /** @var int Default CMID for news type forum */
    public const FORUM_NEWS_CMID = -1;
    /** @var int Default USERID for grading course item */
    public const USERID_COURSEITEM = -1;

    /** @var array Cache of is_course_visible_for_rules() results keyed by course id. */
    private static $coursevisibleforrulescache = [];

    /** @var int[]|null Role ids with the student archetype. Null until the first lookup. */
    private static $studentroleids = null;

    /**
     * Current Unix timestamp via the Moodle Clock API (testable; replaces time() in plugin code).
     *
     * @return int
     */
    public static function now(): int {
        return self::get_clock()->time();
    }

    /**
     * Resolve the Clock service from the DI container.
     *
     * @return \core\clock
     */
    public static function get_clock(): \core\clock {
        return \core\di::get(\core\clock::class);
    }

    /**
     * Whether rules may run for a course (visible course in a visible category chain).
     *
     * @param int $courseid
     * @return bool
     */
    public static function is_course_visible_for_rules($courseid) {
        global $DB;

        if ($courseid <= 0 || $courseid == SITEID) {
            return false;
        }
        if (array_key_exists($courseid, self::$coursevisibleforrulescache)) {
            return self::$coursevisibleforrulescache[$courseid];
        }
        $course = $DB->get_record('course', ['id' => $courseid], 'id, visible, category', IGNORE_MISSING);
        if (!$course || empty($course->visible)) {
            self::$coursevisibleforrulescache[$courseid] = false;
            return false;
        }
        $categoryid = $course->category;
        while ($categoryid) {
            $category = $DB->get_record('course_categories', ['id' => $categoryid], 'id, visible, parent', IGNORE_MISSING);
            if (!$category || empty($category->visible)) {
                self::$coursevisibleforrulescache[$courseid] = false;
                return false;
            }
            $categoryid = $category->parent;
        }
        self::$coursevisibleforrulescache[$courseid] = true;
        return true;
    }

    /**
     * Get the current conditions by plugin and course id
     *
     * @param string $pluginname Plugin name
     * @param int $courseid Course id
     *
     * @return array $data Plugin and course conditions
     */
    public static function get_conditions_by_course($pluginname, $courseid) {
        if (!self::is_course_visible_for_rules($courseid)) {
            return [];
        }

        $conditionssql = 'SELECT nc.id, nr.id AS ruleid, nc.parameters, nc.pluginname, nctx.contextid, nctx.objectid
                            FROM {notificationsagent_condition} nc
                            JOIN {notificationsagent_rule} nr ON nc.ruleid = nr.id
                             AND nr.status = 0 AND nr.template = 1 AND nr.deleted = 0
                            JOIN {notificationsagent_context} nctx ON nctx.ruleid = nr.id
                             AND ((nctx.contextid = :categorycontextid)
                              OR (nctx.contextid = :coursecontextid AND nctx.objectid = :courseid))
                            JOIN {course} c ON nctx.objectid = c.id
                           WHERE nc.pluginname = :pluginname
        ';
        $conditions = self::get_cached_conditions(
            'course_' . $pluginname . '_' . $courseid,
            $conditionssql,
            [
                'pluginname' => $pluginname,
                'categorycontextid' => CONTEXT_COURSECAT,
                'coursecontextid' => CONTEXT_COURSE,
                'courseid' => $courseid,
            ]
        );

        return self::filter_conditions_by_context($conditions, $courseid);
    }

    /**
     * Purge the cached condition queries.
     *
     * Must be called wherever rules, conditions or rule contexts are modified.
     *
     * @return void
     */
    public static function invalidate_conditions_cache() {
        \cache::make('local_notificationsagent', 'conditions')->purge();
    }

    /**
     * Run a condition query through the application cache.
     *
     * Only the raw query result is cached. Course visibility and category membership
     * are resolved by the callers so that course changes take effect without a purge.
     *
     * @param string $cachekey Cache key for this query
     * @param string $sql Query to run on a cache miss
     * @param array $params Query parameters
     *
     * @return array Condition records
     */
    private static function get_cached_conditions($cachekey, $sql, $params) {
        global $DB;

        $cache = \cache::make('local_notificationsagent', 'conditions');

        if (($cached = $cache->get($cachekey)) !== false) {
            return $cached;
        }

        $data = [];
        $conditions = $DB->get_recordset_sql($sql, $params);
        foreach ($conditions as $condition) {
            $data[] = $condition;
        }
        $conditions->close();

        $cache->set($cachekey, $data);

        return $data;
    }

    /**
     * Keep the conditions whose context applies to the given course.
     *
     * @param array $conditions Condition records
     * @param int $courseid Course id
     *
     * @return array $data Conditions indexed by condition id
     */
    private static function filter_conditions_by_context($conditions, $courseid) {
        $coursesbycategory = [];
        $data = [];

        foreach ($conditions as $condition) {
            $conditionid = $condition->id;

            if (isset($data[$conditionid])) {
                continue;
            }

            $contextid = $condition->contextid;
            $objectid = $condition->objectid;
            if ($contextid == CONTEXT_COURSE) {
                $data[$conditionid] = $condition;
                continue;
            }

            // If is category, search the courses inside it.
            if (!isset($coursesbycategory[$objectid])) {
                $coursecat = \core_course_category::get($objectid);
                $coursecategories = $coursecat->get_courses(['recursive' => 1]);
                $coursesbycategory[$objectid] = array_column($coursecategories, 'id');
            }

            if (in_array($courseid, $coursesbycategory[$objectid])) {
                $data[$conditionid] = $condition;
            }
        }

        return $data;
    }

    /**
     * Get the current conditions by plugin, course and cmid
     *
     * @param string $pluginname Plugin name
     * @param int $courseid Course id
     * @param int $cmid Course module id
     *
     * @return array $data Plugin, course and cmid conditions
     */
    public static function get_conditions_by_cm($pluginname, $courseid, $cmid) {
        if (!self::is_course_visible_for_rules($courseid)) {
            return [];
        }

        $conditionssql = 'SELECT nc.id, nr.id AS ruleid, nc.parameters, nc.pluginname, nctx.contextid, nctx.objectid
                            FROM {notificationsagent_condition} nc
                            JOIN {notificationsagent_rule} nr ON nc.ruleid = nr.id
                             AND nr.status = 0 AND nr.template = 1 AND nr.deleted = 0
                            JOIN {notificationsagent_context} nctx ON nctx.ruleid = nr.id
                             AND ((nctx.contextid = :categorycontextid)
                              OR (nctx.contextid = :coursecontextid AND nctx.objectid = :courseid))
                            JOIN {course} c ON nctx.objectid = c.id
                           WHERE nc.pluginname = :pluginname
                             AND nc.cmid = :cmid
        ';
        $conditions = self::get_cached_conditions(
            'cm_' . $pluginname . '_' . $courseid . '_' . $cmid,
            $conditionssql,
            [
                'pluginname' => $pluginname,
                'categorycontextid' => CONTEXT_COURSECAT,
                'coursecontextid' => CONTEXT_COURSE,
                'courseid' => $courseid,
                'cmid' => $cmid,
            ]
        );

        return self::filter_conditions_by_context($conditions, $courseid);
    }

    /**
     * Get the current plugin conditions
     *
     * @param string $pluginname Plugin name
     *
     * @return array $data Plugin conditions
     */
    public static function get_conditions_by_plugin($pluginname) {
        global $DB;

        $data = [];

        $conditionssql = 'SELECT nc.id, nr.id AS ruleid, nc.parameters
                            FROM {notificationsagent_rule} nr
                            JOIN {notificationsagent_condition} nc ON nr.id = nc.ruleid
                             AND nr.status = 0 AND nr.template = 1  AND nr.deleted = 0
                           WHERE nc.pluginname = :pluginname
        ';
        $conditions = $DB->get_recordset_sql(
            $conditionssql,
            [
                'pluginname' => $pluginname,
            ]
        );

        $coursesbyrule = [];

        if ($conditions->valid()) {
            foreach ($conditions as $condition) {
                $conditionid = $condition->id;
                $ruleid = $condition->ruleid;
                if (!isset($coursesbyrule[$ruleid])) {
                    $coursesbyrule[$ruleid] = self::get_all_courses_by_ruleid($ruleid);
                }
                $condition->courses = $coursesbyrule[$ruleid];
                $data[$conditionid] = $condition;
            }
        }

        $conditions->close();

        return $data;
    }

    /**
     * Get conditions of type availability condition
     *
     * @return array $data Availability conditions
     */
    public static function get_availability_conditions() {
        global $DB;

        $data = [];

        $conditionssql = 'SELECT nc.id, nr.id AS ruleid, nc.parameters
                                     FROM {notificationsagent_rule} nr
                                     JOIN {notificationsagent_condition} nc ON nr.id = nc.ruleid
                                      AND nr.status = 0 AND nr.template = 1  AND nr.deleted = 0
                                    WHERE nc.pluginname = :pluginname
                                    AND NOT EXISTS (
                                        SELECT ncaux.id, nraux.id AS ruleid
                                        FROM {notificationsagent_rule} nraux
                                        JOIN {notificationsagent_condition} ncaux ON nraux.id = ncaux.ruleid
                                        WHERE nraux.id = nr.id AND ncaux.pluginname != :pluginnameaux
                                    )
        ';
        $conditions = $DB->get_recordset_sql(
            $conditionssql,
            [
                'pluginname' => self::CONDITION_AVAILABILITY,
                'pluginnameaux' => self::CONDITION_AVAILABILITY,
            ]
        );

        $coursesbyrule = [];

        if ($conditions->valid()) {
            foreach ($conditions as $condition) {
                $conditionid = $condition->id;
                $ruleid = $condition->ruleid;
                if (!isset($coursesbyrule[$ruleid])) {
                    $coursesbyrule[$ruleid] = self::get_all_courses_by_ruleid($ruleid);
                }
                $condition->courses = $coursesbyrule[$ruleid];
                $data[$conditionid] = $condition;
            }
        }

        $conditions->close();

        return $data;
    }

    /**
     * Get the courses associated with the category context given a ruleid
     *
     * @param int $id Rule id
     *
     * @return array $data Courses where the rule is applied
     */
    public static function get_course_category_context_byruleid($id) {
        global $DB;

        $data = [];

        $sqlcategoryctx = 'SELECT nctx.objectid AS id
                             FROM {notificationsagent_rule} nr
                             JOIN {notificationsagent_context} nctx ON nr.id = nctx.ruleid
                              AND nctx.contextid = :categorycontextid
                            WHERE nr.id = :ruleid
        ';
        $categories = $DB->get_records_sql($sqlcategoryctx, [
            'ruleid' => $id,
            'categorycontextid' => CONTEXT_COURSECAT,
        ]);

        if (!empty($categories)) {
            foreach ($categories as $category) {
                $coursecat = \core_course_category::get($category->id);
                $coursecategories = $coursecat->get_courses(['recursive' => 1]);
                $data = array_merge($data, array_column($coursecategories, 'id'));
            }
        }

        return $data;
    }

    /**
     * Get the courses associated with the category context given a ruleid
     *
     * @param int $id Rule id
     *
     * @return array $data Courses where the rule is applied
     */
    public static function get_all_courses_by_ruleid($id) {
        global $DB;

        $data = [];

        $sqlcategoryctx = 'SELECT nctx.objectid, nctx.contextid
                             FROM {notificationsagent_rule} nr
                             JOIN {notificationsagent_context} nctx ON nr.id = nctx.ruleid
                          AND NOT (nctx.contextid = :coursecontextid AND nctx.objectid = :siteid)
                            WHERE nr.id = :ruleid
                              AND nr.status = 0 AND nr.template = 1  AND nr.deleted = 0
        ';
        $contexts = $DB->get_records_sql($sqlcategoryctx, [
            'coursecontextid' => CONTEXT_COURSE,
            'siteid' => SITEID,
            'ruleid' => $id,
        ]);

        if (!empty($contexts)) {
            foreach ($contexts as $context) {
                $contextid = $context->contextid;
                $objectid = $context->objectid;
                if ($contextid == CONTEXT_COURSE) {
                    if (self::is_course_visible_for_rules($objectid)) {
                        $data[$objectid] = $objectid;
                    }
                    continue;
                }

                if ($contextid == CONTEXT_COURSECAT) {
                    $catvisible = $DB->get_field('course_categories', 'visible', ['id' => $objectid], IGNORE_MISSING);
                    if (empty($catvisible)) {
                        continue;
                    }
                    $coursecat = \core_course_category::get($objectid);
                    $coursecategories = $coursecat->get_courses(['recursive' => 1]);
                    $coursesid = array_column($coursecategories, 'id');
                    if (!empty($coursesid)) {
                        foreach ($coursesid as $courseid) {
                            if (self::is_course_visible_for_rules($courseid)) {
                                $data[$courseid] = $courseid;
                            }
                        }
                    }
                }
            }
        }

        return $data;
    }

    /**
     * Role ids whose archetype is student.
     *
     * The default student role is not always id 5. A site can remove it and
     * create another role with the same archetype. Several roles may share it.
     *
     * @return int[]
     */
    public static function get_student_role_ids(): array {
        if (self::$studentroleids === null) {
            $roles = get_archetype_roles('student');
            self::$studentroleids = array_map('intval', array_keys($roles));
        }

        return self::$studentroleids;
    }

    /**
     * Whether a role id belongs to the student archetype.
     *
     * @param int $roleid Role identifier
     * @return bool
     */
    public static function is_student_role(int $roleid): bool {
        return in_array($roleid, self::get_student_role_ids(), true);
    }

    /**
     * Clear the cached student-archetype role ids.
     *
     * @return void
     */
    public static function reset_student_role_ids_cache(): void {
        self::$studentroleids = null;
    }

    /**
     * Students enrolled in a course context.
     *
     * One call per student-archetype role. Passing every id to get_role_users()
     * at once emits a debugging when the field list does not start with ra.id.
     * A user who holds two of those roles is returned once.
     *
     * @param \context $context Course context
     * @return array Users keyed by id
     */
    public static function get_usersbycourse($context): array {
        $users = [];
        foreach (self::get_student_role_ids() as $roleid) {
            $users += get_role_users(
                $roleid,
                $context,
                false,
                'u.*',
                '',
                true,
                '',
                '',
                '',
                'u.suspended = 0',
                ''
            );
        }

        return $users;
    }

    /**
     * Return the MUC store for rule trigger rebuild state.
     *
     * @return \cache
     */
    private static function get_rebuild_state_cache(): \cache {
        return \cache::make('local_notificationsagent', 'rebuildstate');
    }

    /**
     * Build the MUC key for a rule/course rebuild state entry.
     *
     * @param int $ruleid Rule identifier
     * @param int $courseid Course identifier
     * @return string
     */
    private static function get_rebuild_state_key(int $ruleid, int $courseid): string {
        return $ruleid . '_' . $courseid;
    }

    /**
     * Load rebuild state for a rule and course from MUC.
     *
     * @param int $ruleid Rule identifier
     * @param int $courseid Course identifier
     * @return array{token: int, inprogress: bool}
     */
    private static function get_rebuild_state(int $ruleid, int $courseid): array {
        $cache = self::get_rebuild_state_cache();
        $state = $cache->get(self::get_rebuild_state_key($ruleid, $courseid));

        if (!is_array($state)) {
            return ['token' => 0, 'inprogress' => false];
        }

        return [
            'token' => (int) ($state['token'] ?? 0),
            'inprogress' => (bool) ($state['inprogress'] ?? false),
        ];
    }

    /**
     * Persist rebuild state for a rule and course in MUC.
     *
     * @param int $ruleid Rule identifier
     * @param int $courseid Course identifier
     * @param array{token: int, inprogress: bool} $state Rebuild state
     */
    private static function set_rebuild_state(int $ruleid, int $courseid, array $state): void {
        $cache = self::get_rebuild_state_cache();
        $cache->set(self::get_rebuild_state_key($ruleid, $courseid), $state);
    }

    /**
     * Increment and return the rebuild token for a rule and course.
     *
     * @param int $ruleid Rule identifier
     * @param int $courseid Course identifier
     * @return int New token value
     */
    public static function bump_rebuild_token(int $ruleid, int $courseid): int {
        $state = self::get_rebuild_state($ruleid, $courseid);
        $state['token'] = $state['token'] + 1;
        self::set_rebuild_state($ruleid, $courseid, $state);

        return $state['token'];
    }

    /**
     * Return the current rebuild token for a rule and course.
     *
     * @param int $ruleid Rule identifier
     * @param int $courseid Course identifier
     * @return int
     */
    public static function get_rebuild_token(int $ruleid, int $courseid): int {
        return self::get_rebuild_state($ruleid, $courseid)['token'];
    }

    /**
     * Set whether a trigger rebuild is in progress for a rule and course.
     *
     * @param int $ruleid Rule identifier
     * @param int $courseid Course identifier
     * @param bool $inprogress Rebuild in progress flag
     */
    public static function set_rebuild_in_progress(int $ruleid, int $courseid, bool $inprogress): void {
        $state = self::get_rebuild_state($ruleid, $courseid);
        $state['inprogress'] = $inprogress;
        self::set_rebuild_state($ruleid, $courseid, $state);
    }

    /**
     * Whether a trigger rebuild is in progress for a rule and course.
     *
     * @param int $ruleid Rule identifier
     * @param int $courseid Course identifier
     * @return bool
     */
    public static function is_rebuild_in_progress(int $ruleid, int $courseid): bool {
        return self::get_rebuild_state($ruleid, $courseid)['inprogress'];
    }

    /**
     *
     * Set timer cache in the notifications agent cache table.
     *
     * @param array $deletedata
     * @param array $insertdata
     *
     * @return void
     */
    public static function set_timer_cache($deletedata, $insertdata , $params = []) {
        global $DB;
        if (!empty($deletedata)) {
            $todelete = implode(' OR ', $deletedata);
            $DB->delete_records_select('notificationsagent_cache', $todelete, $params);
        }
        if (!empty($insertdata)) {
            $DB->insert_records('notificationsagent_cache', $insertdata);
        }
    }

    /**
     * Set a time trigger for a specific rule, condition, user, and course.
     *
     * @param array $deletedata
     * @param array $insertdata
     *
     * @return void
     */
    public static function set_time_trigger($deletedata, $insertdata , $params = []) {
        global $DB;

        if (!empty($deletedata)) {
            $todelete = implode(' OR ', $deletedata);
            $DB->delete_records_select('notificationsagent_triggers', $todelete, $params);
        }
        if (!empty($insertdata)) {
            $DB->insert_records('notificationsagent_triggers', $insertdata);
        }
    }

    /**
     *  Generate cache and triggers function.
     *
     * @param object $subplugin
     * @param evaluationcontext $context
     * @param bool $duringrebuild Skip rebuild-in-progress guard when called from adhoc rebuild
     * @return void
     */
    public static function generate_cache_triggers($subplugin, $context, bool $duringrebuild = false) {
        global $DB;

        $courseid = $context->get_courseid();
        if ($courseid != SITEID && !self::is_course_visible_for_rules($courseid)) {
            return;
        }

        if (
            !$duringrebuild
            && self::is_rebuild_in_progress($subplugin->rule->id, $courseid)
        ) {
            return;
        }

        $transaction = $DB->start_delegated_transaction();
        $insertdata = [];
        $deletedata = [];
        $params = [];
        $coursecontext = \context_course::instance($courseid);
        $contextuser = $context->get_userid();  // 0 or userid>0
        $rulecreatedby = $subplugin->rule->createdby;
        $isgeneric = $subplugin->is_generic() && rule::is_rule_generic($subplugin->rule->id);
        // Avoid to set triggers for event or cron triggered by users who don't own the rule.
        if (
            $contextuser > 0 && $contextuser != $rulecreatedby
            && !has_capability(
                'local/notificationsagent:managecourserule',
                $coursecontext,
                $rulecreatedby
            )
        ) {
            return;
        }
        // Student or user is from event or cron per user.
        if ($contextuser > 0 && !has_capability('local/notificationsagent:managecourserule', $coursecontext, $rulecreatedby)) {
            $userid = $rulecreatedby;
            $userslimit = rule::get_limit_reached_by_users(
                $courseid,
                $subplugin->rule->id,
                $subplugin->rule->timesfired,
                [$userid]
            );
            if (
                !$userslimit[$userid]
                && !self::is_ruleoff($subplugin->rule->id, $userid, $courseid)
            ) {
                $context->set_userid($userid);
                $cache = $subplugin->estimate_next_time($context);

                $conditionsql = "(userid = ? AND courseid = ? AND conditionid = ?)";
                $params[] = $userid;
                $params[] = $courseid;
                $params[] = $subplugin->get_id();
                $deletedata[] = $conditionsql;

                if (!empty($cache)) {
                    $insertdata[] = [
                        'userid' => $userid,
                        'courseid' => $courseid,
                        'startdate' => $cache,
                        'pluginname' => $subplugin->get_subtype(),
                        'conditionid' => $subplugin->get_id(),
                        'ruleid' => $subplugin->rule->id,
                    ];
                }
            }
            self::set_timer_cache($deletedata, $insertdata, $params);
            self::set_time_trigger($deletedata, $insertdata, $params);
            self::consolidate_rule_triggers($subplugin->rule->id, $courseid);
            $transaction->allow_commit();
            return;
        }
        if (!$isgeneric) {
            // If $USER has student role, only generate triggers for its.
            if (
                has_capability(
                    'local/notificationsagent:managecourserule',
                    $coursecontext,
                    $rulecreatedby
                )
            ) {
                $users = $contextuser ? [(object) ['id' => $contextuser]] : self::get_usersbycourse($coursecontext);
            } else {
                $users = [(object) ['id' => $rulecreatedby]];
            }
            $userslimit = rule::get_limit_reached_by_users(
                $courseid,
                $subplugin->rule->id,
                $subplugin->rule->timesfired,
                array_column($users, 'id')
            );

            foreach ($users as $user) {
                if (
                    !$userslimit[$user->id]
                    && !self::is_ruleoff($subplugin->rule->id, $user->id, $courseid)
                ) {
                    $context->set_userid($user->id);
                    $cache = $subplugin->estimate_next_time($context);

                    $conditionsql = "(userid = ? AND courseid = ? AND conditionid = ?)";
                    $params[] = $user->id;
                    $params[] = $courseid;
                    $params[] = $subplugin->get_id();
                    $deletedata[] = $conditionsql;
                    if (empty($cache)) {
                        continue;
                    }
                    $insertdata[] = [
                        'userid' => $user->id,
                        'courseid' => $courseid,
                        'startdate' => $cache,
                        'pluginname' => $subplugin->get_subtype(),
                        'conditionid' => $subplugin->get_id(),
                        'ruleid' => $subplugin->rule->id,
                    ];
                }
            }
        }

        if ($isgeneric) {
            // If $USER has student role, only generate triggers for the user.
            if (
                has_capability(
                    'local/notificationsagent:managecourserule',
                    $coursecontext,
                    $rulecreatedby
                )
            ) {
                $userid = self::GENERIC_USERID;
            } else {
                $userid = $rulecreatedby;
            }

            $userslimit = rule::get_limit_reached_by_users(
                $courseid,
                $subplugin->rule->id,
                $subplugin->rule->timesfired,
                [$userid]
            );

            if (
                !$userslimit[$userid]
                && !self::is_ruleoff($subplugin->rule->id, $userid, $courseid)
            ) {
                $context->set_userid($userid);
                $cache = $subplugin->estimate_next_time($context);

                $conditionsql = "(userid = ? AND courseid = ? AND conditionid = ?)";
                $params[] = $userid;
                $params[] = $courseid;
                $params[] = $subplugin->get_id();
                $deletedata[] = $conditionsql;
                if (!empty($cache)) {
                    $insertdata[] = [
                        'userid' => $userid,
                        'courseid' => $courseid,
                        'startdate' => $cache,
                        'pluginname' => $subplugin->get_subtype(),
                        'conditionid' => $subplugin->get_id(),
                        'ruleid' => $subplugin->rule->id,
                    ];
                }
            }
        }
        self::set_timer_cache($deletedata, $insertdata, $params);
        self::set_time_trigger($deletedata, $insertdata, $params);
        self::consolidate_rule_triggers($subplugin->rule->id, $courseid);

        $transaction->allow_commit();
    }

    /**
     * Consolidate triggers for a rule and course into one row per user.
     *
     * Uses the maximum startdate across all condition cache entries for the rule,
     * matching the behaviour of save_form_triggers().
     *
     * @param int $ruleid Rule identifier
     * @param int $courseid Course identifier
     * @return void
     */
    public static function consolidate_rule_triggers($ruleid, $courseid) {
        global $DB;

        $sql = 'SELECT nc.userid, nc.conditionid, nc.startdate
                  FROM {notificationsagent_cache} nc
                  JOIN {notificationsagent_condition} ncond ON ncond.id = nc.conditionid
                 WHERE ncond.ruleid = :ruleid
                   AND nc.courseid = :courseid
                   AND nc.startdate IS NOT NULL
              ORDER BY nc.userid, nc.startdate DESC, nc.conditionid DESC';

        $cacherecords = $DB->get_recordset_sql($sql, [
            'ruleid' => $ruleid,
            'courseid' => $courseid,
        ]);

        $consolidated = [];
        foreach ($cacherecords as $record) {
            if (
                !isset($consolidated[$record->userid])
                || $record->startdate > $consolidated[$record->userid]->startdate
            ) {
                $consolidated[$record->userid] = $record;
            }
        }
        $cacherecords->close();

        foreach ($consolidated as $userid => $record) {
            if (
                (int) $userid === self::GENERIC_USERID
                && !rule::is_rule_generic($ruleid)
            ) {
                continue;
            }
            if (self::is_ruleoff($ruleid, $userid, $courseid)) {
                continue;
            }

            $DB->delete_records('notificationsagent_triggers', [
                'ruleid' => $ruleid,
                'courseid' => $courseid,
                'userid' => $userid,
            ]);

            $DB->insert_record('notificationsagent_triggers', (object) [
                'userid' => $userid,
                'courseid' => $courseid,
                'startdate' => $record->startdate,
                'conditionid' => $record->conditionid,
                'ruleid' => $ruleid,
            ]);
        }
    }

    /**
     * Get course module dates by condition.
     *
     * @param int $cmid The course module ID
     *
     * @return stdClass The dates of the course module
     */
    public static function notificationsagent_condition_get_cm_dates($cmid) {
        // Table :course modules.
        global $DB;

        $dates = new stdClass();
        $dates->timestart = null;
        $dates->timeend = null;

        $line = '';
        $starttimequery = "
                    SELECT mcm.id, instance, module, mm.name, mcm.course
                      FROM {course_modules} mcm
                      JOIN {modules} mm ON mm.id = mcm.module
                     WHERE mcm.id = :cmid";

        if ($modtype = $DB->get_record_sql($starttimequery, ['cmid' => $cmid])) {
            $config = get_config('local_notificationsagent', 'startdate');
            $array = explode("\n", $config);

            foreach (preg_grep('/\b' . $modtype->name . '\b/i', $array) as $key => $value) {
                $line = $value;
            }

            if (!empty($line)) {
                $datatables = explode("|", $line);
                $joinarray = [];
                $table = $datatables[1];
                !empty($datatables[2]) ? $joinarray[] = $datatables[2] . " AS timestart " : '';
                !empty($datatables[3]) ? $joinarray[] = $datatables[3] . " AS timeend " : '';

                $joinarray = implode(',', $joinarray);
                $dates = "SELECT " . $joinarray . "
                            FROM {" . $table . "}
                           WHERE id = :instance";

                $dates = $DB->get_record_sql(
                    $dates,
                    [
                        'instance' => $modtype->instance,
                    ]
                );
            }

            if (empty($dates->timestart)) {
                if ($course = helper::get_cache_course($modtype->course)) {
                    $dates->timestart = $course->startdate;
                }
            }

            if (empty($dates->timeend)) {
                if ($course = helper::get_cache_course($modtype->course)) {
                    $dates->timeend = $course->enddate;
                }
            }
        }

        return $dates;
    }

    /**
     *  Is the rule off?
     *
     * @param int $ruleid Rule id
     * @param int $userid User id
     * @param int $courseid Course id
     *
     * @return bool
     */
    public static function is_ruleoff($ruleid, $userid, $courseid) {
        global $DB;
        $ruleoff = $DB->get_field(
            'notificationsagent_triggers',
            'MAX(ruleoff)',
            [
                'ruleid' => $ruleid,
                'userid' => $userid,
                'courseid' => $courseid,
            ]
        );

        return is_numeric($ruleoff);
    }

    /**
     * Get triggers to evaluate.
     *
     * @param int $timestarted
     * @param int $tasklastrunttime
     *
     * @return array
     */
    public static function get_triggersbytimeinterval($timestarted, $tasklastrunttime) {
        global $DB;

        // Get max_rules_cron.
        $maxrulescron = get_config('local_notificationsagent', 'max_rules_cron');
        \local_notificationsagent\helper\helper::custom_mtrace("Task max_rules_cron-> " . $maxrulescron);

        $rulesidquery = '
                    SELECT nt.id, nt.ruleid, nt.conditionid, nt.courseid, nt.userid, nt.startdate
                      FROM {notificationsagent_triggers} nt
                      JOIN {notificationsagent_rule} nr ON nr.id = nt.ruleid AND nr.status = 0
                      JOIN {course} c ON c.id = nt.courseid AND c.visible = 1
                     WHERE nt.startdate
                    BETWEEN :tasklastrunttime AND :timestarted
                       AND nt.courseid != :courseid
                    ORDER BY nt.startdate ASC
        ';

        return $DB->get_records_sql(
            $rulesidquery,
            [
                'tasklastrunttime' => $tasklastrunttime,
                'timestarted' => $timestarted,
                'courseid' => SITEID,
            ],
            0,
            $maxrulescron
        );
    }

    /**
     * Get supported course modules .
     *
     * @param int $cmid The course module ID
     * @param int $courseid The course ID
     *
     * @return bool Whether the module is supported
     */
    public static function supported_cm($cmid, $courseid) {
        $supported = false;

        $fastmodinfo = get_fast_modinfo($courseid);
        $checkcm = $fastmodinfo->cms[$cmid] ?? null;

        if ($checkcm) {
            $modname = $checkcm->modname;
            $config = get_config('local_notificationsagent', 'startdate');
            $array = explode("\n", $config);

            foreach (preg_grep('/\b' . $modname . '\b/i', $array) as $value) {
                $supported = true;
            }
        }

        return $supported;
    }

    /**
     * Deletes cache and triggers records for a given user and a list of condition IDs.
     *
     * @param array $conditionids An array of condition IDs to delete.
     * @param int $userid The user ID whose cache records to delete.
     *
     * @return void
     */
    public static function bulk_delete_conditions_by_userid($conditionids, $userid) {
        global $DB;

        if (!empty($conditionids)) {
            [$conditionsql, $params] = $DB->get_in_or_equal($conditionids, SQL_PARAMS_NAMED);
            $params = ['userid' => $userid] + $params;

            $DB->delete_records_select(
                'notificationsagent_cache',
                "userid = :userid AND conditionid {$conditionsql}",
                $params
            );
            $DB->delete_records_select(
                'notificationsagent_triggers',
                "userid = :userid AND conditionid {$conditionsql}",
                $params
            );
        }
    }

    /**
     * Evaluate the result of an expression based on the given operator.
     *
     * @param string $operator The operator to be used in the expression.
     * @param float $a The first operand in the expression.
     * @param float $b The second operand in the expression.
     *
     * @return  bool           The result of the evaluation.
     */
    public static function evaluate_expression($operator, $a, $b) {
        switch ($operator) {
            case '=':
                return $a == $b;
            case '!=':
                return $a != $b;
            case '>':
                return $a > $b;
            case '<':
                return $a < $b;
            case '>=':
                return $a >= $b;
            case '<=':
                return $a <= $b;
            default:
                return false;
        }
    }

    /**
     * Get rules by course id
     *
     * @param int $courseid Course id
     *
     * @return array $rules
     */
    public static function get_rules_by_course($courseid) {
        global $DB;

        $sql = 'SELECT nr.id as ruleid, nctx.id as contextid
                    FROM {notificationsagent_rule} nr
                    JOIN {notificationsagent_context} nctx ON nctx.ruleid = nr.id
                WHERE nr.template = 1
                    AND (nctx.contextid = :coursecontextid AND nctx.objectid = :courseid)
        ';
        $rules = $DB->get_records_sql(
            $sql,
            [
                'coursecontextid' => CONTEXT_COURSE,
                'courseid' => $courseid,
            ]
        );

        return $rules;
    }

    /**
     * Delete all tables when course is deleted
     *
     * @param int $courseid
     *
     * @return  bool The result of the evaluation.
     */
    public static function delete_all_by_course($courseid) {
        global $DB;

        $DB->delete_records('notificationsagent_bootstrap', ['courseid' => $courseid]);
        $DB->delete_records('notificationsagent_cache', ['courseid' => $courseid]);
        $DB->delete_records('notificationsagent_cmview', ['courseid' => $courseid]);
        $DB->delete_records('notificationsagent_crseview', ['courseid' => $courseid]);
        $DB->delete_records('notificationsagent_launched', ['courseid' => $courseid]);
        $DB->delete_records('notificationsagent_report', ['courseid' => $courseid]);
        $DB->delete_records('notificationsagent_triggers', ['courseid' => $courseid]);

        // Get all rules.
        if ($rules = self::get_rules_by_course($courseid)) {
            [$insql, $inparams] = $DB->get_in_or_equal(array_column($rules, 'ruleid'), SQL_PARAMS_NAMED);
            $DB->delete_records_select(
                'notificationsagent_context',
                "contextid = :contextid AND objectid = :objectid AND ruleid $insql",
                ["contextid" => CONTEXT_COURSE, "objectid" => $courseid, ...$inparams]
            );

            // Check if rule has more contexts.
            $rulesid = [];
            foreach ($rules as $rule) {
                $ruleid = $rule->ruleid;
                $instance = new rule($ruleid, rule::RULE_TYPE, rule::RULE_ONLY);
                if (!$instance->has_context()) {
                    $rulesid[] = $ruleid;
                }
            }
            if (!empty($rulesid)) {
                [$insql, $inparams] = $DB->get_in_or_equal($rulesid, SQL_PARAMS_NAMED);
                $DB->delete_records_select('notificationsagent_action', "ruleid $insql", $inparams);
                $DB->delete_records_select('notificationsagent_condition', "ruleid $insql", $inparams);
                $DB->delete_records_select('notificationsagent_rule', "id $insql", $inparams);
            }

            self::invalidate_conditions_cache();
        }
    }
}
