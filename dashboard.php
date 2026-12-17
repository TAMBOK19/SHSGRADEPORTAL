<?php
declare(strict_types=1);

return function (Router $router): void {
    $router->get('/api/dashboard/summary', function (Request $req): void {
        try {
            $studentCount = (int) Db::value("SELECT COUNT(*) FROM students WHERE status = 'Enrolled'");
            $totalStudents = (int) Db::value('SELECT COUNT(*) FROM students');
            $activeStrandsCount = (int) Db::value('SELECT COUNT(*) FROM strands WHERE active = 1');
            $classroomsCount = (int) Db::value("SELECT COUNT(*) FROM rooms WHERE category = 'Classroom'");
            $facilitiesCount = (int) Db::value("SELECT COUNT(*) FROM rooms WHERE category != 'Classroom'");
            $buildingsCount = (int) Db::value('SELECT COUNT(*) FROM locations');

            $strandStats = Db::all("
                SELECT
                    s.id,
                    s.code,
                    s.name,
                    s.track,
                    s.color,
                    s.coordinator,
                    COUNT(st.id) AS total_students,
                    CAST(SUM(CASE WHEN st.grade_level = 11 THEN 1 ELSE 0 END) AS SIGNED) AS grade_11_count,
                    CAST(SUM(CASE WHEN st.grade_level = 12 THEN 1 ELSE 0 END) AS SIGNED) AS grade_12_count,
                    CAST(SUM(CASE WHEN st.gender = 'Male' THEN 1 ELSE 0 END) AS SIGNED) AS male_count,
                    CAST(SUM(CASE WHEN st.gender = 'Female' THEN 1 ELSE 0 END) AS SIGNED) AS female_count
                FROM strands s
                LEFT JOIN students st ON s.id = st.strand_id
                WHERE s.active = 1
                GROUP BY s.id
                ORDER BY s.id ASC
            ");

            $gradeLevelStats = Db::all("
                SELECT
                    grade_level,
                    COUNT(*) AS total,
                    CAST(SUM(CASE WHEN gender = 'Male' THEN 1 ELSE 0 END) AS SIGNED) AS male,
                    CAST(SUM(CASE WHEN gender = 'Female' THEN 1 ELSE 0 END) AS SIGNED) AS female
                FROM students
                GROUP BY grade_level
                ORDER BY grade_level ASC
            ");

            $statusStats = Db::all('SELECT status, COUNT(*) AS count FROM students GROUP BY status');

            $roomCategoryStats = Db::all("
                SELECT
                    category,
                    COUNT(*) AS count,
                    CAST(SUM(capacity) AS SIGNED) AS total_capacity
                FROM rooms
                GROUP BY category
            ");

            Response::json([
                'summary' => [
                    'totalEnrolledStudents' => $studentCount,
                    'totalAllStudents' => $totalStudents,
                    'totalActiveStrands' => $activeStrandsCount,
                    'totalClassrooms' => $classroomsCount,
                    'totalFacilities' => $facilitiesCount,
                    'totalBuildings' => $buildingsCount,
                ],
                'strandDistribution' => $strandStats,
                'gradeLevelBreakdown' => $gradeLevelStats,
                'statusBreakdown' => $statusStats,
                'roomCategories' => $roomCategoryStats,
            ]);
        } catch (Throwable $e) {
            error_log('Error fetching dashboard summary: ' . $e->getMessage());
            Response::json(['error' => 'Failed to retrieve dashboard metrics.'], 500);
        }
    });
};
