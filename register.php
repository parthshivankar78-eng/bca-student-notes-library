<?php
// ============================================================
// register.php  –  User Registration
// ============================================================

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

if (session_status() === PHP_SESSION_NONE) session_start();

// Redirect if already logged in
if (is_logged_in()) {
    header('Location: dashboard.php');
    exit;
}

$errors  = [];
$success = '';
$old     = [];  // repopulate form values

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF check
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Security token mismatch. Please try again.';
    } else {
        $old = [
            'roll_no' => htmlspecialchars(trim($_POST['roll_no'] ?? '')),
            'email'   => htmlspecialchars(trim($_POST['email'] ?? '')),
            'role'    => ($_POST['role'] ?? 'student') === 'admin' ? 'admin' : 'student',
        ];

        $result = register_user($_POST);

        if (isset($result['error'])) {
            $errors[] = $result['error'];
        } else {
            $success = $result['message'];
            $old = [];  // clear form
        }
    }
}

$activeRole = $old['role'] ?? 'student';
$csrf_token = csrf_generate();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Register – <?= htmlspecialchars(APP_NAME) ?></title>
<link rel="stylesheet" href="assets/css/auth.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
</head>
<body class="auth-body">

<div class="auth-wrapper">
  <!-- ─── Left panel ─── -->
  <div class="auth-brand">
    <div class="brand-content">
      <div class="brand-logo">
        <i class="fas fa-graduation-cap"></i>
      </div>
      <h1><?= htmlspecialchars(APP_NAME) ?></h1>
      <p>Manage your academic journey in one place.</p>
      <ul class="brand-features">
        <li><i class="fas fa-check-circle"></i> Track grades &amp; attendance</li>
        <li><i class="fas fa-check-circle"></i> Submit assignments online</li>
        <li><i class="fas fa-check-circle"></i> Real-time notifications</li>
        <li><i class="fas fa-check-circle"></i> Connect with teachers</li>
      </ul>
    </div>
  </div>

  <!-- ─── Form panel ─── -->
  <div class="auth-form-panel">
    <div class="auth-card">
      <div class="auth-card-header">
        <h2>Create Account</h2>
        <p>Choose your role and enter your credentials</p>
      </div>

      <!-- Success message -->
      <?php if ($success): ?>
      <div class="alert alert-success">
        <i class="fas fa-check-circle"></i>
        <div>
          <?= htmlspecialchars($success) ?>
          <div style="margin-top:8px;">
            <a href="login.php" style="font-weight:600;color:inherit;text-decoration:underline;">Sign in now &rarr;</a>
          </div>
        </div>
      </div>
      <?php endif; ?>

      <!-- Error messages -->
      <?php if ($errors): ?>
      <div class="alert alert-danger">
        <i class="fas fa-exclamation-circle"></i>
        <?= implode('<br>', array_map('htmlspecialchars', $errors)) ?>
      </div>
      <?php endif; ?>

      <?php if (!$success): ?>
      <form method="POST" action="register.php" id="registerForm" novalidate>
        <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
        <input type="hidden" name="role" id="roleInput" value="<?= htmlspecialchars($activeRole) ?>">

        <!-- ── Role Switcher ── -->
        <div class="role-tabs" role="tablist" aria-label="Account Role">
          <button type="button"
                  class="role-tab <?= $activeRole === 'student' ? 'active' : '' ?>"
                  data-role="student"
                  onclick="switchRegisterRole('student')">
            <i class="fas fa-user-graduate"></i> Student
          </button>
          <button type="button"
                  class="role-tab <?= $activeRole === 'admin' ? 'active' : '' ?>"
                  data-role="admin"
                  onclick="switchRegisterRole('admin')">
            <i class="fas fa-user-shield"></i> Admin
          </button>
        </div>

        <!-- ── Student Field: Roll No ── -->
        <div class="form-group" id="studentRollGroup" <?= $activeRole === 'admin' ? 'style="display:none;"' : '' ?>>
          <label for="roll_no">Roll No <span class="req">*</span></label>
          <div class="input-icon">
            <i class="fas fa-id-badge"></i>
            <input type="text" id="roll_no" name="roll_no"
                   value="<?= $old['roll_no'] ?? '' ?>"
                   placeholder="e.g. BCA2024001"
                   maxlength="30"
                   <?= $activeRole === 'admin' ? 'disabled' : 'required' ?>
                   autocomplete="username">
          </div>
          <small class="hint">2–30 chars (letters, numbers, -, _, /, .)</small>
        </div>

        <!-- ── Admin Field: Email ── -->
        <div class="form-group" id="adminEmailGroup" <?= $activeRole !== 'admin' ? 'style="display:none;"' : '' ?>>
          <label for="email">Admin Email <span class="req">*</span></label>
          <div class="input-icon">
            <i class="fas fa-envelope"></i>
            <input type="email" id="email" name="email"
                   value="<?= $old['email'] ?? '' ?>"
                   placeholder="admin@example.com"
                   maxlength="180"
                   <?= $activeRole !== 'admin' ? 'disabled' : 'required' ?>
                   autocomplete="email">
          </div>
        </div>

        <!-- ── Password ── -->
        <div class="form-group">
          <label for="password">Password <span class="req">*</span></label>
          <div class="input-icon">
            <i class="fas fa-key"></i>
            <input type="password" id="password" name="password"
                   placeholder="Min 8 chars, A-z 0-9 !@#"
                   required autocomplete="new-password">
            <button type="button" class="toggle-pw" onclick="togglePw('password')">
              <i class="fas fa-eye" id="eyeIcon_password"></i>
            </button>
          </div>
          <!-- Strength bar -->
          <div class="strength-wrap">
            <div class="strength-bar" id="strengthBar"></div>
          </div>
          <small class="strength-label" id="strengthLabel"></small>
        </div>

        <!-- Password rules checklist -->
        <div class="pw-rules">
          <span id="r-len"   class="rule"><i class="fas fa-circle"></i> 8+ characters</span>
          <span id="r-upper" class="rule"><i class="fas fa-circle"></i> Uppercase letter</span>
          <span id="r-lower" class="rule"><i class="fas fa-circle"></i> Lowercase letter</span>
          <span id="r-num"   class="rule"><i class="fas fa-circle"></i> Number</span>
          <span id="r-sym"   class="rule"><i class="fas fa-circle"></i> Special char</span>
        </div>

        <button type="submit" class="btn btn-primary btn-full" id="submitBtn">
          <i class="fas fa-user-plus"></i> Create Account
        </button>

        <p class="auth-switch">
          Already have an account? <a href="login.php">Sign in here</a>
        </p>
      </form>
      <?php endif; ?>

    </div><!-- .auth-card -->
  </div><!-- .auth-form-panel -->
</div><!-- .auth-wrapper -->

<script src="assets/js/auth.js"></script>
</body>
</html>
