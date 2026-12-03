<?php
declare(strict_types=1);
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/config/db.php';

if (currentUser()) {
    header('Location: index.php');
    exit;
}

$pendingUserId = getPendingOtpUserId();
if (!$pendingUserId) {
    header('Location: login.php');
    exit;
}

$error = null;
$db = Database::getConnection();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf($_POST['csrf_token'] ?? null);

    $code = trim($_POST['otp'] ?? '');

    $stmt = $db->prepare(
        'SELECT id, otp_hash, expires_at, used_at, attempts FROM login_otps
         WHERE user_id = :uid ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute(['uid' => $pendingUserId]);
    $otp = $stmt->fetch();

    if (!$otp || $otp['used_at'] || strtotime($otp['expires_at']) < time()) {
        $error = 'That code has expired. Please sign in again to request a new one.';
        clearPendingOtpUser();
    } elseif ($otp['attempts'] >= 5) {
        $error = 'Too many incorrect attempts. Please sign in again to request a new code.';
        clearPendingOtpUser();
    } elseif (password_verify($code, $otp['otp_hash'])) {
        $db->prepare('UPDATE login_otps SET used_at = NOW() WHERE id = :id')->execute(['id' => $otp['id']]);

        $userStmt = $db->prepare(
            'SELECT id, username, full_name, role, branch_name FROM users WHERE id = :id'
        );
        $userStmt->execute(['id' => $pendingUserId]);
        $_SESSION['user'] = $userStmt->fetch();

        clearPendingOtpUser();
        unset($_SESSION['dev_otp_preview']);
        header('Location: index.php');
        exit;
    } else {
        $db->prepare('UPDATE login_otps SET attempts = attempts + 1 WHERE id = :id')->execute(['id' => $otp['id']]);
        $error = 'Incorrect code. Please try again.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Verify Sign-In — RCB Loan System</title>
<link rel="stylesheet" href="assets/css/app.css">
</head>
<body>
  <div class="centered-page">
  <div class="container-narrow">
  <div class="auth-card">
    <div class="auth-title">
      <div class="auth-logo">RCB</div>
      <h1>Two-Factor Verification</h1>
      <p>Enter the 6-digit code sent to your registered phone.</p>
    </div>

    <?php if (!empty($_SESSION['dev_otp_preview'])): ?>
      <div class="alert alert-warning">
        <p class="font-medium" style="margin:0 0 4px;">Development mode — no SMS gateway configured</p>
        <p style="margin:0;"><?= htmlspecialchars($_SESSION['dev_otp_preview']) ?></p>
      </div>
    <?php endif; ?>

    <?php if ($error): ?>
      <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form method="POST">
      <?= csrfField() ?>
      <div class="field">
        <label class="label">6-digit code</label>
        <input type="text" name="otp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autofocus
               class="input otp-input">
      </div>
      <button type="submit" class="btn btn-primary btn-block">Verify &amp; Sign In</button>
    </form>

    <div class="auth-footer">
      <a href="login.php" class="text-xs text-faint">Cancel and start over</a>
    </div>
  </div>
  </div>
  </div>
</body>
</html>
