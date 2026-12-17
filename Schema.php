<?php
declare(strict_types=1);

final class Schema
{
    public static function statements(): array
    {
        $table = " ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        return [
            "CREATE TABLE IF NOT EXISTS users (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              username VARCHAR(191) COLLATE utf8mb4_bin NOT NULL UNIQUE,
              email VARCHAR(191) COLLATE utf8mb4_bin NOT NULL UNIQUE,
              password_hash VARCHAR(255) NOT NULL,
              role VARCHAR(50) NOT NULL DEFAULT 'admin',
              full_name VARCHAR(255) NOT NULL,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              account_status VARCHAR(20) NOT NULL DEFAULT 'Approved',
              employee_id VARCHAR(100) NULL,
              department VARCHAR(100) NULL,
              specialization VARCHAR(255) NULL,
              max_subjects INT NULL,
              student_record_id INT NULL,
              avatar_url MEDIUMTEXT NULL,
              reviewed_by INT NULL,
              reviewed_at DATETIME NULL,
              rejection_reason TEXT NULL,
              token_version INT NOT NULL DEFAULT 0
            )$table",

            "CREATE TABLE IF NOT EXISTS strands (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              code VARCHAR(50) NOT NULL UNIQUE,
              name VARCHAR(191) NOT NULL,
              track VARCHAR(100) NOT NULL,
              description TEXT NOT NULL,
              coordinator VARCHAR(191) NOT NULL,
              color VARCHAR(20) NOT NULL,
              active TINYINT NULL DEFAULT 1,
              target_careers TEXT NULL,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP
            )$table",

            "CREATE TABLE IF NOT EXISTS locations (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              name VARCHAR(191) NOT NULL,
              code VARCHAR(50) NOT NULL UNIQUE,
              category VARCHAR(100) NOT NULL,
              description TEXT NOT NULL,
              map_x DOUBLE NOT NULL,
              map_y DOUBLE NOT NULL,
              width DOUBLE NOT NULL,
              height DOUBLE NOT NULL,
              color VARCHAR(20) NULL,
              floors_count INT NULL DEFAULT 3,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP
            )$table",

            "CREATE TABLE IF NOT EXISTS rooms (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              room_number VARCHAR(50) NOT NULL UNIQUE,
              name VARCHAR(191) NOT NULL,
              building_id INT NOT NULL,
              floor INT NOT NULL,
              category VARCHAR(100) NOT NULL,
              capacity INT NULL DEFAULT 45,
              description TEXT NOT NULL,
              directions_from_gate TEXT NOT NULL,
              directions_from_lobby TEXT NOT NULL,
              assigned_strand VARCHAR(100) NULL,
              assigned_section VARCHAR(100) NULL,
              assigned_personnel VARCHAR(191) NULL,
              is_accessible TINYINT NULL DEFAULT 1,
              status VARCHAR(50) NULL DEFAULT 'Available',
              svg_x DOUBLE NULL,
              svg_y DOUBLE NULL,
              svg_width DOUBLE NULL,
              svg_height DOUBLE NULL,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              CONSTRAINT fk_rooms_building FOREIGN KEY (building_id) REFERENCES locations(id) ON DELETE CASCADE
            )$table",

            "CREATE TABLE IF NOT EXISTS students (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              student_id VARCHAR(64) NOT NULL UNIQUE,
              first_name VARCHAR(128) NOT NULL,
              last_name VARCHAR(128) NOT NULL,
              gender VARCHAR(20) NOT NULL,
              grade_level INT NOT NULL,
              strand_id INT NOT NULL,
              section VARCHAR(100) NOT NULL,
              status VARCHAR(30) NOT NULL DEFAULT 'Enrolled',
              contact_number VARCHAR(64) NULL,
              email VARCHAR(191) COLLATE utf8mb4_bin NULL,
              enrollment_date VARCHAR(32) NOT NULL,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              CONSTRAINT fk_students_strand FOREIGN KEY (strand_id) REFERENCES strands(id) ON DELETE RESTRICT
            )$table",

            "CREATE TABLE IF NOT EXISTS audit_logs (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              user_id INT NULL,
              user_name VARCHAR(191) NULL,
              action VARCHAR(100) NOT NULL,
              entity VARCHAR(100) NOT NULL,
              entity_id VARCHAR(100) NULL,
              details TEXT NOT NULL,
              ip_address VARCHAR(64) NULL,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              KEY idx_audit_logs_created_at (created_at)
            )$table",

            "CREATE TABLE IF NOT EXISTS subjects (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              code VARCHAR(50) NOT NULL,
              name VARCHAR(191) NOT NULL,
              term VARCHAR(50) NOT NULL,
              year_level INT NOT NULL,
              section VARCHAR(100) NOT NULL,
              status VARCHAR(30) NOT NULL DEFAULT 'Active',
              teacher_id INT NULL,
              academic_year VARCHAR(20) NOT NULL DEFAULT '2026-2027',
              semester VARCHAR(50) NOT NULL DEFAULT '1st Semester',
              max_students INT NULL DEFAULT 45,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              strand_id INT NULL,
              units DOUBLE NULL DEFAULT 1.0,
              subject_type VARCHAR(50) NULL DEFAULT 'Core',
              description TEXT NULL,
              CONSTRAINT fk_subjects_teacher FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE SET NULL
            )$table",

            "CREATE TABLE IF NOT EXISTS schedules (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              subject_id INT NULL,
              day VARCHAR(20) NOT NULL,
              time_start VARCHAR(10) NOT NULL,
              time_end VARCHAR(10) NOT NULL,
              room VARCHAR(100) NULL,
              section VARCHAR(100) NULL,
              status VARCHAR(30) NOT NULL DEFAULT 'Active',
              notify_students TINYINT NULL DEFAULT 0,
              teacher_id INT NULL,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              schedule_type VARCHAR(30) NOT NULL DEFAULT 'Regular',
              override_date VARCHAR(20) NULL,
              override_reason TEXT NULL,
              CONSTRAINT fk_schedules_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
              CONSTRAINT fk_schedules_teacher FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE SET NULL
            )$table",

            "CREATE TABLE IF NOT EXISTS attendance (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              subject_id INT NULL,
              student_id INT NULL,
              date VARCHAR(20) NOT NULL,
              status VARCHAR(30) NOT NULL DEFAULT 'Present',
              remarks TEXT NULL,
              teacher_id INT NULL,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              clock_in_time VARCHAR(30) NULL,
              source VARCHAR(30) NULL DEFAULT 'Faculty',
              UNIQUE KEY uq_attendance_subject_student_date (subject_id, student_id, date),
              KEY idx_attendance_student_date (student_id, date),
              CONSTRAINT fk_attendance_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
              CONSTRAINT fk_attendance_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
              CONSTRAINT fk_attendance_teacher FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE SET NULL
            )$table",

            "CREATE TABLE IF NOT EXISTS grade_periods (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              subject_id INT NULL,
              name VARCHAR(100) NOT NULL,
              weight DOUBLE NOT NULL DEFAULT 50.0,
              status VARCHAR(30) NOT NULL DEFAULT 'Not Set',
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              CONSTRAINT fk_grade_periods_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE
            )$table",

            "CREATE TABLE IF NOT EXISTS grade_components (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              period_id INT NULL,
              name VARCHAR(100) NOT NULL,
              weight DOUBLE NOT NULL DEFAULT 25.0,
              max_score DOUBLE NOT NULL DEFAULT 100.0,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              CONSTRAINT fk_grade_components_period FOREIGN KEY (period_id) REFERENCES grade_periods(id) ON DELETE CASCADE
            )$table",

            "CREATE TABLE IF NOT EXISTS scores (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              component_id INT NULL,
              student_id INT NULL,
              score DOUBLE NULL,
              remarks TEXT NULL,
              updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uq_scores_component_student (component_id, student_id),
              KEY idx_scores_student (student_id),
              CONSTRAINT fk_scores_component FOREIGN KEY (component_id) REFERENCES grade_components(id) ON DELETE CASCADE,
              CONSTRAINT fk_scores_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
            )$table",

            "CREATE TABLE IF NOT EXISTS absence_requests (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              student_id INT NULL,
              subject_id INT NULL,
              date_from VARCHAR(20) NOT NULL,
              date_to VARCHAR(20) NOT NULL,
              reason TEXT NOT NULL,
              status VARCHAR(30) NOT NULL DEFAULT 'Pending',
              teacher_id INT NULL,
              reviewed_at DATETIME NULL,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              CONSTRAINT fk_absence_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
              CONSTRAINT fk_absence_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
              CONSTRAINT fk_absence_teacher FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE SET NULL
            )$table",

            "CREATE TABLE IF NOT EXISTS team_groups (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              name VARCHAR(191) NOT NULL,
              subject_id INT NULL,
              description TEXT NULL,
              status VARCHAR(30) NOT NULL DEFAULT 'Active',
              teacher_id INT NULL,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              CONSTRAINT fk_team_groups_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
              CONSTRAINT fk_team_groups_teacher FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE SET NULL
            )$table",

            "CREATE TABLE IF NOT EXISTS team_members (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              team_id INT NULL,
              student_id INT NULL,
              role VARCHAR(50) NULL DEFAULT 'Member',
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uq_team_members_team_student (team_id, student_id),
              CONSTRAINT fk_team_members_team FOREIGN KEY (team_id) REFERENCES team_groups(id) ON DELETE CASCADE,
              CONSTRAINT fk_team_members_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
            )$table",

            "CREATE TABLE IF NOT EXISTS acknowledgments (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              student_id INT NULL,
              subject_id INT NULL,
              type VARCHAR(100) NOT NULL,
              signed TINYINT NULL DEFAULT 0,
              signature_data MEDIUMTEXT NULL,
              confirmed_at DATETIME NULL,
              teacher_id INT NULL,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              CONSTRAINT fk_ack_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
              CONSTRAINT fk_ack_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
              CONSTRAINT fk_ack_teacher FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE SET NULL
            )$table",

            "CREATE TABLE IF NOT EXISTS freedom_wall (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              poster_id INT NULL,
              content TEXT NOT NULL,
              is_anonymous TINYINT NULL DEFAULT 0,
              subject_id INT NULL,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              CONSTRAINT fk_fw_poster FOREIGN KEY (poster_id) REFERENCES users(id) ON DELETE SET NULL,
              CONSTRAINT fk_fw_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE SET NULL
            )$table",

            "CREATE TABLE IF NOT EXISTS academic_terms (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              academic_year VARCHAR(20) NOT NULL,
              semester VARCHAR(50) NOT NULL,
              name VARCHAR(191) NOT NULL,
              start_date VARCHAR(20) NULL,
              end_date VARCHAR(20) NULL,
              grading_periods TEXT NOT NULL,
              status VARCHAR(30) NOT NULL DEFAULT 'Active',
              is_current TINYINT NOT NULL DEFAULT 0,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP
            )$table",

            "CREATE TABLE IF NOT EXISTS academic_sections (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              name VARCHAR(100) NOT NULL,
              grade_level INT NOT NULL,
              strand_id INT NOT NULL,
              academic_year VARCHAR(20) NOT NULL DEFAULT '2026-2027',
              adviser_id INT NULL,
              room_id INT NULL,
              max_capacity INT NOT NULL DEFAULT 45,
              status VARCHAR(30) NOT NULL DEFAULT 'Active',
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uq_section_name_year (name, academic_year),
              CONSTRAINT fk_sections_strand FOREIGN KEY (strand_id) REFERENCES strands(id) ON DELETE CASCADE,
              CONSTRAINT fk_sections_adviser FOREIGN KEY (adviser_id) REFERENCES users(id) ON DELETE SET NULL,
              CONSTRAINT fk_sections_room FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE SET NULL
            )$table",

            "CREATE TABLE IF NOT EXISTS subject_enrollments (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              subject_id INT NOT NULL,
              student_id INT NOT NULL,
              status VARCHAR(30) NOT NULL DEFAULT 'Enrolled',
              enrolled_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uq_subject_enrollments_subject_student (subject_id, student_id),
              KEY idx_subject_enrollments_student_status (student_id, status),
              CONSTRAINT fk_enrollments_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
              CONSTRAINT fk_enrollments_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
            )$table",

            "CREATE TABLE IF NOT EXISTS student_tasks (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              user_id INT NOT NULL,
              title VARCHAR(255) NOT NULL,
              due_date VARCHAR(20) NULL,
              priority VARCHAR(20) NOT NULL DEFAULT 'Normal',
              completed TINYINT NOT NULL DEFAULT 0,
              completed_at DATETIME NULL,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              CONSTRAINT fk_tasks_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )$table",

            "CREATE TABLE IF NOT EXISTS announcements (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              subject_id INT NULL,
              author_id INT NULL,
              title VARCHAR(255) NOT NULL,
              content TEXT NOT NULL,
              category VARCHAR(100) NOT NULL DEFAULT 'Notices & Updates',
              due_date VARCHAR(20) NULL,
              section VARCHAR(100) NULL,
              status VARCHAR(30) NOT NULL DEFAULT 'Active',
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              CONSTRAINT fk_ann_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
              CONSTRAINT fk_ann_author FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE SET NULL
            )$table",

            "CREATE TABLE IF NOT EXISTS announcement_submissions (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              announcement_id INT NOT NULL,
              student_id INT NOT NULL,
              notes TEXT NULL,
              status VARCHAR(30) NOT NULL DEFAULT 'Submitted',
              submitted_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uq_announcement_submissions (announcement_id, student_id),
              CONSTRAINT fk_annsub_ann FOREIGN KEY (announcement_id) REFERENCES announcements(id) ON DELETE CASCADE,
              CONSTRAINT fk_annsub_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
            )$table",

            "CREATE TABLE IF NOT EXISTS peer_reviewers (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              subject_id INT NULL,
              author_user_id INT NULL,
              title VARCHAR(255) NOT NULL,
              topic VARCHAR(255) NULL,
              summary TEXT NOT NULL,
              resource_link TEXT NULL,
              helpful_count INT NOT NULL DEFAULT 0,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              CONSTRAINT fk_pr_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
              CONSTRAINT fk_pr_author FOREIGN KEY (author_user_id) REFERENCES users(id) ON DELETE CASCADE
            )$table",

            "CREATE TABLE IF NOT EXISTS course_feedback (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              student_id INT NOT NULL,
              subject_id INT NOT NULL,
              rating INT NOT NULL,
              comment TEXT NOT NULL,
              is_anonymous TINYINT NOT NULL DEFAULT 0,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              CONSTRAINT fk_cf_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
              CONSTRAINT fk_cf_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE
            )$table",

            "CREATE TABLE IF NOT EXISTS notifications (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              user_id INT NOT NULL,
              title VARCHAR(255) NOT NULL,
              message TEXT NOT NULL,
              type VARCHAR(30) NOT NULL DEFAULT 'info',
              link_tab VARCHAR(100) NULL,
              is_read TINYINT NOT NULL DEFAULT 0,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
              CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )$table",

            "CREATE TABLE IF NOT EXISTS smtp_settings (
              id INT NOT NULL PRIMARY KEY,
              enabled TINYINT NOT NULL DEFAULT 0,
              host VARCHAR(191) NOT NULL DEFAULT 'smtp.zppsu.edu.ph',
              port INT NOT NULL DEFAULT 587,
              security VARCHAR(30) NOT NULL DEFAULT 'STARTTLS',
              username VARCHAR(191) NULL DEFAULT '',
              password_encrypted VARCHAR(1024) NOT NULL DEFAULT '',
              sender_name VARCHAR(191) NOT NULL DEFAULT 'ZPPSU SHS Portal',
              sender_email VARCHAR(191) NOT NULL DEFAULT 'noreply@zppsu.edu.ph',
              notify_teacher_approval TINYINT NOT NULL DEFAULT 1,
              notify_schedule_override TINYINT NOT NULL DEFAULT 1,
              notify_absence_review TINYINT NOT NULL DEFAULT 1,
              notify_at_risk_alert TINYINT NOT NULL DEFAULT 0,
              last_test_status VARCHAR(30) NULL,
              last_test_message TEXT NULL,
              last_tested_at DATETIME NULL,
              updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP
            )$table",

            "CREATE TABLE IF NOT EXISTS email_dispatch_logs (
              id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
              recipient VARCHAR(191) NOT NULL,
              subject VARCHAR(255) NOT NULL,
              event_type VARCHAR(100) NOT NULL,
              status VARCHAR(30) NOT NULL,
              message TEXT NULL,
              created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP
            )$table",

            "CREATE TABLE IF NOT EXISTS system_policies (
              `key` VARCHAR(100) COLLATE utf8mb4_bin NOT NULL PRIMARY KEY,
              value TEXT NOT NULL,
              category VARCHAR(50) NOT NULL,
              description TEXT NULL,
              updated_by INT NULL,
              updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP
            )$table",

            "CREATE TABLE IF NOT EXISTS schema_migrations (
              version INT NOT NULL PRIMARY KEY,
              applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )$table",

            "CREATE TABLE IF NOT EXISTS rate_limit_buckets (
              bucket_key VARCHAR(191) NOT NULL PRIMARY KEY,
              count INT NOT NULL,
              reset_at BIGINT NOT NULL,
              KEY idx_rate_limit_reset (reset_at)
            )$table",
        ];
    }

    /** @return array<int, array{0:string,1:string,2:string,3:string}> */
    public static function defaultPolicies(): array
    {
        return [
            ['allow_teacher_registration', 'true', 'registration', 'Allow prospective faculty members to submit teacher registration requests for admin approval'],
            ['allow_student_registration', 'false', 'registration', 'Allow self-service student registration from the login portal'],
            ['require_teacher_approval', 'true', 'registration', 'Require administrator approval before new teacher accounts can sign in'],
            ['allow_student_profile_edits', 'true', 'registration', 'Allow students to update personal profile fields from MyStudent Profile'],
            ['allow_anonymous_freedom_wall', 'true', 'academic', 'Allow students and faculty to post anonymously on the Freedom Wall'],
            ['passing_grade_threshold', '75', 'academic', 'Minimum percentage score required for a passing subject standing'],
            ['grade_projection_enabled', 'true', 'academic', 'Enable interactive Grade Projector simulator in MyStudent portal'],
            ['at_risk_absence_limit', '7', 'attendance', 'Number of absences that triggers an At-Risk academic alert'],
            ['attendance_grace_minutes', '15', 'attendance', 'Grace window in minutes after class start before check-in is marked Tardy'],
            ['attendance_self_clock_in_enabled', 'true', 'attendance', 'Allow students to clock in to active class sessions from MyStudent'],
            ['min_password_length', '8', 'security', 'Minimum required length for account passwords'],
            ['jwt_session_hours', '24', 'security', 'Session token lifetime in hours'],
            ['audit_retention_days', '365', 'security', 'Retention period for system audit logs in days'],
            ['default_teacher_subject_limit', '10', 'capacity', 'Default maximum active subjects assigned to or created by a teacher'],
            ['default_subject_max_students', '45', 'capacity', 'Default maximum student enrollment capacity per subject'],
            ['max_student_enrolled_subjects', '10', 'capacity', 'Maximum active subject enrollments permitted per student per semester'],
            ['strict_capacity_enforcement', 'true', 'capacity', 'Block enrollment or subject creation when capacity or quota limits are reached'],
            ['allow_teacher_capacity_override', 'false', 'capacity', 'Allow faculty members to modify subject student caps beyond institutional defaults'],
        ];
    }
}
