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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.
/**
 * Friction Radar report.
 *
 * @package    coursereport_frictionradar
 * @copyright  2026 Jan Svoboda <jan.svoboda@burml.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace coursereport_frictionradar\friction;

use coursereport_frictionradar\local\analysis_mode;
use coursereport_frictionradar\local\course_settings;
use coursereport_frictionradar\local\role_helper;


/**
 * F02 – Didactic Bottlenecks / Didaktische Engstellen
 *
 * v1 metrics (robust, generic):
 * A = activity transition density (how often activity types change across the course sequence)
 * B = support gap ratio (demanding items without nearby explanatory resources)
 * C = retry & delay signal (repeated attempts and late submissions of students within the window)
 *
 * Without evidence for C (structural mode, or no attempts and submissions yet) the weights of A and B are scaled up,
 * so that a missing measurement does not count as "no friction".
 */
class f02_didactic_bottlenecks extends abstract_friction
{
    /**
     * Return the friction key.
     *
     * @return string
     */
    public function get_key(): string {
        return 'f02';
    }

    /**
     * Calculate score and breakdown for a course.
     *
     * @param int $courseid Course id.
     * @param int $windowdays Window size in days.
     * @return array Calculation result.
     */
    public function calculate(int $courseid, int $windowdays): array {
        // A: transitions between module types across the course sequence.
        $a = $this->activity_transition_density($courseid); // 0..1

        // B: demanding items without nearby resource/label/page "support".
        $b = $this->support_gap_ratio($courseid); // 0..1

        // C: retry & delay signal, null when it cannot be measured.
        $c = null;
        if (analysis_mode::includes_learner_activity(course_settings::get_mode($courseid))) {
            $c = $this->retry_delay_signal($courseid, $windowdays);
        }

        $raw = (0.4 * $a + 0.35 * $b) / 0.75;
        if ($c !== null) {
            $raw = 0.4 * $a + 0.35 * $b + 0.25 * $c;
        }
        $score = $this->clamp((int)round(100 * $raw));

        return [
            'score' => $score,
            'breakdown' => [
                'formula' => $this->str($c === null ? 'formula_f02_without_c' : 'formula_f02'),
                'inputs' => [
                    ['key' => 'A', 'label' => $this->str('input_f02_a'), 'value' => round($a, 3)],
                    ['key' => 'B', 'label' => $this->str('input_f02_b'), 'value' => round($b, 3)],
                    ['key' => 'C', 'label' => $this->str('input_f02_c'), 'value' => $c === null ? '-' : round($c, 3)],
                ],
                'notes' => $this->str('notes_f02', $windowdays),
            ],
        ];
    }

    /**
     * A – Activity transition density (0..1).
     *
     * We build a sequence of visible course modules ordered by section then by cm.id,
     * then count transitions where the module type changes (e.g. forum -> quiz).
     *
     * A = transitions / max(1, (n-1))
     */
    private function activity_transition_density(int $courseid): float {
        global $DB;

        $sql = "SELECT cm.id, m.name AS modname
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module
                  JOIN {course_sections} cs ON cs.id = cm.section
                 WHERE cm.course = :courseid
                   AND cm.visible = 1
                   AND cm.deletioninprogress = 0
              ORDER BY cs.section ASC, cm.id ASC";

        $rows = $DB->get_records_sql($sql, ['courseid' => $courseid]);
        if (!$rows) {
            return 0.0;
        }

        $mods = [];
        foreach ($rows as $r) {
            $mods[] = (string)$r->modname;
        }

        $n = count($mods);
        if ($n <= 1) {
            return 0.0;
        }

        $transitions = 0;
        for ($i = 1; $i < $n; $i++) {
            if ($mods[$i] !== $mods[$i - 1]) {
                $transitions++;
            }
        }

        return min(1.0, max(0.0, $transitions / ($n - 1)));
    }

    /**
     * B – Support gap ratio (0..1).
     *
     * "Demanding" modules (generic approximation):
     * - quiz, assign, workshop, lesson, scorm, lti, data, glossary, feedback
     *
     * "Support" modules:
     * - label, page, resource, book, url
     *
     * We count demanding items that have NO support item within +/- 2 items in the
     * ordered course sequence.
     *
     * B = unsupported_demanding / max(1, demanding_count)
     */
    private function support_gap_ratio(int $courseid): float {
        global $DB;

        $sql = "SELECT cm.id, m.name AS modname
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module
                  JOIN {course_sections} cs ON cs.id = cm.section
                 WHERE cm.course = :courseid
                   AND cm.visible = 1
                   AND cm.deletioninprogress = 0
              ORDER BY cs.section ASC, cm.id ASC";

        $rows = $DB->get_records_sql($sql, ['courseid' => $courseid]);
        if (!$rows) {
            return 0.0;
        }

        $seq = [];
        foreach ($rows as $r) {
            $seq[] = (string)$r->modname;
        }

        $demanding = [
            'quiz' => true,
            'assign' => true,
            'workshop' => true,
            'lesson' => true,
            'scorm' => true,
            'lti' => true,
            'data' => true,
            'glossary' => true,
            'feedback' => true,
        ];

        $support = [
            'label' => true,
            'page' => true,
            'resource' => true,
            'book' => true,
            'url' => true,
        ];

        $demandingcount = 0;
        $unsupported = 0;

        $n = count($seq);
        for ($i = 0; $i < $n; $i++) {
            $mod = $seq[$i];
            if (!isset($demanding[$mod])) {
                continue;
            }

            $demandingcount++;

            // Look around within +/-2 items for support.
            $hassupport = false;
            $from = max(0, $i - 2);
            $to   = min($n - 1, $i + 2);

            for ($j = $from; $j <= $to; $j++) {
                if ($j === $i) {
                    continue;
                }
                if (isset($support[$seq[$j]])) {
                    $hassupport = true;
                    break;
                }
            }

            if (!$hassupport) {
                $unsupported++;
            }
        }

        if ($demandingcount <= 0) {
            return 0.0;
        }

        return min(1.0, max(0.0, $unsupported / $demandingcount));
    }

    /**
     * C – Retry & delay signal (0..1).
     *
     * Mean of the two parts that can be measured:
     * - retries: share of student/activity pairs with more than one attempt (quiz attempts, reopened assignments)
     * - delay: share of submissions handed in after the due date (personal extensions are respected)
     *
     * @param int $courseid Course id.
     * @param int $windowdays Window size in days.
     * @return float|null Null when students have no attempts or submissions within the window.
     */
    private function retry_delay_signal(int $courseid, int $windowdays): ?float {
        $roleids = role_helper::get_student_role_ids();
        if (empty($roleids)) {
            return null;
        }
        $since = time() - ($windowdays * DAYSECS);

        $quiz = $this->quiz_attempt_stats($courseid, $since, $roleids);
        $assign = $this->submission_stats($courseid, $since, $roleids);

        $parts = [];
        $pairs = $quiz['pairs'] + $assign['submissions'];
        if ($pairs > 0) {
            $parts[] = ($quiz['retried'] + $assign['retried']) / $pairs;
        }
        if ($assign['withduedate'] > 0) {
            $parts[] = $assign['late'] / $assign['withduedate'];
        }
        if (empty($parts)) {
            return null;
        }

        return min(1.0, max(0.0, array_sum($parts) / count($parts)));
    }

    /**
     * Count student/quiz pairs with finished attempts, and those with more than one attempt.
     *
     * @param int $courseid Course id.
     * @param int $since Unix timestamp.
     * @param int[] $roleids Student-like role ids.
     * @return int[] Keys: pairs, retried.
     */
    private function quiz_attempt_stats(int $courseid, int $since, array $roleids): array {
        global $DB;

        if (!$this->table_exists('quiz_attempts')) {
            return ['pairs' => 0, 'retried' => 0];
        }

        [$rolesql, $params] = $DB->get_in_or_equal($roleids, SQL_PARAMS_NAMED, 'role');
        $sql = "SELECT COUNT(1) AS pairs,
                       SUM(CASE WHEN p.attempts > 1 THEN 1 ELSE 0 END) AS retried
                  FROM (SELECT qa.quiz, qa.userid, COUNT(DISTINCT qa.id) AS attempts
                          FROM {quiz_attempts} qa
                          JOIN {quiz} q ON q.id = qa.quiz
                          JOIN {context} ctx ON ctx.contextlevel = :contextlevel AND ctx.instanceid = q.course
                          JOIN {role_assignments} ra ON ra.contextid = ctx.id AND ra.userid = qa.userid
                         WHERE q.course = :courseid
                           AND qa.preview = 0
                           AND qa.state = :state
                           AND qa.timefinish >= :since
                           AND ra.roleid $rolesql
                      GROUP BY qa.quiz, qa.userid) p";
        $row = $DB->get_record_sql($sql, $params + [
            'contextlevel' => CONTEXT_COURSE,
            'courseid' => $courseid,
            'state' => 'finished',
            'since' => $since,
        ]);

        return ['pairs' => (int)$row->pairs, 'retried' => (int)$row->retried];
    }

    /**
     * Count submitted assignments, reopened ones and late ones.
     *
     * @param int $courseid Course id.
     * @param int $since Unix timestamp.
     * @param int[] $roleids Student-like role ids.
     * @return int[] Keys: submissions, retried, withduedate, late.
     */
    private function submission_stats(int $courseid, int $since, array $roleids): array {
        global $DB;

        if (!$this->table_exists('assign_submission')) {
            return ['submissions' => 0, 'retried' => 0, 'withduedate' => 0, 'late' => 0];
        }

        [$rolesql, $params] = $DB->get_in_or_equal($roleids, SQL_PARAMS_NAMED, 'role');
        $sql = "SELECT COUNT(DISTINCT s.id) AS submissions,
                       COUNT(DISTINCT CASE WHEN s.attemptnumber > 0 THEN s.id END) AS retried,
                       COUNT(DISTINCT CASE WHEN a.duedate > 0 THEN s.id END) AS withduedate,
                       COUNT(DISTINCT CASE WHEN a.duedate > 0
                                            AND s.timemodified > a.duedate
                                            AND s.timemodified > COALESCE(uf.extensionduedate, 0) THEN s.id END) AS late
                  FROM {assign_submission} s
                  JOIN {assign} a ON a.id = s.assignment
                  JOIN {context} ctx ON ctx.contextlevel = :contextlevel AND ctx.instanceid = a.course
                  JOIN {role_assignments} ra ON ra.contextid = ctx.id AND ra.userid = s.userid
             LEFT JOIN {assign_user_flags} uf ON uf.assignment = s.assignment AND uf.userid = s.userid
                 WHERE a.course = :courseid
                   AND s.latest = 1
                   AND s.status = :status
                   AND s.timemodified >= :since
                   AND ra.roleid $rolesql";
        $row = $DB->get_record_sql($sql, $params + [
            'contextlevel' => CONTEXT_COURSE,
            'courseid' => $courseid,
            'status' => 'submitted',
            'since' => $since,
        ]);

        return array_map('intval', (array)$row);
    }
}
