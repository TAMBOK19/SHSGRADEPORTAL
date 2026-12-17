<?php
declare(strict_types=1);

/**
 * PHP port of backend/src/db/portalBootstrap.ts.
 *
 * Runs after the schema is installed:
 *  - always links existing "student" portal users to a students row,
 *  - when demo seeding is enabled, inserts the showcase terms, faculty,
 *    sections, subjects, schedules, grades, attendance, coursework and
 *    student portal demo data.
 */
final class Bootstrap
{
    public static function run(bool $demoSeedingEnabled): void
    {
        // ── 4. Seed Academic Terms if empty ───────────────────────────────────
        if ($demoSeedingEnabled) {
            $termCount = (int) Db::value('SELECT COUNT(*) FROM academic_terms');
            if ($termCount === 0) {
                Db::run(
                    'INSERT INTO academic_terms (academic_year, semester, name, start_date, end_date, grading_periods, status, is_current) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    ['2026-2027', '1st Semester', 'A.Y. 2026-2027 • 1st Semester', '2026-06-15', '2026-10-31', '["Midterm","Final Term"]', 'Active', 1]
                );
                Db::run(
                    'INSERT INTO academic_terms (academic_year, semester, name, start_date, end_date, grading_periods, status, is_current) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    ['2026-2027', '2nd Semester', 'A.Y. 2026-2027 • 2nd Semester', '2026-11-02', '2027-03-31', '["3rd Quarter","4th Quarter"]', 'Upcoming', 0]
                );
            }
        }

        // ── 5. Seed Faculty Users (Approved + Pending for Admin Approval) ─────
        $teacherCount = (int) Db::value("SELECT COUNT(*) FROM users WHERE role = 'teacher'");
        if ($demoSeedingEnabled && $teacherCount === 0) {
            $demoPassword = (string) Config::get('demo_teacher_password', '');
            if (js_strlen($demoPassword) < 12) {
                throw new RuntimeException('DEMO_TEACHER_PASSWORD must be set to at least 12 characters when demo seeding is enabled.');
            }
            $hash = password_hash($demoPassword, PASSWORD_BCRYPT, ['cost' => 12]);
            $teachers = [
                ['prof.hiolin', 'joean.hiolin@zppsu.edu.ph', 'Hiolin, Joean Mark B.', 'Approved', 'FAC-2024-018', 'STEM', 'Software Engineering & Computing', 10],
                ['prof.lim', 'arnold.lim@zppsu.edu.ph', 'Prof. Arnold C. Lim, MAT', 'Approved', 'FAC-2023-009', 'GAS', 'Social Sciences & Humanities', 10],
                ['engr.fabian', 'jomar.fabian@zppsu.edu.ph', 'Engr. Jomar T. Fabian, MSIT', 'Approved', 'FAC-2022-004', 'TVL', 'Information & Communications Technology', 12],
                ['ms.santos.faculty', 'clarissa.santos@zppsu.edu.ph', 'Prof. Clarissa M. Santos', 'Pending', 'FAC-2026-101', 'STEM', 'General Mathematics & Pre-Calculus', 10],
                ['mr.torres.faculty', 'rafael.torres@zppsu.edu.ph', 'Engr. Rafael D. Torres', 'Pending', 'FAC-2026-102', 'TVL', 'Computer Systems Servicing', 10],
            ];
            foreach ($teachers as $t) {
                Db::run(
                    "INSERT IGNORE INTO users (username, email, password_hash, role, full_name, account_status, employee_id, department, specialization, max_subjects)
                     VALUES (?, ?, ?, 'teacher', ?, ?, ?, ?, ?, ?)",
                    [$t[0], $t[1], $hash, $t[2], $t[3], $t[4], $t[5], $t[6], $t[7]]
                );
            }
        }

        // ── 6. Seed Academic Sections if empty ────────────────────────────────
        $strands = Db::all('SELECT id, code FROM strands');
        $strandMap = [];
        foreach ($strands as $s) {
            $strandMap[$s['code']] = (int) $s['id'];
        }

        $sectionCount = (int) Db::value('SELECT COUNT(*) FROM academic_sections');
        if ($demoSeedingEnabled && $sectionCount === 0 && count($strands) > 0) {
            $teachers = Db::all("SELECT id, department FROM users WHERE role = 'teacher' AND account_status = 'Approved'");
            $rooms = Db::all('SELECT id, assigned_section, room_number FROM rooms');

            $findTeacher = static function (string $dept) use ($teachers) {
                foreach ($teachers as $t) {
                    if (($t['department'] ?? null) === $dept) {
                        return (int) $t['id'];
                    }
                }
                return isset($teachers[0]) ? (int) $teachers[0]['id'] : null;
            };
            $findRoom = static function (string $hint) use ($rooms) {
                $needle = mb_strtolower($hint, 'UTF-8');
                foreach ($rooms as $r) {
                    if (str_contains(mb_strtolower((string) ($r['assigned_section'] ?? ''), 'UTF-8'), $needle)) {
                        return (int) $r['id'];
                    }
                }
                return null;
            };

            $sectionSpecs = [
                ['11-Archimedes', 11, 'GAS', 'Archimedes'],
                ['11-Galileo', 11, 'GAS', 'Galileo'],
                ['GAS-11A', 11, 'GAS', 'Archimedes'],
                ['12-Newton', 12, 'GAS', 'Newton'],
                ['12-Pascal', 12, 'GAS', 'Pascal'],
                ['11-Einstein', 11, 'STEM', 'Einstein'],
                ['11-Curie', 11, 'STEM', 'Curie'],
                ['12-Hawking', 12, 'STEM', 'Hawking'],
                ['12-Darwin', 12, 'STEM', 'Darwin'],
                ['11-Turing', 11, 'TVL', 'Turing'],
                ['11-Babbage', 11, 'TVL', 'Babbage'],
                ['12-Lovelace', 12, 'TVL', 'Lovelace'],
                ['12-Jobs', 12, 'TVL', 'Jobs'],
            ];
            foreach ($sectionSpecs as [$name, $gl, $code, $roomHint]) {
                $sId = $strandMap[$code] ?? (int) $strands[0]['id'];
                Db::run(
                    "INSERT IGNORE INTO academic_sections (name, grade_level, strand_id, academic_year, adviser_id, room_id, max_capacity, status)
                     VALUES (?, ?, ?, '2026-2027', ?, ?, 45, 'Active')",
                    [$name, $gl, $sId, $findTeacher($code), $findRoom($roomHint)]
                );
            }
        }

        // ── 7. Ensure student users link to a real student record ─────────────
        $studentUsers = Db::all("SELECT id, username, email, full_name, student_record_id FROM users WHERE role = 'student'");
        foreach ($studentUsers as $su) {
            if (!empty($su['student_record_id'])) {
                continue;
            }
            $st = Db::get('SELECT id FROM students WHERE email = ?', [$su['email']]);
            if (!$st && count($strands) > 0) {
                $stemId = $strandMap['STEM'] ?? (int) $strands[0]['id'];
                $cleanedName = preg_replace('/\(.*\)/', '', (string) $su['full_name']);
                $cleanedName = js_trim((string) $cleanedName);
                $parts = preg_split('/\s+/', $cleanedName) ?: [];
                $parts = array_values(array_filter($parts, static fn($p) => $p !== ''));
                $firstName = $parts[0] ?? (string) $su['username'];
                $lastName = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : 'Student';
                $studentCode = '2026-' . str_pad((string) (2400 + (int) $su['id']), 4, '0', STR_PAD_LEFT);
                $newId = Db::insert(
                    "INSERT INTO students (student_id, first_name, last_name, gender, grade_level, strand_id, section, status, contact_number, email, enrollment_date)
                     VALUES (?, ?, ?, 'Male', 11, ?, '11-Einstein', 'Enrolled', '0917-555-2026', ?, '2026-06-15')",
                    [$studentCode, $firstName, $lastName, $stemId, $su['email']]
                );
                $st = ['id' => $newId];
            }
            if ($st) {
                Db::run('UPDATE users SET student_record_id = ? WHERE id = ?', [$st['id'], $su['id']]);
            }
        }

        // ── 8. Seed Subjects, Schedules, Grades, Attendance & Student Data ────
        $subjectCount = (int) Db::value('SELECT COUNT(*) FROM subjects');
        if (!$demoSeedingEnabled || $subjectCount !== 0 || count($strands) === 0) {
            return;
        }

        $firstTeacher = Db::get("SELECT id FROM users WHERE role = 'teacher' ORDER BY id LIMIT 1");
        $hiolinRow = Db::get("SELECT id FROM users WHERE username = 'prof.hiolin'");
        $hiolin = $hiolinRow['id'] ?? ($firstTeacher['id'] ?? null);
        $limRow = Db::get("SELECT id FROM users WHERE username = 'prof.lim'");
        $lim = $limRow['id'] ?? $hiolin;
        $fabianRow = Db::get("SELECT id FROM users WHERE username = 'engr.fabian'");
        $fabian = $fabianRow['id'] ?? $hiolin;

        $gasId = $strandMap['GAS'] ?? (int) $strands[0]['id'];
        $stemId = $strandMap['STEM'] ?? (int) $strands[0]['id'];
        $tvlId = $strandMap['TVL'] ?? (int) $strands[0]['id'];
        if ($hiolin !== null) {
            $hiolin = (int) $hiolin;
        }
        if ($lim !== null) {
            $lim = (int) $lim;
        }
        if ($fabian !== null) {
            $fabian = (int) $fabian;
        }

        $subSpecs = [
            ['CSPC 101', 'Software Engineering & Systems Design', 11, 'GAS-11A', $hiolin, $gasId, 'Applied', 'Introduction to software lifecycles, requirements analysis, and agile project workflows.'],
            ['ITPC 106', 'Integrative Programming & Technologies', 11, 'GAS-11A', $fabian, $gasId, 'Applied', 'Practical programming, API integration, and modular web engineering.'],
            ['GEN-MATH', 'General Mathematics & Statistics', 11, 'GAS-11A', $lim, $gasId, 'Core', 'Functions, rational equations, business mathematics, and logic.'],
            ['EMP-TECH', 'Empowerment Technologies (ICT)', 11, '11-Einstein', $fabian, $stemId, 'Applied', 'ICT tools, productivity software, web platforms, and collaborative digital design.'],
            ['PRE-CALC', 'Pre-Calculus & Analytical Geometry', 11, '11-Einstein', $hiolin, $stemId, 'Specialized', 'Conic sections, series, trigonometry, and analytic geometry for STEM.'],
            ['OR-COMM', 'Oral Communication in Context', 11, '11-Archimedes', $lim, $gasId, 'Core', 'Effective speech communication, listening comprehension, and public speaking.'],
            ['TVL-PROG', 'Computer Programming (.NET & Web)', 11, '11-Turing', $fabian, $tvlId, 'Specialized', 'Full-stack programming fundamentals and database design for TVL-ICT.'],
        ];

        $createdSubjectIds = [];
        foreach ($subSpecs as [$code, $name, $yl, $section, $teacherId, $strandId, $stype, $desc]) {
            $newId = Db::insert(
                "INSERT INTO subjects (code, name, term, year_level, section, status, teacher_id, academic_year, semester, max_students, strand_id, units, subject_type, description)
                 VALUES (?, ?, '1st Semester', ?, ?, 'Active', ?, '2026-2027', '1st Semester', 45, ?, 1.0, ?, ?)",
                [$code, $name, $yl, $section, $teacherId, $strandId, $stype, $desc]
            );
            $createdSubjectIds[] = [
                'id' => $newId,
                'code' => $code,
                'section' => $section,
                'teacherId' => $teacherId,
                'strandId' => $strandId,
            ];
        }

        // Schedules across Monday-Saturday so Today's Schedule & Clock-In always have realistic entries
        $weekdays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $insertSched = static function (array $sub, string $day, string $start, string $end, string $room, string $type, ?string $reason): void {
            Db::run(
                "INSERT INTO schedules (subject_id, day, time_start, time_end, room, section, status, notify_students, teacher_id, schedule_type, override_reason)
                 VALUES (?, ?, ?, ?, ?, ?, 'Active', 1, ?, ?, ?)",
                [$sub['id'], $day, $start, $end, $room, $sub['section'], $sub['teacherId'], $type, $reason]
            );
        };
        foreach ($createdSubjectIds as $sub) {
            if ($sub['code'] === 'CSPC 101') {
                $insertSched($sub, 'Monday', '08:00', '09:30', 'ACAD-101', 'Regular', null);
                $insertSched($sub, 'Wednesday', '08:00', '09:30', 'ACAD-101', 'Regular', null);
                $insertSched($sub, 'Friday', '08:00', '09:30', 'ACAD-101', 'Cancelled', 'Class session is suspended or cancelled.');
            } elseif ($sub['code'] === 'ITPC 106') {
                $insertSched($sub, 'Tuesday', '10:00', '11:30', 'TVL-201', 'Regular', null);
                $insertSched($sub, 'Thursday', '10:00', '11:30', 'TVL-201', 'Regular', null);
                $insertSched($sub, 'Saturday', '09:00', '10:30', 'TVL-201', 'Rescheduled', 'Laboratory make-up session');
            } elseif ($sub['code'] === 'GEN-MATH') {
                $insertSched($sub, 'Monday', '13:00', '14:30', 'ACAD-102', 'Regular', null);
                $insertSched($sub, 'Thursday', '13:00', '14:30', 'ACAD-102', 'Regular', null);
                $insertSched($sub, 'Friday', '13:00', '14:30', 'ACAD-102', 'Regular', null);
            } else {
                $d1 = $weekdays[$sub['id'] % 5];
                $d2 = $weekdays[($sub['id'] + 2) % 5];
                $insertSched($sub, $d1, '09:30', '11:00', 'ACAD-103', 'Regular', null);
                $insertSched($sub, $d2, '14:00', '15:30', 'ACAD-103', 'Regular', null);
            }
        }

        // Enroll students into subjects (by matching section, plus first few students in same strand)
        $allStudents = Db::all('SELECT id, strand_id, grade_level, section FROM students');
        foreach ($createdSubjectIds as $sub) {
            $matching = [];
            $strandFallback = [];
            foreach ($allStudents as $st) {
                if ($st['section'] === $sub['section']) {
                    $matching[] = $st;
                }
                if ((int) $st['strand_id'] === (int) $sub['strandId'] && (int) $st['grade_level'] === 11 && count($strandFallback) < 10) {
                    $strandFallback[] = $st;
                }
            }
            $pool = count($matching) >= 5 ? $matching : array_merge($matching, $strandFallback);
            $seen = [];
            foreach ($pool as $st) {
                $sid = (int) $st['id'];
                if (isset($seen[$sid])) {
                    continue;
                }
                $seen[$sid] = true;
                Db::run(
                    "INSERT IGNORE INTO subject_enrollments (subject_id, student_id, status) VALUES (?, ?, 'Enrolled')",
                    [$sub['id'], $sid]
                );
            }
        }

        // Also make sure all linked student portal users have subjects in GAS-11A / 11-Einstein
        foreach ($studentUsers as $su) {
            $uRow = Db::get('SELECT student_record_id FROM users WHERE id = ?', [$su['id']]);
            if (!$uRow || empty($uRow['student_record_id'])) {
                continue;
            }
            $stInfo = Db::get('SELECT section, strand_id FROM students WHERE id = ?', [$uRow['student_record_id']]);
            if (!$stInfo) {
                continue;
            }
            $subsToJoin = [];
            foreach ($createdSubjectIds as $s) {
                if ($s['section'] === $stInfo['section'] || (int) $s['strandId'] === (int) $stInfo['strand_id']) {
                    $subsToJoin[] = $s;
                }
            }
            $subsToJoin = array_slice($subsToJoin, 0, 3);
            foreach ($subsToJoin as $sub) {
                Db::run(
                    "INSERT IGNORE INTO subject_enrollments (subject_id, student_id, status) VALUES (?, ?, 'Enrolled')",
                    [$sub['id'], $uRow['student_record_id']]
                );
            }
        }

        // Seed Grade Periods & Grade Components & realistic Scores
        $componentTemplates = [
            ['Written Work', 20, 100],
            ['Quiz', 15, 50],
            ['Performance Task', 25, 100],
            ['Project', 20, 100],
            ['Midterm Exam', 10, 100],
            ['Attendance', 10, 100],
        ];

        foreach ($createdSubjectIds as $sub) {
            $p1 = Db::insert("INSERT INTO grade_periods (subject_id, name, weight, status) VALUES (?, 'Midterm', 50, 'Complete')", [$sub['id']]);
            $p2 = Db::insert("INSERT INTO grade_periods (subject_id, name, weight, status) VALUES (?, 'Final Term', 50, 'Complete')", [$sub['id']]);

            $enrolled = Db::all('SELECT student_id FROM subject_enrollments WHERE subject_id = ?', [$sub['id']]);

            foreach ($componentTemplates as [$cName, $cWeight, $cMax]) {
                $comp1 = Db::insert(
                    'INSERT INTO grade_components (period_id, name, weight, max_score) VALUES (?, ?, ?, ?)',
                    [$p1, $cName, $cWeight, $cMax]
                );
                Db::insert(
                    'INSERT INTO grade_components (period_id, name, weight, max_score) VALUES (?, ?, ?, ?)',
                    [$p2, $cName, $cWeight, $cMax]
                );

                foreach ($enrolled as $idx => $en) {
                    $studentId = (int) $en['student_id'];
                    $ratio = 0.72 + (((($studentId * 7 + $sub['id'] * 11 + $idx * 3 + js_strlen($cName)) % 25)) / 100);
                    $raw = floor($cMax * min(0.98, $ratio) * 10 + 0.5) / 10;
                    Db::run(
                        'INSERT INTO scores (component_id, student_id, score, remarks) VALUES (?, ?, ?, ?)',
                        [$comp1, $studentId, $raw, ($raw / $cMax) >= 0.75 ? 'Passing' : 'Needs Review']
                    );
                }
            }
        }

        // Seed Attendance logs across recent dates
        $pastDates = ['2026-11-12', '2026-11-13', '2026-11-19', '2026-11-26', '2026-11-27', '2026-12-03'];
        foreach (array_slice($createdSubjectIds, 0, 4) as $sub) {
            $enrolled = Db::all('SELECT student_id FROM subject_enrollments WHERE subject_id = ?', [$sub['id']]);
            foreach ($enrolled as $en) {
                $studentId = (int) $en['student_id'];
                foreach ($pastDates as $i => $d) {
                    $mod = ($studentId + $i + $sub['id']) % 5;
                    $status = $mod === 0 ? 'Absent' : ($mod === 1 ? 'Tardy' : 'Present');
                    $clock = $status === 'Present' ? '08:02 AM' : ($status === 'Tardy' ? '08:19 AM' : '—');
                    Db::run(
                        "INSERT INTO attendance (subject_id, student_id, date, status, remarks, teacher_id, clock_in_time, source)
                         VALUES (?, ?, ?, ?, ?, ?, ?, 'Faculty')",
                        [$sub['id'], $studentId, $d, $status, $status === 'Tardy' ? 'Arrived within grace period' : null, $sub['teacherId'], $clock]
                    );
                }
            }
        }

        // Seed Announcements & Coursework
        $firstSub = $createdSubjectIds[0];
        $secondSub = $createdSubjectIds[1] ?? $firstSub;
        $adminRow = Db::get("SELECT id FROM users WHERE role IN ('admin', 'administrator') ORDER BY id LIMIT 1");
        $defaultAuthorId = $adminRow['id'] ?? $firstSub['teacherId'];
        $insertAnn = static function (?int $subjectId, $authorId, string $title, string $content, string $category, ?string $dueDate, string $section): void {
            Db::run(
                "INSERT INTO announcements (subject_id, author_id, title, content, category, due_date, section, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'Active')",
                [$subjectId, $authorId, $title, $content, $category, $dueDate, $section]
            );
        };
        $insertAnn($firstSub['id'], $firstSub['teacherId'], 'System Requirements Specification (SRS) Draft', 'Submit your team SRS document covering functional and non-functional requirements for the SHS project.', 'Tasks & Requirements', '2026-12-10', $firstSub['section']);
        $insertAnn($secondSub['id'], $secondSub['teacherId'], 'REST API Lab Exercise #3', 'Complete the CRUD endpoint validation activity and upload your test screenshots.', 'Tasks & Requirements', '2026-12-12', $secondSub['section']);
        $insertAnn(null, $defaultAuthorId, 'SHS Midterm Consultation & Academic Advisory Week', 'Students with pending requirements or attendance warnings are advised to coordinate with their subject advisers.', 'Notices & Updates', null, 'All Sections');
        $insertAnn($firstSub['id'], $firstSub['teacherId'], 'Friday Class Advisory — CSPC 101', 'Regular session is suspended for Friday departmental faculty calibration. Attendance is exempted.', 'Schedule Advisory', '2026-12-04', $firstSub['section']);

        // Seed Student Tasks, Notifications, Peer Reviewers, Teams, Freedom Wall
        foreach ($studentUsers as $su) {
            Db::run(
                'INSERT INTO student_tasks (user_id, title, due_date, priority, completed) VALUES (?, ?, ?, ?, ?)',
                [$su['id'], 'Review Software Engineering UML diagrams', '2026-12-06', 'High', 0]
            );
            Db::run(
                'INSERT INTO student_tasks (user_id, title, due_date, priority, completed) VALUES (?, ?, ?, ?, ?)',
                [$su['id'], 'Complete Integrative Programming quiz notes', '2026-12-08', 'Normal', 0]
            );
            Db::run(
                'INSERT INTO notifications (user_id, title, message, type, link_tab) VALUES (?, ?, ?, ?, ?)',
                [$su['id'], 'Welcome to MyStudent Portal', 'Your SHS schedule, grades, and attendance tools are now live.', 'info', 'student-dashboard']
            );
            Db::run(
                'INSERT INTO notifications (user_id, title, message, type, link_tab) VALUES (?, ?, ?, ?, ?)',
                [$su['id'], 'New Coursework Posted', 'System Requirements Specification (SRS) Draft is due on Dec 10, 2026.', 'warning', 'student-todo']
            );
        }

        $studentUserAuthor = $studentUsers[0]['id'] ?? $defaultAuthorId;
        Db::run(
            'INSERT INTO peer_reviewers (subject_id, author_user_id, title, topic, summary, helpful_count) VALUES (?, ?, ?, ?, ?, ?)',
            [$firstSub['id'], $studentUserAuthor, 'SDLC & Agile Scrum Quick Sheet', 'Software Process Models', 'Concise breakdown of Waterfall vs Iterative vs Scrum ceremonies, sprints, and backlog grooming for Midterm prep.', 14]
        );
        Db::run(
            'INSERT INTO peer_reviewers (subject_id, author_user_id, title, topic, summary, helpful_count) VALUES (?, ?, ?, ?, ?, ?)',
            [$secondSub['id'], $studentUserAuthor, 'HTTP Status Codes & REST Best Practices', 'Web APIs', '200 OK, 201 Created, 400 Bad Request, 401 Unauthorized, 403 Forbidden, and 404 Not Found cheat sheet.', 9]
        );

        $tgId = Db::insert(
            "INSERT INTO team_groups (name, subject_id, description, status, teacher_id) VALUES (?, ?, ?, 'Active', ?)",
            ['Alpha Systems Builders', $firstSub['id'], 'Capstone software requirements & architecture group', $firstSub['teacherId']]
        );
        $enrolledFirst = Db::all('SELECT student_id FROM subject_enrollments WHERE subject_id = ? LIMIT 4', [$firstSub['id']]);
        foreach ($enrolledFirst as $idx => $en) {
            Db::run(
                'INSERT INTO team_members (team_id, student_id, role) VALUES (?, ?, ?)',
                [$tgId, $en['student_id'], $idx === 0 ? 'Team Lead' : 'Member']
            );
        }

        $fwCount = (int) Db::value('SELECT COUNT(*) FROM freedom_wall');
        if ($fwCount === 0) {
            Db::run(
                'INSERT INTO freedom_wall (poster_id, content, is_anonymous, subject_id) VALUES (?, ?, 0, ?)',
                [$hiolin, 'Good luck to all Grade 11 and Grade 12 SHS students on your upcoming Midterm projects! Drop by the Faculty Lounge during consultation hours if you need help.', $firstSub['id']]
            );
            Db::run(
                'INSERT INTO freedom_wall (poster_id, content, is_anonymous, subject_id) VALUES (?, ?, 1, NULL)',
                [$studentUserAuthor, 'Shoutout to our classmates sharing reviewers for Pre-Calculus and Software Engineering!']
            );
        }
    }

    /** Backwards-compatible entry point used by older callers/tools. */
    public static function demoDefaults(): void
    {
        self::run(true);
    }
}
