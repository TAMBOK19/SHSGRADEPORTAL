<?php
declare(strict_types=1);

/**
 * ZPPSU SHS Portal - optional demo seed tool (CLI only).
 *
 * Mirrors backend/src/db/seed.ts: resets all portal tables and re-creates the
 * GAS / STEM / TVL showcase dataset (135 students, campus map, demo teachers,
 * subjects, schedules, grades, attendance, coursework, tasks, etc.).
 *
 * Usage (from the api/ directory):
 *   php tools/seed.php
 *
 * Requirements:
 *   - env (APP_ENV/NODE_ENV) must not be "production" unless
 *     allow_demo_seed_in_production is true (ENABLE_DEMO_SEED=true as well).
 *   - demo_admin_password and demo_teacher_password (>= 12 chars) must be set
 *     in config.php or via DEMO_ADMIN_PASSWORD / DEMO_TEACHER_PASSWORD env vars.
 *
 * WARNING: this deletes all existing portal data.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'This tool can only be run from the command line.';
    exit(1);
}

require __DIR__ . '/../src/bootstrap.php';

try {
    Config::load();
    if (!Config::isDemoSeedingEnabled()) {
        throw new RuntimeException(
            'Demo seeding is disabled. Set enable_demo_seed=true (ENABLE_DEMO_SEED=true) and use a non-production environment, or set allow_demo_seed_in_production=true.'
        );
    }
    $adminPassword = (string) Config::get('demo_admin_password', '');
    $teacherPassword = (string) Config::get('demo_teacher_password', '');
    if (js_strlen($adminPassword) < 12) {
        throw new RuntimeException('DEMO_ADMIN_PASSWORD must be set to at least 12 characters when demo seeding is enabled.');
    }
    if (js_strlen($teacherPassword) < 12) {
        throw new RuntimeException('DEMO_TEACHER_PASSWORD must be set to at least 12 characters when demo seeding is enabled.');
    }

    echo "--- Initializing ZPPSU SHS Database ---\n";
    Db::init();

    echo "Clearing existing records for fresh strand configuration...\n";
    $tables = [
        'announcement_submissions', 'announcements', 'course_feedback', 'peer_reviewers',
        'student_tasks', 'notifications', 'freedom_wall', 'acknowledgments',
        'team_members', 'team_groups', 'absence_requests', 'scores',
        'grade_components', 'grade_periods', 'attendance', 'schedules',
        'subject_enrollments', 'subjects', 'academic_sections', 'academic_terms',
        'audit_logs', 'students', 'rooms', 'locations', 'strands', 'users',
    ];
    foreach ($tables as $table) {
        Db::run('DELETE FROM ' . $table);
    }

    echo "Seeding initial administrators...\n";
    $adminHash = password_hash($adminPassword, PASSWORD_BCRYPT, ['cost' => 12]);
    $insertUser = static function (string $username, string $email, string $hash, string $role, string $fullName): void {
        Db::run(
            'INSERT INTO users (username, email, password_hash, role, full_name) VALUES (?, ?, ?, ?, ?)',
            [$username, $email, $hash, $role, $fullName]
        );
    };
    $insertUser('admin', 'admin@zppsu.edu.ph', $adminHash, 'admin', 'Engr. Rogelio S. Martinez (SHS Administrator)');
    $insertUser('principal', 'principal@zppsu.edu.ph', $adminHash, 'admin', 'Dr. Maria Elena Santos, EdD (SHS Principal)');

    echo "Seeding SHS strands (GAS, STEM, TVL)...\n";
    $strands = [
        ['GAS', 'General Academic Strand', 'Academic Track', 'Designed for students exploring broad-based interdisciplinary curriculum in social sciences, humanities, management, education, and pre-law degree programs.', 'Prof. Arnold C. Lim, MAT', '#991b1b', 'Education, Pre-Law, Public Governance, Business Administration, Psychology, Mass Communication, Liberal Arts'],
        ['STEM', 'Science, Technology, Engineering, and Mathematics', 'Academic Track', 'Rigorous academic pathway emphasizing advanced mathematics, biology, chemistry, physics, research methodology, robotics, and scientific computation.', 'Engr. Maria Elena Santos, M.Eng', '#0284c7', 'Civil/Mechanical/Electrical Engineering, Computer Science, Architecture, Medicine, Data Science, Biotechnology'],
        ['TVL', 'Technical-Vocational-Livelihood Track', 'Technical-Vocational-Livelihood (TVL) Track', 'Specialized competency-based hands-on training focusing on Information & Communications Technology (ICT), Computer Systems Servicing, Industrial Arts, and Home Economics.', 'Engr. Jomar T. Fabian, MSIT', '#d97706', 'Computer Systems Servicing, Software Development, Network Engineering, Culinary Arts, Technical Support, Electrical Installation'],
    ];
    foreach ($strands as $s) {
        Db::run(
            'INSERT INTO strands (code, name, track, description, coordinator, color, active, target_careers) VALUES (?, ?, ?, ?, ?, ?, 1, ?)',
            $s
        );
    }

    echo "Seeding campus buildings / locations...\n";
    $locations = [
        ['SHS Academic Hall (Building A)', 'BLD-ACAD', 'Academic', 'Three-story academic building housing GAS & STEM lecture classrooms, departmental faculty lounges, and smart seminar rooms.', 120, 100, 240, 140, '#991b1b', 3],
        ['Tech-Voc Innovation Building (Building B)', 'BLD-TVL', 'Tech-Voc', 'Three-story technical building equipped with state-of-the-art TVL computer labs, network testing bays, commercial kitchens, and livelihood workshops.', 420, 100, 240, 140, '#d97706', 3],
        ['SHS Administration & Executive Hall (Building C)', 'BLD-ADMIN', 'Administration', 'Central administrative facility hosting the Principal’s Office, Registrar, Guidance & Counseling Office, and Health Services Clinic.', 120, 300, 200, 130, '#0f766e', 2],
        ['Learning Resource Center & Library (Building D)', 'BLD-LRC', 'Student Services', 'Two-story modern knowledge hub containing the SHS Central Library, e-Resource kiosks, research cubicles, and Audio-Visual Hall (AVR).', 380, 300, 190, 130, '#0284c7', 2],
        ['Student Activity Center & Gymnasium', 'BLD-GYM', 'Recreation', 'Multi-purpose covered gymnasium and varsity court for school assemblies, cultural events, sports meets, and physical education.', 620, 280, 220, 160, '#7f1d1d', 1],
        ['Food Pavilion & Student Plaza', 'BLD-CANTEEN', 'Amenity', 'Spacious school cafeteria, cooperative snack counter, and open-air sheltered quadrangle study booths.', 700, 100, 160, 140, '#16a34a', 1],
    ];
    foreach ($locations as $loc) {
        Db::run(
            'INSERT INTO locations (name, code, category, description, map_x, map_y, width, height, color, floors_count) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            $loc
        );
    }

    echo "Seeding campus rooms...\n";
    $rooms = [
        ['ADM-101', 'Office of the SHS Principal', 3, 1, 'Principal Office', 15, 'Executive office of the Senior High School Principal. Open for academic inquiries, official endorsements, and administrative concerns.', 'Enter through Main Campus Gate, proceed 35m north along the main pergola. Enter Building C (Admin Hall) ground floor. Turn right past the information desk.', 'Immediately on the right wing of the central administrative reception desk.', 'All Strands', 'Executive', 'Dr. Maria Elena Santos, EdD (SHS Principal)', 1, 'Available', 130, 310, 80, 50],
        ['ADM-102', 'SHS Registrar & Records Office', 3, 1, 'Administrative', 20, 'Official student registration, transcript issuance, enrollment validation, and certificate authentication counter.', 'From Main Gate, walk 35m forward into Building C (Admin Hall). Located on the ground floor directly facing the reception counter.', 'Directly in front of the lobby entrance turnstiles.', 'All Strands', 'Registrar', 'Mr. Noel G. Perez (Head Registrar)', 1, 'Available', 220, 310, 85, 50],
        ['ADM-103', 'Guidance & Counseling Center', 3, 1, 'Student Services', 15, 'Safe and confidential guidance office for career counseling, psychological support, and student welfare consultation.', 'Enter Building C (Admin Hall) ground floor, turn left past the administration board.', 'Left corridor from the lobby, Room 103 beside the medical clinic.', 'All Strands', 'Counseling', 'Guidance Counselor Sofia D. Ramos, RGC', 1, 'Available', 130, 370, 80, 50],
        ['ADM-104', 'SHS Health Services Clinic', 3, 1, 'Clinic', 12, 'Campus emergency medical and dental assistance unit equipped with first-aid kits, triage beds, and resting quarters.', 'Enter Building C (Admin Hall) ground floor, proceed to the south corridor.', 'Ground floor, end of the south corridor adjacent to Guidance.', 'All Strands', 'Healthcare', 'Nurse Anthony B. Cruz, RN', 1, 'Available', 220, 370, 85, 50],
        ['LRC-101', 'SHS Central Library & Reading Hall', 4, 1, 'Library', 120, 'Comprehensive multi-disciplinary print library with reading tables, thesis archives, reference stacks, and periodical sections.', 'From Main Gate, walk along Central Walkway past the flagpole. Enter Building D (LRC). The main reading hall spans the entire ground floor.', 'Exit Admin lobby east door, walk across the shaded garden 20m into Building D ground floor.', 'All Strands', 'General Library', 'Ms. Rosalie Mendoza, RL (Chief Librarian)', 1, 'Available', 390, 310, 170, 55],
        ['LRC-201', 'E-Library & Digital Research Hub', 4, 2, 'Library', 60, 'Equipped with 45 high-speed desktop terminals with access to Philippine e-Lib, EBSCOhost, and IEEE academic databases.', 'Enter Building D (LRC), take the stairs to the 2nd floor, turn left into Room 201.', 'Proceed up the circular staircase in the LRC lobby to the 2nd level.', 'All Strands', 'Research', 'Mr. Kevin P. Tan (Digital Archivist)', 1, 'Available', 390, 370, 80, 50],
        ['LRC-202', 'Audio-Visual Center & Conference Room (AVR)', 4, 2, 'Laboratory', 85, 'Acoustically treated auditorium with projection screens and sound system for academic defenses, symposiums, and masterclasses.', 'Enter Building D (LRC), proceed up to the 2nd floor, located right wing.', 'Second floor of LRC, east wing.', 'All Strands', 'Symposium', 'AVR Technician Rommel Diaz', 1, 'Available', 480, 370, 80, 50],
        ['ACAD-101', 'GAS Class - Archimedes (11-A)', 1, 1, 'Classroom', 45, 'Smart classroom for Grade 11 General Academic Strand Section Archimedes. Features digital smartboard and ergonomic lecture seating.', 'From Main Gate, turn northwest towards Building A (Academic Hall). Ground floor, Room 101 on the west wing.', 'Exit Admin building, head north 30m into Academic Hall ground floor, west wing.', 'GAS', 'Grade 11 - Archimedes', 'Prof. Angela T. Gomez (Adviser)', 1, 'Available', 130, 110, 50, 55],
        ['ACAD-102', 'GAS Class - Galileo (11-B)', 1, 1, 'Classroom', 45, 'Classroom for Grade 11 General Academic Strand Section Galileo.', 'Building A (Academic Hall) ground floor, west corridor, Room 102 next to Archimedes.', 'Northwest corridor of Academic Hall ground floor.', 'GAS', 'Grade 11 - Galileo', 'Prof. Mark L. Delos Santos (Adviser)', 1, 'Available', 190, 110, 50, 55],
        ['ACAD-103', 'STEM Class - Einstein (11-A)', 1, 1, 'Classroom', 45, 'Classroom for Grade 11 STEM Section Albert Einstein. Equipped for calculus and physical science lectures.', 'Building A (Academic Hall) ground floor, central corridor east, Room 103.', 'Academic Hall ground floor, central corridor east.', 'STEM', 'Grade 11 - Einstein', 'Engr. Maria Elena Santos (Adviser)', 1, 'Available', 250, 110, 50, 55],
        ['ACAD-104', 'STEM Class - Curie (11-B)', 1, 1, 'Classroom', 45, 'Classroom for Grade 11 STEM Section Marie Curie.', 'Building A (Academic Hall) ground floor, far east wing, Room 104.', 'Academic Hall ground floor, east corner.', 'STEM', 'Grade 11 - Curie', 'Prof. Leandro M. Castro (Adviser)', 1, 'Available', 305, 110, 50, 55],
        ['ACAD-201', 'SHS General Faculty Lounge & Offices', 1, 2, 'Faculty Office', 50, 'Central academic consultation room and workstation hall for SHS academic track teachers and strand coordinators.', 'Enter Building A (Academic Hall), take the main center stairs to the 2nd floor. The faculty room is immediately ahead.', 'Take central stairway to Floor 2, enter double glass doors.', 'All Strands', 'Faculty', 'Prof. Arnold C. Lim (Department Chair)', 1, 'Available', 130, 175, 70, 55],
        ['ACAD-202', 'GAS Class - Newton (12-A)', 1, 2, 'Classroom', 45, 'Classroom for Grade 12 General Academic Strand Section Isaac Newton.', 'Building A (Academic Hall), 2nd floor, west wing corridor, Room 202.', 'Floor 2, west wing adjacent to Faculty Lounge.', 'GAS', 'Grade 12 - Newton', 'Prof. Ronald V. Soriano (Adviser)', 1, 'Available', 210, 175, 45, 55],
        ['ACAD-203', 'GAS Class - Pascal (12-B)', 1, 2, 'Classroom', 45, 'Classroom for Grade 12 General Academic Strand Section Blaise Pascal.', 'Building A (Academic Hall), 2nd floor, Room 203.', 'Floor 2, middle west corridor.', 'GAS', 'Grade 12 - Pascal', 'Prof. Maria Cristina Cruz (Adviser)', 1, 'Available', 260, 175, 45, 55],
        ['ACAD-204', 'STEM Class - Hawking (12-A)', 1, 2, 'Classroom', 45, 'Classroom for Grade 12 STEM Section Stephen Hawking.', 'Building A (Academic Hall), 2nd floor, east wing corridor, Room 204.', 'Floor 2, east wing.', 'STEM', 'Grade 12 - Hawking', 'Prof. Dennis O. Navarro (Adviser)', 1, 'Available', 310, 175, 45, 55],
        ['ACAD-301', 'STEM Class - Darwin (12-B)', 1, 3, 'Classroom', 45, 'Classroom for Grade 12 STEM Section Charles Darwin. Located on 3rd floor adjoining biological sciences lab.', 'Building A (Academic Hall), 3rd floor, west wing corridor, Room 301.', 'Floor 3, west wing.', 'STEM', 'Grade 12 - Darwin', 'Dr. Patricia Nicole Ramos (Adviser)', 1, 'Available', 190, 110, 50, 55],
        ['TVL-101', 'TVL Culinary Arts & Food Preparation Lab', 2, 1, 'Laboratory', 40, 'Industry-standard culinary preparation suite with stainless steel cooking stations, commercial ranges, deep fryers, and sanitation stations.', 'From Main Gate, walk northeast directly toward Building B (Tech-Voc Hall). Ground floor west entrance.', 'Directly on the ground floor west wing of Tech-Voc Innovation Building.', 'TVL', 'Culinary Arts', 'Chef Marco S. Villanueva (Lead Chef Instructor)', 1, 'Available', 430, 110, 55, 55],
        ['TVL-102', 'TVL Bread and Pastry Production Studio', 2, 1, 'Laboratory', 35, 'Baking laboratory equipped with multi-deck convection ovens, spiral mixers, proofing cabinets, and fondant modeling stations.', 'Building B (Tech-Voc Hall), ground floor, Room 102 next to Commercial Kitchen.', 'Ground floor, central laboratory hallway.', 'TVL', 'Bread & Pastry', 'Chef Liza V. Alvarez (Pastry Instructor)', 1, 'Available', 495, 110, 55, 55],
        ['TVL-103', 'TVL Hotel & Tourism Simulation Suite', 2, 1, 'Laboratory', 30, 'Front-office mock reception, suite bedroom simulation, and mock banquet dining setup for hospitality training.', 'Building B (Tech-Voc Hall), ground floor east corridor, Room 103.', 'Ground floor east corridor.', 'TVL', 'Tourism & Hospitality', 'Ms. Patricia Nicole Flores (Instructor)', 1, 'Available', 560, 110, 55, 55],
        ['TVL-201', 'TVL Computer Lab 1 (Software & Web Systems)', 2, 2, 'Laboratory', 45, 'Air-conditioned laboratory with 45 Core i7 workstations configured for Web Development, Python, Java, and Database Systems.', 'Enter Building B, take the central stairs to the 2nd floor. First lab on the west wing.', 'Floor 2, west wing of Tech-Voc Hall.', 'TVL', 'Programming Specialization', 'Engr. Jomar T. Fabian (Lab Supervisor)', 1, 'Available', 430, 175, 55, 55],
        ['TVL-202', 'TVL Computer Lab 2 (Networking & Hardware Servicing)', 2, 2, 'Laboratory', 45, 'Hardware assembly and Cisco networking laboratory equipped with server racks, patch panels, crimping stations, and diagnostic tools.', 'Building B, 2nd floor, Room 202 adjacent to Lab 1.', 'Floor 2, central corridor.', 'TVL', 'Computer Systems Servicing', 'Engr. Dexter G. Ramos (Instructor)', 1, 'Available', 495, 175, 55, 55],
        ['TVL-203', 'TVL Class - Alan Turing (11-A)', 2, 2, 'Classroom', 45, 'Classroom for Grade 11 TVL Section Alan Turing.', 'Building B, 2nd floor east wing, Room 203.', 'Floor 2, east wing.', 'TVL', 'Grade 11 - Turing', 'Prof. Arlene V. Sotto (Adviser)', 1, 'Available', 560, 175, 55, 55],
        ['TVL-204', 'TVL Class - Charles Babbage (11-B)', 2, 2, 'Classroom', 45, 'Classroom for Grade 11 TVL Section Charles Babbage.', 'Building B, 2nd floor east wing, Room 204.', 'Floor 2, east wing next to Turing.', 'TVL', 'Grade 11 - Babbage', 'Prof. Roberto C. Mendoza (Adviser)', 1, 'Available', 625, 175, 55, 55],
        ['TVL-301', 'TVL Class - Ada Lovelace (12-A)', 2, 3, 'Classroom', 45, 'Classroom for Grade 12 TVL Section Ada Lovelace.', 'Building B, 3rd floor west wing, Room 301.', 'Floor 3, west wing.', 'TVL', 'Grade 12 - Lovelace', 'Engr. Jomar T. Fabian (Adviser)', 1, 'Available', 430, 175, 55, 55],
        ['TVL-302', 'TVL Class - Steve Jobs (12-B)', 2, 3, 'Classroom', 45, 'Classroom for Grade 12 TVL Section Steve Jobs.', 'Building B, 3rd floor east wing, Room 302.', 'Floor 3, east wing.', 'TVL', 'Grade 12 - Jobs', 'Engr. Jomar T. Fabian (Adviser)', 1, 'Available', 560, 175, 55, 55],
        ['GYM-101', 'ZPPSU SHS Gymnasium & Athletics Arena', 5, 1, 'Other', 800, 'Spacious covered multi-court with electronic scoreboard, locker rooms, bleachers, and stage for university-wide functions.', 'From Main Gate, follow eastern perimeter lane 90m directly to the Grand Gymnasium entrance.', 'East walkway straight ahead.', 'All Strands', 'Physical Education', 'Coach Reynaldo M. Basa (Sports Director)', 1, 'Available', 630, 290, 200, 140],
        ['CAN-101', 'SHS Canteen & Nutrition Pavilion', 6, 1, 'Other', 250, 'Hygienic campus food service center serving hot balanced meals, refreshments, and cooperative snacks.', 'Walk past Building B toward northeast perimeter. Canteen is visible with outdoor canopy umbrellas.', 'Northeast quadrangle area.', 'All Strands', 'Food Service', 'Ms. Gloria C. Perez (Canteen Manager)', 1, 'Available', 710, 110, 140, 120],
    ];
    foreach ($rooms as $room) {
        Db::run(
            'INSERT INTO rooms (room_number, name, building_id, floor, category, capacity, description, directions_from_gate, directions_from_lobby, assigned_strand, assigned_section, assigned_personnel, is_accessible, status, svg_x, svg_y, svg_width, svg_height)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            $room
        );
    }

    echo "Seeding student enrollment records across GAS, STEM, TVL...\n";
    $insertStudent = static function (string $studentId, string $firstName, string $lastName, string $gender, int $gradeLevel, int $strandId, string $section, string $status, string $contact, string $email, string $enrollmentDate): void {
        Db::run(
            'INSERT INTO students (student_id, first_name, last_name, gender, grade_level, strand_id, section, status, contact_number, email, enrollment_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$studentId, $firstName, $lastName, $gender, $gradeLevel, $strandId, $section, $status, $contact, $email, $enrollmentDate]
        );
    };

    $cohortSpecs = [
        [
            'strandId' => 1,
            'code' => 'GAS',
            'g11Secs' => ['11-Archimedes', '11-Galileo'],
            'g12Secs' => ['12-Newton', '12-Pascal'],
            'students' => [
                ['Juan Carlos', 'Dela Cruz', 'Male', 11, '11-Archimedes', 'Enrolled'],
                ['Maria Sophia', 'Gonzales', 'Female', 11, '11-Archimedes', 'Enrolled'],
                ['Christian Gabriel', 'Santos', 'Male', 11, '11-Archimedes', 'Enrolled'],
                ['Alyssa Nicole', 'Tan', 'Female', 11, '11-Galileo', 'Enrolled'],
                ['Mark Anthony', 'Reyes', 'Male', 11, '11-Galileo', 'Pending'],
                ['Princess Diana', 'Flores', 'Female', 11, '11-Galileo', 'Enrolled'],
                ['Jerome Patrick', 'Villanueva', 'Male', 11, '11-Archimedes', 'Enrolled'],
                ['Bea Samantha', 'Torres', 'Female', 11, '11-Galileo', 'Enrolled'],
                ['Kenneth Joshua', 'Alvarez', 'Male', 12, '12-Newton', 'Enrolled'],
                ['Chloe Danielle', 'Mendoza', 'Female', 12, '12-Newton', 'Enrolled'],
                ['Dave Matthew', 'Aquino', 'Male', 12, '12-Pascal', 'Enrolled'],
                ['Janelle Therese', 'Castillo', 'Female', 12, '12-Pascal', 'Enrolled'],
                ['Vincent Paul', 'Navarro', 'Male', 12, '12-Newton', 'Enrolled'],
                ['Erika Mae', 'Bautista', 'Female', 12, '12-Pascal', 'Enrolled'],
            ],
        ],
        [
            'strandId' => 2,
            'code' => 'STEM',
            'g11Secs' => ['11-Einstein', '11-Curie'],
            'g12Secs' => ['12-Hawking', '12-Darwin'],
            'students' => [
                ['Angelo Rafael', 'Lim', 'Male', 11, '11-Einstein', 'Enrolled'],
                ['Katrina Isabel', 'Soriano', 'Female', 11, '11-Einstein', 'Enrolled'],
                ['Lance Ethan', 'Perez', 'Male', 11, '11-Einstein', 'Enrolled'],
                ['Hannah Patricia', 'Morales', 'Female', 11, '11-Curie', 'Enrolled'],
                ['Dominic John', 'Gomez', 'Male', 11, '11-Curie', 'Pending'],
                ['Andrea Louise', 'Diaz', 'Female', 11, '11-Curie', 'Enrolled'],
                ['Francis Xavier', 'Fernandez', 'Male', 11, '11-Einstein', 'Enrolled'],
                ['Gabrielle Rose', 'Cruz', 'Female', 11, '11-Curie', 'Enrolled'],
                ['Nathaniel David', 'Salazar', 'Male', 12, '12-Hawking', 'Enrolled'],
                ['Mikhaela Jane', 'Ocampo', 'Female', 12, '12-Hawking', 'Enrolled'],
                ['Justin Kyle', 'Mercado', 'Male', 12, '12-Darwin', 'Enrolled'],
                ['Trisha Gail', 'Pascual', 'Female', 12, '12-Darwin', 'Enrolled'],
                ['Marc Daniel', 'Del Rosario', 'Male', 12, '12-Hawking', 'Enrolled'],
                ['Clarisse Anne', 'Tolentino', 'Female', 12, '12-Darwin', 'Enrolled'],
            ],
        ],
        [
            'strandId' => 3,
            'code' => 'TVL',
            'g11Secs' => ['11-Turing', '11-Babbage'],
            'g12Secs' => ['12-Lovelace', '12-Jobs'],
            'students' => [
                ['Karl Cedric', 'Macapagal', 'Male', 11, '11-Turing', 'Enrolled'],
                ['Ashley Joy', 'Evangelista', 'Female', 11, '11-Turing', 'Enrolled'],
                ['Adrian Sean', 'Ramos', 'Male', 11, '11-Turing', 'Enrolled'],
                ['Samira Faye', 'Corpuz', 'Female', 11, '11-Babbage', 'Enrolled'],
                ['Bryan Joseph', 'Valdez', 'Male', 11, '11-Babbage', 'Enrolled'],
                ['Kaye Celine', 'Cortez', 'Female', 11, '11-Babbage', 'Enrolled'],
                ['Neil Patrick', 'Santiago', 'Male', 11, '11-Turing', 'Enrolled'],
                ['Zoe Beatrice', 'Dela Rosa', 'Female', 11, '11-Babbage', 'Pending'],
                ['Ian Christopher', 'Bernardo', 'Male', 12, '12-Lovelace', 'Enrolled'],
                ['Danielle Marie', 'Pineda', 'Female', 12, '12-Lovelace', 'Enrolled'],
                ['Zachary Paul', 'Velasco', 'Male', 12, '12-Jobs', 'Enrolled'],
                ['Lianna Claire', 'Gutierrez', 'Female', 12, '12-Jobs', 'Enrolled'],
                ['Enrico Miguel', 'Miranda', 'Male', 12, '12-Lovelace', 'Enrolled'],
                ['Roxanne Joy', 'Villanueva', 'Female', 12, '12-Jobs', 'Enrolled'],
            ],
        ],
    ];

    $idNum = 1;
    foreach ($cohortSpecs as $cohort) {
        foreach ($cohort['students'] as [$fn, $ln, $g, $gl, $sec, $st]) {
            $studentId = '2026-' . $cohort['code'] . '-' . str_pad((string) $idNum++, 3, '0', STR_PAD_LEFT);
            $emailLocal = strtolower(preg_replace('/\s+/', '', $fn)) . '.' . strtolower(preg_replace('/\s+/', '', $ln));
            $email = $emailLocal . '@student.zppsu.edu.ph';
            $insertStudent($studentId, $fn, $ln, $g, $gl, $cohort['strandId'], $sec, $st, '0917-555-' . str_pad((string) $idNum, 4, '0', STR_PAD_LEFT), $email, '2026-06-15');
        }
    }

    $additionalNames = [
        ['Arvin', 'Mabanta', 'Male'], ['Jasmine', 'Villar', 'Female'],
        ['Gino', 'Salcedo', 'Male'], ['Precious', 'Alcantara', 'Female'],
        ['Renz', 'Dizon', 'Male'], ['Clarissa', 'Buenaventura', 'Female'],
        ['Dexter', 'Calderon', 'Male'], ['Kristine', 'Cabrera', 'Female'],
        ['Gerald', 'Laxamana', 'Male'], ['Hazel', 'Montemayor', 'Female'],
        ['Cedric', 'Samson', 'Male'], ['Monica', 'Peña', 'Female'],
        ['Bryan', 'Valenzuela', 'Male'], ['Angelica', 'Ferrer', 'Female'],
        ['Rowell', 'Tiongson', 'Male'], ['Shiela', 'Lozano', 'Female'],
        ['Marvin', 'Del Castillo', 'Male'], ['Liezel', 'Serrano', 'Female'],
        ['Alvin', 'Panganiban', 'Male'], ['Glenda', 'Castaneda', 'Female'],
        ['Paolo Joaquin', 'De Leon', 'Male'], ['Camille Ann', 'Domingo', 'Female'],
        ['Ethan James', 'Rosales', 'Male'], ['Christine Joy', 'Suarez', 'Female'],
        ['Sean Alexander', 'Padilla', 'Male'], ['Bernadette Mia', 'Arellano', 'Female'],
        ['Marco Luis', 'Ignacio', 'Male'], ['Rhea Camille', 'Soriano', 'Female'],
        ['Rafael Dominic', 'Manalo', 'Male'], ['Mary Grace', 'San Jose', 'Female'],
        ['Gerald Anthony', 'Estrella', 'Male'],
    ];

    $simIdCounter = 100;
    $simTotal = count($additionalNames);
    foreach ($cohortSpecs as $stObj) {
        for ($i = 0; $i < 31; $i++) {
            $simIdCounter++;
            [$fn, $ln, $g] = $additionalNames[$i % $simTotal];
            $gl = $i % 2 === 0 ? 11 : 12;
            $secList = $gl === 11 ? $stObj['g11Secs'] : $stObj['g12Secs'];
            $section = $secList[$i % count($secList)];
            $studentId = '2026-' . $stObj['code'] . '-' . str_pad((string) $simIdCounter, 3, '0', STR_PAD_LEFT);
            $emailLocal = strtolower(preg_replace('/\s+/', '', $fn)) . '.' . strtolower(preg_replace('/\s+/', '', $ln));
            $email = $emailLocal . $i . '@student.zppsu.edu.ph';
            $contact = '09' . random_int(10, 89) . '-555-' . str_pad((string) $simIdCounter, 4, '0', STR_PAD_LEFT);
            $insertStudent($studentId, $fn, $ln . ' (Batch 2026)', $g, $gl, $stObj['strandId'], $section, 'Enrolled', $contact, $email, '2026-06-19');
        }
    }

    // Bootstrap portal academic structure, faculty accounts, subjects, grades, and policies
    Bootstrap::run(true);

    Audit::log('SYSTEM_INIT', 'SYSTEM', '1', 'ZPPSU Senior High School database successfully initialized with GAS, STEM, and TVL academic strands.', 'System', 1);
    echo "--- ZPPSU SHS Database Seed Completed: GAS, STEM, TVL Configured ---\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Seed failed: ' . $e->getMessage() . "\n");
    exit(1);
}
