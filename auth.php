<?php
declare(strict_types=1);

return function (Router $router): void {
    $router->group('/api/auth', [], function (Router $r): void {
        $r->get('/registration-policy', function (Request $req): void {
            Response::json([
                'allowTeacherRegistration' => Policies::bool('allow_teacher_registration', true),
                'allowStudentRegistration' => Config::publicRegistrationEnabled() || Policies::bool('allow_student_registration', false),
                'requireTeacherApproval' => Policies::bool('require_teacher_approval', true),
                'minPasswordLength' => Policies::number('min_password_length', 8),
            ]);
        });

        $r->post('/login', function (Request $req): void {
            try {
                $identifier = $req->input('identifier');
                $password = $req->input('password');
                if (!is_string($identifier) || !is_string($password) || js_trim($identifier) === '' || $password === '') {
                    Response::json(['error' => 'Username/Email and password are required.'], 400);
                    return;
                }
                $ident = js_trim($identifier);
                $user = Db::get('SELECT * FROM users WHERE username = ? OR email = ? LIMIT 1', [$ident, $ident]);
                if (!$user) {
                    Response::json(['error' => 'Invalid username/email or password.'], 401);
                    return;
                }
                if (!password_verify($password, (string) $user['password_hash'])) {
                    Response::json(['error' => 'Invalid username/email or password.'], 401);
                    return;
                }
                $accountStatus = $user['account_status'] ?: 'Approved';
                if ($accountStatus === 'Pending') {
                    Response::json(['error' => 'Your faculty account is pending administrator approval.'], 403);
                    return;
                }
                if ($accountStatus === 'Rejected') {
                    Response::json(['error' => 'Your account application was declined by the administrator.'], 403);
                    return;
                }
                if ($accountStatus === 'Suspended') {
                    Response::json(['error' => 'Your account has been suspended. Please contact your school administrator.'], 403);
                    return;
                }
                $jwtPayload = [
                    'id' => (int) $user['id'],
                    'username' => $user['username'],
                    'email' => $user['email'],
                    'role' => $user['role'],
                    'full_name' => $user['full_name'],
                    'token_version' => (int) ($user['token_version'] ?? 0),
                ];
                $sessionHours = max(1, min(168, (float) Policies::number('jwt_session_hours', 24)));
                $token = Auth::createToken($jwtPayload, (int) floor($sessionHours * 3600));
                Audit::log(
                    'USER_LOGIN',
                    'users',
                    (string) $user['id'],
                    $user['role'] . ' ' . $user['username'] . ' logged into system',
                    $user['full_name'],
                    (int) $user['id'],
                    $req->ip
                );
                Response::json([
                    'message' => 'Login successful',
                    'token' => $token,
                    'user' => Auth::buildUserPayload($user),
                ]);
            } catch (Throwable $e) {
                error_log('Login error: ' . $e->getMessage());
                Response::json(['error' => 'Internal server error during authentication.'], 500);
            }
        });

        $r->get('/me', function (Request $req): void {
            try {
                $user = Db::get('SELECT * FROM users WHERE id = ?', [$req->user['id']]);
                if (!$user) {
                    Response::json(['error' => 'User not found.'], 404);
                    return;
                }
                if (($user['account_status'] ?: 'Approved') !== 'Approved') {
                    Response::json(['error' => 'Your account is not currently active.'], 403);
                    return;
                }
                Response::json(['user' => Auth::buildUserPayload($user)]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Error fetching profile.'], 500);
            }
        }, [fn(Request $r) => Auth::authenticate($r)]);

        $r->post('/logout-everywhere', function (Request $req): void {
            try {
                Db::run('UPDATE users SET token_version = token_version + 1 WHERE id = ?', [$req->user['id']]);
                Audit::log(
                    'LOGOUT_EVERYWHERE',
                    'users',
                    (string) $req->user['id'],
                    'All active sessions revoked for ' . $req->user['username'],
                    $req->user['full_name'],
                    (int) $req->user['id'],
                    $req->ip
                );
                Response::json(['message' => 'All sessions have been revoked. Sign in again to continue.']);
            } catch (Throwable $e) {
                Response::json(['error' => 'Could not revoke active sessions.'], 500);
            }
        }, [fn(Request $r) => Auth::authenticate($r)]);

        $r->get('/users', function (Request $req): void {
            try {
                $users = Db::all(
                    'SELECT id, username, email, role, full_name, account_status, employee_id, department, specialization, max_subjects, created_at FROM users ORDER BY id ASC'
                );
                Response::json(['users' => $users]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Error fetching users list.'], 500);
            }
        }, [fn(Request $r) => Auth::authenticate($r), fn(Request $r) => Auth::requireAdmin($r)]);

        $r->post('/register-teacher', function (Request $req): void {
            if (!Policies::bool('allow_teacher_registration', true)) {
                Response::json(['error' => 'Teacher account applications are currently disabled by administrator policy.'], 403);
                return;
            }
            try {
                $fullName = $req->input('full_name');
                $username = $req->input('username');
                $email = $req->input('email');
                $password = $req->input('password');
                $employeeId = $req->input('employee_id', '');
                $department = $req->input('department', 'STEM');
                $specialization = $req->input('specialization', '');
                foreach ([$fullName, $username, $email] as $v) {
                    if (!is_string($v) || js_trim($v) === '') {
                        Response::json(['error' => 'Full Name, Username, Email, and Password are required.'], 400);
                        return;
                    }
                }
                if ($password === null || $password === '' || $password === false || $password === 0) {
                    Response::json(['error' => 'Full Name, Username, Email, and Password are required.'], 400);
                    return;
                }
                $minLen = Policies::number('min_password_length', 8);
                $passwordError = Security::validatePassword($password, $minLen);
                if ($passwordError !== null) {
                    Response::json(['error' => $passwordError], 400);
                    return;
                }
                $existing = Db::get('SELECT id FROM users WHERE username = ? OR email = ?', [js_trim($username), js_trim($email)]);
                if ($existing) {
                    Response::json(['error' => 'Username or email is already registered.'], 400);
                    return;
                }
                $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
                $requiresApproval = Policies::bool('require_teacher_approval', true);
                $initialStatus = $requiresApproval ? 'Pending' : 'Approved';
                $employee = is_string($employeeId) ? js_trim($employeeId) : '';
                $dept = is_string($department) ? js_trim($department) : '';
                $spec = is_string($specialization) ? js_trim($specialization) : '';
                $newUserId = Db::insert(
                    "INSERT INTO users (username, email, password_hash, role, full_name, account_status, employee_id, department, specialization) VALUES (?, ?, ?, 'teacher', ?, ?, ?, ?, ?)",
                    [
                        js_trim($username),
                        js_trim($email),
                        $hash,
                        js_trim($fullName),
                        $initialStatus,
                        $employee !== '' ? $employee : null,
                        $dept !== '' ? $dept : 'STEM',
                        $spec !== '' ? $spec : null,
                    ]
                );
                Audit::log(
                    'TEACHER_APPLICATION',
                    'users',
                    (string) $newUserId,
                    'Teacher account application submitted by ' . js_trim($fullName) . ' (' . js_trim($username) . ') — Status: ' . $initialStatus,
                    js_trim($fullName),
                    $newUserId,
                    $req->ip
                );
                $admins = Db::all("SELECT id FROM users WHERE role IN ('admin', 'administrator')");
                foreach ($admins as $adm) {
                    Db::run(
                        "INSERT INTO notifications (user_id, title, message, type, link_tab) VALUES (?, ?, ?, 'warning', 'admin-teachers')",
                        [
                            (int) $adm['id'],
                            'New Teacher Approval Request',
                            js_trim($fullName) . ' (' . (is_string($department) ? $department : '') . ') requested a Faculty account.',
                        ]
                    );
                }
                Response::json([
                    'message' => $initialStatus === 'Pending'
                        ? 'Teacher application submitted! An administrator will review and approve your account.'
                        : 'Teacher account created and activated.',
                    'account_status' => $initialStatus,
                ], 201);
            } catch (Throwable $e) {
                error_log('Teacher registration error: ' . $e->getMessage());
                Response::json(['error' => 'Failed to submit teacher application.'], 500);
            }
        });

        $r->post('/register', function (Request $req): void {
            if (!Config::publicRegistrationEnabled() && !Policies::bool('allow_student_registration', false)) {
                Response::json(['error' => 'Account registration is temporarily disabled. Contact your school administrator.'], 503);
                return;
            }
            try {
                $username = $req->input('username');
                $email = $req->input('email');
                $password = $req->input('password');
                $fullName = $req->input('full_name');
                $role = $req->input('role', 'student');
                foreach ([$username, $email, $fullName] as $v) {
                    if (!is_string($v) || js_trim($v) === '') {
                        Response::json(['error' => 'All fields (Username, Email, Full Name, Password) are required.'], 400);
                        return;
                    }
                }
                if (js_falsy($password)) {
                    Response::json(['error' => 'All fields (Username, Email, Full Name, Password) are required.'], 400);
                    return;
                }
                $passwordError = Security::validatePassword($password, Policies::number('min_password_length', 8));
                if ($passwordError !== null) {
                    Response::json(['error' => $passwordError], 400);
                    return;
                }
                $existing = Db::get('SELECT id FROM users WHERE username = ? OR email = ?', [$username, $email]);
                if ($existing) {
                    Response::json(['error' => 'Username or email is already registered.'], 400);
                    return;
                }
                $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
                $safeRole = $role === 'parent' ? 'parent' : 'student';
                $newUserId = Db::insert(
                    "INSERT INTO users (username, email, password_hash, role, full_name, account_status) VALUES (?, ?, ?, ?, ?, 'Approved')",
                    [js_trim($username), js_trim($email), $hash, $safeRole, js_trim($fullName)]
                );
                $userRow = Db::get('SELECT * FROM users WHERE id = ?', [$newUserId]);
                $payload = [
                    'id' => $newUserId,
                    'username' => js_trim($username),
                    'email' => js_trim($email),
                    'role' => $safeRole,
                    'full_name' => js_trim($fullName),
                    'token_version' => (int) ($userRow['token_version'] ?? 0),
                ];
                $token = Auth::createToken($payload, 24 * 3600);
                Audit::log(
                    'USER_REGISTER',
                    'users',
                    (string) $newUserId,
                    'Registered ' . $safeRole . ' account: ' . $username,
                    $fullName,
                    $newUserId,
                    $req->ip
                );
                Response::json([
                    'message' => 'Account created successfully.',
                    'token' => $token,
                    'user' => Auth::buildUserPayload($userRow),
                ], 201);
            } catch (Throwable $e) {
                error_log('Register error: ' . $e->getMessage());
                Response::json(['error' => 'Failed to create account.'], 500);
            }
        });

        $r->post('/register-applicant', function (Request $req): void {
            if (!Config::publicRegistrationEnabled() && !Policies::bool('allow_student_registration', false)) {
                Response::json(['error' => 'Applicant registration is temporarily disabled. Contact your school administrator.'], 503);
                return;
            }
            try {
                $firstName = $req->input('first_name');
                $lastName = $req->input('last_name');
                $gender = $req->input('gender', 'Male');
                $gradeLevel = $req->input('grade_level', 11);
                $strandCode = $req->input('strand_code', 'STEM');
                $applicantType = $req->input('applicant_type', 'Freshman');
                $username = $req->input('username');
                $email = $req->input('email');
                $password = $req->input('password');
                $contactNumber = $req->input('contact_number', '');

                if (js_falsy($firstName) || js_falsy($lastName) || js_falsy($username) || js_falsy($email) || js_falsy($password)) {
                    Response::json(['error' => 'Please complete all required applicant fields.'], 400);
                    return;
                }
                $passwordError = Security::validatePassword($password, Policies::number('min_password_length', 8));
                if ($passwordError !== null) {
                    Response::json(['error' => $passwordError], 400);
                    return;
                }
                $existing = Db::get('SELECT id FROM users WHERE username = ? OR email = ?', [$username, $email]);
                if ($existing) {
                    Response::json(['error' => 'Username or email is already in use.'], 400);
                    return;
                }
                $strand = Db::get('SELECT id, code FROM strands WHERE code = ?', [$strandCode]);
                if (!$strand) {
                    $strand = Db::get('SELECT id, code FROM strands LIMIT 1');
                }
                $studentId = 'ZPPSU-2026-' . random_int(1000, 9999);
                $today = gmdate('Y-m-d');
                $section = $strand['code'] . '-' . $gradeLevel . 'A';
                $stId = Db::insert(
                    "INSERT INTO students (student_id, first_name, last_name, gender, grade_level, strand_id, section, status, contact_number, email, enrollment_date) VALUES (?, ?, ?, ?, ?, ?, ?, 'Enrolled', ?, ?, ?)",
                    [
                        $studentId,
                        js_trim($firstName),
                        js_trim($lastName),
                        $gender,
                        js_int($gradeLevel),
                        (int) $strand['id'],
                        $section,
                        $contactNumber,
                        js_trim($email),
                        $today,
                    ]
                );
                $fullName = js_trim($firstName) . ' ' . js_trim($lastName) . ' (' . $applicantType . ' - ' . $strand['code'] . ')';
                $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
                $newUserId = Db::insert(
                    "INSERT INTO users (username, email, password_hash, role, full_name, account_status, student_record_id) VALUES (?, ?, ?, 'student', ?, 'Approved', ?)",
                    [js_trim($username), js_trim($email), $hash, $fullName, $stId]
                );
                $userRow = Db::get('SELECT * FROM users WHERE id = ?', [$newUserId]);
                $payload = [
                    'id' => $newUserId,
                    'username' => js_trim($username),
                    'email' => js_trim($email),
                    'role' => 'student',
                    'full_name' => $fullName,
                    'token_version' => (int) ($userRow['token_version'] ?? 0),
                ];
                $token = Auth::createToken($payload, 24 * 3600);
                Audit::log(
                    'APPLICANT_ENROLLED',
                    'students',
                    $studentId,
                    'New ' . $applicantType . ' applicant registered: ' . $firstName . ' ' . $lastName . ' (' . $strand['code'] . ')',
                    $fullName,
                    $newUserId,
                    $req->ip
                );
                Response::json([
                    'message' => 'Application submitted! Assigned Student ID: ' . $studentId,
                    'student_id' => $studentId,
                    'token' => $token,
                    'user' => Auth::buildUserPayload($userRow),
                ], 201);
            } catch (Throwable $e) {
                error_log('Applicant registration error: ' . $e->getMessage());
                Response::json(['error' => 'Failed to submit application.'], 500);
            }
        });

        $r->post('/reset-password', function (Request $req): void {
            Response::json([
                'error' => 'Self-service password reset is disabled until a verified recovery flow is configured. Contact your school administrator.',
            ], 410);
        });

        $r->post('/activate', function (Request $req): void {
            Response::json([
                'error' => 'Self-service account activation is disabled until identity verification is configured. Contact your school administrator.',
            ], 410);
        });
    });
};
