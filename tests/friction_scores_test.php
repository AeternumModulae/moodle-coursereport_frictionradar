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
 * @copyright  2027 Jan Svoboda <252793909+AeternumModulae@users.noreply.github.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace coursereport_frictionradar;

use advanced_testcase;
use coursereport_frictionradar\friction\f02_didactic_bottlenecks;
use coursereport_frictionradar\friction\f03_navigation_chaos;
use coursereport_frictionradar\friction\f12_deadline_panic;
use coursereport_frictionradar\local\analysis_mode;
use coursereport_frictionradar\local\course_settings;

/**
 * Exact values of single frictions.
 *
 * @covers \coursereport_frictionradar\friction\f02_didactic_bottlenecks
 * @covers \coursereport_frictionradar\friction\f03_navigation_chaos
 * @covers \coursereport_frictionradar\friction\f12_deadline_panic
 */
final class friction_scores_test extends advanced_testcase {
    /**
     * Return one input value of a friction result.
     *
     * @param array $result Friction result.
     * @param string $key Input key.
     * @return mixed
     */
    private function input(array $result, string $key) {
        return array_column($result['breakdown']['inputs'], 'value', 'key')[$key] ?? null;
    }

    /**
     * All module types of a section are counted, not only the last one.
     */
    public function test_f03_counts_every_module_type_of_a_section(): void {
        $this->resetAfterTest(true);
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['numsections' => 2]);
        foreach (['page', 'page', 'url', 'label'] as $type) {
            $generator->create_module($type, ['course' => $course->id, 'section' => 1]);
        }
        $generator->create_module('assign', ['course' => $course->id, 'section' => 2]);

        $result = (new f03_navigation_chaos())->calculate($course->id, 42);

        $this->assertSame(2, $this->input($result, 'sections_nonempty'));
        $this->assertSame(5, $this->input($result, 'modules_total'));
        $this->assertSame(4, $this->input($result, 'types_unique'));
        $this->assertEqualsWithDelta(0.6, $this->input($result, 'B'), 0.001);
    }

    /**
     * Only deadlines of the course count, also when instance ids of other module types are the same.
     */
    public function test_f12_ignores_other_courses_and_hidden_activities(): void {
        global $DB;
        $this->resetAfterTest(true);
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $other = $generator->create_course();
        $due = time() + 20 * DAYSECS;

        $assign = $generator->create_module('assign', ['course' => $other->id, 'duedate' => $due]);
        do { // The page gets the same instance id as the assignment of the other course.
            $page = $generator->create_module('page', ['course' => $course->id]);
        } while ($page->id < $assign->id);
        $DB->set_field('course_modules', 'instance', $assign->id, ['id' => $page->cmid]);
        $generator->create_module('assign', ['course' => $course->id, 'duedate' => $due, 'visible' => 0]);

        $result = (new f12_deadline_panic())->calculate($course->id, 42);
        $this->assertSame(0, $result['score']);
        $this->assertSame([], $result['breakdown']['inputs']);
    }

    /**
     * Activities with the same deadline count one by one, and a past deadline is not short notice by itself.
     */
    public function test_f12_shared_and_past_deadlines(): void {
        global $DB;
        $this->resetAfterTest(true);
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $past = time() - 5 * DAYSECS;

        $cmids = [];
        for ($i = 0; $i < 3; $i++) {
            $cmids[] = $generator->create_module('assign', ['course' => $course->id, 'duedate' => $past])->cmid;
        }
        $cmids[] = $generator->create_module('quiz', ['course' => $course->id, 'timeclose' => $past])->cmid;
        foreach ($cmids as $cmid) {
            $DB->set_field('course_modules', 'added', $past - 30 * DAYSECS, ['id' => $cmid]);
        }

        $result = (new f12_deadline_panic())->calculate($course->id, 42);
        $this->assertSame(4, $this->input($result, 'deadlines'));
        $this->assertEqualsWithDelta(1.0, $this->input($result, 'B'), 0.001);
        $this->assertEqualsWithDelta(0.0, $this->input($result, 'C'), 0.001);

        $DB->set_field('course_modules', 'added', $past - DAYSECS, ['id' => $cmids[0]]);
        $result = (new f12_deadline_panic())->calculate($course->id, 42);
        $this->assertEqualsWithDelta(0.25, $this->input($result, 'C'), 0.001);
    }

    /**
     * Repeated attempts and late submissions raise C; without data or in structural mode C is not measured.
     */
    public function test_f02_retry_and_delay_signal(): void {
        global $DB;
        $this->resetAfterTest(true);
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $students = [
            $generator->create_and_enrol($course, 'student'),
            $generator->create_and_enrol($course, 'student'),
        ];
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $quiz = $generator->create_module('quiz', ['course' => $course->id]);
        $assign = $generator->create_module('assign', ['course' => $course->id, 'duedate' => time() - 3 * DAYSECS]);

        // Quiz and assignment without any resource: A = 1 and B = 1.
        $result = (new f02_didactic_bottlenecks())->calculate($course->id, 42);
        $this->assertSame('-', $this->input($result, 'C'));
        $this->assertSame(100, $result['score']);

        $uniqueid = 1000;
        $attempt = function (int $userid, int $number, int $preview = 0) use ($DB, $quiz, &$uniqueid): void {
            $DB->insert_record('quiz_attempts', (object)[
                'quiz' => $quiz->id, 'userid' => $userid, 'attempt' => $number, 'uniqueid' => $uniqueid++,
                'layout' => '', 'currentpage' => 0, 'preview' => $preview, 'state' => 'finished',
                'timestart' => time() - 60, 'timefinish' => time() - 30, 'timemodified' => time() - 30,
                'timecheckstate' => 0, 'sumgrades' => null,
            ]);
        };
        $attempt($students[0]->id, 1);
        $attempt($students[0]->id, 2);
        $attempt($students[1]->id, 1);
        $attempt($teacher->id, 1);
        $attempt($teacher->id, 2);

        // One of two students needed a second attempt; the teacher does not count.
        $result = (new f02_didactic_bottlenecks())->calculate($course->id, 42);
        $this->assertEqualsWithDelta(0.5, $this->input($result, 'C'), 0.001);

        foreach ($students as $i => $student) {
            $DB->insert_record('assign_submission', (object)[
                'assignment' => $assign->id, 'userid' => $student->id, 'timecreated' => time() - DAYSECS,
                'timemodified' => time() - DAYSECS, 'status' => 'submitted', 'groupid' => 0, 'attemptnumber' => 0, 'latest' => 1,
            ]);
        }
        $DB->insert_record('assign_user_flags', (object)[
            'userid' => $students[1]->id, 'assignment' => $assign->id, 'extensionduedate' => time() + DAYSECS,
        ]);

        // Retries: 1 of 4 pairs. Late: 1 of 2, the other student has an extension.
        $result = (new f02_didactic_bottlenecks())->calculate($course->id, 42);
        $this->assertEqualsWithDelta((0.25 + 0.5) / 2, $this->input($result, 'C'), 0.001);
        $this->assertSame((int)round(100 * (0.75 + 0.25 * 0.375)), $result['score']);

        course_settings::save_mode($course->id, analysis_mode::MODE_STRUCTURAL);
        $result = (new f02_didactic_bottlenecks())->calculate($course->id, 42);
        $this->assertSame('-', $this->input($result, 'C'));
        $this->assertSame(100, $result['score']);
    }
}
