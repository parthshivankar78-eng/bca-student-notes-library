<?php
// ============================================================
// includes/auth.php  –  Auth helper functions
// ============================================================

require_once __DIR__ . '/../config/database.php';

// ── Brute-force settings ────────────────────────────────────
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOCKOUT_MINUTES',    15);
define('REMEMBER_ME_DAYS',   30);

// ============================================================
// CSRF helpers
// ============================================================

function csrf_generate(): string
{
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_verify(string $token): bool
{
    if (session_status() === PHP_SESSION_NONE) session_start();
    return isset($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

// ============================================================
// SCHEMA COMPATIBILITY
// ============================================================

function ensure_auth_schema(PDO $pdo): void
{
    static $checked = false;
    if ($checked) return;
    $checked = true;

    try {
        $col = $pdo->query("SHOW COLUMNS FROM users LIKE 'roll_no'")->fetch();
        if (!$col) {
            $pdo->exec("ALTER TABLE users
                ADD COLUMN roll_no VARCHAR(60) DEFAULT NULL UNIQUE AFTER username,
                MODIFY COLUMN full_name VARCHAR(120) NOT NULL DEFAULT '',
                MODIFY COLUMN email VARCHAR(180) DEFAULT NULL,
                MODIFY COLUMN username VARCHAR(60) DEFAULT NULL,
                ADD INDEX idx_roll_no (roll_no)");
        }
    } catch (Exception $e) {
        error_log('Auth schema check error: ' . $e->getMessage());
    }
}

// ============================================================
// REGISTRATION
// ============================================================

/**
 * Register a new user.
 * Students register with roll_no + password.
 * Admins register with email + password.
 * Returns ['success'=>true, 'user_id'=>...] or ['error'=>'...']
 */
function register_user(array $data): array
{
    $pdo = getDB();
    ensure_auth_schema($pdo);

    $role     = ($data['role'] ?? 'student') === 'admin' ? 'admin' : 'student';
    $password = $data['password'] ?? '';

    if (empty($password)) {
        return ['error' => 'Password is required.'];
    }

    // Password strength
    $pwd_error = validate_password_strength($password);
    if ($pwd_error) return ['error' => $pwd_error];

    if (isset($data['confirm_password']) && $data['confirm_password'] !== '' && $password !== $data['confirm_password']) {
        return ['error' => 'Passwords do not match.'];
    }

    $email     = null;
    $roll_no   = null;
    $username  = null;
    $full_name = '';

    if ($role === 'admin') {
        $email = strtolower(trim($data['email'] ?? ''));
        if (empty($email)) {
            return ['error' => 'Email is required for admin registration.'];
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['error' => 'Invalid email address.'];
        }

        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            return ['error' => 'An account with that email already exists.'];
        }

        $local     = strstr($email, '@', true);
        $full_name = $local ? substr($local, 0, 120) : 'Admin';
    } else {
        $roll_no = strtoupper(trim($data['roll_no'] ?? ''));
        if (empty($roll_no)) {
            return ['error' => 'Roll No is required.'];
        }
        if (!preg_match('/^[a-zA-Z0-9\-_\/\.]{2,30}$/', $roll_no)) {
            return ['error' => 'Roll No must be 2–30 characters (letters, numbers, -, _, /, .).'];
        }

        $stmt = $pdo->prepare('SELECT id FROM users WHERE roll_no = ? LIMIT 1');
        $stmt->execute([$roll_no]);
        if ($stmt->fetch()) {
            return ['error' => 'An account with that Roll No already exists.'];
        }

        $full_name = $roll_no;
    }

    // ── Hash password (Argon2ID preferred, bcrypt fallback) ─
    $hash = password_hash($password,
        defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT,
        ['cost' => 12]
    );

    // ── Email verification token ─────────────────────────────
    $verify_token   = bin2hex(random_bytes(32));
    $verify_expires = date('Y-m-d H:i:s', strtotime('+24 hours'));

    // ── Insert user ──────────────────────────────────────────
    $sql = '
        INSERT INTO users
            (full_name, email, username, roll_no, password_hash, role,
             verify_token, verify_expires, is_verified)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)
    ';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        $full_name, $email, $username, $roll_no, $hash, $role,
        $verify_token, $verify_expires
    ]);
    $user_id = (int) $pdo->lastInsertId();

    // ── Create student profile row ───────────────────────────
    if ($role === 'student') {
        $pdo->prepare('INSERT INTO student_profiles (user_id, student_id) VALUES (?, ?)')
            ->execute([$user_id, $roll_no]);
    }

    $msg = ($role === 'admin')
        ? 'Admin registration successful! You can now sign in with your email and password.'
        : 'Registration successful! You can now sign in with your Roll No and password.';

    return [
        'success'      => true,
        'user_id'      => $user_id,
        'verify_token' => $verify_token,
        'message'      => $msg,
    ];
}

// ============================================================
// LOGIN
// ============================================================

/**
 * Authenticate a user.
 * Returns ['success'=>true, 'user'=>[...]] or ['error'=>'...']
 */
function login_user(string $identifier, string $password, bool $remember_me = false): array
{
    $pdo = getDB();
    ensure_auth_schema($pdo);
    $ip  = get_client_ip();
    $ua  = $_SERVER['HTTP_USER_AGENT'] ?? '';

    $identifier = strtolower(trim($identifier));

    // ── Find user by email, username, or roll_no ─────────────
    $stmt = $pdo->prepare(
        'SELECT * FROM users WHERE email = ? OR username = ? OR roll_no = ? LIMIT 1'
    );
    $stmt->execute([$identifier, $identifier, strtoupper($identifier)]);
    $user = $stmt->fetch();

    // ── Account not found ────────────────────────────────────
    if (!$user) {
        log_login(null, $identifier, $ip, $ua, 'fail');
        return ['error' => 'Invalid credentials.'];
    }

    // ── Account disabled ─────────────────────────────────────
    if (!$user['is_active']) {
        return ['error' => 'Your account has been disabled. Contact support.'];
    }

    // ── Brute-force lock check ───────────────────────────────
    if ($user['locked_until'] && strtotime($user['locked_until']) > time()) {
        $mins = ceil((strtotime($user['locked_until']) - time()) / 60);
        log_login($user['id'], $identifier, $ip, $ua, 'locked');
        return ['error' => "Account temporarily locked. Try again in {$mins} minute(s)."];
    }

    // ── Verify password ──────────────────────────────────────
    if (!password_verify($password, $user['password_hash'])) {
        $attempts = (int)$user['login_attempts'] + 1;

        if ($attempts >= MAX_LOGIN_ATTEMPTS) {
            $locked_until = date('Y-m-d H:i:s', strtotime('+' . LOCKOUT_MINUTES . ' minutes'));
            $pdo->prepare('UPDATE users SET login_attempts=?, locked_until=? WHERE id=?')
                ->execute([$attempts, $locked_until, $user['id']]);
            log_login($user['id'], $identifier, $ip, $ua, 'locked');
            return ['error' => "Too many failed attempts. Account locked for " . LOCKOUT_MINUTES . " minutes."];
        }

        $pdo->prepare('UPDATE users SET login_attempts=? WHERE id=?')
            ->execute([$attempts, $user['id']]);
        log_login($user['id'], $identifier, $ip, $ua, 'fail');
        $left = MAX_LOGIN_ATTEMPTS - $attempts;
        return ['error' => "Invalid credentials. {$left} attempt(s) remaining."];
    }

    // ── Rehash if needed (algo upgrade) ─────────────────────
    if (password_needs_rehash($user['password_hash'],
        defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT,
        ['cost' => 12]
    )) {
        $newHash = password_hash($password,
            defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT,
            ['cost' => 12]
        );
        $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')
            ->execute([$newHash, $user['id']]);
    }

    // ── Reset failed attempts ────────────────────────────────
    $pdo->prepare('UPDATE users SET login_attempts=0, locked_until=NULL, last_login=NOW(), last_ip=? WHERE id=?')
        ->execute([$ip, $user['id']]);

    // ── Start session ────────────────────────────────────────
    if (session_status() === PHP_SESSION_NONE) session_start();
    session_regenerate_id(true);

    $_SESSION['user_id']   = $user['id'];
    $_SESSION['username']  = $user['username'] ?? $user['roll_no'] ?? $user['email'] ?? '';
    $_SESSION['full_name'] = $user['full_name'] ?: ($user['roll_no'] ?? $user['email'] ?? 'User');
    $_SESSION['role']      = $user['role'];
    $_SESSION['email']     = $user['email'] ?? '';
    $_SESSION['roll_no']   = $user['roll_no'] ?? '';
    $_SESSION['logged_in'] = true;

    // ── Remember-me cookie ───────────────────────────────────
    if ($remember_me) {
        $token      = bin2hex(random_bytes(32));
        $token_hash = hash('sha256', $token);
        $expires    = time() + (REMEMBER_ME_DAYS * 86400);
        $expires_dt = date('Y-m-d H:i:s', $expires);

        // Clean old tokens for this user
        $pdo->prepare('DELETE FROM remember_tokens WHERE user_id=?')->execute([$user['id']]);

        $pdo->prepare('INSERT INTO remember_tokens (user_id, token_hash, expires_at) VALUES (?,?,?)')
            ->execute([$user['id'], $token_hash, $expires_dt]);

        setcookie('remember_token', $user['id'] . ':' . $token, [
            'expires'  => $expires,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Strict',
            // 'secure' => true,  // uncomment on HTTPS
        ]);
    }

    log_login($user['id'], $identifier, $ip, $ua, 'success');

    return [
        'success' => true,
        'user'    => [
            'id'        => $user['id'],
            'full_name' => $user['full_name'],
            'username'  => $user['username'],
            'email'     => $user['email'],
            'role'      => $user['role'],
            'avatar'    => $user['avatar_url'],
        ],
    ];
}

// ============================================================
// LOGOUT
// ============================================================

function logout_user(): void
{
    if (session_status() === PHP_SESSION_NONE) session_start();

    // Delete remember-me token from DB
    if (isset($_SESSION['user_id'])) {
        if (isset($_COOKIE['remember_token'])) {
            [$uid, $rawToken] = explode(':', $_COOKIE['remember_token'], 2) + ['', ''];
            $tokenHash = hash('sha256', $rawToken);
            getDB()->prepare('DELETE FROM remember_tokens WHERE user_id=? AND token_hash=?')
                   ->execute([$uid, $tokenHash]);
        }
    }

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    setcookie('remember_token', '', time() - 42000, '/', '', false, true);
    session_destroy();
}

// ============================================================
// REMEMBER-ME auto-login
// ============================================================

function try_remember_me_login(): void
{
    if (is_logged_in()) return;
    if (empty($_COOKIE['remember_token'])) return;

    [$uid, $rawToken] = explode(':', $_COOKIE['remember_token'], 2) + ['', ''];
    if (!$uid || !$rawToken) return;

    $tokenHash = hash('sha256', $rawToken);
    $pdo = getDB();
    ensure_auth_schema($pdo);

    $stmt = $pdo->prepare(
        'SELECT rt.*, u.id, u.full_name, u.username, u.roll_no, u.email, u.role, u.is_active
         FROM remember_tokens rt
         JOIN users u ON u.id = rt.user_id
         WHERE rt.user_id=? AND rt.token_hash=? AND rt.expires_at > NOW()
         LIMIT 1'
    );
    $stmt->execute([$uid, $tokenHash]);
    $row = $stmt->fetch();

    if ($row && $row['is_active']) {
        if (session_status() === PHP_SESSION_NONE) session_start();
        session_regenerate_id(true);
        $_SESSION['user_id']   = $row['id'];
        $_SESSION['username']  = $row['username'] ?? $row['roll_no'] ?? $row['email'] ?? '';
        $_SESSION['full_name'] = $row['full_name'] ?: ($row['roll_no'] ?? $row['email'] ?? 'User');
        $_SESSION['role']      = $row['role'];
        $_SESSION['email']     = $row['email'] ?? '';
        $_SESSION['roll_no']   = $row['roll_no'] ?? '';
        $_SESSION['logged_in'] = true;
    }
}

// ============================================================
// UTILITIES
// ============================================================

function is_logged_in(): bool
{
    return !empty($_SESSION['logged_in']) && !empty($_SESSION['user_id']);
}

function require_login(string $redirect = 'login.php'): void
{
    try_remember_me_login();
    if (!is_logged_in()) {
        header('Location: ' . APP_URL . '/' . $redirect);
        exit;
    }
}

function require_role(string $role): void
{
    require_login();
    if ($_SESSION['role'] !== $role) {
        header('Location: ' . APP_URL . '/dashboard.php');
        exit;
    }
}

function get_client_ip(): string
{
    foreach (['HTTP_CLIENT_IP','HTTP_X_FORWARDED_FOR','REMOTE_ADDR'] as $k) {
        if (!empty($_SERVER[$k])) {
            $ip = trim(explode(',', $_SERVER[$k])[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
    }
    return '0.0.0.0';
}

function log_login(?int $user_id, string $identifier, string $ip, string $ua, string $status): void
{
    try {
        getDB()->prepare(
            'INSERT INTO login_logs (user_id, identifier, ip_address, user_agent, status)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$user_id, $identifier, $ip, $ua, $status]);
    } catch (Exception $e) {
        error_log('Login log error: ' . $e->getMessage());
    }
}

/**
 * Returns null on success, or an error message string.
 */
function validate_password_strength(string $password): ?string
{
    if (strlen($password) < 8) {
        return 'Password must be at least 8 characters.';
    }
    if (!preg_match('/[A-Z]/', $password)) {
        return 'Password must contain at least one uppercase letter.';
    }
    if (!preg_match('/[a-z]/', $password)) {
        return 'Password must contain at least one lowercase letter.';
    }
    if (!preg_match('/[0-9]/', $password)) {
        return 'Password must contain at least one number.';
    }
    if (!preg_match('/[\W_]/', $password)) {
        return 'Password must contain at least one special character (!@#$%^&*...).';
    }
    return null;
}

// ============================================================
// PASSWORD RESET (token generation)
// ============================================================

function generate_password_reset_token(string $email): array
{
    $pdo   = getDB();
    $email = strtolower(trim($email));

    $stmt = $pdo->prepare('SELECT id FROM users WHERE email=? AND is_active=1 LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    // Always return success to prevent email enumeration
    if (!$user) {
        return ['success' => true, 'message' => 'If that email is registered, a reset link has been sent.'];
    }

    $token   = bin2hex(random_bytes(32));
    $expires = date('Y-m-d H:i:s', strtotime('+1 hour'));

    $pdo->prepare('UPDATE users SET reset_token=?, reset_expires=? WHERE id=?')
        ->execute([$token, $expires, $user['id']]);

    // In production: send email with link APP_URL/reset_password.php?token=$token
    return [
        'success' => true,
        'token'   => $token,   // remove in production
        'message' => 'If that email is registered, a reset link has been sent.',
    ];
}

function reset_password(string $token, string $new_password, string $confirm): array
{
    if ($new_password !== $confirm) {
        return ['error' => 'Passwords do not match.'];
    }

    $err = validate_password_strength($new_password);
    if ($err) return ['error' => $err];

    $pdo  = getDB();
    $stmt = $pdo->prepare(
        'SELECT id FROM users WHERE reset_token=? AND reset_expires > NOW() LIMIT 1'
    );
    $stmt->execute([$token]);
    $user = $stmt->fetch();

    if (!$user) {
        return ['error' => 'Invalid or expired reset link.'];
    }

    $hash = password_hash($new_password,
        defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT,
        ['cost' => 12]
    );

    $pdo->prepare(
        'UPDATE users SET password_hash=?, reset_token=NULL, reset_expires=NULL,
         login_attempts=0, locked_until=NULL WHERE id=?'
    )->execute([$hash, $user['id']]);

    return ['success' => true, 'message' => 'Password reset successfully. You can now log in.'];
}

function generate_password_reset_otp(string $role, string $identifier, string $email): array
{
    $pdo = getDB();
    ensure_auth_schema($pdo);

    $role       = $role === 'admin' ? 'admin' : 'student';
    $email      = strtolower(trim($email));
    $identifier = trim($identifier);

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['error' => 'Please enter a valid email address.'];
    }

    if ($role === 'admin') {
        $stmt = $pdo->prepare('SELECT id, full_name, email FROM users WHERE role="admin" AND email=? AND is_active=1 LIMIT 1');
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        if (!$user) {
            return ['error' => 'No active Admin account found with that email address.'];
        }
    } else {
        if ($identifier === '') {
            return ['error' => 'Please enter your Roll No.'];
        }
        $stmt = $pdo->prepare(
            'SELECT id, full_name, roll_no, email FROM users
             WHERE role="student" AND (roll_no=? OR username=? OR email=?) AND is_active=1 LIMIT 1'
        );
        $stmt->execute([strtoupper($identifier), strtolower($identifier), strtolower($identifier)]);
        $user = $stmt->fetch();
        if (!$user) {
            return ['error' => 'No active Student account found with that Roll No.'];
        }
    }

    $otp     = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $otpHash = hash('sha256', $otp);
    $expires = date('Y-m-d H:i:s', strtotime('+10 minutes'));

    $pdo->prepare('UPDATE users SET reset_token=?, reset_expires=? WHERE id=?')
        ->execute([$otpHash, $expires, $user['id']]);

    $subject = APP_NAME . ' - Password Reset OTP';
    $body    = "Hello,\n\nYour 6-digit OTP to reset your password is: {$otp}\nValid for 10 minutes.\n";
    $headers = 'From: no-reply@localhost';
    $sent    = @mail($email, $subject, $body, $headers);

    return [
        'success'   => true,
        'user_id'   => (int) $user['id'],
        'email'     => $email,
        'mail_sent' => $sent,
        'otp'       => $sent ? null : $otp,
        'message'   => $sent
            ? "A 6-digit OTP has been sent to {$email}."
            : "OTP generated for {$email}.",
    ];
}

function reset_password_with_otp(int $user_id, string $otp, string $new_password, string $confirm, string $email = ''): array
{
    if ($new_password !== $confirm) {
        return ['error' => 'Passwords do not match.'];
    }

    $err = validate_password_strength($new_password);
    if ($err) return ['error' => $err];

    $pdo     = getDB();
    $otpHash = hash('sha256', trim($otp));
    $stmt    = $pdo->prepare(
        'SELECT id, email FROM users WHERE id=? AND reset_token=? AND reset_expires > NOW() LIMIT 1'
    );
    $stmt->execute([$user_id, $otpHash]);
    $user = $stmt->fetch();

    if (!$user) {
        return ['error' => 'Invalid or expired OTP. Please request a new one.'];
    }

    $hash = password_hash($new_password,
        defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT,
        ['cost' => 12]
    );

    $emailToSave = $user['email'];
    if (empty($emailToSave) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $emailToSave = strtolower(trim($email));
    }

    $pdo->prepare(
        'UPDATE users SET password_hash=?, email=?, reset_token=NULL, reset_expires=NULL,
         login_attempts=0, locked_until=NULL WHERE id=?'
    )->execute([$hash, $emailToSave, $user['id']]);

    return ['success' => true, 'message' => 'Password reset successfully. You can now sign in.'];
}
