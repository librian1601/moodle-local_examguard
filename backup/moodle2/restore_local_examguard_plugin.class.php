<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Restore support for local_examguard per-quiz configuration.
 *
 * Restores local_examguard_quiz settings whenever a quiz is duplicated,
 * imported, or restored from a Moodle 2 backup archive.
 *
 * @package    local_examguard
 * @copyright  2026 Librian Yudhista Pambudi (https://librian.my.id)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Defines restore structure for local_examguard attached to quiz modules.
 */
class restore_local_examguard_plugin extends restore_local_plugin {

    /** @var \stdClass|null Buffered quiz configuration waiting for quiz instance creation. */
    protected $pendingquizconfig = null;

    /**
     * Define the restore paths attached to each restored course module.
     *
     * @return restore_path_element[]
     */
    protected function define_module_plugin_structure() {
        if (!$this->task || !method_exists($this->task, 'get_modulename')
                || $this->task->get_modulename() !== 'quiz') {
            return [];
        }

        return [
            new restore_path_element('examguard_quiz', $this->get_pathfor('/examguard_quiz')),
        ];
    }

    /**
     * Process a backed-up local_examguard_quiz record.
     *
     * During restore_module_structure_step (module.xml), the new quiz instance row has
     * not yet been created so $this->task->get_activityid() is 0. Buffer the sanitised
     * configuration and persist it in after_restore_module() once the quiz exists.
     *
     * @param array|object $data XML element data.
     */
    public function process_examguard_quiz($data) {
        if (!$this->task || !method_exists($this->task, 'get_modulename')
                || $this->task->get_modulename() !== 'quiz') {
            return;
        }

        $data = (object) $data;

        $defaultpenalty = \local_examguard\penalty_manager::setting_int(
            'penaltyseconds',
            \local_examguard\penalty_manager::DEFAULT_PENALTYSECONDS
        );
        $defaultmaxpenalty = \local_examguard\penalty_manager::setting_int(
            'maxpenaltyseconds',
            \local_examguard\penalty_manager::DEFAULT_MAXPENALTYSECONDS
        );
        $defaultfreeze = \local_examguard\penalty_manager::setting_int(
            'freezetimermax',
            \local_examguard\penalty_manager::DEFAULT_FREEZEMAX
        );
        $defaultwatermark = \local_examguard\penalty_manager::setting_bool('watermarkenabled', true) ? 1 : 0;
        $defaulttokenenabled = \local_examguard\penalty_manager::setting_bool('tokenenabled', true) ? 1 : 0;
        $defaulttokeninterval = max(
            \local_examguard\penalty_manager::MIN_TOKENINTERVAL,
            \local_examguard\penalty_manager::setting_int(
                'tokeninterval',
                \local_examguard\penalty_manager::DEFAULT_TOKENINTERVAL
            )
        );
        $defaultlateenabled = \local_examguard\penalty_manager::setting_bool('lateentryenabled', false) ? 1 : 0;
        $defaultlateminutes = max(
            \local_examguard\penalty_manager::MIN_LATEENTRYMINUTES,
            \local_examguard\penalty_manager::setting_int(
                'lateentryminutes',
                \local_examguard\penalty_manager::DEFAULT_LATEENTRYMINUTES
            )
        );

        $enabled          = !empty($data->enabled) ? 1 : 0;
        $penalty          = max(1, (int) ($data->penaltyseconds ?? $defaultpenalty));
        $maxpenalty       = max($penalty, (int) ($data->maxpenaltyseconds ?? $defaultmaxpenalty));
        $freeze           = max(0, (int) ($data->freezetimermax ?? $defaultfreeze));
        $watermark        = isset($data->watermark) ? ((int) $data->watermark ? 1 : 0) : $defaultwatermark;
        $rawlang          = isset($data->lang) ? (string) $data->lang : null;
        $lang             = \local_examguard\lang_helper::resolve_lang($rawlang);
        $tokenenabled     = isset($data->tokenenabled) ? ((int) $data->tokenenabled ? 1 : 0) : $defaulttokenenabled;
        $tokeninterval    = max(
            \local_examguard\penalty_manager::MIN_TOKENINTERVAL,
            (int) ($data->tokeninterval ?? $defaulttokeninterval)
        );
        $lateentryenabled = isset($data->lateentryenabled) ? ((int) $data->lateentryenabled ? 1 : 0) : $defaultlateenabled;
        $lateentryminutes = max(
            \local_examguard\penalty_manager::MIN_LATEENTRYMINUTES,
            (int) ($data->lateentryminutes ?? $defaultlateminutes)
        );

        $config = (object) [
            'enabled'           => $enabled,
            'penaltyseconds'    => $penalty,
            'maxpenaltyseconds' => $maxpenalty,
            'freezetimermax'    => $freeze,
            'watermark'         => $watermark,
            'lang'              => $lang,
            'tokenenabled'      => $tokenenabled,
            'tokeninterval'     => $tokeninterval,
            'lateentryenabled'  => $lateentryenabled,
            'lateentryminutes'  => $lateentryminutes,
        ];

        $quizid = method_exists($this->task, 'get_activityid') ? (int) $this->task->get_activityid() : 0;
        if ($quizid > 0) {
            $this->upsert_quiz_config($quizid, $config);
        } else {
            $this->pendingquizconfig = $config;
        }
    }

    /**
     * Persist buffered per-quiz ExamGuard settings once the restored quiz instance id is available.
     */
    public function after_restore_module() {
        global $DB;

        if ($this->pendingquizconfig === null) {
            return;
        }

        $quizid = method_exists($this->task, 'get_activityid') ? (int) $this->task->get_activityid() : 0;
        if ($quizid <= 0 && method_exists($this->task, 'get_moduleid')) {
            $cmid = (int) $this->task->get_moduleid();
            if ($cmid > 0) {
                $quizid = (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid]);
            }
        }

        if ($quizid > 0) {
            $this->upsert_quiz_config($quizid, $this->pendingquizconfig);
        }
        $this->pendingquizconfig = null;
    }

    /**
     * Upsert the restored ExamGuard configuration into local_examguard_quiz.
     *
     * @param int $quizid newly restored quiz instance id.
     * @param \stdClass $config sanitised settings object.
     */
    protected function upsert_quiz_config(int $quizid, \stdClass $config): void {
        global $DB;

        $now = time();
        // Always generate an independent random token secret on restore/duplicate.
        $freshsecret = \local_examguard\penalty_manager::generate_token_secret();
        $existing = $DB->get_record('local_examguard_quiz', ['quizid' => $quizid]);
        if ($existing) {
            $existing->enabled           = $config->enabled;
            $existing->penaltyseconds    = $config->penaltyseconds;
            $existing->maxpenaltyseconds = $config->maxpenaltyseconds;
            $existing->freezetimermax    = $config->freezetimermax;
            $existing->watermark         = $config->watermark;
            $existing->lang              = $config->lang;
            $existing->tokenenabled      = $config->tokenenabled;
            $existing->tokeninterval     = $config->tokeninterval;
            $existing->tokensecret       = $freshsecret;
            $existing->lateentryenabled  = $config->lateentryenabled;
            $existing->lateentryminutes  = $config->lateentryminutes;
            $existing->timemodified      = $now;
            $DB->update_record('local_examguard_quiz', $existing);
        } else {
            $DB->insert_record('local_examguard_quiz', (object) [
                'quizid'            => $quizid,
                'enabled'           => $config->enabled,
                'penaltyseconds'    => $config->penaltyseconds,
                'maxpenaltyseconds' => $config->maxpenaltyseconds,
                'freezetimermax'    => $config->freezetimermax,
                'watermark'         => $config->watermark,
                'lang'              => $config->lang,
                'tokenenabled'      => $config->tokenenabled,
                'tokeninterval'     => $config->tokeninterval,
                'tokensecret'       => $freshsecret,
                'lateentryenabled'  => $config->lateentryenabled,
                'lateentryminutes'  => $config->lateentryminutes,
                'timecreated'       => $now,
                'timemodified'      => $now,
            ]);
        }
    }
}
