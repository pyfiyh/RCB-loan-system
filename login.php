<?php
declare(strict_types=1);
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/config/db.php';

// Already fully logged in? Skip straight to the dashboard.
if (currentUser()) {
    header('Location: index.php');
    exit;
}

$error = null;
const MAX_ATTEMPTS = 5;
const LOCKOUT_MINUTES = 15;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf($_POST['csrf_token'] ?? null);

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $db = Database::getConnection();

    $stmt = $db->prepare(
        'SELECT id, username, password_hash, full_name, role, branch_name, phone_number,
                is_active, failed_login_attempts, locked_until
         FROM users WHERE username = :u'
    );
    $stmt->execute(['u' => $username]);
    $user = $stmt->fetch();

    if ($user && $user['locked_until'] && strtotime($user['locked_until']) > time()) {
        $minutesLeft = (int) ceil((strtotime($user['locked_until']) - time()) / 60);
        $error = "This account is temporarily locked after repeated failed sign-ins. Try again in {$minutesLeft} minute(s), or reset your password.";
    } elseif ($user && $user['is_active'] && password_verify($password, $user['password_hash'])) {
        // Correct password - log in directly, no OTP step.
        $db->prepare('UPDATE users SET failed_login_attempts = 0, locked_until = NULL WHERE id = :id')
           ->execute(['id' => $user['id']]);

        $userStmt = $db->prepare(
            'SELECT id, username, full_name, role, branch_name FROM users WHERE id = :id'
        );
        $userStmt->execute(['id' => $user['id']]);
        $_SESSION['user'] = $userStmt->fetch();

        header('Location: index.php');
        exit;
    } elseif ($user) {
        $attempts = $user['failed_login_attempts'] + 1;
        if ($attempts >= MAX_ATTEMPTS) {
            $db->prepare('UPDATE users SET failed_login_attempts = :a, locked_until = DATE_ADD(NOW(), INTERVAL :m MINUTE) WHERE id = :id')
               ->execute(['a' => $attempts, 'm' => LOCKOUT_MINUTES, 'id' => $user['id']]);
            $error = 'Too many failed attempts. This account is now locked for ' . LOCKOUT_MINUTES . ' minutes.';
        } else {
            $db->prepare('UPDATE users SET failed_login_attempts = :a WHERE id = :id')
               ->execute(['a' => $attempts, 'id' => $user['id']]);
            $remaining = MAX_ATTEMPTS - $attempts;
            $error = "Invalid username or password. {$remaining} attempt(s) remaining before this account is locked.";
        }
    } else {
        // Unknown username - same generic message, no user enumeration.
        $error = 'Invalid username or password.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>RCB Loan System — Sign In</title>
<link rel="stylesheet" href="assets/css/app.css">
</head>
<body>
  <div class="centered-page">
  <div class="container-narrow">
  <div class="auth-card">
    <div class="auth-title">
      <div class="auth-logo">RCB</div>
      <h1>Loan Tracking &amp; Approval System</h1>
      <p>Rural &amp; Community Bank Staff Portal</p>
    </div>

    <?php if ($error): ?>
      <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form method="POST">
      <?= csrfField() ?>
      <div class="field">
        <label class="label">Username</label>
        <input type="text" name="username" required autofocus class="input">
      </div>
      <div class="field">
        <label class="label">Password</label>
        <input type="password" name="password" required class="input">
      </div>
      <button type="submit" class="btn btn-primary btn-block">Sign In</button>
    </form>

    <div class="auth-footer">
      <a href="forgot_password.php" class="text-xs">Forgot your password?</a>
    </div>

    <div class="demo-box">
      <p class="font-medium text-muted" style="margin-bottom:4px;">Demo accounts (password: Password@123)</p>
      <p>ama.owusu (Branch Credit Officer) · kojo.mensah (Branch Manager)</p>
      <p>efua.asante (HO Credit Officer) · yaw.boateng (Risk &amp; Compliance)</p>
      <p>abena.darko (CEO) · kwame.addo (Board of Directors)</p>
    </div>
  </div>
  </div>
  </div>
</body>
</html>
