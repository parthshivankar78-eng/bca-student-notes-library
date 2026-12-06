<?php
// ============================================================
// forgot_password.php
// ============================================================
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

if (session_status() === PHP_SESSION_NONE) session_start();
if (is_logged_in()) { header('Location: dashboard.php'); exit; }

$message = '';
$isError = false;
$step    = (int) ($_POST['step'] ?? 1);
$role    = ($_POST['role'] ?? 'student') === 'admin' ? 'admin' : 'student';
$done    = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $message = 'Security error. Please try again.';
        $isError = true;
    } elseif ($step === 2) {
        $uid     = (int) ($_SESSION['otp_reset_uid'] ?? 0);
        $toEmail = (string) ($_SESSION['otp_reset_email'] ?? '');
        $result  = reset_password_with_otp(
            $uid,
            trim($_POST['otp'] ?? ''),
            $_POST['password'] ?? '',
            $_POST['confirm_password'] ?? '',
            $toEmail
        );
        if (isset($result['error'])) {
            $message = $result['error'];
            $isError = true;
        } else {
            unset($_SESSION['otp_reset_uid'], $_SESSION['otp_reset_email']);
            $message = $result['message'];
            $done    = true;
        }
    } else {
        $result = generate_password_reset_otp(
            $role,
            trim($_POST['roll_no'] ?? ''),
            trim($_POST['email'] ?? '')
        );
        if (isset($result['error'])) {
            $message = $result['error'];
            $isError = true;
            $step    = 1;
        } else {
            $_SESSION['otp_reset_uid']   = $result['user_id'];
            $_SESSION['otp_reset_email'] = $result['email'];
            $message = $result['message'];
            if (!empty($result['otp'])) {
                $message .= ' <br><small style="opacity:.75">[Local Mail Fallback] OTP: <strong>'
                          . htmlspecialchars($result['otp']) . '</strong></small>';
            }
            $step = 2;
        }
    }
}
$csrf_token = csrf_generate();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Forgot Password – <?= htmlspecialchars(APP_NAME) ?></title>
<link rel="stylesheet" href="assets/css/auth.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
</head>
<body class="auth-body">
<div class="auth-wrapper auth-wrapper--center">
  <div class="auth-card auth-card--narrow">
    <div class="auth-card-header">
      <div class="card-icon"><i class="fas fa-paper-plane"></i></div>
      <h2>Forgot Password</h2>
      <p>Reset your Student or Admin password using Email OTP.</p>
    </div>

    <?php if ($message): ?>
    <div class="alert <?= $isError ? 'alert-danger' : 'alert-success' ?>">
      <?= $message ?>
    </div>
    <?php endif; ?>

    <?php if ($done): ?>
      <p class="auth-switch"><a href="login.php"><i class="fas fa-sign-in-alt"></i> Sign in now</a></p>
    <?php elseif ($step === 2): ?>
    <form method="POST" action="forgot_password.php">
      <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
      <input type="hidden" name="step" value="2">
      <input type="hidden" name="role" value="<?= htmlspecialchars($role) ?>">

      <div class="form-group">
        <label for="otp">6-Digit OTP</label>
        <div class="input-icon">
          <i class="fas fa-key"></i>
          <input type="text" id="otp" name="otp" maxlength="6" placeholder="Enter 6-digit OTP" required autofocus>
        </div>
      </div>

      <div class="form-group">
        <label for="password">New Password</label>
        <div class="input-icon">
          <i class="fas fa-lock"></i>
          <input type="password" id="password" name="password" placeholder="Min 8 chars, A-z 0-9 !@#" required>
        </div>
      </div>

      <div class="form-group">
        <label for="confirm_password">Confirm Password</label>
        <div class="input-icon">
          <i class="fas fa-lock"></i>
          <input type="password" id="confirm_password" name="confirm_password" placeholder="Repeat password" required>
        </div>
      </div>

      <button type="submit" class="btn btn-primary btn-full">
        <i class="fas fa-check"></i> Verify OTP &amp; Reset Password
      </button>
    </form>
    <?php else: ?>
    <form method="POST" action="forgot_password.php">
      <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
      <input type="hidden" name="step" value="1">
      <input type="hidden" name="role" id="fpRoleInput" value="<?= htmlspecialchars($role) ?>">

      <div class="role-tabs" role="tablist">
        <button type="button" class="role-tab <?= $role === 'student' ? 'active' : '' ?>"
                onclick="setFpRole('student', this)">
          <i class="fas fa-user-graduate"></i> Student
        </button>
        <button type="button" class="role-tab <?= $role === 'admin' ? 'active' : '' ?>"
                onclick="setFpRole('admin', this)">
          <i class="fas fa-user-shield"></i> Admin
        </button>
      </div>

      <div class="form-group" id="fpRollGroup" <?= $role === 'admin' ? 'style="display:none;"' : '' ?>>
        <label for="roll_no">Student Roll No</label>
        <div class="input-icon">
          <i class="fas fa-id-badge"></i>
          <input type="text" id="roll_no" name="roll_no" placeholder="e.g. BCA2024001"
                 <?= $role === 'admin' ? 'disabled' : 'required' ?>>
        </div>
      </div>

      <div class="form-group">
        <label for="email">Email Address (for OTP)</label>
        <div class="input-icon">
          <i class="fas fa-envelope"></i>
          <input type="email" id="email" name="email" placeholder="you@example.com" required autofocus>
        </div>
      </div>

      <button type="submit" class="btn btn-primary btn-full">
        <i class="fas fa-paper-plane"></i> Send OTP to Email
      </button>
    </form>
    <script>
      function setFpRole(role, btn) {
        document.getElementById('fpRoleInput').value = role;
        document.querySelectorAll('.role-tab').forEach(b => b.classList.remove('active'));
        btn.classList.add('active');
        var rollGroup = document.getElementById('fpRollGroup');
        var rollInput = document.getElementById('roll_no');
        var isAdmin = role === 'admin';
        rollGroup.style.display = isAdmin ? 'none' : '';
        rollInput.disabled = isAdmin;
        rollInput.required = !isAdmin;
      }
    </script>
    <?php endif; ?>
    <p class="auth-switch"><a href="login.php"><i class="fas fa-arrow-left"></i> Back to login</a></p>
  </div>
</div>
</body>
</html>
